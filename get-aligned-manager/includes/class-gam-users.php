<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Users. Passwords are never read, set or returned: WordPress emails the user a link instead.
 * The automation account cannot be changed, and there is always an administrator left.
 */
class GAM_Users {

	const FIELDS = array(
		'name'        => 'display_name',
		'first_name'  => 'first_name',
		'last_name'   => 'last_name',
		'email'       => 'user_email',
		'url'         => 'user_url',
		'description' => 'description',
	);

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** @return WP_User|WP_Error */
	private static function find( $id ) {
		$user = get_userdata( (int) $id );
		if ( ! $user ) {
			return self::bad( 'gam_not_found', 'There is no user with this ID.', 404 );
		}
		return in_array( GAM_ROLE, (array) $user->roles, true ) || GAM_USER_LOGIN === $user->user_login
			? self::bad( 'gam_self', 'The automation account cannot be changed through the API.', 403 )
			: $user;
	}

	private static function is_admin( $user ) {
		return in_array( 'administrator', (array) $user->roles, true );
	}

	/** Would the site be without an administrator if this user stopped being one? */
	private static function is_last( $user ) {
		return self::is_admin( $user ) && ! get_users( array(
			'role'    => 'administrator',
			'exclude' => array( $user->ID ),
			'number'  => 1,
			'fields'  => 'ID',
		) );
	}

