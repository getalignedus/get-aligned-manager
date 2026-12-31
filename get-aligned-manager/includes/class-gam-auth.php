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

	public static function init() {
		// The automation user can never sign in with a password or an application password.
		add_filter( 'authenticate', array( __CLASS__, 'block_interactive_login' ), 100, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'block_app_passwords' ), 10, 2 );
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
