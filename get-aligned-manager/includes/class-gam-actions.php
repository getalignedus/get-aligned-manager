<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything a full key can do, in one list.
 *
 * run() is the only way in: it checks the key's level and the site switches, lends the capabilities,
 * handles dry runs and writes the log. It knows nothing about HTTP, so GAM_REST_Full (and later an
 * MCP connector) only has to pass an action name and an array of parameters.
 */
class GAM_Actions {

	/**
	 * name => array( HTTP method, path, callback, description, capabilities to lend, rule )
	 * Anything but GET is a write: it accepts dry_run and is logged.
	 * Rule "site" refuses multisite networks; "files" also needs permission to change files on the server.
	 * The actions in GAM_Admin_Actions have a seventh value: "admin" needs an administrator access key,
	 * and "confirm" also needs a second request that repeats the code from the first.
	 */
	public static function all() {
		$design = array( 'edit_theme_options' );
		$ext    = array( 'activate_plugins', 'update_plugins', 'install_plugins', 'switch_themes', 'update_themes', 'install_themes', 'update_core', 'edit_theme_options' );
		$id     = '/(?P<id>\d+)';
		return GAM_Admin_Actions::all() + array(
			'actions.list'      => array( 'GET', '/actions', array( __CLASS__, 'describe' ), 'This list' ),

			'types.list'        => array( 'GET', '/types', array( 'GAM_Content', 'list_types' ), 'Content types, their taxonomies and templates' ),
			'content.list'      => array( 'GET', '/content', array( 'GAM_Content', 'index' ), 'Pages, posts or another type, drafts included (type, status, search, slug, parent, per_page, page)', 'content' ),
			'content.create'    => array( 'POST', '/content', array( 'GAM_Content', 'create' ), 'Create a page, post or other type. Draft unless status says otherwise', 'content' ),
			'content.read'      => array( 'GET', '/content' . $id, array( 'GAM_Content', 'read' ), 'One item with its raw content', 'content' ),
			'content.update'    => array( 'PATCH', '/content' . $id, array( 'GAM_Content', 'update' ), 'Edit any item', 'content' ),
			'content.trash'     => array( 'POST', '/content' . $id . '/trash', array( 'GAM_Content', 'trash' ), 'Move to the trash', 'content' ),
			'content.restore'   => array( 'POST', '/content' . $id . '/restore', array( 'GAM_Content', 'restore' ), 'Take out of the trash (as_draft)', 'content' ),
			'content.copy'      => array( 'POST', '/content' . $id . '/copy', array( 'GAM_Content', 'copy' ), 'Make a new draft from an existing item, builder content and custom fields included. Takes the same fields as creating', 'content' ),
			'fields.read'       => array( 'GET', '/content' . $id . '/fields', array( 'GAM_Fields', 'read' ), 'Custom fields of an item, Advanced Custom Fields included', 'content' ),
			'fields.update'     => array( 'PATCH', '/content' . $id . '/fields', array( 'GAM_Fields', 'update' ), 'Change custom fields (fields)', 'content' ),
			'authors.list'      => array( 'GET', '/authors', array( 'GAM_Content', 'authors' ), 'ID and public name of everyone who can be the author of a post' ),
			'elementor.read'    => array( 'GET', '/content' . $id . '/elementor', array( 'GAM_Builders', 'read_elementor' ), 'Elementor data of a page; with outline_only the structure, or with element, css_id, css_class, widget or text only the matching elements', 'content' ),
			'elementor.update'  => array( 'PATCH', '/content' . $id . '/elementor', array( 'GAM_Builders', 'write_elementor' ), 'Change single elements (edits: set, replace_text, hide, show, insert, replace, copy, move, remove), or replace data or page_settings (convert)', 'content' ),

			'divi.read'         => array( 'GET', '/content' . $id . '/divi', array( 'GAM_Divi', 'read' ), 'Divi 5 layout of a page, Theme Builder layout or library item: outline and block markup (path for one block, outline_only)', 'content' ),
			'divi.update'       => array( 'PATCH', '/content' . $id . '/divi', array( 'GAM_Divi', 'write' ), 'Change a Divi 5 layout: edits (set, insert, replace, remove, move, copy), or content for the whole layout (convert)', 'content' ),
			'layout.list'       => array( 'GET', '/layouts', array( 'GAM_Layouts', 'parts' ), 'Headers, footers, templates and library items of page builders; change them with /content/{id}/layout or /divi', 'content' ),
			'layout.read'       => array( 'GET', '/content' . $id . '/layout', array( 'GAM_Layouts', 'read' ), 'Layout of a page made with Divi 4, WPBakery, Avada, Beaver Builder, Bricks, Oxygen or Breakdance: outline and content (path for one element, text to search, outline_only)', 'content' ),
			'layout.update'     => array( 'PATCH', '/content' . $id . '/layout', array( 'GAM_Layouts', 'write' ), 'Change such a layout: edits (set, replace_text, insert, replace, copy, move, remove), or content for the whole layout (convert)', 'content' ),
			'divi.modules'      => array( 'GET', '/divi/modules', array( 'GAM_Divi', 'modules' ), 'Divi modules on this site' ),
			'divi.design'       => array( 'GET', '/divi/design', array( 'GAM_Divi', 'read_design' ), 'Divi global colors, variables, theme colors and fonts, presets (full)', $design ),
			'divi.design.update' => array( 'PATCH', '/divi/design', array( 'GAM_Divi', 'update_design' ), 'Add or change global colors, variables, theme_colors, theme_fonts or presets', $design ),
			'divi.templates'    => array( 'GET', '/divi/templates', array( 'GAM_Divi', 'templates' ), 'Divi Theme Builder templates and their header, body and footer', $design ),
			'divi.template.create' => array( 'POST', '/divi/templates', array( 'GAM_Divi', 'create_template' ), 'Create a Theme Builder template (title, default, use_on, exclude_from, header, body, footer)', $design ),
			'divi.template.update' => array( 'PATCH', '/divi/templates' . $id, array( 'GAM_Divi', 'update_template' ), 'Change where a template applies, or its header, body or footer', $design ),
			'divi.template.trash' => array( 'POST', '/divi/templates' . $id . '/trash', array( 'GAM_Divi', 'trash_template' ), 'Take a template out of the Theme Builder', $design ),

			'library.list'      => array( 'GET', '/library', array( 'GAM_Content', 'media_index' ), 'All media (search, missing_alt, per_page, page)' ),
			'library.read'      => array( 'GET', '/library' . $id, array( 'GAM_Content', 'media_read' ), 'One media item' ),
			'media.details'     => array( 'PATCH', '/library' . $id, array( 'GAM_Content', 'media_update' ), 'Change alt, title or caption of any media item', 'content' ),

			'terms.list'        => array( 'GET', '/terms', array( 'GAM_Structure', 'list_terms' ), 'Categories, tags or another taxonomy (taxonomy, search)' ),
			'term.create'       => array( 'POST', '/terms', array( 'GAM_Structure', 'create_term' ), 'Create a category, tag or term', 'content' ),
			'term.update'       => array( 'PATCH', '/terms' . $id, array( 'GAM_Structure', 'update_term' ), 'Edit a category, tag or term', 'content' ),

			'menus.list'        => array( 'GET', '/menus', array( 'GAM_Structure', 'list_menus' ), 'Menus with their items, and the theme\'s menu locations' ),
			'menu.create'       => array( 'POST', '/menus', array( 'GAM_Structure', 'create_menu' ), 'Create a menu (name, items, locations)', $design ),
			'menu.update'       => array( 'PATCH', '/menus' . $id, array( 'GAM_Structure', 'update_menu' ), 'Rename, replace the items of, or assign a menu', $design ),

			'css.read'          => array( 'GET', '/design/css', array( 'GAM_Design', 'read_css' ), 'Additional CSS of the active theme' ),
			'css.update'        => array( 'PUT', '/design/css', array( 'GAM_Design', 'update_css' ), 'Replace the additional CSS, or add to it (css, append)', $design ),
			'styles.read'       => array( 'GET', '/design/styles', array( 'GAM_Design', 'read_styles' ), 'Global styles of a block theme', $design ),
			'styles.update'     => array( 'PUT', '/design/styles', array( 'GAM_Design', 'update_styles' ), 'Replace the settings or styles part of the global styles', $design ),
			'templates.read'    => array( 'GET', '/design/templates', array( 'GAM_Design', 'templates' ), 'Block templates (type: wp_template, wp_template_part or wp_navigation); with id, one of them in full', $design ),
			'template.update'   => array( 'PUT', '/design/templates', array( 'GAM_Design', 'update_template' ), 'Edit a block template, template part or navigation (type, id, content)', $design ),

			'plugins.list'      => array( 'GET', '/plugins', array( 'GAM_Extensions', 'plugins' ), 'Plugins with versions and waiting updates (refresh)', $ext ),
			'plugin.install'    => array( 'POST', '/plugins/install', array( 'GAM_Extensions', 'install_plugin' ), 'Install from WordPress.org (slug)', $ext, 'files' ),
			'plugin.update'     => array( 'POST', '/plugins/update', array( 'GAM_Extensions', 'update_plugin' ), 'Install the waiting update (plugin)', $ext, 'files' ),
			'plugin.activate'   => array( 'POST', '/plugins/activate', array( 'GAM_Extensions', 'activate_plugin' ), 'Switch a plugin on (plugin)', $ext, 'site' ),
			'plugin.deactivate' => array( 'POST', '/plugins/deactivate', array( 'GAM_Extensions', 'deactivate_plugin' ), 'Switch a plugin off (plugin)', $ext, 'site' ),

			'themes.list'       => array( 'GET', '/themes', array( 'GAM_Extensions', 'themes' ), 'Themes with versions and waiting updates (refresh)', $ext ),
			'theme.install'     => array( 'POST', '/themes/install', array( 'GAM_Extensions', 'install_theme' ), 'Install from WordPress.org (slug)', $ext, 'files' ),
			'theme.update'      => array( 'POST', '/themes/update', array( 'GAM_Extensions', 'update_theme' ), 'Install the waiting update (theme)', $ext, 'files' ),
			'theme.activate'    => array( 'POST', '/themes/activate', array( 'GAM_Extensions', 'activate_theme' ), 'Switch to a theme (theme)', $ext, 'site' ),
			'theme.files'       => array( 'GET', '/themes/files', array( 'GAM_Theme_Files', 'index' ), 'Files of a child theme; with path, one file in full (theme, path)' ),
			'theme.file'        => array( 'PUT', '/themes/files', array( 'GAM_Theme_Files', 'save' ), 'Create or replace a file of a child theme (theme, path, content, if_sha1, check_urls)' ),

			'core.read'         => array( 'GET', '/core', array( 'GAM_Extensions', 'core' ), 'WordPress version and waiting updates (refresh)', $ext ),
			'core.update'       => array( 'POST', '/core/update', array( 'GAM_Extensions', 'update_core' ), 'Install the waiting minor update', $ext, 'files' ),

			'settings.read'     => array( 'GET', '/settings', array( 'GAM_Site', 'read' ), 'Title, tagline, time zone, date format, homepage, permalinks' ),
			'settings.update'   => array( 'PATCH', '/settings', array( 'GAM_Site', 'update' ), 'Change those settings, and no others' ),

			'changes.list'      => array( 'GET', '/undo', array( __CLASS__, 'changes' ), 'Recent changes, and which can be undone (per_page, page)' ),
			'undo'              => array( 'POST', '/undo' . $id, array( __CLASS__, 'undo' ), 'Undo one change (force)', 'all' ),
		);
	}

