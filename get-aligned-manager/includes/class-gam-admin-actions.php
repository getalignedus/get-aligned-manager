<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What an administrator access key can do on top of a full key, and the confirmation that the
 * dangerous part of it needs. GAM_Actions::run() is still the only way in.
 */
class GAM_Admin_Actions {

	const CONFIRM_SECONDS = 900;

	/** The same list as GAM_Actions::all(), with "admin" or "confirm" as the seventh value. */
	public static function all() {
		$id  = '/(?P<id>\d+)';
		$row = function ( $method, $path, $callback, $about, $level = 'admin', $rule = '' ) {
			return array( $method, $path, $callback, $about, array(), $rule, $level );
		};
		return array(
			'users.list'       => $row( 'GET', '/users', array( 'GAM_Users', 'index' ), 'Users with their roles (search, role, per_page, page), and the roles on this site' ),
			'user.create'      => $row( 'POST', '/users', array( 'GAM_Users', 'create' ), 'Create a user (login, email, role, name). WordPress emails them a link to set a password', 'confirm' ),
			'user.update'      => $row( 'PATCH', '/users' . $id, array( 'GAM_Users', 'update' ), 'Change name, first_name, last_name, email, url, description or role', 'confirm' ),
			'user.reset'       => $row( 'POST', '/users' . $id . '/reset-password', array( 'GAM_Users', 'reset' ), 'Email the user a link to set a new password. lock: true also ends the old password and signs them out', 'confirm' ),
			'user.delete'      => $row( 'POST', '/users' . $id . '/delete', array( 'GAM_Users', 'delete' ), 'Delete a user for good (reassign: ID of the user who gets their content)', 'confirm' ),

			'comments.list'    => $row( 'GET', '/comments', array( 'GAM_Comments', 'index' ), 'Comments (status, post, search, per_page, page)' ),
			'comment.create'   => $row( 'POST', '/comments', array( 'GAM_Comments', 'create' ), 'Reply to a comment or post (post, parent, content, author)' ),
			'comment.update'   => $row( 'PATCH', '/comments' . $id, array( 'GAM_Comments', 'update' ), 'Change status (approve, hold, spam, trash) or content' ),
			'comment.delete'   => $row( 'POST', '/comments' . $id . '/delete', array( 'GAM_Comments', 'delete' ), 'Delete a comment for good', 'confirm' ),

			'content.delete'   => $row( 'POST', '/content' . $id . '/delete', array( 'GAM_System', 'delete_content' ), 'Delete a page, post or other item for good', 'confirm' ),
			'library.delete'   => $row( 'POST', '/library' . $id . '/delete', array( 'GAM_System', 'delete_media' ), 'Delete a media item and its files for good', 'confirm' ),
			'term.delete'      => $row( 'POST', '/terms' . $id . '/delete', array( 'GAM_System', 'delete_term' ), 'Delete a category, tag or term for good', 'confirm' ),
			'menu.delete'      => $row( 'POST', '/menus' . $id . '/delete', array( 'GAM_System', 'delete_menu' ), 'Delete a menu for good', 'confirm' ),
			'plugin.delete'    => $row( 'POST', '/plugins/delete', array( 'GAM_Packages', 'delete_plugin' ), 'Delete a plugin that is switched off (plugin)', 'confirm', 'files' ),
			'theme.delete'     => $row( 'POST', '/themes/delete', array( 'GAM_Packages', 'delete_theme' ), 'Delete a theme that is not in use (theme)', 'confirm', 'files' ),
			'plugin.upload'    => $row( 'POST', '/plugins/upload', array( 'GAM_Packages', 'upload_plugin' ), 'Install a plugin from a zip file (url or data as base64; replace: true to overwrite an installed one)', 'confirm', 'files' ),
			'theme.upload'     => $row( 'POST', '/themes/upload', array( 'GAM_Packages', 'upload_theme' ), 'Install a theme from a zip file (url or data as base64; replace: true to overwrite an installed one)', 'confirm', 'files' ),
			'core.upgrade'     => $row( 'POST', '/core/upgrade', array( 'GAM_Extensions', 'upgrade_core' ), 'Update WordPress to the newest version, major ones included', 'confirm', 'files' ),

			'core_settings.read'   => $row( 'GET', '/settings/all', array( 'GAM_Options', 'read_core' ), 'Every setting on WordPress\'s own settings screens' ),
			'core_settings.update' => $row( 'PATCH', '/settings/all', array( 'GAM_Options', 'update_core' ), 'Change those settings, site address and admin email included', 'confirm' ),
			'options.list'     => $row( 'GET', '/options', array( 'GAM_Options', 'index' ), 'Names of the settings that plugins and themes keep (search); with name, the value of one. Passwords and keys are hidden' ),
			'option.update'    => $row( 'PATCH', '/options', array( 'GAM_Options', 'update' ), 'Change one of them (name, and value for all of it or merge for a part)', 'confirm' ),
			'meta.read'        => $row( 'GET', '/content' . $id . '/meta', array( 'GAM_Options', 'read_meta' ), 'All hidden fields that plugins keep with a post' ),
			'meta.update'      => $row( 'PATCH', '/content' . $id . '/meta', array( 'GAM_Options', 'update_meta' ), 'Change one of them (name, and value or merge)' ),
			'rest.read'        => $row( 'GET', '/rest', array( 'GAM_System', 'rest_read' ), 'Read from another plugin\'s own API (route, params); without route, the list of routes' ),
			'rest.call'        => $row( 'POST', '/rest', array( 'GAM_System', 'rest_call' ), 'Use another plugin\'s own API (method, route, params)', 'confirm' ),

			'widgets.read'     => $row( 'GET', '/widgets', array( 'GAM_Classic', 'read_widgets' ), 'Widget areas and their widgets' ),
			'widgets.update'   => $row( 'PATCH', '/widgets', array( 'GAM_Classic', 'update_widgets' ), 'Set the widgets of one area, in order (sidebar, items). Widgets left out become inactive' ),
			'customizer.read'  => $row( 'GET', '/customizer', array( 'GAM_Classic', 'read_mods' ), 'Customizer settings of the active theme (search)' ),
			'customizer.update' => $row( 'PATCH', '/customizer', array( 'GAM_Classic', 'update_mods' ), 'Change them (settings; null puts one back to its default)' ),

			'cron.list'        => $row( 'GET', '/cron', array( 'GAM_System', 'cron' ), 'Scheduled events' ),
			'cron.update'      => $row( 'PATCH', '/cron', array( 'GAM_System', 'update_cron' ), 'Move a scheduled event, or take it off (hook, id, next, recurrence, remove)' ),
			'cron.run'         => $row( 'POST', '/cron/run', array( 'GAM_System', 'run_cron' ), 'Run a scheduled event now (hook, id)', 'confirm' ),
			'export'           => $row( 'GET', '/export', array( 'GAM_System', 'export' ), 'WordPress export file (type)' ),
			'import'           => $row( 'POST', '/import', array( 'GAM_System', 'import' ), 'Import a WordPress export file (content, media)', 'confirm' ),
		);
	}

