<?php
/**
 * Runs when the plugin is deleted from Plugins → Installed Plugins.
 * Removes keys, settings, the log and undo tables, the role and the automation user.
 * Posts and images created through the API are kept, and reassigned to the first administrator.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

delete_option( 'gam_keys' );
delete_option( 'gam_settings' );
delete_option( 'gam_db_version' );
delete_option( 'gam_update_status' );
delete_site_transient( 'gam_update_info' );
wp_clear_scheduled_hook( 'gam_daily_prune' );

$table = $wpdb->prefix . 'gam_log';
$wpdb->query( "DROP TABLE IF EXISTS $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$table = $wpdb->prefix . 'gam_changes';
$wpdb->query( "DROP TABLE IF EXISTS $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

$user = get_user_by( 'login', 'get-aligned-manager' );
if ( $user && in_array( 'gam_automation', (array) $user->roles, true ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	wp_delete_user( $user->ID, $admins ? (int) $admins[0] : null );
}
remove_role( 'gam_automation' );
