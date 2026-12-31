<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installing plugins and themes from a zip file, and deleting them.
 *
 * A zip file is PHP code from an unknown source, so it also needs the PHP switch. Once its code runs,
 * nothing in this plugin can hold it back.
 */
class GAM_Packages {

	const MAX_MB       = 64;
	const MAX_OPEN_MB  = 400;
	const MAX_FILES    = 30000;

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** @return string|WP_Error path of a temporary file */
	private static function fetch( $p ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( isset( $p['url'] ) === isset( $p['data'] ) ) {
			return self::bad( 'gam_missing_fields', 'Send either url (https) or data (base64).' );
		}
		if ( isset( $p['data'] ) ) {
			if ( ! is_string( $p['data'] ) || strlen( $p['data'] ) > self::MAX_MB * MB_IN_BYTES * 1.4 ) {
				return self::bad( 'gam_too_large', 'The file is larger than ' . self::MAX_MB . ' MB.', 413 );
			}
			$bytes = base64_decode( $p['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( ! $bytes ) {
				return self::bad( 'gam_bad_data', 'data is not valid base64.' );
			}
			$tmp = wp_tempnam( 'gam-package' );
			file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $tmp;
		}
		$url   = is_string( $p['url'] ) ? $p['url'] : '';
		$parts = wp_parse_url( $url );
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || ! wp_http_validate_url( $url ) ) {
			return self::bad( 'gam_bad_url', 'url must be a public https address without a password in it.' );
		}
		$limit = function ( $args ) {
			$args['limit_response_size'] = self::MAX_MB * MB_IN_BYTES + 1;
			return $args;
		};
		// WordPress refuses private and local addresses here, also after a redirect.
		add_filter( 'http_request_args', $limit );
		$tmp = download_url( $url, 120 );
		remove_filter( 'http_request_args', $limit );
		if ( is_wp_error( $tmp ) ) {
			return self::bad( 'gam_download_failed', $tmp->get_error_message(), 502 );
		}
		if ( filesize( $tmp ) > self::MAX_MB * MB_IN_BYTES ) {
			wp_delete_file( $tmp );
			return self::bad( 'gam_too_large', 'The file is larger than ' . self::MAX_MB . ' MB.', 413 );
		}
		return $tmp;
	}

