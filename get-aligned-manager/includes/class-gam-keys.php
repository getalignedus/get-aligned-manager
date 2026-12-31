<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * API keys. A key looks like  gam_<12 hex id>.<40 char secret>.
 * Only a SHA-256 hash of the secret is stored; the full key is shown once, when it is created.
 */
class GAM_Keys {

	const OPTION = 'gam_keys';

	public static function all() {
		$keys = get_option( self::OPTION );
		return is_array( $keys ) ? $keys : array();
	}

	private static function save( $keys ) {
		update_option( self::OPTION, $keys, false );
	}

	public static function get( $id ) {
		$keys = self::all();
		return isset( $keys[ $id ] ) ? $keys[ $id ] : null;
	}

	/**
	 * Create a key. Returns array( 'id' => ..., 'key' => full key string ) or WP_Error.
	 */
	public static function create( $label ) {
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
			'created_gmt'   => gmdate( 'Y-m-d H:i:s' ),
			'created_by'    => get_current_user_id(),
			'last_used_gmt' => '',
			'last_ip'       => '',
			'revoked'       => false,
		);
		self::save( $keys );
		GAM_Log::add( 'key.create', 'ok', 'Key "' . $keys[ $id ]['label'] . '" created by user ' . get_current_user_id(), 0, $id );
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
