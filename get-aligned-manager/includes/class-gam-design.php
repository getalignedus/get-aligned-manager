<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Additional CSS (any theme), and global styles, templates and navigation for block themes.
 */
class GAM_Design {

	/* ------------------------------------------------------------------ */
	/* Additional CSS                                                      */
	/* ------------------------------------------------------------------ */

	public static function read_css() {
		return array(
			'theme' => get_stylesheet(),
			'css'   => (string) wp_get_custom_css(),
		);
	}

	public static function write_css( $css, $stylesheet ) {
		$r = GAM_HTML::without_filters( function () use ( $css, $stylesheet ) {
			return wp_update_custom_css_post( $css, array( 'stylesheet' => $stylesheet ) );
		} );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		GAM_Cache::purge();
		return true;
	}

	public static function update_css( $p, $dry ) {
		$css = isset( $p['css'] ) ? $p['css'] : null;
		$ok  = GAM_HTML::check_css( $css );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! empty( $p['append'] ) ) {
			$css = rtrim( (string) wp_get_custom_css() ) . "\n\n" . $css;
		}
		if ( $dry ) {
			return array(
				'theme' => get_stylesheet(),
				'bytes' => strlen( $css ),
			);
		}
		$change = GAM_Changes::begin( 'css.update', 'custom_css', get_stylesheet(), 'Additional CSS for ' . get_stylesheet() );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = self::write_css( $css, get_stylesheet() );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		return array_merge( self::read_css(), array( 'change_id' => $change ) );
	}

	/* ------------------------------------------------------------------ */
	/* Block themes                                                        */
	/* ------------------------------------------------------------------ */

	private static function need_block_theme() {
		return wp_is_block_theme() ? null : new WP_Error( 'gam_not_block_theme', 'The active theme is not a block theme, so it has no global styles or block templates. Use /design/css instead.', array( 'status' => 409 ) );
	}

	public static function read_styles() {
		$error = self::need_block_theme();
		if ( $error ) {
			return $error;
		}
		$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
		$data = $post ? json_decode( $post['post_content'], true ) : array();
		return array(
			'theme'    => get_stylesheet(),
			'settings' => ! empty( $data['settings'] ) ? $data['settings'] : new stdClass(),
			'styles'   => ! empty( $data['styles'] ) ? $data['styles'] : new stdClass(),
			'presets'  => wp_get_global_settings( array( 'color', 'palette' ) ),
		);
	}

	public static function update_styles( $p, $dry ) {
		$error = self::need_block_theme();
		if ( $error ) {
			return $error;
		}
		$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
		$old  = $post ? json_decode( $post['post_content'], true ) : array();
		$new  = array(
			'version'  => WP_Theme_JSON::LATEST_SCHEMA,
			'settings' => isset( $old['settings'] ) ? $old['settings'] : array(),
			'styles'   => isset( $old['styles'] ) ? $old['styles'] : array(),
		);
		$sent = array();
		foreach ( array( 'settings', 'styles' ) as $part ) {
			if ( ! isset( $p[ $part ] ) ) {
				continue;
			}
			if ( ! is_array( $p[ $part ] ) ) {
				return new WP_Error( 'gam_bad_styles', $part . ' must be an object, as in theme.json.', array( 'status' => 400 ) );
			}
			$new[ $part ] = $p[ $part ];
			$sent[]       = $part;
		}
		if ( ! $sent ) {
			return new WP_Error( 'gam_missing_fields', 'Send settings, styles, or both. Each one replaces what is there, so read it first.', array( 'status' => 400 ) );
		}
		$bad = null;
		array_walk_recursive( $p, function ( $value, $key ) use ( &$bad ) {
			if ( ! is_string( $value ) ) {
				return;
			}
			if ( 'css' === $key ) {
				$ok  = GAM_HTML::check_css( $value );
				$bad = is_wp_error( $ok ) ? $ok : $bad;
			} elseif ( false !== strpos( $value, '<' ) || preg_match( '#javascript\s*:#i', $value ) ) {
				$bad = new WP_Error( 'gam_unsafe_css', 'Styles must not contain HTML tags or script.', array( 'status' => 422 ) );
			}
		} );
		if ( $bad ) {
			return $bad;
		}

		// WordPress's own check drops anything it does not know or trust. Custom CSS was checked above.
		$allow_css = function ( $caps, $cap ) {
			return 'edit_css' === $cap ? array( 'read' ) : $caps;
		};
		add_filter( 'map_meta_cap', $allow_css, 10, 2 );
		$clean = WP_Theme_JSON::remove_insecure_properties( $new, 'custom' );
		remove_filter( 'map_meta_cap', $allow_css, 10 );
		$dropped = array_values( array_diff( self::paths( array_intersect_key( $new, array_flip( $sent ) ) ), self::paths( $clean ) ) );
		if ( $dropped ) {
			return new WP_Error( 'gam_bad_styles', 'WordPress does not accept these settings, so nothing was saved: ' . implode( ', ', array_slice( $dropped, 0, 10 ) ), array( 'status' => 422 ) );
		}
		if ( $dry ) {
			return array( 'changes' => $sent );
		}

		$post_id = $post ? (int) $post['ID'] : (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$change  = $post_id ? GAM_Changes::begin( 'styles.update', 'post', $post_id, 'Global styles for ' . get_stylesheet() . ': ' . implode( ', ', $sent ) ) : new WP_Error( 'gam_no_styles', 'WordPress could not open the global styles.', array( 'status' => 500 ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$clean['isGlobalStylesUserThemeJSON'] = true;

		$r = GAM_Content::save( array(
			'ID'           => $post_id,
			'post_content' => wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ),
		) );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		self::flush_styles();
		return array_merge( self::read_styles(), array( 'change_id' => $change ) );
	}

	public static function flush_styles() {
		if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
			wp_clean_theme_json_cache();
		} else {
			WP_Theme_JSON_Resolver::clean_cached_data();
		}
		delete_transient( 'global_styles_' . get_stylesheet() );
		GAM_Cache::purge();
	}

	/** The path of every value in a nested array, e.g. "styles.color.text". */
	private static function paths( $value, $prefix = '' ) {
		if ( ! is_array( $value ) ) {
			return array( $prefix );
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$out = array_merge( $out, self::paths( $v, '' === $prefix ? (string) $k : $prefix . '.' . $k ) );
		}
		return $out;
	}

	const TEMPLATE_TYPES = array( 'wp_template', 'wp_template_part', 'wp_navigation' );

	private static function template_type( $p ) {
		$type  = isset( $p['type'] ) ? (string) $p['type'] : 'wp_template';
		$error = self::need_block_theme();
		if ( $error ) {
			return $error;
		}
		return in_array( $type, self::TEMPLATE_TYPES, true ) ? $type : new WP_Error( 'gam_bad_type', 'type must be one of: ' . implode( ', ', self::TEMPLATE_TYPES ) . '.', array( 'status' => 400 ) );
	}

	private static function format_template( $t, $type, $with_content ) {
		if ( $t instanceof WP_Post ) {
			$out = array(
				'id'         => (string) $t->ID,
				'type'       => $type,
				'slug'       => $t->post_name,
				'title'      => $t->post_title,
				'customized' => true,
				'post_id'    => $t->ID,
				'content'    => $t->post_content,
			);
		} else {
			$out = array(
				'id'         => $t->id,
				'type'       => $type,
				'slug'       => $t->slug,
				'title'      => $t->title,
				'customized' => 'custom' === $t->source,
				'post_id'    => (int) $t->wp_id,
				'content'    => $t->content,
			);
		}
		if ( ! $with_content ) {
			unset( $out['content'] );
		}
		return $out;
	}

	public static function templates( $p ) {
		$type = self::template_type( $p );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		if ( ! empty( $p['id'] ) ) {
			$t = self::find_template( (string) $p['id'], $type );
			return is_wp_error( $t ) ? $t : self::format_template( $t, $type, true );
		}
		$all = 'wp_navigation' === $type
			? get_posts( array(
				'post_type'   => $type,
				'numberposts' => 100,
			) )
			: get_block_templates( array(), $type );
		$out = array();
		foreach ( $all as $t ) {
			$out[] = self::format_template( $t, $type, false );
		}
		return array( 'items' => $out );
	}

	private static function find_template( $id, $type ) {
		if ( 'wp_navigation' === $type ) {
			$t = ctype_digit( $id ) ? get_post( (int) $id ) : null;
			$t = $t && $type === $t->post_type && 'publish' === $t->post_status ? $t : null;
		} else {
			$t = preg_match( '#^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)?//[A-Za-z0-9_-]+$#', $id ) ? get_block_template( $id, $type ) : null;
		}
		return $t ? $t : new WP_Error( 'gam_not_found', 'There is no such template. GET /design/templates lists them.', array( 'status' => 404 ) );
	}

	public static function update_template( $p, $dry ) {
		$type = self::template_type( $p );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$t = self::find_template( isset( $p['id'] ) && is_scalar( $p['id'] ) ? (string) $p['id'] : '', $type );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		if ( ! isset( $p['content'] ) || ! is_string( $p['content'] ) || '' === trim( $p['content'] ) ) {
			return new WP_Error( 'gam_missing_fields', 'content is required.', array( 'status' => 400 ) );
		}
		$old     = $t instanceof WP_Post ? $t->post_content : $t->content;
		$post_id = $t instanceof WP_Post ? $t->ID : (int) $t->wp_id;
		$title   = $t instanceof WP_Post ? $t->post_title : $t->title;
		$checked = GAM_HTML::check( $p['content'], GAM_HTML::pieces( $old ) );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$notes = $checked['normalized'] ? array( 'Stored in WordPress\'s own spelling of the same markup.' ) : array();
		if ( $dry ) {
			return array(
				'id'    => (string) $p['id'],
				'notes' => $notes,
			);
		}

		if ( $post_id ) {
			$change = GAM_Changes::begin( 'template.update', 'post', $post_id, $type . ' "' . $title . '"' );
			if ( is_wp_error( $change ) ) {
				return $change;
			}
			$r = GAM_Content::save( array(
				'ID'           => $post_id,
				'post_content' => $checked['html'],
			) );
			if ( is_wp_error( $r ) ) {
				GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
				return $r;
			}
			GAM_Changes::done( $change );
		} else {
			// The first edit of a theme's template makes a copy in the database, like the site editor does.
			$r = GAM_Content::save( array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_name'    => $t->slug,
				'post_title'   => $t->title,
				'post_excerpt' => (string) $t->description,
				'post_content' => $checked['html'],
				'meta_input'   => array( 'origin' => $t->source ),
				'tax_input'    => array(),
			) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			wp_set_object_terms( $r, $t->theme, 'wp_theme' );
			if ( 'wp_template_part' === $type ) {
				wp_set_object_terms( $r, $t->area ? $t->area : 'uncategorized', 'wp_template_part_area' );
			}
			// Saving a second time makes WordPress settle the slug now that the theme is known.
			GAM_Content::save( array(
				'ID'        => $r,
				'post_name' => $t->slug,
			) );
			$change = GAM_Changes::created( 'template.update', 'post', $r, $type . ' "' . $title . '" (first customization; undo returns to the theme\'s version)' );
			if ( is_wp_error( $change ) ) {
				$change = 0;
			}
		}
		GAM_Cache::purge();
		$out              = self::format_template( self::find_template( (string) $p['id'], $type ), $type, true );
		$out['notes']     = $notes;
		$out['change_id'] = $change;
		return $out;
	}
}
