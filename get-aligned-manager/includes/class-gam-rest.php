<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes under /wp-json/get-aligned-manager/v1/.
 * Every route needs an automation key (see GAM_Auth::check) and is logged.
 * These are the routes blog keys can use. Routes for full keys are in GAM_REST_Full.
 */
class GAM_REST {

	const IMAGE_MIMES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'webp'         => 'image/webp',
		'gif'          => 'image/gif',
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$auth = array( 'GAM_Auth', 'check' );
		$id   = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route( GAM_NS, '/status', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'status' ),
			'permission_callback' => $auth,
		) );

		register_rest_route( GAM_NS, '/posts', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_posts' ),
				'permission_callback' => $auth,
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create_post' ),
				'permission_callback' => $auth,
			),
		) );

		register_rest_route( GAM_NS, '/posts/(?P<id>\d+)', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_post' ),
				'permission_callback' => $auth,
				'args'                => $id,
			),
			array(
				'methods'             => 'PATCH, PUT, POST',
				'callback'            => array( __CLASS__, 'update_post' ),
				'permission_callback' => $auth,
				'args'                => $id,
			),
		) );

		register_rest_route( GAM_NS, '/categories', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'list_categories' ),
			'permission_callback' => $auth,
		) );

		register_rest_route( GAM_NS, '/media', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_media' ),
				'permission_callback' => $auth,
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upload_media' ),
				'permission_callback' => $auth,
			),
		) );

		register_rest_route( GAM_NS, '/media/(?P<id>\d+)', array(
			'methods'             => 'PATCH, PUT, POST',
			'callback'            => array( __CLASS__, 'update_media' ),
			'permission_callback' => $auth,
			'args'                => $id,
		) );

		register_rest_route( GAM_NS, '/cache/purge', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'purge_cache' ),
			'permission_callback' => $auth,
		) );

		register_rest_route( GAM_NS, '/log', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_log' ),
			'permission_callback' => $auth,
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	private static function error( $code, $message, $status, $action = '', $object_id = 0 ) {
		if ( $action ) {
			GAM_Log::add( $action, 'error', $code . ': ' . $message, $object_id );
		}
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** Full keys can add dry_run to every write. For blog keys these routes ignore it, as they always have. */
	private static function full_dry_run( $p ) {
		return GAM_Auth::is_full() && is_array( $p ) && isset( $p['dry_run'] ) && rest_sanitize_boolean( $p['dry_run'] );
	}

	private static function created_by_automation( $post_id ) {
		return '' !== (string) get_post_meta( $post_id, '_gam_created', true );
	}

	private static function post_author_id() {
		$author = (int) GAM_Settings::get( 'author_id' );
		if ( $author && user_can( $author, 'publish_posts' ) ) {
			return $author;
		}
		return get_current_user_id();
	}

	private static function format_post( $post ) {
		$post = get_post( $post );
		return array(
			'id'                => $post->ID,
			'title'             => get_the_title( $post ),
			'slug'              => $post->post_name,
			'status'            => $post->post_status,
			'date'              => get_post_datetime( $post ) ? get_post_datetime( $post )->format( DATE_RFC3339 ) : '',
			'link'              => get_permalink( $post ),
			'excerpt'           => $post->post_excerpt,
			'categories'        => wp_get_post_categories( $post->ID ),
			'tags'              => wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ),
			'featured_media'    => (int) get_post_thumbnail_id( $post ),
			'seo'               => GAM_SEO::read( $post->ID ),
			'created_by_api'    => self::created_by_automation( $post->ID ),
		);
	}

	public static function format_media( $id ) {
		$large = wp_get_attachment_image_src( $id, 'large' );
		return array(
			'id'             => (int) $id,
			'title'          => get_the_title( $id ),
			'alt'            => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'        => (string) wp_get_attachment_caption( $id ),
			'date'           => mysql_to_rfc3339( get_post_field( 'post_date', $id ) ),
			'mime_type'      => get_post_mime_type( $id ),
			'source_url'     => wp_get_attachment_url( $id ),
			'large_url'      => $large ? $large[0] : wp_get_attachment_url( $id ),
			'filename'       => wp_basename( (string) get_attached_file( $id ) ),
			'created_by_api' => self::created_by_automation( $id ),
		);
	}

	/**
	 * Check categories exist; returns int[] or WP_Error.
	 */
	private static function validate_categories( $cats ) {
		if ( null === $cats ) {
			return null;
		}
		$cats = array_filter( array_map( 'absint', (array) $cats ) );
		foreach ( $cats as $c ) {
			if ( ! term_exists( $c, 'category' ) ) {
				return self::error( 'gam_bad_category', 'Category ' . $c . ' does not exist. GET /categories lists them.', 400 );
			}
		}
		return array_values( $cats );
	}

	private static function validate_featured( $id ) {
		$id = absint( $id );
		if ( $id && ! wp_attachment_is_image( $id ) ) {
			return self::error( 'gam_bad_featured_media', 'featured_media ' . $id . ' is not an image in the media library.', 400 );
		}
		return $id;
	}

	/* ------------------------------------------------------------------ */
	/* Status                                                              */
	/* ------------------------------------------------------------------ */

	public static function status( WP_REST_Request $request ) {
		$limit = (int) GAM_Settings::get( 'daily_post_limit' );
		$today = GAM_Log::posts_created_today();
		$key   = GAM_Keys::get( GAM_Auth::current_key_id() );
		$cache = array();
		if ( function_exists( 'sg_cachepress_purge_cache' ) || function_exists( 'sg_cachepress_purge_everything' ) ) {
			$cache[] = 'siteground';
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			$cache[] = 'wp-rocket';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			$cache[] = 'w3-total-cache';
		}
		if ( defined( 'LSCWP_V' ) ) {
			$cache[] = 'litespeed';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			$cache[] = 'wp-super-cache';
		}
		$out = array(
			'site'                 => get_bloginfo( 'name' ),
			'url'                  => home_url( '/' ),
			'timezone'             => wp_timezone_string(),
			'wordpress'            => get_bloginfo( 'version' ),
			'plugin_version'       => GAM_VERSION,
			'key'                  => $key ? $key['label'] : '',
			'publish_mode'         => GAM_Settings::get( 'publish_mode' ),
			'daily_post_limit'     => $limit,
			'posts_created_today'  => $today,
			'posts_remaining_today' => max( 0, $limit - $today ),
			'allow_own_edits'      => (bool) GAM_Settings::get( 'allow_own_edits' ),
			'seo_plugins'          => GAM_SEO::active_plugins(),
			'cache_plugins'        => $cache,
		);
		if ( GAM_Keys::LEVEL_BLOG !== GAM_Keys::level( $key ) ) {
			// Not for blog keys, which get exactly what they always got.
			$out['key_level']   = GAM_Keys::level( $key );
			$out['full_access'] = GAM_Auth::is_full();
			if ( GAM_Auth::is_full() ) {
				$ok = GAM_Theme_Files::allowed();

				$out['admin_access']    = GAM_Auth::is_admin_key();
				$out['allow_scripts']   = (bool) GAM_Settings::get( 'allow_scripts' );
				$out['allow_theme_php'] = (bool) GAM_Settings::get( 'allow_theme_php' );
				$out['file_edits']      = true === $ok;
				$out['installs']        = ! is_multisite() && wp_is_file_mod_allowed( 'gam_site_change' );
				$out['theme']           = get_stylesheet();
				$out['block_theme']     = wp_is_block_theme();
				$out['child_theme']     = is_child_theme();
				$out['page_builders']   = GAM_Builders::active();
				$out['php']             = PHP_VERSION;
			}
		}
		return rest_ensure_response( $out );
	}

	/* ------------------------------------------------------------------ */
	/* Posts                                                               */
	/* ------------------------------------------------------------------ */

	public static function list_posts( WP_REST_Request $request ) {
		$per_page = max( 1, min( 100, (int) ( $request['per_page'] ? $request['per_page'] : 20 ) ) );
		$page     = max( 1, (int) ( $request['page'] ? $request['page'] : 1 ) );
		$args     = array(
			'post_type'      => 'post',
			'post_status'    => array( 'publish', 'future' ),
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( $request['search'] ) {
			$args['s'] = sanitize_text_field( $request['search'] );
		}
		$q   = new WP_Query( $args );
		$out = array();
		foreach ( $q->posts as $p ) {
			$out[] = array(
				'id'             => $p->ID,
				'title'          => get_the_title( $p ),
				'slug'           => $p->post_name,
				'status'         => $p->post_status,
				'date'           => get_post_datetime( $p ) ? get_post_datetime( $p )->format( DATE_RFC3339 ) : '',
				'link'           => get_permalink( $p ),
				'featured_media' => (int) get_post_thumbnail_id( $p ),
				'categories'     => wp_get_post_categories( $p->ID ),
			);
		}
		$res = rest_ensure_response( $out );
		$res->header( 'X-WP-Total', (int) $q->found_posts );
		$res->header( 'X-WP-TotalPages', (int) $q->max_num_pages );
		return $res;
	}

	public static function get_post( WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'post' !== $post->post_type ) {
			return self::error( 'gam_not_found', 'Post not found.', 404 );
		}
		// Published posts are public; drafts only if this API created them.
		if ( 'publish' !== $post->post_status && ! self::created_by_automation( $post->ID ) ) {
			return self::error( 'gam_not_found', 'Post not found.', 404 );
		}
		return rest_ensure_response( self::format_post( $post ) );
	}

	public static function create_post( WP_REST_Request $request ) {
		$p       = $request->get_json_params();
		$p       = is_array( $p ) ? $p : $request->get_params();
		$dry_run = ! empty( $p['dry_run'] );
		$notes   = array();

		$title   = isset( $p['title'] ) ? trim( (string) $p['title'] ) : '';
		$content = isset( $p['content'] ) ? (string) $p['content'] : '';
		if ( '' === $title || '' === trim( $content ) ) {
			return self::error( 'gam_missing_fields', 'title and content are required.', 400, 'post.create' );
		}

		// Status: the site's publish mode can force drafts.
		$status = isset( $p['status'] ) ? (string) $p['status'] : 'publish';
		if ( ! in_array( $status, array( 'publish', 'draft', 'future' ), true ) ) {
			return self::error( 'gam_bad_status', 'status must be publish, draft or future.', 400, 'post.create' );
		}
		$date_gmt = '';
		if ( ! empty( $p['date'] ) ) {
			$ts = rest_parse_date( (string) $p['date'] );
			if ( ! $ts ) {
				return self::error( 'gam_bad_date', 'date must be ISO 8601, e.g. 2027-01-04T09:00:00-05:00.', 400, 'post.create' );
			}
			$date_gmt = gmdate( 'Y-m-d H:i:s', $ts );
			if ( 'future' === $status && $ts <= time() ) {
				return self::error( 'gam_bad_date', 'A future post needs a date in the future.', 400, 'post.create' );
			}
		} elseif ( 'future' === $status ) {
			return self::error( 'gam_bad_date', 'status future needs a date.', 400, 'post.create' );
		}
		if ( 'draft' === GAM_Settings::get( 'publish_mode' ) && 'draft' !== $status ) {
			$status  = 'draft';
			$notes[] = 'This site is set to drafts only, so the post was saved as a draft.';
		}

		// Daily limit.
		$limit = (int) GAM_Settings::get( 'daily_post_limit' );
		if ( ! $dry_run && GAM_Log::posts_created_today() >= $limit ) {
			return self::error( 'gam_daily_limit', 'Daily post limit (' . $limit . ') reached for this site.', 429, 'post.create' );
		}

		// Duplicate guards.
		$slug = isset( $p['slug'] ) ? sanitize_title( (string) $p['slug'] ) : '';
		if ( $slug ) {
			$existing = get_posts( array(
				'name'        => $slug,
				'post_type'   => array( 'post', 'page' ),
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'numberposts' => 1,
				'fields'      => 'ids',
			) );
			if ( $existing ) {
				return self::error( 'gam_duplicate_slug', 'The slug "' . $slug . '" is already used by post ' . $existing[0] . '.', 409, 'post.create', $existing[0] );
			}
		}
		if ( empty( $p['allow_duplicate_title'] ) ) {
			global $wpdb;
			$dupe = $wpdb->get_var( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status IN ('publish','future','draft') AND post_title = %s LIMIT 1",
				$title
			) );
			if ( $dupe ) {
				return self::error( 'gam_duplicate_title', 'A post with this exact title already exists (ID ' . $dupe . '). Send allow_duplicate_title: true to override.', 409, 'post.create', (int) $dupe );
			}
		}

		$cats = self::validate_categories( isset( $p['categories'] ) ? $p['categories'] : null );
		if ( is_wp_error( $cats ) ) {
			GAM_Log::add( 'post.create', 'error', $cats->get_error_message() );
			return $cats;
		}
		$featured = self::validate_featured( isset( $p['featured_media'] ) ? $p['featured_media'] : 0 );
		if ( is_wp_error( $featured ) ) {
			GAM_Log::add( 'post.create', 'error', $featured->get_error_message() );
			return $featured;
		}
		$seo = GAM_SEO::normalize( isset( $p['seo'] ) ? $p['seo'] : null );
		if ( is_wp_error( $seo ) ) {
			GAM_Log::add( 'post.create', 'error', $seo->get_error_message() );
			return $seo;
		}
		// Default the social sharing image to the featured image.
		if ( $featured && ! isset( $seo['og_image_id'] ) ) {
			$seo['og_image_id'] = $featured;
		}

		$postarr = array(
			'post_type'    => 'post',
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => isset( $p['excerpt'] ) ? sanitize_textarea_field( (string) $p['excerpt'] ) : '',
			'post_status'  => $status,
			'post_author'  => self::post_author_id(),
			'meta_input'   => array_merge(
				GAM_SEO::to_meta( $seo ),
				array( '_gam_created' => GAM_Auth::current_key_id() )
			),
		);
		if ( $slug ) {
			$postarr['post_name'] = $slug;
		}
		if ( $date_gmt ) {
			$postarr['post_date_gmt'] = $date_gmt;
			$postarr['post_date']     = get_date_from_gmt( $date_gmt );
		}
		if ( null !== $cats && $cats ) {
			$postarr['post_category'] = $cats;
		}
		if ( ! empty( $p['tags'] ) ) {
			$postarr['tags_input'] = array_map( 'sanitize_text_field', (array) $p['tags'] );
		}

		if ( $dry_run ) {
			return rest_ensure_response( array(
				'dry_run'  => true,
				'valid'    => true,
				'status'   => $status,
				'slug'     => $slug ? $slug : sanitize_title( $title ),
				'notes'    => $notes,
				'seo_meta' => array_keys( GAM_SEO::to_meta( $seo ) ),
			) );
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return self::error( 'gam_insert_failed', $post_id->get_error_message(), 500, 'post.create' );
		}
		if ( $featured ) {
			set_post_thumbnail( $post_id, $featured );
		}
		// Attach images uploaded by this API to the post, so they show under it in the media library.
		if ( $featured && self::created_by_automation( $featured ) && ! wp_get_post_parent_id( $featured ) ) {
			wp_update_post( array( 'ID' => $featured, 'post_parent' => $post_id ) );
		}

		GAM_Log::add( 'post.create', 'ok', $status . ': ' . $title, $post_id );
		if ( GAM_Auth::is_full() ) {
			GAM_Changes::created( 'post.create', 'post', $post_id, 'post "' . $title . '" (' . $status . ')' );
		}

		$out          = self::format_post( $post_id );
		$out['notes'] = $notes;
		$res          = rest_ensure_response( $out );
		$res->set_status( 201 );
		return $res;
	}

	public static function update_post( WP_REST_Request $request ) {
		if ( GAM_Auth::is_full() ) {
			return GAM_REST_Full::forward( 'content.update', $request );
		}
		$post_id = (int) $request['id'];
		$post    = get_post( $post_id );
		if ( ! $post || 'post' !== $post->post_type ) {
			return self::error( 'gam_not_found', 'Post not found.', 404, 'post.update', $post_id );
		}
		if ( ! GAM_Settings::get( 'allow_own_edits' ) ) {
			return self::error( 'gam_edits_off', 'Edits through the API are switched off for this site.', 403, 'post.update', $post_id );
		}
		if ( ! self::created_by_automation( $post_id ) ) {
			return self::error( 'gam_not_own', 'Only posts created through this API can be changed through it.', 403, 'post.update', $post_id );
		}

		$p     = $request->get_json_params();
		$p     = is_array( $p ) ? $p : $request->get_params();
		$arr   = array( 'ID' => $post_id );
		$notes = array();

		if ( isset( $p['title'] ) ) {
			$arr['post_title'] = (string) $p['title'];
		}
		if ( isset( $p['content'] ) ) {
			$arr['post_content'] = (string) $p['content'];
		}
		if ( isset( $p['excerpt'] ) ) {
			$arr['post_excerpt'] = sanitize_textarea_field( (string) $p['excerpt'] );
		}
		if ( isset( $p['slug'] ) ) {
			$arr['post_name'] = sanitize_title( (string) $p['slug'] );
		}
		if ( isset( $p['status'] ) ) {
			$status = (string) $p['status'];
			if ( ! in_array( $status, array( 'publish', 'draft' ), true ) ) {
				return self::error( 'gam_bad_status', 'status must be publish or draft.', 400, 'post.update', $post_id );
			}
			if ( 'publish' === $status && 'draft' === GAM_Settings::get( 'publish_mode' ) ) {
				$status  = 'draft';
				$notes[] = 'This site is set to drafts only, so the post stays a draft.';
			}
			$arr['post_status'] = $status;
		}
		if ( isset( $p['categories'] ) ) {
			$cats = self::validate_categories( $p['categories'] );
			if ( is_wp_error( $cats ) ) {
				GAM_Log::add( 'post.update', 'error', $cats->get_error_message(), $post_id );
				return $cats;
			}
			$arr['post_category'] = $cats;
		}
		if ( isset( $p['tags'] ) ) {
			$arr['tags_input'] = array_map( 'sanitize_text_field', (array) $p['tags'] );
		}
		$seo = GAM_SEO::normalize( isset( $p['seo'] ) ? $p['seo'] : null );
		if ( is_wp_error( $seo ) ) {
			GAM_Log::add( 'post.update', 'error', $seo->get_error_message(), $post_id );
			return $seo;
		}
		if ( isset( $p['featured_media'] ) ) {
			$featured = self::validate_featured( $p['featured_media'] );
			if ( is_wp_error( $featured ) ) {
				GAM_Log::add( 'post.update', 'error', $featured->get_error_message(), $post_id );
				return $featured;
			}
			if ( $featured && ! isset( $seo['og_image_id'] ) ) {
				$seo['og_image_id'] = $featured;
			}
		}
		if ( $seo ) {
			$arr['meta_input'] = GAM_SEO::to_meta( $seo );
		}

		$r = wp_update_post( wp_slash( $arr ), true );
		if ( is_wp_error( $r ) ) {
			return self::error( 'gam_update_failed', $r->get_error_message(), 500, 'post.update', $post_id );
		}
		if ( isset( $featured ) ) {
			if ( $featured ) {
				set_post_thumbnail( $post_id, $featured );
			} else {
				delete_post_thumbnail( $post_id );
			}
		}
		GAM_Log::add( 'post.update', 'ok', 'Fields: ' . implode( ', ', array_keys( array_diff_key( $p, array( 'id' => 1 ) ) ) ), $post_id );
		$out          = self::format_post( $post_id );
		$out['notes'] = $notes;
		return rest_ensure_response( $out );
	}

	public static function list_categories( WP_REST_Request $request ) {
		$terms = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false ) );
		$out   = array();
		foreach ( (array) $terms as $t ) {
			$out[] = array(
				'id'     => $t->term_id,
				'name'   => $t->name,
				'slug'   => $t->slug,
				'parent' => $t->parent,
				'count'  => $t->count,
			);
		}
		return rest_ensure_response( $out );
	}

	/* ------------------------------------------------------------------ */
	/* Media                                                               */
	/* ------------------------------------------------------------------ */

	public static function list_media( WP_REST_Request $request ) {
		$per_page = max( 1, min( 100, (int) ( $request['per_page'] ? $request['per_page'] : 20 ) ) );
		$args     = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => $per_page,
			'paged'          => max( 1, (int) ( $request['page'] ? $request['page'] : 1 ) ),
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( $request['search'] ) {
			$args['s'] = sanitize_text_field( $request['search'] );
		}
		if ( $request['source_url'] ) {
			$args['meta_query'] = array(
				array(
					'key'   => '_gam_source_url',
					'value' => esc_url_raw( $request['source_url'] ),
				),
			);
		}
		$q   = new WP_Query( $args );
		$out = array();
		foreach ( $q->posts as $a ) {
			$out[] = self::format_media( $a->ID );
		}
		$res = rest_ensure_response( $out );
		$res->header( 'X-WP-Total', (int) $q->found_posts );
		return $res;
	}

	/**
	 * Upload an image, either from a public https URL ("url") or as base64 ("data").
	 * If the same image (same source URL or same bytes) was uploaded before, the existing one is returned.
	 */
	public static function upload_media( WP_REST_Request $request ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$p        = $request->get_json_params();
		$p        = is_array( $p ) ? $p : $request->get_params();
		$url      = isset( $p['url'] ) ? trim( (string) $p['url'] ) : '';
		$data     = isset( $p['data'] ) ? (string) $p['data'] : '';
		$filename = isset( $p['filename'] ) ? sanitize_file_name( (string) $p['filename'] ) : '';
		$alt      = isset( $p['alt'] ) ? sanitize_text_field( (string) $p['alt'] ) : '';
		$title    = isset( $p['title'] ) ? sanitize_text_field( (string) $p['title'] ) : '';
		$caption  = isset( $p['caption'] ) ? sanitize_textarea_field( (string) $p['caption'] ) : '';
		$max      = (int) GAM_Settings::get( 'max_image_mb' ) * MB_IN_BYTES;

		if ( ( '' === $url ) === ( '' === $data ) ) {
			return self::error( 'gam_bad_media', 'Send exactly one of url or data.', 400, 'media.upload' );
		}
		if ( '' === $alt ) {
			return self::error( 'gam_missing_alt', 'alt text is required.', 400, 'media.upload' );
		}

		// Same source URL already uploaded?
		if ( $url ) {
			$parts = wp_parse_url( $url );
			if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				return self::error( 'gam_bad_url', 'url must be a public https URL.', 400, 'media.upload' );
			}
			if ( ! GAM_Settings::host_allowed( $parts['host'] ) ) {
				return self::error( 'gam_host_not_allowed', 'Downloads from ' . $parts['host'] . ' are not allowed on this site.', 403, 'media.upload' );
			}
			$existing = self::find_media_by_meta( '_gam_source_url', esc_url_raw( $url ) );
			if ( $existing ) {
				GAM_Log::add( 'media.upload', 'duplicate', 'Same source URL as attachment ' . $existing, $existing );
				$out              = self::format_media( $existing );
				$out['duplicate'] = true;
				return rest_ensure_response( $out );
			}
			// wp_safe_remote_get under the hood: refuses private and local addresses.
			$tmp = download_url( $url, 30 );
			if ( is_wp_error( $tmp ) ) {
				return self::error( 'gam_download_failed', $tmp->get_error_message(), 502, 'media.upload' );
			}
			if ( ! $filename ) {
				$filename = sanitize_file_name( wp_basename( $parts['path'] ?? 'image' ) );
			}
		} else {
			if ( strlen( $data ) > ( $max * 4 / 3 ) + 1024 ) {
				return self::error( 'gam_too_large', 'Image is larger than ' . GAM_Settings::get( 'max_image_mb' ) . ' MB.', 413, 'media.upload' );
			}
			$data  = preg_replace( '#^data:[^;]+;base64,#', '', $data );
			$bytes = base64_decode( $data, true );
			if ( false === $bytes || '' === $bytes ) {
				return self::error( 'gam_bad_data', 'data is not valid base64.', 400, 'media.upload' );
			}
			$tmp = wp_tempnam( 'gam-upload' );
			file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			unset( $bytes, $data );
			if ( ! $filename ) {
				$filename = 'image';
			}
		}

		$cleanup = function () use ( &$tmp ) {
			if ( $tmp && file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		};

		if ( filesize( $tmp ) > $max ) {
			$cleanup();
			return self::error( 'gam_too_large', 'Image is larger than ' . GAM_Settings::get( 'max_image_mb' ) . ' MB.', 413, 'media.upload' );
		}

		// Check what the file really is, and give it the right extension.
		$real = wp_get_image_mime( $tmp );
		$ext  = $real ? array_search( $real, self::IMAGE_MIMES, true ) : false;
		if ( ! $real || false === $ext ) {
			$cleanup();
			return self::error( 'gam_not_image', 'The file is not a JPEG, PNG, WebP or GIF image.', 415, 'media.upload' );
		}
		$ext      = explode( '|', $ext )[0];
		$base     = preg_replace( '/\.[A-Za-z0-9]+$/', '', $filename );
		$filename = ( $base ? $base : 'image' ) . '.' . $ext;

		// Same bytes already uploaded?
		$sha1     = sha1_file( $tmp );
		$existing = self::find_media_by_meta( '_gam_sha1', $sha1 );
		if ( $existing ) {
			$cleanup();
			GAM_Log::add( 'media.upload', 'duplicate', 'Same image as attachment ' . $existing, $existing );
			$out              = self::format_media( $existing );
			$out['duplicate'] = true;
			return rest_ensure_response( $out );
		}

		if ( self::full_dry_run( $p ) ) {
			$cleanup();
			return rest_ensure_response( array(
				'dry_run'  => true,
				'valid'    => true,
				'filename' => $filename,
			) );
		}

		$file = array(
			'name'     => $filename,
			'tmp_name' => $tmp,
		);
		$id = media_handle_sideload( $file, 0, $title ? $title : null, array( 'post_excerpt' => $caption ) );
		if ( is_wp_error( $id ) ) {
			$cleanup();
			return self::error( 'gam_upload_failed', $id->get_error_message(), 500, 'media.upload' );
		}

		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $id, '_gam_created', GAM_Auth::current_key_id() );
		update_post_meta( $id, '_gam_sha1', $sha1 );
		if ( $url ) {
			update_post_meta( $id, '_gam_source_url', esc_url_raw( $url ) );
		}
		if ( ! empty( $p['source_page'] ) ) {
			update_post_meta( $id, '_gam_source_page', esc_url_raw( (string) $p['source_page'] ) );
		}

		GAM_Log::add( 'media.upload', 'ok', $filename, $id );
		if ( GAM_Auth::is_full() ) {
			$change = GAM_Changes::begin_final( 'media.upload', $id, 'Uploaded ' . $filename, 'An upload cannot be undone from here. Delete the file in the media library.' );
			if ( ! is_wp_error( $change ) ) {
				GAM_Changes::done( $change );
			}
		}
		$out              = self::format_media( $id );
		$out['duplicate'] = false;
		$res              = rest_ensure_response( $out );
		$res->set_status( 201 );
		return $res;
	}

	private static function find_media_by_meta( $key, $value ) {
		$ids = get_posts( array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'numberposts' => 1,
			'fields'      => 'ids',
			'meta_key'    => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => $value, // phpcs:ignore WordPress.DB.SlowDBQuery
		) );
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Change alt text, title or caption. Only on images this API uploaded.
	 */
	public static function update_media( WP_REST_Request $request ) {
		if ( GAM_Auth::is_full() ) {
			return GAM_REST_Full::forward( 'media.details', $request );
		}
		$id = (int) $request['id'];
		if ( 'attachment' !== get_post_type( $id ) ) {
			return self::error( 'gam_not_found', 'Media not found.', 404, 'media.update', $id );
		}
		if ( ! self::created_by_automation( $id ) ) {
			return self::error( 'gam_not_own', 'Only images uploaded through this API can be changed through it.', 403, 'media.update', $id );
		}
		$p   = $request->get_json_params();
		$p   = is_array( $p ) ? $p : $request->get_params();
		$arr = array( 'ID' => $id );
		if ( isset( $p['title'] ) ) {
			$arr['post_title'] = sanitize_text_field( (string) $p['title'] );
		}
		if ( isset( $p['caption'] ) ) {
			$arr['post_excerpt'] = sanitize_textarea_field( (string) $p['caption'] );
		}
		if ( count( $arr ) > 1 ) {
			wp_update_post( wp_slash( $arr ) );
		}
		if ( isset( $p['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $p['alt'] ) );
		}
		GAM_Log::add( 'media.update', 'ok', 'Fields: ' . implode( ', ', array_intersect( array_keys( $p ), array( 'alt', 'title', 'caption' ) ) ), $id );
		return rest_ensure_response( self::format_media( $id ) );
	}

	/* ------------------------------------------------------------------ */
	/* Cache and log                                                       */
	/* ------------------------------------------------------------------ */

	public static function purge_cache( WP_REST_Request $request ) {
		$p    = $request->get_json_params();
		$urls = array();
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( is_array( $p ) && ! empty( $p['urls'] ) ) {
			foreach ( (array) $p['urls'] as $u ) {
				// Only this site's own URLs.
				if ( wp_parse_url( (string) $u, PHP_URL_HOST ) === $home ) {
					$urls[] = esc_url_raw( (string) $u );
				}
			}
		}
		if ( self::full_dry_run( $p ) ) {
			return rest_ensure_response( array(
				'dry_run' => true,
				'valid'   => true,
				'urls'    => $urls,
			) );
		}
		$done = GAM_Cache::purge( $urls );
		GAM_Log::add( 'cache.purge', 'ok', implode( ', ', $done ) . ( $urls ? ' (' . count( $urls ) . ' URLs)' : ' (all)' ) );
		return rest_ensure_response( array(
			'purged' => $done,
			'urls'   => $urls,
		) );
	}

	public static function get_log( WP_REST_Request $request ) {
		$limit = $request['limit'] ? (int) $request['limit'] : 50;
		return rest_ensure_response( GAM_Auth::is_full() ? GAM_Log::recent( $limit ) : GAM_Log::recent_blog( $limit ) );
	}
}
