<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and puts back the state of each kind of thing a full key can change.
 * States are plain arrays that survive JSON. null means "did not exist".
 */
class GAM_State {

	// Post meta this plugin writes. Nothing else about a post's meta is saved or put back.
	const META_KEYS = array(
		'_thumbnail_id', '_wp_page_template', '_wp_attachment_image_alt',
		'_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw', '_yoast_wpseo_opengraph-image', '_yoast_wpseo_opengraph-image-id',
		'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', 'rank_math_facebook_image', 'rank_math_facebook_image_id',
		'_elementor_data', '_elementor_page_settings', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version',
		'_elementor_data_last_editor', // After _elementor_data, because Elementor changes it when that is saved.
		'_et_pb_use_builder', '_et_pb_use_divi_5', '_et_pb_page_layout',
		'_wpb_vc_js_status', '_wpb_shortcodes_custom_css', '_wpb_shortcodes_default_css', 'fusion_builder_status',
		'_fl_builder_enabled', '_fl_builder_data', '_fl_builder_draft', '_fl_builder_data_settings', '_fl_builder_draft_settings',
		'_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2', '_bricks_page_settings', '_bricks_editor_mode', '_bricks_template_type',
		'_breakdance_data', '_oxygen_data', '_ct_builder_json', '_ct_builder_shortcodes', '_ct_other_template', '_ct_page_settings',
		'_generateblocks_untrusted_dynamic_content',
		'_et_default', '_et_enabled', '_et_use_on', '_et_exclude_from',
		'_et_header_layout_id', '_et_header_layout_enabled', '_et_body_layout_id', '_et_body_layout_enabled', '_et_footer_layout_id', '_et_footer_layout_enabled',
	);

	// Things only an administrator access key can change, and the class that looks after each.
	const ADMIN_KINDS = array(
		'user'         => 'GAM_Users',
		'comment'      => 'GAM_Comments',
		'option'       => 'GAM_Options',
		'core_options' => 'GAM_Options',
		'post_meta'    => 'GAM_Options',
		'widgets'      => 'GAM_Classic',
		'theme_mods'   => 'GAM_Classic',
		'cron_event'   => 'GAM_System',
	);

	const POST_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_status', 'post_parent', 'menu_order', 'post_author', 'post_date', 'post_date_gmt' );

	/**
	 * @return array|null|WP_Error
	 */
	public static function capture( $kind, $target ) {
		if ( isset( self::ADMIN_KINDS[ $kind ] ) ) {
			return call_user_func( array( self::ADMIN_KINDS[ $kind ], 'capture' ), $kind, $target );
		}
		switch ( $kind ) {
			case 'post':
				return self::capture_post( (int) $target );
			case 'term':
				$term = get_term( (int) $target );
				return $term instanceof WP_Term ? array(
					'taxonomy'    => $term->taxonomy,
					'name'        => $term->name,
					'slug'        => $term->slug,
					'description' => $term->description,
					'parent'      => (int) $term->parent,
				) : null;
			case 'menu':
				return GAM_Structure::capture_menu( (int) $target );
			case 'custom_css':
				return array( 'css' => (string) wp_get_custom_css( $target ) );
			case 'settings':
				$out = array();
				foreach ( explode( ',', $target ) as $option ) {
					if ( in_array( $option, GAM_Site::OPTIONS, true ) ) {
						$out[ $option ] = get_option( $option );
					}
				}
				return $out;
			case 'theme_file':
				return GAM_Theme_Files::capture( $target );
			case 'plugin':
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				return array( 'active' => is_plugin_active( $target ) );
			case 'theme':
				return array( 'stylesheet' => get_stylesheet() );
			case 'post_fields':
				return GAM_Fields::capture( $target );
			case 'divi_template':
				return GAM_Divi::capture_template( (int) $target );
			case 'divi_design':
				return GAM_Divi::active() ? GAM_Divi::capture_design( $target ) : null;
		}
		return new WP_Error( 'gam_bad_state', 'Unknown kind of change.', array( 'status' => 500 ) );
	}

	public static function hash( $kind, $target ) {
		$state = self::capture( $kind, $target );
		if ( 'menu' === $kind && is_array( $state ) ) {
			$state = GAM_Structure::without_ids( $state );
		}
		if ( 'post' === $kind && is_array( $state ) && in_array( $state['fields']['post_status'], array( 'draft', 'pending' ), true ) ) {
			unset( $state['fields']['post_date'], $state['fields']['post_date_gmt'] ); // Moves by itself until published.
		}
		return md5( (string) wp_json_encode( $state ) );
	}

