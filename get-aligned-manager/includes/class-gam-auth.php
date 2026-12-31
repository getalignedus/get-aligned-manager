<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Key authentication for this plugin's routes only. A key never signs anyone in to wp-admin
 * or to WordPress's own REST API.
 */
class GAM_Auth {

	const MAX_FAILURES   = 10;  // Failed attempts per IP ...
	const FAILURE_WINDOW = 600; // ... per 10 minutes before a 429.

	private static $current_key = null;

	/**
	 * Capabilities lent to the automation user while one full-access action runs. Never stored.
	 *
	 * @var string[]
	 */
	private static $lent_caps = array();

	private static $denial_logged = false;

	// Never lent, whatever an action or a custom post type asks for.
	const NEVER_CAPS = array(
		'manage_options', 'unfiltered_html', 'unfiltered_upload', 'list_users', 'create_users', 'edit_users', 'delete_users',
		'promote_users', 'remove_users', 'add_users', 'edit_files', 'edit_plugins', 'edit_themes', 'delete_plugins', 'delete_themes',
		'delete_site', 'export', 'import', 'manage_network', 'manage_sites', 'manage_network_users', 'manage_network_plugins',
		'manage_network_themes', 'manage_network_options', 'setup_network', 'upgrade_network', 'administrator', 'do_not_allow',
	);

	public static function init() {
		// The automation user can never sign in with a password or an application password.
		add_filter( 'authenticate', array( __CLASS__, 'block_interactive_login' ), 100, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'block_app_passwords' ), 10, 2 );
		add_filter( 'user_has_cap', array( __CLASS__, 'lend_caps' ), 10, 4 );
	}

	public static function block_interactive_login( $user, $username ) {
		if ( $user instanceof WP_User && in_array( GAM_ROLE, (array) $user->roles, true ) ) {
			return new WP_Error( 'gam_no_login', __( 'This account is for the automation API only.', 'get-aligned-manager' ) );
		}
		return $user;
	}

	public static function block_app_passwords( $available, $user ) {
		if ( $user instanceof WP_User && in_array( GAM_ROLE, (array) $user->roles, true ) ) {
			return false;
		}
		return $available;
	}

	public static function current_key_id() {
		return self::$current_key ? self::$current_key['id'] : '';
	}

	public static function client_ip() {
		// REMOTE_ADDR only: forwarded headers are easy to fake. Hosts behind a proxy can filter this.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'gam_client_ip', $ip );
	}

	/**
	 * permission_callback for every route. Returns true or WP_Error.
	 */
	public static function check( WP_REST_Request $request ) {
		if ( ! is_ssl() && ! apply_filters( 'gam_allow_http', false ) ) {
			return new WP_Error( 'gam_https_required', __( 'HTTPS is required.', 'get-aligned-manager' ), array( 'status' => 403 ) );
		}

		// A valid key always gets through: automation often runs from shared cloud addresses,
		// so other people's failed attempts must not lock it out. Invalid attempts are slowed per IP.
		$presented = self::presented_key( $request );
		$record    = $presented ? GAM_Keys::verify( $presented ) : null;
		if ( ! $record ) {
			$ip_key = 'gam_fail_' . md5( self::client_ip() );
			$fails  = (int) get_transient( $ip_key );
			if ( $fails >= self::MAX_FAILURES ) {
				return new WP_Error( 'gam_rate_limited', __( 'Too many failed attempts. Try again in a few minutes.', 'get-aligned-manager' ), array( 'status' => 429 ) );
			}
			set_transient( $ip_key, $fails + 1, self::FAILURE_WINDOW );
			if ( $presented ) {
				GAM_Log::add( 'auth', 'denied', 'Invalid or revoked key', 0, '-' );
			}
			return new WP_Error( 'gam_unauthorized', __( 'A valid automation key is required.', 'get-aligned-manager' ), array( 'status' => 401 ) );
		}

		if ( ! GAM_Settings::get( 'enabled' ) ) {
			return new WP_Error( 'gam_disabled', __( 'Automation is switched off for this site.', 'get-aligned-manager' ), array( 'status' => 503 ) );
		}

		$user = get_user_by( 'id', (int) $record['user_id'] );
		if ( ! $user || ! in_array( GAM_ROLE, (array) $user->roles, true ) ) {
			return new WP_Error( 'gam_bad_user', __( 'The automation user for this key is missing or has the wrong role.', 'get-aligned-manager' ), array( 'status' => 403 ) );
		}

		self::$current_key = $record;
		wp_set_current_user( $user->ID );
		GAM_Keys::touch( $record['id'] );
		return true;
	}

	/**
	 * permission_callback for every full-access route: a valid key, of level "full", on a site
	 * where the administrator switched full access on.
	 */
	public static function check_full( WP_REST_Request $request ) {
		$ok = self::check( $request );
		if ( true !== $ok ) {
			return $ok;
		}
		$error = self::full_error();
		if ( $error ) {
			if ( ! self::$denial_logged ) {
				self::$denial_logged = true; // WordPress asks again when it builds the Allow header.
				GAM_Log::add( 'full.denied', 'denied', $request->get_method() . ' ' . $request->get_route() . ': ' . $error->get_error_code() );
			}
			return $error;
		}
		return true;
	}

	/**
	 * Why the current key may not use full access, or null if it may.
	 */
	public static function full_error() {
		if ( ! self::$current_key || GAM_Keys::LEVEL_FULL !== GAM_Keys::level( self::$current_key ) ) {
			return new WP_Error( 'gam_full_required', __( 'This needs a full access key. This key can only publish blog posts and images.', 'get-aligned-manager' ), array( 'status' => 403 ) );
		}
		if ( ! GAM_Settings::get( 'enabled' ) ) {
			return new WP_Error( 'gam_disabled', __( 'Automation is switched off for this site.', 'get-aligned-manager' ), array( 'status' => 503 ) );
		}
		if ( ! GAM_Settings::get( 'allow_full' ) ) {
			return new WP_Error( 'gam_full_off', __( 'Full site access is switched off on this site. An administrator can turn it on under Settings > Get Aligned Manager.', 'get-aligned-manager' ), array( 'status' => 403 ) );
		}
		return null;
	}

	public static function is_full() {
		return self::$current_key && null === self::full_error();
	}

	/**
	 * Run a callback with extra capabilities for the automation user, then take them away again.
	 * The role in the database is never changed, so blog keys and stolen cookies gain nothing.
	 */
	public static function with_caps( $caps, $callback ) {
		$before          = self::$lent_caps;
		self::$lent_caps = self::is_full() ? array_diff( $caps, self::NEVER_CAPS ) : array();
		try {
			return call_user_func( $callback );
		} finally {
			self::$lent_caps = $before;
		}
	}

	public static function lend_caps( $allcaps, $caps, $args, $user ) {
		if ( self::$lent_caps && self::$current_key && $user instanceof WP_User && (int) $user->ID === (int) self::$current_key['user_id'] ) {
			foreach ( self::$lent_caps as $cap ) {
				$allcaps[ $cap ] = true;
			}
		}
		return $allcaps;
	}

	private static function presented_key( WP_REST_Request $request ) {
		$header = (string) $request->get_header( 'x_gam_key' );
		if ( '' !== $header ) {
			return $header;
		}
		$auth = (string) $request->get_header( 'authorization' );
		if ( preg_match( '/^Bearer\s+(gam_\S+)$/i', $auth, $m ) ) {
			return $m[1];
		}
		return '';
	}
}