	/**
	 * Dangerous actions take two requests. The first changes nothing: it says exactly what would happen
	 * and gives a code. The second repeats the request with that code. The code only fits the same key,
	 * the same request and the same outcome, for 15 minutes.
	 */
	public static function confirmed( $name, $callback, $params, $dry ) {
		$sent = isset( $params['confirm'] ) && is_string( $params['confirm'] ) ? $params['confirm'] : '';
		unset( $params['confirm'], $params['dry_run'] );
		$plan = call_user_func( $callback, $params, true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$code = function ( $time ) use ( $name, $params, $plan ) {
			ksort( $params );
			return $time . '-' . substr( hash_hmac( 'sha256', wp_json_encode( array( $time, GAM_Auth::current_key_id(), $name, $params, $plan ) ), wp_salt( 'nonce' ) ), 0, 24 );
		};
		$time = (int) strtok( $sent, '-' );
		if ( ! $dry && '' !== $sent && $time <= time() && $time > time() - self::CONFIRM_SECONDS && hash_equals( $code( $time ), $sent ) ) {
			return call_user_func( $callback, $params, false );
		}
		$new = array(
			'plan'    => $plan,
			'confirm' => $code( time() ),
		);
		if ( $dry ) {
			return $plan + $new;
		}
		return new WP_Error(
			'gam_confirm_needed',
			( '' !== $sent ? 'This code does not fit: it is too old, or the request or the site has changed. ' : '' ) . 'Nothing was changed yet. Check "plan" with the person you work for, then send the same request again with the "confirm" code.',
			array( 'status' => 409 ) + $new
		);
	}
}
