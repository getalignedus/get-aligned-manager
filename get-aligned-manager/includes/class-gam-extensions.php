<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugins, themes and WordPress itself: list, install from WordPress.org, update, switch on and off.
 */
class GAM_Extensions {

	public static function load() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/theme-install.php';
	}

	/**
	 * @param bool $files does the action add or replace files on the server?
	 * @return true|WP_Error
	 */
	public static function allowed( $files ) {
		if ( is_multisite() ) {
			return new WP_Error( 'gam_multisite', 'On a multisite network, plugins, themes and updates affect every site, so they are not available here.', array( 'status' => 403 ) );
		}
		if ( ! $files ) {
			return true;
		}
		if ( ! wp_is_file_mod_allowed( 'gam_site_change' ) ) {
			return new WP_Error( 'gam_file_mods_off', 'This site does not allow installing or updating (DISALLOW_FILE_MODS in wp-config.php).', array( 'status' => 403 ) );
		}
		self::load();
		if ( 'direct' !== get_filesystem_method() ) {
			return new WP_Error( 'gam_no_direct_files', 'WordPress cannot write files directly on this server, so installing and updating is not possible here.', array( 'status' => 409 ) );
		}
		return WP_Filesystem() ? true : new WP_Error( 'gam_no_direct_files', 'WordPress could not open the file system.', array( 'status' => 500 ) );
	}

	/** Is this Get Aligned Manager itself, by whatever file or folder? */
	public static function is_self( $file ) {
		return strtolower( strtok( (string) $file, '/' ) ) === strtolower( dirname( plugin_basename( GAM_FILE ) ) )
			|| 0 === strpos( strtolower( (string) $file ), 'get-aligned-manager' );
	}

	public static function self_error() {
		return new WP_Error( 'gam_self', 'Get Aligned Manager cannot change itself through the API.', array( 'status' => 403 ) );
	}

	/** @return array|WP_Error plugin data */
	public static function find_plugin( $p ) {
		self::load();
		$file    = isset( $p['plugin'] ) && is_string( $p['plugin'] ) ? $p['plugin'] : '';
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $file ] ) ) {
			return new WP_Error( 'gam_not_found', 'This plugin is not installed. Use the "plugin" value from GET /plugins, e.g. akismet/akismet.php.', array( 'status' => 404 ) );
		}
		if ( self::is_self( $file ) ) {
			return self::self_error();
		}
		return $plugins[ $file ];
	}

	/** @return WP_Theme|WP_Error */
	public static function find_theme( $p ) {
		self::load();
		$slug   = isset( $p['theme'] ) && is_string( $p['theme'] ) ? $p['theme'] : '';
		$themes = wp_get_themes( array( 'errors' => null ) );
		return isset( $themes[ $slug ] ) ? $themes[ $slug ] : new WP_Error( 'gam_not_found', 'This theme is not installed. Use the "theme" value from GET /themes.', array( 'status' => 404 ) );
	}

	public static function health_note( $health ) {
		return 'unverified' === $health['status'] ? $health['problems'] : array();
	}

	/* ------------------------------------------------------------------ */
	/* Backups of a folder, for putting the old version back               */
	/* ------------------------------------------------------------------ */

	public static function backup( $path, $name ) {
		global $wp_filesystem;
		// WordPress's own place for this. It empties the folder once a week.
		$dir = WP_CONTENT_DIR . '/upgrade-temp-backup/gam-' . $name . '-' . bin2hex( random_bytes( 6 ) );
		$bad = new WP_Error( 'gam_no_backup', 'The current version could not be backed up, so nothing was changed. The disk may be full.', array( 'status' => 500 ) );
		if ( ! file_exists( $path ) || ! wp_mkdir_p( $dir ) ) {
			return $bad;
		}
		if ( ! file_exists( dirname( $dir ) . '/index.php' ) ) {
			file_put_contents( dirname( $dir ) . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$r = is_dir( $path ) ? copy_dir( $path, $dir ) : $wp_filesystem->copy( $path, $dir . '/' . basename( $path ), true );
		if ( ! $r || is_wp_error( $r ) ) {
			$wp_filesystem->delete( $dir, true );
			return $bad;
		}
		return $dir;
	}

	public static function put_back( $dir, $path, $is_dir ) {
		global $wp_filesystem;
		if ( $is_dir ) {
			$wp_filesystem->delete( $path, true );
			$r = wp_mkdir_p( $path ) ? copy_dir( $dir, $path ) : false;
		} else {
			$r = $wp_filesystem->copy( $dir . '/' . basename( $path ), $path, true );
		}
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		return true === $r ? true : new WP_Error( 'gam_put_back_failed', 'The old version could not be put back. A copy is in ' . str_replace( ABSPATH, '', $dir ) );
	}

	/* ------------------------------------------------------------------ */
	/* Plugins                                                             */
	/* ------------------------------------------------------------------ */

	public static function plugins( $p ) {
		self::load();
		if ( ! empty( $p['refresh'] ) ) {
			wp_clean_plugins_cache( true );
			wp_update_plugins();
		}
		$updates = get_site_transient( 'update_plugins' );
		$auto    = (array) get_site_option( 'auto_update_plugins', array() );
		$out     = array();
		foreach ( get_plugins() as $file => $data ) {
			$new   = isset( $updates->response[ $file ] ) ? (object) $updates->response[ $file ] : null;
			$out[] = array(
				'plugin'      => $file,
				'name'        => $data['Name'],
				'version'     => $data['Version'],
				'active'      => is_plugin_active( $file ),
				'update'      => $new && ! empty( $new->new_version ) ? $new->new_version : null,
				'auto_update' => in_array( $file, $auto, true ) || ( isset( $new->autoupdate ) && $new->autoupdate ),
				'editable'    => ! self::is_self( $file ),
			);
		}
		return array(
			'items'            => $out,
			'last_checked_gmt' => ! empty( $updates->last_checked ) ? gmdate( 'Y-m-d H:i:s', $updates->last_checked ) : null,
		);
	}

	private static function slug( $p ) {
		$slug = isset( $p['slug'] ) && is_string( $p['slug'] ) ? $p['slug'] : '';
		if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,98}[a-z0-9])?$/', $slug ) ) {
			return new WP_Error( 'gam_bad_slug', 'slug must be the name from the WordPress.org address, e.g. "contact-form-7". Links and zip files are not accepted.', array( 'status' => 400 ) );
		}
		return $slug;
	}

	/** Only packages from WordPress.org itself, whatever a filter on this site answers. */
	private static function official( $url, $kind ) {
		$u = wp_parse_url( (string) $url );
		return is_array( $u ) && 'https' === ( $u['scheme'] ?? '' ) && 'downloads.wordpress.org' === ( $u['host'] ?? '' )
			&& 0 === strpos( $u['path'] ?? '', '/' . $kind . '/' ) && empty( $u['user'] ) && empty( $u['port'] );
	}

	private static function not_official() {
		return new WP_Error( 'gam_not_official', 'WordPress.org did not offer an official download for this.', array( 'status' => 502 ) );
	}

	public static function install_plugin( $p, $dry ) {
		$slug = self::slug( $p );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		if ( self::is_self( $slug ) ) {
			return self::self_error();
		}
		self::load();
		if ( is_dir( WP_PLUGIN_DIR . '/' . $slug ) ) {
			return new WP_Error( 'gam_installed', 'This plugin is already installed.', array( 'status' => 409 ) );
		}
		$info = plugins_api( 'plugin_information', array(
			'slug'   => $slug,
			'fields' => array( 'sections' => false ),
		) );
		if ( is_wp_error( $info ) ) {
			return new WP_Error( 'gam_not_on_wporg', 'WordPress.org has no plugin "' . $slug . '", or could not be reached: ' . $info->get_error_message(), array( 'status' => 404 ) );
		}
		if ( empty( $info->download_link ) || ! self::official( $info->download_link, 'plugin' ) || ( $info->slug ?? '' ) !== $slug ) {
			return self::not_official();
		}
		$plan = array(
			'slug'    => $slug,
			'name'    => wp_strip_all_tags( $info->name ),
			'version' => $info->version,
			'active'  => false,
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'plugin.install', $slug, 'Installed ' . $plan['name'] . ' ' . $plan['version'] . ' (not activated)', 'Installing cannot be undone from here. The plugin does nothing until it is activated; to remove it, delete it under Plugins in wp-admin.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$upgrader = new Plugin_Upgrader( new WP_Ajax_Upgrader_Skin() );
		$error    = self::upgrader_error( $upgrader, $upgrader->install( $info->download_link ) );
		if ( $error ) {
			GAM_Changes::fail( $change, 'failed', $error->get_error_message() );
			return $error;
		}
		GAM_Changes::done( $change );
		wp_clean_plugins_cache( false );
		$plan['plugin']    = $upgrader->plugin_info();
		$plan['change_id'] = $change;
		$plan['notes']     = array( 'Installed but not active. Use /plugins/activate to switch it on.' );
		return $plan;
	}

	/** @return WP_Error|null */
	public static function upgrader_error( $upgrader, $result ) {
		$error = null;
		if ( is_array( $result ) ) {
			$result = reset( $result );
		}
		if ( is_wp_error( $result ) ) {
			$error = $result;
		} elseif ( is_wp_error( $upgrader->skin->result ) ) {
			$error = $upgrader->skin->result;
		} elseif ( $upgrader->skin->get_errors()->has_errors() ) {
			$error = $upgrader->skin->get_errors();
		} elseif ( ! $result || true === $result && null === $upgrader->result ) {
			$error = new WP_Error( 'gam_upgrade_failed', 'WordPress could not complete this.' );
		}
		if ( ! $error ) {
			return null;
		}
		$why = $error->get_error_messages();
		if ( is_string( $error->get_error_data() ) ) {
			$why[] = $error->get_error_data(); // "Download failed." alone does not help. The reason is in here.
		}
		return new WP_Error( 'gam_upgrade_failed', wp_strip_all_tags( implode( ' ', array_unique( $why ) ) ), array( 'status' => 500 ) );
	}

	public static function update_plugin( $p, $dry ) {
		$data = self::find_plugin( $p );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$file    = $p['plugin'];
		$updates = get_site_transient( 'update_plugins' );
		$new     = isset( $updates->response[ $file ] ) ? (object) $updates->response[ $file ] : null;
		if ( ! $new || empty( $new->new_version ) ) {
			return new WP_Error( 'gam_no_update', $data['Name'] . ' ' . $data['Version'] . ' has no update waiting. GET /plugins?refresh=1 checks again.', array( 'status' => 409 ) );
		}
		if ( empty( $new->package ) ) {
			return new WP_Error( 'gam_no_package', 'The update for ' . $data['Name'] . ' cannot be downloaded. Paid plugins usually need a valid licence on the site.', array( 'status' => 409 ) );
		}
		$plan = array(
			'plugin'      => $file,
			'name'        => $data['Name'],
			'old_version' => $data['Version'],
			'new_version' => $new->new_version,
			'active'      => is_plugin_active( $file ),
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'plugin.update', $file, $data['Name'] . ' ' . $data['Version'] . ' to ' . $new->new_version, 'A plugin update cannot be undone from here. The version before was ' . $data['Version'] . '.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$is_dir = false !== strpos( $file, '/' );
		$path   = WP_PLUGIN_DIR . '/' . ( $is_dir ? dirname( $file ) : $file );
		$health = self::replace( new Plugin_Upgrader( new WP_Ajax_Upgrader_Skin() ), $file, $path, $is_dir, $change );
		wp_clean_plugins_cache( false );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		$now                 = get_plugins();
		$plan['new_version'] = $now[ $file ]['Version'] ?? $new->new_version;
		$plan['active']      = is_plugin_active( $file );
		$plan['health']      = $health;
		$plan['notes']       = self::health_note( $health );
		$plan['change_id']   = $change;
		$plan['undo']        = 'Not possible for an update. The version before was ' . $data['Version'] . '.';
		return $plan;
	}

	/**
	 * Replace a plugin or theme with its update, and put the old files back if the site stops loading.
	 */
	private static function replace( $upgrader, $name, $path, $is_dir, $change ) {
		global $wp_filesystem;
		$backup = self::backup( $path, sanitize_file_name( basename( $path ) ) );
		if ( is_wp_error( $backup ) ) {
			GAM_Changes::fail( $change, 'failed', $backup->get_error_message() );
			return $backup;
		}
		$health = GAM_Health::guarded(
			function () use ( $upgrader, $name ) {
				$error = self::upgrader_error( $upgrader, $upgrader->bulk_upgrade( array( $name ) ) );
				return $error ? $error : true;
			},
			function () use ( $backup, $path, $is_dir ) {
				global $wp_filesystem;
				if ( file_exists( ABSPATH . '.maintenance' ) ) {
					$wp_filesystem->delete( ABSPATH . '.maintenance' );
				}
				return self::put_back( $backup, $path, $is_dir );
			},
			array( 'change_id' => $change )
		);
		$data = is_wp_error( $health ) ? $health->get_error_data() : array();
		if ( ! is_wp_error( $health ) || ! isset( $data['rolled_back'] ) || $data['rolled_back'] ) {
			$wp_filesystem->delete( $backup, true ); // Kept only when putting it back failed.
		}
		if ( ! is_wp_error( $health ) ) {
			GAM_Changes::done( $change );
			GAM_Cache::purge();
		}
		return $health;
	}

	/**
	 * Switch a plugin on or off, and back again if the site stops loading. Also used by undo.
	 *
	 * @return array|WP_Error health report
	 */
	public static function set_active( $file, $active, $change_id = 0 ) {
		$data = self::find_plugin( array( 'plugin' => $file ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$set = function ( $on, $quiet ) use ( $file ) {
			if ( $on ) {
				$r = activate_plugin( $file, '', false, $quiet );
				return is_wp_error( $r ) ? $r : true;
			}
			deactivate_plugins( $file, $quiet );
			return is_plugin_active( $file ) ? new WP_Error( 'gam_still_active', 'The plugin is still active.' ) : true;
		};
		$health = GAM_Health::guarded(
			function () use ( $set, $active ) {
				ob_start(); // Some plugins print things while activating.
				try {
					return $set( $active, false );
				} catch ( \Throwable $e ) {
					return new WP_Error( 'gam_plugin_error', 'The plugin crashed: ' . $e->getMessage() );
				} finally {
					ob_end_clean();
				}
			},
			function () use ( $set, $active ) {
				return $set( ! $active, true );
			},
			array( 'change_id' => $change_id )
		);
		if ( ! is_wp_error( $health ) ) {
			GAM_Cache::purge();
		}
		return $health;
	}

	private static function toggle_plugin( $p, $dry, $active ) {
		$data = self::find_plugin( $p );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$file = $p['plugin'];
		if ( is_plugin_active( $file ) === $active ) {
			return new WP_Error( 'gam_no_change', $data['Name'] . ( $active ? ' is already active.' : ' is not active.' ), array( 'status' => 409 ) );
		}
		if ( $active ) {
			$r = validate_plugin_requirements( $file );
			if ( is_wp_error( $r ) ) {
				return new WP_Error( 'gam_requirements', wp_strip_all_tags( $r->get_error_message() ), array( 'status' => 409 ) );
			}
		}
		if ( ! $active && class_exists( 'WP_Plugin_Dependencies' ) && WP_Plugin_Dependencies::has_active_dependents( $file ) ) {
			return new WP_Error( 'gam_needed', $data['Name'] . ' is needed by another active plugin. Deactivate that one first.', array( 'status' => 409 ) );
		}
		$plan = array(
			'plugin'  => $file,
			'name'    => $data['Name'],
			'version' => $data['Version'],
			'active'  => $active,
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( $active ? 'plugin.activate' : 'plugin.deactivate', 'plugin', $file, $data['Name'] . ' ' . $data['Version'] );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$health = self::set_active( $file, $active, $change );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		GAM_Changes::done( $change );
		$plan['health']    = $health;
		$plan['notes']     = self::health_note( $health );
		$plan['change_id'] = $change;
		return $plan;
	}

	public static function activate_plugin( $p, $dry ) {
		return self::toggle_plugin( $p, $dry, true );
	}

	public static function deactivate_plugin( $p, $dry ) {
		return self::toggle_plugin( $p, $dry, false );
	}

	/* ------------------------------------------------------------------ */
	/* Themes                                                              */
	/* ------------------------------------------------------------------ */

	public static function themes( $p ) {
		self::load();
		if ( ! empty( $p['refresh'] ) ) {
			wp_clean_themes_cache( true );
			wp_update_themes();
		}
		$updates = get_site_transient( 'update_themes' );
		$out     = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$new   = isset( $updates->response[ $slug ] ) ? (array) $updates->response[ $slug ] : array();
			$out[] = array(
				'theme'       => (string) $slug,
				'name'        => $theme->get( 'Name' ),
				'version'     => $theme->get( 'Version' ),
				'active'      => get_stylesheet() === (string) $slug,
				'parent'      => $theme->parent() ? $theme->get_template() : null,
				'block_theme' => $theme->is_block_theme(),
				'update'      => ! empty( $new['new_version'] ) ? $new['new_version'] : null,
				'files'       => $theme->parent() ? 'editable' : 'not editable (only child themes are)',
			);
		}
		return array( 'items' => $out );
	}

	public static function install_theme( $p, $dry ) {
		$slug = self::slug( $p );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		self::load();
		if ( wp_get_theme( $slug )->exists() || is_dir( get_theme_root() . '/' . $slug ) ) {
			return new WP_Error( 'gam_installed', 'This theme is already installed.', array( 'status' => 409 ) );
		}
		$info = themes_api( 'theme_information', array(
			'slug'   => $slug,
			'fields' => array( 'sections' => false ),
		) );
		if ( is_wp_error( $info ) ) {
			return new WP_Error( 'gam_not_on_wporg', 'WordPress.org has no theme "' . $slug . '", or could not be reached: ' . $info->get_error_message(), array( 'status' => 404 ) );
		}
		if ( empty( $info->download_link ) || ! self::official( $info->download_link, 'theme' ) || ( $info->slug ?? '' ) !== $slug ) {
			return self::not_official();
		}
		$plan = array(
			'theme'   => $slug,
			'name'    => wp_strip_all_tags( $info->name ),
			'version' => $info->version,
			'active'  => false,
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'theme.install', $slug, 'Installed theme ' . $plan['name'] . ' ' . $plan['version'] . ' (not activated)', 'Installing cannot be undone from here. To remove the theme, delete it under Appearance in wp-admin.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$upgrader = new Theme_Upgrader( new WP_Ajax_Upgrader_Skin() );
		$error    = self::upgrader_error( $upgrader, $upgrader->install( $info->download_link ) );
		if ( $error ) {
			GAM_Changes::fail( $change, 'failed', $error->get_error_message() );
			return $error;
		}
		GAM_Changes::done( $change );
		$plan['change_id'] = $change;
		return $plan;
	}

	public static function update_theme( $p, $dry ) {
		$theme = self::find_theme( $p );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		$slug    = $theme->get_stylesheet();
		$updates = get_site_transient( 'update_themes' );
		$new     = isset( $updates->response[ $slug ] ) ? (array) $updates->response[ $slug ] : array();
		$old     = $theme->get( 'Version' );
		if ( empty( $new['new_version'] ) ) {
			return new WP_Error( 'gam_no_update', $theme->get( 'Name' ) . ' ' . $old . ' has no update waiting. GET /themes?refresh=1 checks again.', array( 'status' => 409 ) );
		}
		if ( empty( $new['package'] ) ) {
			return new WP_Error( 'gam_no_package', 'The update for this theme cannot be downloaded. Paid themes usually need a valid licence on the site.', array( 'status' => 409 ) );
		}
		$plan = array(
			'theme'       => $slug,
			'name'        => $theme->get( 'Name' ),
			'old_version' => $old,
			'new_version' => $new['new_version'],
			'notes'       => array( 'Updating replaces the theme\'s own files, including any edits made directly to them.' ),
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'theme.update', $slug, 'Theme ' . $plan['name'] . ' ' . $old . ' to ' . $new['new_version'], 'A theme update cannot be undone from here. The version before was ' . $old . '.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$health = self::replace( new Theme_Upgrader( new WP_Ajax_Upgrader_Skin() ), $slug, $theme->get_stylesheet_directory(), true, $change );
		wp_clean_themes_cache( false );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		$plan['health']    = $health;
		$plan['notes']     = self::health_note( $health );
		$plan['change_id'] = $change;
		$plan['undo']      = 'Not possible for an update. The version before was ' . $old . '.';
		return $plan;
	}

	/** Switch theme, and back again if the site stops loading. Also used by undo. */
	public static function switch_to( $slug, $change_id = 0 ) {
		$theme = self::find_theme( array( 'theme' => $slug ) );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		$old    = get_stylesheet();
		$health = GAM_Health::guarded(
			function () use ( $slug ) {
				switch_theme( $slug );
				return get_option( 'stylesheet' ) === $slug ? true : new WP_Error( 'gam_not_switched', 'WordPress did not switch the theme.' );
			},
			function () use ( $old ) {
				switch_theme( $old );
				return true;
			},
			array( 'change_id' => $change_id )
		);
		if ( ! is_wp_error( $health ) ) {
			GAM_Cache::purge();
		}
		return $health;
	}

	public static function activate_theme( $p, $dry ) {
		$theme = self::find_theme( $p );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		$slug = $theme->get_stylesheet();
		if ( get_stylesheet() === $slug ) {
			return new WP_Error( 'gam_no_change', 'This theme is already active.', array( 'status' => 409 ) );
		}
		if ( $theme->errors() ) {
			return new WP_Error( 'gam_broken_theme', 'This theme is broken: ' . wp_strip_all_tags( $theme->errors()->get_error_message() ), array( 'status' => 409 ) );
		}
		$r = validate_theme_requirements( $slug );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'gam_requirements', wp_strip_all_tags( $r->get_error_message() ), array( 'status' => 409 ) );
		}
		$plan = array(
			'theme'     => $slug,
			'name'      => $theme->get( 'Name' ),
			'old_theme' => get_stylesheet(),
			'notes'     => array( 'Menu locations, widgets and additional CSS belong to each theme, so the site can look different until they are set again.' ),
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'theme.activate', 'theme', 'active', 'Theme ' . get_stylesheet() . ' to ' . $slug );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$health = self::switch_to( $slug, $change );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		GAM_Changes::done( $change );
		$plan['health']    = $health;
		$plan['notes']     = array_merge( $plan['notes'], self::health_note( $health ) );
		$plan['change_id'] = $change;
		return $plan;
	}

	/* ------------------------------------------------------------------ */
	/* WordPress itself                                                    */
	/* ------------------------------------------------------------------ */

	private static function branch( $version ) {
		return implode( '.', array_slice( array_pad( explode( '.', preg_replace( '/[^0-9.].*$/', '', $version ) ), 2, '0' ), 0, 2 ) );
	}

	/** Every update on offer, and the minor one (same x.y) if there is one. */
	private static function core_offers() {
		$version = get_bloginfo( 'version' );
		$all     = array();
		$minor   = null;
		$newest  = null;
		$updates = get_site_transient( 'update_core' ); // Read directly: get_core_updates() leaves minor updates out.
		foreach ( isset( $updates->updates ) ? (array) $updates->updates : array() as $u ) {
			if ( ! is_object( $u ) || ! in_array( $u->response, array( 'upgrade', 'autoupdate' ), true ) || ! preg_match( '/^[0-9.]+$/', $u->current ) || ! version_compare( $u->current, $version, '>' ) ) {
				continue;
			}
			$all[] = $u->current;
			if ( self::branch( $u->current ) === self::branch( $version ) && ( ! $minor || version_compare( $u->current, $minor->current, '>' ) ) ) {
				$minor = $u;
			}
			if ( ! $newest || version_compare( $u->current, $newest->current, '>' ) ) {
				$newest = $u;
			}
		}
		$all = array_values( array_unique( $all ) );
		usort( $all, 'version_compare' );
		return array( $all, $minor, $newest );
	}

	public static function core( $p ) {
		self::load();
		if ( ! empty( $p['refresh'] ) ) {
			wp_version_check( array(), true );
		}
		list( $all, $minor ) = self::core_offers();
		return array(
			'version'         => get_bloginfo( 'version' ),
			'php'             => PHP_VERSION,
			'updates'         => $all,
			'minor_update'    => $minor ? $minor->current : null,
			'notes'           => array_diff( $all, array( $minor ? $minor->current : '' ) ) ? array( 'Major updates need an administrator access key (POST /core/upgrade) or wp-admin. Make a backup first.' ) : array(),
		);
	}

	/** The newest version, major ones included. Needs an administrator access key. */
	public static function upgrade_core( $p, $dry ) {
		return self::update_core( $p, $dry, true );
	}

	public static function update_core( $p, $dry, $major = false ) {
		self::load();
		list( , $minor, $newest ) = self::core_offers();

		$minor = $major ? $newest : $minor;
		$old   = get_bloginfo( 'version' );
		if ( $major && ! $minor ) {
			return new WP_Error( 'gam_no_update', 'There is no update for WordPress ' . $old . '. GET /core?refresh=1 checks again.', array( 'status' => 409 ) );
		}
		if ( ! $minor ) {
			return new WP_Error( 'gam_no_update', 'There is no minor update for WordPress ' . $old . '. Major updates need an administrator access key (POST /core/upgrade) or wp-admin.', array( 'status' => 409 ) );
		}
		$plan = array(
			'old_version' => $old,
			'new_version' => $minor->current,
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'core.update', 'wordpress', 'WordPress ' . $old . ' to ' . $minor->current, 'A WordPress update cannot be undone from here. The version before was ' . $old . '.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$health = GAM_Health::guarded(
			function () use ( $minor ) {
				$upgrader = new Core_Upgrader( new WP_Ajax_Upgrader_Skin() );
				$r        = $upgrader->upgrade( $minor, array( 'attempt_rollback' => true ) );
				return is_wp_error( $r ) || is_string( $r ) ? $r : new WP_Error( 'gam_upgrade_failed', 'WordPress could not complete the update.' );
			},
			function () use ( $old ) {
				return new WP_Error( 'gam_no_core_rollback', 'WordPress itself cannot be rolled back from here; the version before was ' . $old );
			},
			array( 'change_id' => $change )
		);
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		GAM_Changes::done( $change );
		GAM_Cache::purge();
		$plan['health']    = $health;
		$plan['notes']     = self::health_note( $health );
		$plan['change_id'] = $change;
		$plan['undo']      = 'Not possible for an update. The version before was ' . $old . '.';
		return $plan;
	}
}
