<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * API keys. A key looks like  gam_<12 hex id>.<40 char secret>.
 * Only a SHA-256 hash of the secret is stored; the full key is shown once, when it is created.
 *
 * Every key has a level: "blog" (posts and images only), "full" (the whole site) or "admin" (also users,
 * deleting for good, and everything else an administrator can do).
 * A record without a level, or with anything unexpected in it, is a blog key.
 */
class GAM_Keys {

	const OPTION     = 'gam_keys';
	const LEVEL_BLOG = 'blog';
	const LEVEL_FULL  = 'full';
	const LEVEL_ADMIN = 'admin';

	/** Is the plugin itself writing the keys? See GAM_Auth::shield(). */
	public static $saving = false;

	public static function all() {
		$keys = get_option( self::OPTION );
		return is_array( $keys ) ? $keys : array();
	}

	private static function save( $keys ) {
		self::$saving = true;
		update_option( self::OPTION, $keys, false );
		self::$saving = false;
	}

	public static function get( $id ) {
		$keys = self::all();
		return isset( $keys[ $id ] ) ? $keys[ $id ] : null;
	}

	/**
	 * The level of a key record. Only the exact values "full" and "admin" give more than blog access.
	 */
	public static function level( $record ) {
		$level = is_array( $record ) && isset( $record['level'] ) ? $record['level'] : '';
		return in_array( $level, array( self::LEVEL_FULL, self::LEVEL_ADMIN ), true ) ? $level : self::LEVEL_BLOG;
	}

	/**
	 * May the current user create full keys and change the full-access switches?
	 * Only administrators signed in to wp-admin, never an API request. Some sites give other roles
	 * manage_options, so this also needs the right to manage users.
	 */
	public static function can_manage_full() {
		return is_admin()
			&& '' === GAM_Auth::current_key_id()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& current_user_can( 'manage_options' )
			&& current_user_can( 'delete_users' );
	}

	/**
	 * Create a key. Returns array( 'id' => ..., 'key' => full key string ) or WP_Error.
	 */
	public static function create( $label, $level = self::LEVEL_BLOG ) {
		if ( '' !== GAM_Auth::current_key_id() ) {
			return new WP_Error( 'gam_not_allowed', __( 'Keys cannot be created through the API.', 'get-aligned-manager' ) );
		}
		if ( self::LEVEL_BLOG !== $level && ( ! in_array( $level, array( self::LEVEL_FULL, self::LEVEL_ADMIN ), true ) || ! self::can_manage_full() ) ) {
			return new WP_Error( 'gam_not_allowed', __( 'Only an administrator signed in to wp-admin can create a full access key.', 'get-aligned-manager' ) );
		}
		$user_id = self::automation_user_id( true );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$id     = bin2hex( random_bytes( 6 ) );
		$secret = self::random_secret( 40 );
		$keys   = self::all();
		$keys[ $id ] = array(
			'id'            => $id,
			'label'         => sanitize_text_field( $label ? $label : __( 'Automation key', 'get-aligned-manager' ) ),
			'hash'          => hash( 'sha256', $secret ),
			'user_id'       => (int) $user_id,
			'level'         => $level,
			'created_gmt'   => gmdate( 'Y-m-d H:i:s' ),
			'created_by'    => get_current_user_id(),
			'last_used_gmt' => '',
			'last_ip'       => '',
			'revoked'       => false,
		);
		self::save( $keys );
		GAM_Log::add( 'key.create', 'ok', ( self::LEVEL_ADMIN === $level ? 'ADMINISTRATOR ACCESS key "' : ( self::LEVEL_FULL === $level ? 'FULL ACCESS key "' : 'Key "' ) ) . $keys[ $id ]['label'] . '" created by user ' . get_current_user_id(), 0, $id );
		return array(
			'id'  => $id,
			'key' => 'gam_' . $id . '.' . $secret,
		);
	}

	public static function revoke( $id ) {
		$keys = self::all();
		if ( ! isset( $keys[ $id ] ) ) {
			return false;
		}
		$keys[ $id ]['revoked'] = true;
		self::save( $keys );
		GAM_Log::add( 'key.revoke', 'ok', 'Key "' . $keys[ $id ]['label'] . '" revoked by user ' . get_current_user_id(), 0, $id );
		return true;
	}

	public static function delete( $id ) {
		$keys = self::all();
		if ( ! isset( $keys[ $id ] ) || empty( $keys[ $id ]['revoked'] ) ) {
			return false; // Only revoked keys can be deleted, so a live key is never removed by accident.
		}
		unset( $keys[ $id ] );
		self::save( $keys );
		return true;
	}

	/**
	 * Check a presented key string. Returns the key record or null.
	 */
	public static function verify( $presented ) {
		$presented = trim( (string) $presented );
		if ( ! preg_match( '/^gam_([a-f0-9]{12})\.([A-Za-z0-9]{40})$/', $presented, $m ) ) {
			return null;
		}
		$record = self::get( $m[1] );
		if ( ! $record || ! empty( $record['revoked'] ) ) {
			// Still hash, so timing does not reveal whether the id exists.
			hash_equals( str_repeat( '0', 64 ), hash( 'sha256', $m[2] ) );
			return null;
		}
		if ( ! hash_equals( $record['hash'], hash( 'sha256', $m[2] ) ) ) {
			return null;
		}
		return $record;
	}

	public static function touch( $id ) {
		$keys = self::all();
		if ( ! isset( $keys[ $id ] ) ) {
			return;
		}
		// Write at most once a minute to avoid churning the option.
		$last = $keys[ $id ]['last_used_gmt'] ? strtotime( $keys[ $id ]['last_used_gmt'] . ' UTC' ) : 0;
		if ( time() - $last < 60 ) {
			return;
		}
		$keys[ $id ]['last_used_gmt'] = gmdate( 'Y-m-d H:i:s' );
		$keys[ $id ]['last_ip']       = GAM_Auth::client_ip();
		self::save( $keys );
	}

	/**
	 * The dedicated automation user. It has the Automation role and cannot sign in to wp-admin.
	 */
	public static function automation_user_id( $create = false ) {
		$user = get_user_by( 'login', GAM_USER_LOGIN );
		if ( $user ) {
			if ( ! in_array( GAM_ROLE, (array) $user->roles, true ) ) {
				// Never take over an existing account that someone else made with this login.
				return new WP_Error( 'gam_user_conflict', __( 'A user named "get-aligned-manager" already exists without the Automation role. Rename or remove it, then try again.', 'get-aligned-manager' ) );
			}
			return (int) $user->ID;
		}
		if ( ! $create ) {
			return 0;
		}
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );
		$email = 'automation+' . bin2hex( random_bytes( 3 ) ) . '@' . ( $host ? $host : 'example.invalid' );
		$id    = wp_insert_user(
			array(
				'user_login'   => GAM_USER_LOGIN,
				'user_pass'    => self::random_secret( 64 ),
				'user_email'   => $email,
				'display_name' => __( 'Automation', 'get-aligned-manager' ),
				'role'         => GAM_ROLE,
			)
		);
		return $id;
	}

	private static function random_secret( $length ) {
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$max      = strlen( $alphabet ) - 1;
		$out      = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, $max ) ];
		}
		return $out;
	}
}
