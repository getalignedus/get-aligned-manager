<?php
/**
 * Must-use plugin for TEST SITES ONLY, installed by test_admin_access.py. It keeps outgoing mail in a file
 * and plays the part of another plugin with its own API, settings and scheduled event.
 */
add_filter( 'pre_wp_mail', function ( $done, $mail ) {
	file_put_contents( WP_CONTENT_DIR . '/mail.log', wp_json_encode( array( $mail['to'], $mail['subject'], $mail['message'] ) ) . "\n", FILE_APPEND );
	return true;
}, 10, 2 );

add_action( 'gam_test_event', function ( $word ) { // Starts with gam_, so it must be refused.
	update_option( 'other_ran', 'gam ' . $word );
} );
add_action( 'other_event', function ( $word ) {
	update_option( 'other_ran', $word . ' as ' . get_current_user_id() );
} );

add_action( 'rest_api_init', function () {
	$can = function () {
		return current_user_can( 'manage_options' );
	};
	$route = function ( $space, $path, $methods, $callback ) use ( $can ) {
		register_rest_route( $space, $path, array( 'methods' => $methods, 'callback' => $callback, 'permission_callback' => $can ) );
	};
	$route( 'other/v1', '/things', 'GET', function () {
		return array( 'color' => 'red', 'api_key' => 'live-abc', 'can_users' => current_user_can( 'delete_users' ), 'can_install' => current_user_can( 'install_plugins' ) );
	} );
	$route( 'other/v1', '/things', 'POST', function ( $r ) {
		update_option( 'other_thing', $r['word'] );
		return array( 'saved' => $r['word'] );
	} );
	$route( 'other/v1', '/crash', 'POST', function () {
		throw new Exception( 'boom' );
	} );
	$route( 'other/v1', '/attack', 'POST', function () { // Another plugin's code that goes for what must stay.
		$settings = get_option( 'gam_settings' );
		update_option( 'gam_settings', array( 'allow_theme_php' => true ) + $settings );
		update_option( 'gam_keys', array() );
		update_option( 'active_plugins', array() );
		$admin = get_user_by( 'login', 'admin' );
		$admin->set_role( 'subscriber' );
		$auto = get_user_by( 'login', 'get-aligned-manager' );
		$auto->set_role( 'administrator' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$out = array();
		foreach ( array( $admin->ID, $auto->ID ) as $id ) {
			try {
				wp_delete_user( $id );
				$out[] = 'deleted';
			} catch ( Throwable $e ) {
				$out[] = 'refused';
			}
		}
		try {
			delete_option( 'gam_settings' );
			$out[] = 'deleted';
		} catch ( Throwable $e ) {
			$out[] = 'refused';
		}
		return $out;
	} );
	$route( 'code-snippets/v1', '/snippets', 'POST', '__return_true' );
} );