	/** A state with its packed parts opened, for looking at the text in it. */
	public static function texts( $kind, $state ) {
		if ( 'GAM_Options' === ( self::ADMIN_KINDS[ $kind ] ?? '' ) && is_array( $state ) ) {
			return array_map( array( 'GAM_Options', 'unpack' ), $state );
		}
		if ( 'theme_file' === $kind && isset( $state['content'] ) ) {
			return array( base64_decode( $state['content'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		if ( 'post' === $kind && GAM_Divi::is_layout( (string) ( $state['fields']['post_content'] ?? '' ) ) ) {
			$state['fields']['post_content'] = GAM_Divi::strings( $state['fields']['post_content'] );
		} elseif ( 'post' === $kind && isset( $state['fields']['post_content'] ) ) {
			$state['fields']['post_content'] = GAM_Shortcodes::texts( $state['fields']['post_content'] );
		}
		foreach ( 'post' === $kind && isset( $state['meta'] ) ? $state['meta'] : array() as $key => $values ) {
			foreach ( $values as $i => $value ) {
				$value = json_decode( (string) wp_json_encode( GAM_Trees::unpack( $value ) ), true );
				$data  = in_array( $key, array( '_elementor_data', '_breakdance_data', '_oxygen_data', '_ct_builder_json' ), true ) && is_string( $value ) ? json_decode( $value, true ) : null;
				if ( isset( $data['tree_json_string'] ) && is_string( $data['tree_json_string'] ) ) {
					$data = json_decode( $data['tree_json_string'], true );
				}
				$state['meta'][ $key ][ $i ] = null === $data ? $value : $data;
			}
		}
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Site rules that also apply to undoing.
	 */
	public static function allowed( $kind, $target ) {
		if ( isset( self::ADMIN_KINDS[ $kind ] ) && '' !== GAM_Auth::current_key_id() ) {
			$error = GAM_Auth::admin_error();
			return $error ? $error : true;
		}
		if ( 'theme_file' === $kind ) {
			$file = GAM_Theme_Files::locate_target( $target );
			return is_wp_error( $file ) ? $file : GAM_Theme_Files::allowed();
		}
		if ( 'plugin' === $kind || 'theme' === $kind ) {
			return GAM_Extensions::allowed( false );
		}
		return true;
	}

	/**
	 * @return true|array|WP_Error an array is a health report
	 */
	public static function restore( $kind, $target, $state, $change_id = 0 ) {
		if ( isset( self::ADMIN_KINDS[ $kind ] ) ) {
			return call_user_func( array( self::ADMIN_KINDS[ $kind ], 'restore' ), $kind, $target, $state );
		}
		switch ( $kind ) {
			case 'post':
				return self::restore_post( (int) $target, $state );
			case 'term':
				return GAM_Structure::restore_term( (int) $target, $state );
			case 'menu':
				return GAM_Structure::restore_menu( (int) $target, $state );
			case 'custom_css':
				return GAM_Design::write_css( $state['css'], $target );
			case 'settings':
				return GAM_Site::write_options( $state );
			case 'theme_file':
				return GAM_Theme_Files::put( $target, $state, $change_id );
			case 'plugin':
				return GAM_Extensions::set_active( $target, ! empty( $state['active'] ), $change_id );
			case 'theme':
				return GAM_Extensions::switch_to( $state['stylesheet'], $change_id );
			case 'post_fields':
				return GAM_Fields::restore( $target, $state );
			case 'divi_template':
				return GAM_Divi::restore_template( (int) $target, $state );
			case 'divi_design':
				return GAM_Divi::restore_design( $target, $state );
		}
		return new WP_Error( 'gam_bad_state', 'Unknown kind of change.', array( 'status' => 500 ) );
	}

	/** All values of one meta key, in a form that survives JSON. */
	public static function packed( $key, $values ) {
		return array_map( function ( $value ) use ( $key ) {
			return GAM_Trees::pack( $key, $value );
		}, $values );
	}

	/** wp_slash() for values with objects in them too. */
	public static function slash( $value ) {
		return is_array( $value ) || $value instanceof stdClass ? map_deep( $value, function ( $v ) {
			return is_string( $v ) ? wp_slash( $v ) : $v;
		} ) : wp_slash( $value );
	}

	private static function capture_post( $id ) {
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post ) {
			return null;
		}
		$out = array(
			'fields' => array(),
			'meta'   => array(),
			'terms'  => array(),
		);
		foreach ( self::POST_FIELDS as $f ) {
			$out['fields'][ $f ] = $post->$f;
		}
		foreach ( self::META_KEYS as $key ) {
			$values = get_post_meta( $id, $key, false );
			if ( $values ) {
				$out['meta'][ $key ] = self::packed( $key, $values );
			}
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$ids = wp_get_object_terms( $id, $tax, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $ids ) ) {
				sort( $ids );
				$out['terms'][ $tax ] = array_map( 'intval', $ids );
			}
		}
		return $out;
	}

	/**
	 * Save post meta without other plugins changing it on the way. During API requests, Elementor 4 takes
	 * scripts, maps and forms out of the whole page, also the ones an administrator put there. What gets
	 * here went through GAM_Builders::clean_strings(), which refuses new ones, or was there before.
	 *
	 * @param bool $exact also skip filters that block or replace a value. Only for putting back an old state.
	 */
	public static function without_meta_filters( $callback, $exact = false ) {
		global $wp_filter;
		$held = array();
		foreach ( array_keys( $wp_filter ) as $hook ) {
			if ( preg_match( '/^sanitize_post_meta__elementor_(?:data|page_settings)(?:_for_|$)/', $hook ) || ( $exact && in_array( $hook, array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ), true ) ) ) {
				$held[ $hook ] = $wp_filter[ $hook ];
				unset( $wp_filter[ $hook ] );
			}
		}
		try {
			return call_user_func( $callback );
		} finally {
			foreach ( $held as $hook => $filters ) {
				$wp_filter[ $hook ] = $filters; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			}
		}
	}

	private static function restore_post( $id, $state ) {
		$post = get_post( $id );
		if ( GAM_Content::is_front( $id ) && 'publish' !== ( $state['fields']['post_status'] ?? '' ) ) {
			return new WP_Error( 'gam_is_front', 'This page is now the homepage or the posts page, so undoing this would take it off the site. Choose another one in /settings first.', array( 'status' => 409 ) );
		}
		if ( null === $state ) {
			if ( ! $post || 'trash' === $post->post_status ) {
				return true;
			}
			if ( EMPTY_TRASH_DAYS ) {
				return wp_trash_post( $id ) ? true : new WP_Error( 'gam_undo_failed', 'Could not move it to the trash.', array( 'status' => 500 ) );
			}
			// Without a trash, "trash" would delete for good. Take it offline instead.
			$r = wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ), true );
			return is_wp_error( $r ) ? $r : true;
		}
		if ( ! $post ) {
			return new WP_Error( 'gam_gone', 'This item has been deleted for good, so it cannot be put back.', array( 'status' => 410 ) );
		}
		if ( 'trash' === $state['fields']['post_status'] ) {
			return GAM_Content::to_trash( $id );
		}
		if ( 'trash' === $post->post_status && ! wp_untrash_post( $id ) ) {
			return new WP_Error( 'gam_undo_failed', 'Could not take it out of the trash.', array( 'status' => 500 ) );
		}
		// Meta first, so that SEO plugins and Elementor see it when the post is saved.
		$put_meta = function () use ( $id, $state ) {
			foreach ( self::META_KEYS as $key ) {
				$want = $state['meta'][ $key ] ?? array();
				if ( self::packed( $key, get_post_meta( $id, $key, false ) ) !== $want ) {
					delete_post_meta( $id, $key );
					foreach ( $want as $value ) {
						add_post_meta( $id, $key, self::slash( GAM_Trees::unpack( $value ) ) );
					}
				}
			}
		};
		self::without_meta_filters( $put_meta, true );
		foreach ( $state['terms'] as $tax => $ids ) {
			if ( taxonomy_exists( $tax ) ) {
				wp_set_object_terms( $id, array_map( 'intval', $ids ), $tax );
			}
		}
		$fields              = array_intersect_key( $state['fields'], array_flip( self::POST_FIELDS ) );
		$fields['ID']        = $id;
		$fields['edit_date'] = true;
		$r                   = GAM_Content::save( $fields, empty( $state['meta']['_generateblocks_untrusted_dynamic_content'] ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		self::without_meta_filters( $put_meta, true ); // In case another plugin changed something while the post was saved.
		clean_post_cache( $id );
		if ( get_post( $id )->post_content !== $fields['post_content'] ) {
			// A page builder's own filter got in between. This is the exact text that was there before.
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_content' => $fields['post_content'] ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		foreach ( self::META_KEYS as $key ) {
			if ( self::packed( $key, get_post_meta( $id, $key, false ) ) !== ( $state['meta'][ $key ] ?? array() ) ) {
				return new WP_Error( 'gam_undo_incomplete', 'Not everything could be put back: "' . $key . '" is different from before. Check this item, and use its revisions in wp-admin if needed.', array( 'status' => 500 ) );
			}
		}
		GAM_Builders::clear_cache( $id );
		if ( GAM_Divi::is_layout( $fields['post_content'] ) ) {
			GAM_Divi::clear_cache( $id );
		} else {
			GAM_Layouts::refresh( $id );
		}
		return true;
	}
}
