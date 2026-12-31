<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and edits files of child themes, and nothing outside them.
 * Every edit is backed up, checked for syntax, and rolled back if the site stops loading.
 */
class GAM_Theme_Files {

	const EXTENSIONS = array( 'css', 'php', 'js', 'json', 'html', 'txt' );
	const MAX_BYTES  = 1048576;

	/** @return true|WP_Error */
	public static function allowed() {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return new WP_Error( 'gam_file_edit_off', 'This site does not allow editing theme files (DISALLOW_FILE_EDIT in wp-config.php).', array( 'status' => 403 ) );
		}
		if ( ! wp_is_file_mod_allowed( 'gam_theme_files' ) ) {
			return new WP_Error( 'gam_file_mods_off', 'This site does not allow changing files (DISALLOW_FILE_MODS in wp-config.php).', array( 'status' => 403 ) );
		}
		return GAM_Extensions::allowed( false );
	}

	/** @return WP_Theme|WP_Error an installed child theme */
	private static function child_theme( $slug ) {
		$themes = wp_get_themes();
		$slug   = is_string( $slug ) ? $slug : '';
		if ( ! isset( $themes[ $slug ] ) ) {
			return new WP_Error( 'gam_not_found', 'This theme is not installed. Use the "theme" value from GET /themes.', array( 'status' => 404 ) );
		}
		if ( ! $themes[ $slug ]->parent() ) {
			return new WP_Error( 'gam_not_child_theme', 'Only files of a child theme can be read or edited. An update of a normal theme would wipe the edits.', array( 'status' => 403 ) );
		}
		return $themes[ $slug ];
	}

	/**
	 * Turn a theme and a relative path into a full path that is certain to be inside the theme.
	 *
	 * @return array|WP_Error root, path (relative), full, ext, exists
	 */
	public static function locate( $slug, $path ) {
		$theme = self::child_theme( $slug );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		$bad = function ( $why ) {
			return new WP_Error( 'gam_bad_path', $why, array( 'status' => 400 ) );
		};
		if ( ! is_string( $path ) || strlen( $path ) > 180 || ! preg_match( '#^[A-Za-z0-9_-][A-Za-z0-9_. -]*(?:/[A-Za-z0-9_-][A-Za-z0-9_. -]*)*$#D', $path ) || false !== strpos( $path, '..' ) || 0 !== validate_file( $path ) ) {
			return $bad( 'path must be a file inside the theme, such as style.css or template-parts/header.php.' );
		}
		$parts = explode( '.', strtolower( basename( $path ) ) );
		$ext   = count( $parts ) > 1 ? array_pop( $parts ) : '';
		if ( ! in_array( $ext, self::EXTENSIONS, true ) ) {
			return $bad( 'Only these file types can be used: ' . implode( ', ', self::EXTENSIONS ) . '.' );
		}
		// Some servers run "file.php.txt" as PHP.
		if ( 'php' !== $ext && preg_grep( '/^(?:php\d*|phtml|phar|phps|cgi|pl|py|asp|aspx|jsp|sh)$/', array_slice( $parts, 1 ) ) ) {
			return $bad( 'This file name is not allowed.' );
		}
		if ( false !== stripos( dirname( $path ) . '/', '.ph' ) ) {
			return $bad( 'This folder name is not allowed.' );
		}
		$root = realpath( $theme->get_stylesheet_directory() );
		if ( ! $root ) {
			return new WP_Error( 'gam_not_found', 'The theme folder could not be found.', array( 'status' => 404 ) );
		}
		$full = $root . '/' . $path;

		// Follow the folders that exist, so that a link inside the theme cannot lead out of it.
		$check = $full;
		while ( ! file_exists( $check ) && ! is_link( $check ) && strlen( $check ) > strlen( $root ) ) {
			$check = dirname( $check );
		}
		$real = realpath( $check );
		if ( is_link( $full ) || ! $real || ( $real !== $root && 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) ) {
			return $bad( 'This path leads outside the theme.' );
		}
		if ( file_exists( $full ) && ! is_file( $full ) ) {
			return $bad( 'This is a folder, not a file.' );
		}
		return array(
			'theme'  => $theme->get_stylesheet(),
			'root'   => $root,
			'path'   => $path,
			'full'   => $full,
			'ext'    => $ext,
			'exists' => is_file( $full ),
		);
	}

	/** A change's target is "theme:path". */
	public static function locate_target( $target ) {
		$parts = explode( ':', $target, 2 );
		return self::locate( $parts[0], $parts[1] ?? '' );
	}

	public static function index( $p ) {
		$theme = self::child_theme( isset( $p['theme'] ) ? $p['theme'] : get_stylesheet() );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		if ( ! empty( $p['path'] ) ) {
			return self::read( $theme->get_stylesheet(), $p['path'] );
		}
		$out = array();
		foreach ( $theme->get_files( self::EXTENSIONS, 6 ) as $path => $full ) {
			if ( count( $out ) >= 1000 ) {
				break;
			}
			if ( ! is_wp_error( self::locate( $theme->get_stylesheet(), $path ) ) ) {
				$out[] = array(
					'path'  => $path,
					'bytes' => (int) filesize( $full ),
				);
			}
		}
		$ok = self::allowed();
		return array(
			'theme'        => $theme->get_stylesheet(),
			'editable'     => true === $ok,
			'php_editable' => true === $ok && (bool) GAM_Settings::get( 'allow_theme_php' ),
			'items'        => $out,
		);
	}

	private static function read( $slug, $path ) {
		$file = self::locate( $slug, $path );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! $file['exists'] ) {
			return new WP_Error( 'gam_not_found', 'There is no such file in this theme.', array( 'status' => 404 ) );
		}
		if ( filesize( $file['full'] ) > self::MAX_BYTES ) {
			return new WP_Error( 'gam_too_large', 'This file is larger than 1 MB.', array( 'status' => 413 ) );
		}
		$content = (string) file_get_contents( $file['full'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( 1 !== preg_match( '//u', $content ) ) {
			return new WP_Error( 'gam_not_text', 'This file is not plain UTF-8 text.', array( 'status' => 415 ) );
		}
		return array(
			'theme'   => $file['theme'],
			'path'    => $file['path'],
			'sha1'    => sha1( $content ),
			'content' => $content,
		);
	}

	/** For undo: the contents of a file, or null if there is none. */
	public static function capture( $target ) {
		$file = self::locate_target( $target );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		clearstatcache();
		return is_file( $file['full'] ) ? array( 'content' => base64_encode( (string) file_get_contents( $file['full'] ) ) ) : null; // phpcs:ignore
	}

	/**
	 * Rules per file type. Editing PHP or JavaScript means running new code on the site, so each has its own switch.
	 */
	private static function check( $file, $content, $old ) {
		$fail = function ( $code, $why, $status = 422 ) {
			return new WP_Error( $code, $why, array( 'status' => $status ) );
		};
		if ( ! is_string( $content ) || strlen( $content ) > self::MAX_BYTES ) {
			return $fail( 'gam_bad_content', 'content must be text of at most 1 MB.', 400 );
		}
		if ( 1 !== preg_match( '//u', $content ) || false !== strpos( $content, "\0" ) ) {
			return $fail( 'gam_bad_content', 'content must be plain UTF-8 text.', 400 );
		}
		if ( 'php' !== $file['ext'] && preg_match( '/<\?(?:php|=|\s)/i', $content ) ) {
			return $fail( 'gam_php_not_allowed', 'PHP code is only possible in .php files.' );
		}
		switch ( $file['ext'] ) {
			case 'php':
				if ( ! GAM_Settings::get( 'allow_theme_php' ) ) {
					return $fail( 'gam_theme_php_off', 'Editing PHP files is switched off on this site. An administrator can tick "Allow PHP edits in the child theme" under Settings > Get Aligned Manager.', 403 );
				}
				try {
					token_get_all( $content, TOKEN_PARSE );
				} catch ( \Throwable $e ) {
					return $fail( 'gam_syntax_error', 'The PHP has a syntax error on line ' . $e->getLine() . ': ' . $e->getMessage() . '. Nothing was saved.' );
				}
				return true;
			case 'js':
				return GAM_Settings::get( 'allow_scripts' ) ? true : $fail( 'gam_scripts_off', 'Editing JavaScript is switched off on this site. An administrator can tick "Allow scripts and embeds" under Settings > Get Aligned Manager.', 403 );
			case 'json':
				$data = json_decode( $content, true );
				if ( ! is_array( $data ) ) {
					return $fail( 'gam_syntax_error', 'This is not valid JSON: ' . json_last_error_msg() . '. Nothing was saved.' );
				}
				$bad = false;
				array_walk_recursive( $data, function ( $v ) use ( &$bad ) {
					$bad = $bad || is_string( $v ) && preg_match( '#</|<script|javascript\s*:#i', $v );
				} );
				return $bad && ! GAM_Settings::get( 'allow_scripts' ) ? $fail( 'gam_unsafe_css', 'The JSON contains HTML or script.' ) : true;
			case 'css':
				$ok = GAM_HTML::check_css( $content );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				if ( 'style.css' === $file['path'] && self::parent_of( $content ) !== self::parent_of( (string) $old ) ) {
					return $fail( 'gam_bad_header', 'The "Template:" line at the top of style.css must stay as it is. It ties the child theme to its parent.' );
				}
				return true;
			case 'html':
				$r = GAM_HTML::check( $content, GAM_HTML::pieces( (string) $old ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				return $r['normalized'] ? $fail( 'gam_bad_markup', 'The HTML is not written the way WordPress expects (check quotes and & signs).' ) : true;
		}
		return true;
	}

	private static function parent_of( $css ) {
		return preg_match( '/^[ \t\/*#@]*Template:(.*)$/mi', substr( str_replace( "\r", "\n", $css ), 0, 8192 ), $m ) ? trim( $m[1] ) : '';
	}

	private static function write( $file, $content ) {
		if ( null === $content ) {
			$ok = ! file_exists( $file['full'] ) || unlink( $file['full'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} else {
			if ( ! wp_mkdir_p( dirname( $file['full'] ) ) ) {
				return new WP_Error( 'gam_write_failed', 'The folder could not be created.', array( 'status' => 500 ) );
			}
			// Write next to the file and move it into place, so visitors never load a half-written file.
			$tmp = dirname( $file['full'] ) . '/gam-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
			$ok  = strlen( $content ) === @file_put_contents( $tmp, $content ); // phpcs:ignore
			if ( $ok ) {
				$mode = $file['exists'] ? fileperms( $file['full'] ) & 0777 : ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
				@chmod( $tmp, $mode ); // phpcs:ignore
				$ok = rename( $tmp, $file['full'] ); // phpcs:ignore
			}
			if ( ! $ok && file_exists( $tmp ) ) {
				unlink( $tmp ); // phpcs:ignore
			}
		}
		clearstatcache();
		if ( function_exists( 'wp_opcache_invalidate' ) && 'php' === $file['ext'] ) {
			wp_opcache_invalidate( $file['full'], true );
		}
		return $ok ? true : new WP_Error( 'gam_write_failed', 'The file could not be written. The server may not allow it.', array( 'status' => 500 ) );
	}

	/**
	 * Put contents in place with the site check around it. Also used by undo.
	 *
	 * @param array|null $state array( 'content' => base64 ), or null to remove the file
	 * @return array|WP_Error health report
	 */
	public static function put( $target, $state, $change_id = 0, $urls = array() ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = self::locate_target( $target );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$old     = $file['exists'] ? (string) file_get_contents( $file['full'] ) : null; // phpcs:ignore
		$content = null === $state ? null : base64_decode( $state['content'] ); // phpcs:ignore
		$health  = GAM_Health::guarded(
			function () use ( $file, $content ) {
				return self::write( $file, $content );
			},
			function () use ( $file, $old ) {
				return self::write( $file, $old );
			},
			array(
				'change_id'   => $change_id,
				'extra_urls'  => $urls,
				// Code that nobody can check is not worth the risk.
				'must_verify' => in_array( $file['ext'], array( 'php', 'html', 'json' ), true ),
			)
		);
		if ( ! is_wp_error( $health ) ) {
			if ( in_array( $file['ext'], array( 'json', 'html' ), true ) ) {
				GAM_Design::flush_styles();
			}
			GAM_Cache::purge();
		}
		return $health;
	}

	public static function save( $p, $dry ) {
		$ok = self::allowed();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$file = self::locate( isset( $p['theme'] ) ? $p['theme'] : get_stylesheet(), isset( $p['path'] ) ? $p['path'] : '' );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$old = $file['exists'] ? (string) file_get_contents( $file['full'] ) : null; // phpcs:ignore
		if ( isset( $p['if_sha1'] ) && $p['if_sha1'] !== sha1( (string) $old ) ) {
			return new WP_Error( 'gam_modified', 'The file has changed since you read it. Read it again first.', array( 'status' => 409 ) );
		}
		$content = isset( $p['content'] ) ? $p['content'] : null;
		$ok      = self::check( $file, $content, $old );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$plan = array(
			'theme'   => $file['theme'],
			'path'    => $file['path'],
			'created' => ! $file['exists'],
			'bytes'   => strlen( $content ),
			'sha1'    => sha1( $content ),
		);
		if ( $dry ) {
			return $plan;
		}
		if ( $content === $old ) {
			$plan['notes'] = array( 'Nothing to change.' );
			return $plan;
		}
		$target = $file['theme'] . ':' . $file['path'];
		$change = GAM_Changes::begin( 'theme.file', 'theme_file', $target, ( $file['exists'] ? 'Edited ' : 'Created ' ) . $file['path'] . ' in ' . $file['theme'] );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$health = self::put( $target, array( 'content' => base64_encode( $content ) ), $change, isset( $p['check_urls'] ) ? (array) $p['check_urls'] : array() ); // phpcs:ignore
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		GAM_Changes::done( $change );
		$plan['health']    = $health;
		$plan['notes']     = 'unverified' === $health['status'] ? $health['problems'] : array();
		$plan['change_id'] = $change;
		return $plan;
	}
}