	/** Does this role come close to an administrator? */
	public static function is_powerful( $role ) {
		$role = get_role( $role );
		foreach ( array( 'manage_options', 'edit_users', 'promote_users', 'create_users', 'delete_users', 'activate_plugins', 'edit_plugins', 'install_plugins', 'edit_themes', 'unfiltered_upload' ) as $cap ) {
			if ( $role && $role->has_cap( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return WP_Error|null */
	private static function check_role( $role ) {
		if ( ! is_string( $role ) || GAM_ROLE === $role || ! isset( wp_roles()->roles[ $role ] ) ) {
			return self::bad( 'gam_bad_role', 'role must be one of the roles in GET /users.' );
		}
		return null;
	}

	private static function format( $user ) {
		return array(
			'id'         => (int) $user->ID,
			'login'      => $user->user_login,
			'name'       => $user->display_name,
			'first_name' => $user->first_name,
			'last_name'  => $user->last_name,
			'email'      => $user->user_email,
			'url'        => $user->user_url,
			'roles'      => array_values( (array) $user->roles ),
			'registered' => $user->user_registered,
			'automation' => in_array( GAM_ROLE, (array) $user->roles, true ),
		);
	}

	public static function index( $p ) {
		$args = array(
			'number'  => max( 1, min( 100, (int) ( $p['per_page'] ?? 50 ) ) ),
			'paged'   => max( 1, (int) ( $p['page'] ?? 1 ) ),
			'orderby' => 'ID',
		);
		if ( ! empty( $p['search'] ) && is_string( $p['search'] ) ) {
			$args['search'] = '*' . sanitize_text_field( $p['search'] ) . '*';
		}
		if ( ! empty( $p['role'] ) && is_string( $p['role'] ) ) {
			$args['role'] = $p['role'];
		}
		$q     = new WP_User_Query( $args );
		$roles = array();
		foreach ( wp_roles()->roles as $id => $role ) {
			if ( GAM_ROLE !== $id ) {
				$roles[ $id ] = translate_user_role( $role['name'] );
			}
		}
		return array(
			'items' => array_map( array( __CLASS__, 'format' ), $q->get_results() ),
			'total' => (int) $q->get_total(),
			'roles' => $roles,
		);
	}

	/** Checked fields for wp_insert_user() and wp_update_user(). */
	private static function prepare( $p, $user = null ) {
		$out = array();
		foreach ( self::FIELDS as $name => $column ) {
			if ( ! isset( $p[ $name ] ) ) {
				continue;
			}
			if ( ! is_scalar( $p[ $name ] ) ) {
				return self::bad( 'gam_bad_field', $name . ' must be text.' );
			}
			$value = 'description' === $name ? sanitize_textarea_field( (string) $p[ $name ] ) : sanitize_text_field( (string) $p[ $name ] );
			if ( 'url' === $name ) {
				$value = esc_url_raw( $value );
			}
			if ( 'email' === $name ) {
				$owner = is_email( $value ) ? email_exists( $value ) : false;
				if ( ! is_email( $value ) || ( $owner && ( ! $user || $owner !== $user->ID ) ) ) {
					return self::bad( 'gam_bad_email', 'email must be a valid address that no other user has.' );
				}
			}
			$out[ $column ] = $value;
		}
		if ( isset( $p['role'] ) ) {
			$error = self::check_role( $p['role'] );
			if ( $error ) {
				return $error;
			}
			$out['role'] = $p['role'];
		}
		foreach ( array( 'password', 'user_pass', 'pass' ) as $key ) {
			if ( isset( $p[ $key ] ) ) {
				return self::bad( 'gam_no_passwords', 'Passwords cannot be sent. The user gets a link to choose one.', 403 );
			}
		}
		return $out;
	}

	/** Tell the people who should know when someone gains, or could take over, an administrator account. */
	private static function warn( $what ) {
		$to = wp_list_pluck( get_users( array(
			'role'   => 'administrator',
			'number' => 20,
			'fields' => array( 'user_email' ),
		) ), 'user_email' );
		$to[] = get_option( 'admin_email' );
		$site = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
		foreach ( array_unique( array_filter( $to ) ) as $email ) {
			wp_mail( $email, '[' . $site . '] An administrator account was changed', $what . "\n\nThis was done with an API key (" . GAM_Auth::current_key_id() . ") through Get Aligned Manager on " . home_url() . ".\n\nIf you did not expect this, sign in, switch off \"Full administrator access\" under Settings > Get Aligned Manager, and revoke the key." );
		}
	}

	public static function create( $p, $dry ) {
		$login = isset( $p['login'] ) && is_string( $p['login'] ) ? $p['login'] : '';
		if ( '' === $login || sanitize_user( $login, true ) !== $login || strlen( $login ) > 60 || username_exists( $login ) || GAM_USER_LOGIN === $login ) {
			return self::bad( 'gam_bad_login', 'login must be a new user name of letters, digits, spaces and _ . - @.' );
		}
		if ( ! isset( $p['email'], $p['role'] ) ) {
			return self::bad( 'gam_missing_fields', 'login, email and role are required.' );
		}
		$fields = self::prepare( $p );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$plan = array(
			'login'  => $login,
			'email'  => $fields['user_email'],
			'role'   => $fields['role'],
			'emails' => 'WordPress emails ' . $fields['user_email'] . ' a link to set a password.',
		);
		if ( self::is_powerful( $fields['role'] ) ) {
			$plan['warning'] = 'This person can control the whole site, this plugin included.';
		}
		if ( $dry ) {
			return $plan;
		}
		if ( self::is_powerful( $fields['role'] ) ) {
			self::warn( 'A new user "' . $login . '" (' . $fields['user_email'] . ') is being created with the role "' . $fields['role'] . '".' );
		}
		$id = wp_insert_user( wp_slash( $fields ) + array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 32, true, true ), // Nobody ever sees this one.
		) );
		if ( is_wp_error( $id ) ) {
			return self::bad( 'gam_user_failed', $id->get_error_message(), 422 );
		}
		$change = GAM_Changes::created( 'user.create', 'user', $id, 'User "' . $login . '" with the role ' . $fields['role'] );
		wp_new_user_notification( $id, null, 'user' );
		return self::format( get_userdata( $id ) ) + array( 'change_id' => is_wp_error( $change ) ? 0 : $change );
	}

	public static function update( $p, $dry ) {
		$user = self::find( $p['id'] );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$fields = self::prepare( $p, $user );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$changes = array();
		foreach ( $fields as $column => $value ) {
			$now = 'role' === $column ? implode( ', ', $user->roles ) : (string) $user->$column;
			if ( $now !== $value ) {
				$changes[ $column ] = array(
					'from' => $now,
					'to'   => $value,
				);
			}
		}
		if ( ! $changes ) {
			return self::bad( 'gam_no_change', 'Nothing to change. Send name, first_name, last_name, email, url, description or role.', 409 );
		}
		if ( isset( $changes['role'] ) && 'administrator' !== $fields['role'] && self::is_last( $user ) ) {
			return self::bad( 'gam_last_admin', 'This is the only administrator, so their role cannot be changed.', 409 );
		}
		$plan = array(
			'id'      => $user->ID,
			'login'   => $user->user_login,
			'changes' => $changes,
		);
		$warn = isset( $changes['role'] ) && self::is_powerful( $fields['role'] ) ? 'This person will be able to control the whole site.' : ( isset( $changes['user_email'] ) && array_filter( $user->roles, array( __CLASS__, 'is_powerful' ) ) ? 'Whoever reads the new address can take over this powerful account with a password link.' : '' );
		if ( $warn ) {
			$plan['warning'] = $warn;
		}
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'user.update', 'user', $user->ID, 'User "' . $user->user_login . '": ' . implode( ', ', array_keys( $changes ) ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		if ( $warn ) {
			self::warn( 'The user "' . $user->user_login . '" was changed: ' . implode( '; ', array_map( function ( $field, $c ) {
				return $field . ' from "' . $c['from'] . '" to "' . $c['to'] . '"';
			}, array_keys( $changes ), $changes ) ) . '.' );
		}
		$r = wp_update_user( wp_slash( array( 'ID' => $user->ID ) + array_intersect_key( $fields, $changes ) ) );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return self::bad( 'gam_user_failed', $r->get_error_message(), 422 );
		}
		GAM_Changes::done( $change );
		return self::format( get_userdata( $user->ID ) ) + array( 'change_id' => $change );
	}

	public static function reset( $p, $dry ) {
		$user = self::find( $p['id'] );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$lock = ! empty( $p['lock'] ) && rest_sanitize_boolean( $p['lock'] );
		$plan = array(
			'id'     => $user->ID,
			'login'  => $user->user_login,
			'emails' => 'WordPress emails ' . $user->user_email . ' a link to set a new password.',
			'lock'   => $lock ? 'The old password stops working now, and the user is signed out everywhere.' : 'The old password keeps working until they choose a new one.',
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'user.reset', $user->ID, 'Password link for "' . $user->user_login . '"' . ( $lock ? ', old password ended' : '' ), 'A password reset cannot be undone.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		if ( $lock ) {
			wp_set_password( wp_generate_password( 32, true, true ), $user->ID );
			WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
		}
		$r = retrieve_password( $user->user_login );
		if ( is_wp_error( $r ) ) {
			$why = wp_strip_all_tags( $r->get_error_message() ) . ( $lock ? ' The old password was ended all the same. The user can ask for a new link on the sign-in page.' : '' );
			GAM_Changes::fail( $change, $lock ? 'broken' : 'failed', $why );
			return self::bad( 'gam_mail_failed', $why, 502 );
		}
		GAM_Changes::done( $change );
		return $plan + array( 'change_id' => $change );
	}

	public static function delete( $p, $dry ) {
		$user = self::find( $p['id'] );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( self::is_last( $user ) ) {
			return self::bad( 'gam_last_admin', 'This is the only administrator, so they cannot be deleted.', 409 );
		}
		$to = isset( $p['reassign'] ) ? get_userdata( absint( $p['reassign'] ) ) : null;
		if ( ! $to || $to->ID === $user->ID ) {
			return self::bad( 'gam_missing_fields', 'reassign must be the ID of another user, who gets this user\'s content.' );
		}
		global $wpdb;
		$plan = array(
			'id'       => $user->ID,
			'login'    => $user->user_login,
			'email'    => $user->user_email,
			'roles'    => array_values( $user->roles ),
			'items'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_author = %d AND post_type <> 'revision'", $user->ID ) ),
			'reassign' => $to->user_login,
			'undo'     => 'Not possible.',
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'user.delete', $user->ID, 'Deleted user "' . $user->user_login . '" (' . $user->user_email . '), content to "' . $to->user_login . '"', 'A deleted user cannot be brought back from here.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( ! wp_delete_user( $user->ID, $to->ID ) ) {
			GAM_Changes::fail( $change, 'failed', 'WordPress refused.' );
			return self::bad( 'gam_user_failed', 'WordPress could not delete this user.', 500 );
		}
		GAM_Changes::done( $change );
		return $plan + array( 'change_id' => $change );
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                                */
	/* ------------------------------------------------------------------ */

	public static function capture( $kind, $id ) {
		clean_user_cache( (int) $id );
		$user = get_userdata( (int) $id );
		if ( ! $user ) {
			return null;
		}
		$out = array( 'roles' => array_values( $user->roles ) );
		foreach ( self::FIELDS as $column ) {
			$out[ $column ] = (string) $user->$column;
		}
		return $out;
	}

	public static function restore( $kind, $id, $state ) {
		$user = self::find( $id );
		if ( is_wp_error( $user ) ) {
			return null === $state && 'gam_not_found' === $user->get_error_code() ? true : $user;
		}
		if ( self::is_last( $user ) && ( null === $state || ! in_array( 'administrator', $state['roles'], true ) ) ) {
			return self::bad( 'gam_last_admin', 'This is the only administrator now, so this cannot be undone.', 409 );
		}
		if ( null === $state ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			global $wpdb;
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_author = %d LIMIT 1", $user->ID ) ) ) {
				return self::bad( 'gam_has_content', 'This user has made content since. Use /users/' . $user->ID . '/delete and say who gets it.', 409 );
			}
			return wp_delete_user( $user->ID ) ? true : self::bad( 'gam_undo_failed', 'The user could not be removed.', 500 );
		}
		if ( array_diff( $state['roles'], $user->roles ) && array_filter( $state['roles'], array( __CLASS__, 'is_powerful' ) ) ) {
			self::warn( 'The user "' . $user->user_login . '" gets the role "' . implode( ', ', $state['roles'] ) . '" back.' );
		}
		$roles = $state['roles'];
		unset( $state['roles'] );
		$r = wp_update_user( wp_slash( array( 'ID' => $user->ID ) + $state ) );
		if ( is_wp_error( $r ) ) {
			return self::bad( 'gam_undo_failed', $r->get_error_message(), 500 );
		}
		$user = get_userdata( $user->ID );
		if ( array_values( $user->roles ) !== $roles ) {
			$user->set_role( '' );
			foreach ( $roles as $role ) {
				$user->add_role( $role );
			}
		}
		return true;
	}
}
