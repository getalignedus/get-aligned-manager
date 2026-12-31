<?php
/**
 * Plugin Name:       Get Aligned Manager
 * Update URI:        https://github.com/get-aligned-manager
 * Description:       Lets your agency's automated tools publish blog posts, or manage the whole site, through a key-based API. What a key can do depends on its level: blog keys (the default) can only publish posts and images; full access keys must be created and switched on by an administrator. Every action is logged, and one switch turns it off.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Get Aligned
 * License:           GPL-2.0-or-later
 * Text Domain:       get-aligned-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GAM_VERSION', '1.1.0' );
define( 'GAM_FILE', __FILE__ );
define( 'GAM_DIR', plugin_dir_path( __FILE__ ) );
define( 'GAM_NS', 'get-aligned-manager/v1' );
define( 'GAM_ROLE', 'gam_automation' );
define( 'GAM_USER_LOGIN', 'get-aligned-manager' );
// GitHub repository that publishes releases (owner/name). Can be overridden in wp-config.php.
if ( ! defined( 'GAM_UPDATE_REPO' ) ) {
	define( 'GAM_UPDATE_REPO', 'getalignedus/get-aligned-manager' );
}

require_once GAM_DIR . 'includes/class-gam-settings.php';
require_once GAM_DIR . 'includes/class-gam-log.php';
require_once GAM_DIR . 'includes/class-gam-keys.php';
require_once GAM_DIR . 'includes/class-gam-auth.php';
require_once GAM_DIR . 'includes/class-gam-seo.php';
require_once GAM_DIR . 'includes/class-gam-cache.php';
require_once GAM_DIR . 'includes/class-gam-rest.php';
require_once GAM_DIR . 'includes/class-gam-html.php';
require_once GAM_DIR . 'includes/class-gam-health.php';
require_once GAM_DIR . 'includes/class-gam-changes.php';
require_once GAM_DIR . 'includes/class-gam-state.php';
require_once GAM_DIR . 'includes/class-gam-content.php';
require_once GAM_DIR . 'includes/class-gam-builders.php';
require_once GAM_DIR . 'includes/class-gam-elementor.php';
require_once GAM_DIR . 'includes/class-gam-divi.php';
require_once GAM_DIR . 'includes/class-gam-layouts.php';
require_once GAM_DIR . 'includes/class-gam-shortcodes.php';
require_once GAM_DIR . 'includes/class-gam-trees.php';
require_once GAM_DIR . 'includes/class-gam-fields.php';
require_once GAM_DIR . 'includes/class-gam-structure.php';
require_once GAM_DIR . 'includes/class-gam-design.php';
require_once GAM_DIR . 'includes/class-gam-extensions.php';
require_once GAM_DIR . 'includes/class-gam-theme-files.php';
require_once GAM_DIR . 'includes/class-gam-site.php';
require_once GAM_DIR . 'includes/class-gam-options.php';
require_once GAM_DIR . 'includes/class-gam-users.php';
require_once GAM_DIR . 'includes/class-gam-comments.php';
require_once GAM_DIR . 'includes/class-gam-classic.php';
require_once GAM_DIR . 'includes/class-gam-system.php';
require_once GAM_DIR . 'includes/class-gam-packages.php';
require_once GAM_DIR . 'includes/class-gam-admin-actions.php';
require_once GAM_DIR . 'includes/class-gam-actions.php';
require_once GAM_DIR . 'includes/class-gam-rest-full.php';
require_once GAM_DIR . 'includes/class-gam-admin.php';
require_once GAM_DIR . 'includes/class-gam-updater.php';

/**
 * Activation: create the role, the log table and default settings.
 */
function gam_activate() {
	gam_register_role();
	GAM_Log::install();
	GAM_Changes::install();
	GAM_Settings::install();
	if ( ! wp_next_scheduled( 'gam_daily_prune' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'gam_daily_prune' );
	}
}
register_activation_hook( __FILE__, 'gam_activate' );

/**
 * Deactivation: stop the cron job. Keys, log and the role stay until uninstall.
 */
function gam_deactivate() {
	wp_clear_scheduled_hook( 'gam_daily_prune' );
}
register_deactivation_hook( __FILE__, 'gam_deactivate' );

/**
 * The Automation role: write and publish posts, upload media. Nothing else.
 * It has no unfiltered_html, so WordPress strips scripts and unsafe markup from content.
 * Full keys use the same user and role. What they need on top is lent for the length of one action
 * (see GAM_Auth::with_caps) and never stored.
 */
function gam_register_role() {
	$caps = array(
		'read'                 => true,
		'edit_posts'           => true,
		'publish_posts'        => true,
		'edit_published_posts' => true,
		'upload_files'         => true,
	);
	$role = get_role( GAM_ROLE );
	if ( ! $role ) {
		add_role( GAM_ROLE, __( 'Automation (API only)', 'get-aligned-manager' ), $caps );
		return;
	}
	foreach ( $caps as $cap => $grant ) {
		if ( ! $role->has_cap( $cap ) ) {
			$role->add_cap( $cap );
		}
	}
}

add_action( 'gam_daily_prune', array( 'GAM_Log', 'prune' ) );
add_action( 'gam_daily_prune', array( 'GAM_Changes', 'prune' ) );

add_action( 'plugins_loaded', function () {
	// Upgrade path: make sure the table and role exist after an update.
	if ( get_option( 'gam_db_version' ) !== GAM_VERSION ) {
		gam_register_role();
		GAM_Log::install();
		GAM_Changes::install();
		GAM_Settings::install();
		update_option( 'gam_db_version', GAM_VERSION, false );
	}
	GAM_Auth::init();
	GAM_REST::init();
	GAM_REST_Full::init();
	GAM_Health::init();
	GAM_Updater::init();
	if ( is_admin() ) {
		GAM_Admin::init();
	}
} );