	/**
	 * Look inside the zip file without unpacking it.
	 *
	 * @return array|WP_Error folder, name, version, files
	 */
	private static function inspect( $tmp, $kind ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return self::bad( 'gam_no_zip', 'PHP on this server cannot open zip files.', 409 );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $tmp ) ) {
			return self::bad( 'gam_bad_zip', 'This is not a zip file.', 422 );
		}
		$folder = null;
		$size   = 0;
		$main   = array();
		$error  = null;
		if ( ! $zip->numFiles || $zip->numFiles > self::MAX_FILES ) { // phpcs:ignore WordPress.NamingConventions
			$error = 'it is empty or has too many files.';
		}
		for ( $i = 0; ! $error && $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions
			$stat  = $zip->statIndex( $i );
			$name  = (string) $stat['name'];
			$size += $stat['size'];
			$system = 0;
			$attr   = 0;
			$zip->getExternalAttributesIndex( $i, $system, $attr );
			if ( 0 === strpos( $name, '__MACOSX/' ) ) {
				continue;
			}
			if ( '' === $name || validate_file( $name ) || preg_match( '/[\\\\\x00-\x1f]|^\/|^[a-z]:/i', $name ) ) {
				$error = 'it has a file with an unsafe path.';
			} elseif ( 3 === $system && 0120000 === ( ( $attr >> 16 ) & 0170000 ) ) {
				$error = 'it has a symbolic link.';
			} elseif ( $size > self::MAX_OPEN_MB * MB_IN_BYTES ) {
				$error = 'it is too large when unpacked.';
			} elseif ( false === strpos( $name, '/' ) || ( null !== $folder && strtok( $name, '/' ) !== $folder ) ) {
				$error = 'everything must be in one folder. A zip file that holds other zip files has to be opened first.';
			}
			$folder = strtok( $name, '/' );
			if ( ! $error && preg_match( 'theme' === $kind ? '#^[^/]+/style\.css\z#' : '#^[^/]+/[^/]+\.php\z#', $name ) ) {
				$main[] = array( $name, substr( (string) $zip->getFromIndex( $i, 8192 ), 0, 8192 ) );
			}
		}
		$zip->close();
		if ( ! $error && ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/', $folder ) ) {
			$error = 'the folder in it has an unusual name.';
		}
		if ( $error ) {
			return self::bad( 'gam_bad_zip', 'This zip file cannot be installed: ' . $error, 422 );
		}
		foreach ( $main as $file ) {
			if ( preg_match( '/^[ \t\/*#@]*' . ( 'theme' === $kind ? 'Theme' : 'Plugin' ) . ' Name:(.*)$/mi', $file[1], $m ) ) {
				return array(
					'folder'  => $folder,
					'main'    => $file[0],
					'name'    => sanitize_text_field( $m[1] ),
					'version' => preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', $file[1], $v ) ? sanitize_text_field( $v[1] ) : '',
				);
			}
		}
		return self::bad( 'gam_bad_zip', 'This zip file does not hold a WordPress ' . $kind . '.', 422 );
	}

	public static function upload_plugin( $p, $dry ) {
		return self::upload( 'plugin', $p, $dry );
	}

	public static function upload_theme( $p, $dry ) {
		return self::upload( 'theme', $p, $dry );
	}

	private static function upload( $kind, $p, $dry ) {
		if ( ! GAM_Settings::get( 'allow_theme_php' ) ) {
			return self::bad( 'gam_theme_php_off', 'A zip file is PHP code, so an administrator also has to tick "Allow PHP code" under Settings > Get Aligned Manager.', 403 );
		}
		GAM_Extensions::load();
		$tmp = self::fetch( $p );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		try {
			return self::install( $kind, $tmp, ! empty( $p['replace'] ) && rest_sanitize_boolean( $p['replace'] ), isset( $p['url'] ) ? $p['url'] : '', $dry );
		} finally {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}

	private static function install( $kind, $tmp, $replace, $url, $dry ) {
		$info = self::inspect( $tmp, $kind );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( GAM_Extensions::is_self( $info['folder'] ) || preg_match( '/get\s*aligned\s*manager/i', $info['name'] ) ) {
			return GAM_Extensions::self_error();
		}
		$path = ( 'theme' === $kind ? get_theme_root() : WP_PLUGIN_DIR ) . '/' . $info['folder'];
		$old  = '';
		if ( file_exists( $path ) ) {
			if ( ! $replace ) {
				return self::bad( 'gam_installed', 'There is already a ' . $kind . ' in the folder "' . $info['folder'] . '". Send replace: true to overwrite it.', 409 );
			}
			$old = 'unknown';
			if ( 'theme' === $kind ) {
				$old = (string) wp_get_theme( $info['folder'] )->get( 'Version' );
			} else {
				foreach ( get_plugins( '/' . $info['folder'] ) as $data ) {
					$old = $data['Version'];
				}
			}
		}
		$plan = array(
			'name'        => $info['name'],
			'version'     => $info['version'],
			'folder'      => $info['folder'],
			'old_version' => $old ? $old : null,
			'sha256'      => hash_file( 'sha256', $tmp ),
			'from'        => $url ? (string) wp_parse_url( $url, PHP_URL_HOST ) : 'a file sent with the request',
			'warning'     => 'Its code can do anything on this site. Install it only if you trust where it comes from.',
		);
		if ( $dry ) {
			return $plan;
		}
		$note   = $old ? 'Replacing a ' . $kind . ' cannot be undone from here. The version before was ' . $old . '.' : 'To remove it again, delete it.';
		$change = GAM_Changes::begin_final( $kind . '.upload', $info['folder'], ( $old ? 'Replaced ' : 'Installed ' ) . $info['name'] . ' ' . ( $old ? $old . ' with ' : '' ) . $info['version'] . ' from ' . $plan['from'] . ' (sha256 ' . $plan['sha256'] . ')', $note );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$backup = $old ? GAM_Extensions::backup( $path, $info['folder'] ) : '';
		if ( is_wp_error( $backup ) ) {
			GAM_Changes::fail( $change, 'failed', $backup->get_error_message() );
			return $backup;
		}
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = 'theme' === $kind ? new Theme_Upgrader( $skin ) : new Plugin_Upgrader( $skin );
		$health   = GAM_Health::guarded( function () use ( $upgrader, $tmp, $old ) {
			$error = GAM_Extensions::upgrader_error( $upgrader, $upgrader->install( $tmp, array( 'overwrite_package' => (bool) $old ) ) );
			return $error ? $error : true;
		}, function () use ( $backup, $path ) {
			global $wp_filesystem;
			if ( $backup ) {
				return GAM_Extensions::put_back( $backup, $path, true );
			}
			return ! file_exists( $path ) || $wp_filesystem->delete( $path, true ) ? true : self::bad( 'gam_undo_failed', 'The new files could not be removed.' );
		}, array( 'change_id' => $change ) );
		if ( $backup && ( ! is_wp_error( $health ) || ! empty( $health->get_error_data()['rolled_back'] ) ) ) {
			global $wp_filesystem;
			$wp_filesystem->delete( $backup, true );
		}
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		GAM_Changes::done( $change );
		'theme' === $kind ? wp_clean_themes_cache( false ) : wp_clean_plugins_cache( false );
		GAM_Cache::purge();
		$plan[ $kind ]     = 'theme' === $kind ? $info['folder'] : $upgrader->plugin_info();
		$plan['health']    = $health;
		$plan['change_id'] = $change;
		$plan['notes']     = $old ? array() : array( 'Installed but not active.' );
		return $plan;
	}

	public static function delete_plugin( $p, $dry ) {
		$data = GAM_Extensions::find_plugin( $p );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( is_plugin_active( $p['plugin'] ) ) {
			return self::bad( 'gam_active', $data['Name'] . ' is active. Switch it off first and check that the site still works.', 409 );
		}
		$plan = array(
			'plugin'  => $p['plugin'],
			'name'    => $data['Name'],
			'version' => $data['Version'],
			'warning' => is_uninstallable_plugin( $p['plugin'] ) ? 'This plugin has its own clean-up, which may delete everything it stored, such as forms and entries.' : 'Its files are deleted.',
			'undo'    => 'Not possible.',
		);
		return self::remove( 'plugin', $p['plugin'], $plan, $dry, function () use ( $p ) {
			return delete_plugins( array( $p['plugin'] ) );
		} );
	}

	public static function delete_theme( $p, $dry ) {
		$theme = GAM_Extensions::find_theme( $p );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		if ( in_array( $p['theme'], array( get_stylesheet(), get_template() ), true ) ) {
			return self::bad( 'gam_active', 'This theme, or a child theme of it, is in use.', 409 );
		}
		foreach ( wp_get_themes() as $slug => $other ) {
			if ( $slug !== $p['theme'] && $other->get_template() === $p['theme'] ) {
				return self::bad( 'gam_needed', 'The child theme "' . $slug . '" needs this theme.', 409 );
			}
		}
		$plan = array(
			'theme'   => $p['theme'],
			'name'    => $theme->get( 'Name' ),
			'version' => $theme->get( 'Version' ),
			'undo'    => 'Not possible.',
		);
		return self::remove( 'theme', $p['theme'], $plan, $dry, function () use ( $p ) {
			return delete_theme( $p['theme'] );
		} );
	}

	private static function remove( $kind, $target, $plan, $dry, $delete ) {
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( $kind . '.delete', $target, 'Deleted ' . $kind . ' ' . $plan['name'] . ' ' . $plan['version'], 'A deleted ' . $kind . ' cannot be brought back from here. It was version ' . $plan['version'] . '.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		try {
			ob_start();
			$r = $delete();
		} catch ( \Throwable $e ) {
			$r = new WP_Error( 'gam_plugin_error', 'Its own clean-up crashed: ' . $e->getMessage() );
		} finally {
			ob_end_clean();
		}
		if ( true !== $r ) {
			$why = is_wp_error( $r ) ? $r->get_error_message() : 'WordPress could not delete the files.';
			GAM_Changes::fail( $change, 'failed', $why );
			return self::bad( 'gam_delete_failed', $why, 500 );
		}
		GAM_Changes::done( $change );
		return $plan + array( 'change_id' => $change );
	}
}