	/**
	 * Run one action.
	 *
	 * @param string $name   a key of all()
	 * @param array  $params plain values; "dry_run" checks everything without changing anything
	 * @return array|WP_Error
	 */
	public static function run( $name, $params ) {
		$all = self::all();
		if ( ! isset( $all[ $name ] ) ) {
			return new WP_Error( 'gam_unknown_action', 'Unknown action.', array( 'status' => 404 ) );
		}
		$error = GAM_Auth::full_error(); // The route checks this too. Nothing may get here without it.
		if ( $error ) {
			return $error;
		}
		$action = $all[ $name ];
		$admin  = ! empty( $action[6] );
		$error  = $admin ? GAM_Auth::admin_error() : null;
		if ( $error ) {
			GAM_Log::add( 'admin.denied', 'denied', $name . ': ' . $error->get_error_code() );
			return $error;
		}
		$params = is_array( $params ) ? $params : array();
		$write  = 'GET' !== $action[0];
		$dry    = $write && isset( $params['dry_run'] ) && rest_sanitize_boolean( $params['dry_run'] );
		$caps   = $action[4] ?? array();
		if ( 'content' === $caps ) {
			$caps = GAM_Content::caps();
		} elseif ( $admin ) {
			$caps = array_merge( GAM_Auth::admin_caps(), GAM_Content::caps() );
		} elseif ( 'all' === $caps ) {
			$caps = array_merge( GAM_Content::caps(), $all['plugin.activate'][4] );
		}

		$result = GAM_Auth::with_caps( $caps, function () use ( $name, $action, $params, $write, $dry ) {
			$rule = $action[5] ?? '';
			if ( $rule ) {
				$ok = GAM_Extensions::allowed( 'files' === $rule );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
			}
			if ( 'confirm' === ( $action[6] ?? '' ) ) {
				return GAM_Admin_Actions::confirmed( $name, $action[2], $params, $dry );
			}
			return $write ? call_user_func( $action[2], $params, $dry ) : call_user_func( $action[2], $params );
		}, $admin );

		$object = isset( $params['id'] ) && is_scalar( $params['id'] ) ? absint( $params['id'] ) : 0;
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
				$result = new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 500 ) );
			}
			if ( $write && 'gam_confirm_needed' !== $result->get_error_code() ) {
				GAM_Log::add( $name, 'error', ( $dry ? '(dry run) ' : '' ) . self::target( $params ) . $result->get_error_code() . ': ' . $result->get_error_message(), $object );
			}
			return $result;
		}
		if ( $dry ) {
			return array_merge( array(
				'dry_run' => true,
				'valid'   => true,
			), $result );
		}
		if ( $write && 'undo' !== $name ) { // undo writes its own line, also when used from wp-admin.
			$change = ! empty( $result['change_id'] ) ? GAM_Changes::get( $result['change_id'] ) : null;
			$is_post = $change && 'post' === $change['kind'];
			GAM_Log::add( $name, 'ok', $change ? $change['summary'] . ' (change ' . $change['id'] . ')' : 'Nothing to change.', $is_post ? (int) $change['target'] : 0 );
		}
		return $result;
	}

	/** What a failed request was about, for the log. */
	private static function target( $params ) {
		foreach ( array( 'plugin', 'theme', 'slug', 'title', 'name' ) as $key ) {
			if ( ! empty( $params[ $key ] ) && is_string( $params[ $key ] ) ) {
				return substr( $params[ $key ], 0, 100 ) . ( isset( $params['path'] ) && is_string( $params['path'] ) ? ':' . substr( $params['path'], 0, 100 ) : '' ) . ' - ';
			}
		}
		return '';
	}

	public static function describe() {
		$out = array();
		foreach ( self::all() as $name => $action ) {
			if ( ! empty( $action[6] ) && ! GAM_Auth::is_admin_key() ) {
				continue;
			}
			$out[] = array(
				'action'      => $name,
				'method'      => $action[0],
				'path'        => str_replace( '(?P<id>\d+)', '{id}', $action[1] ),
				'description' => $action[3],
				'dry_run'     => 'GET' !== $action[0],
			) + ( 'confirm' === ( $action[6] ?? '' ) ? array( 'confirm' => true ) : array() );
		}
		return array( 'items' => $out );
	}

	public static function changes( $p ) {
		$per = max( 1, min( 200, (int) ( $p['per_page'] ?? 50 ) ) );
		return array( 'items' => GAM_Changes::recent( $per, $per * ( max( 1, (int) ( $p['page'] ?? 1 ) ) - 1 ) ) );
	}

	public static function undo( $p, $dry ) {
		return GAM_Changes::undo( (int) $p['id'], ! empty( $p['force'] ) && rest_sanitize_boolean( $p['force'] ), $dry );
	}
}
