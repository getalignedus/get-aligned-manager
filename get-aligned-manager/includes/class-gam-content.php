<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pages, posts and public custom post types for full keys, plus details of any media item.
 * Methods take plain arrays and return plain arrays or WP_Error, so they do not depend on HTTP.
 */
class GAM_Content {

	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/** Post types a full key may work with: every public one except media. */
	public static function types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		return $types;
	}

	/** Public types, and two that show up inside other pages: synced patterns, and the Elements of GeneratePress Premium. */
	private static function all_types() {
		$types = self::types();
		foreach ( array( 'wp_block', 'gp_elements' ) as $type ) {
			if ( post_type_exists( $type ) ) {
				$types[ $type ] = get_post_type_object( $type );
			}
		}
		return $types;
	}

	/** GeneratePress Premium shows the content of block Elements only. The others keep theirs in settings, which can hold PHP. */
	private static function other_element( $post ) {
		return $post && 'gp_elements' === $post->post_type && 'block' !== get_post_meta( $post->ID, '_generate_element_type', true );
	}

	/** @return WP_Post|WP_Error */
	public static function find( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || ! isset( self::all_types()[ $post->post_type ] ) ) {
			return new WP_Error( 'gam_not_found', 'There is no page, post or other public content with this ID.', array( 'status' => 404 ) );
		}
		return $post;
	}

	/** The capabilities WordPress would ask for when editing this post type. */
	public static function caps() {
		$caps = array( 'upload_files', 'manage_categories', 'assign_categories', 'edit_categories' );
		foreach ( self::types() as $type ) {
			foreach ( (array) $type->cap as $cap ) {
				$caps[] = $cap;
			}
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			$caps = array_merge( $caps, array_values( (array) $tax->cap ) );
		}
		return array_unique( array_filter( $caps, 'is_string' ) );
	}

	public static function list_types() {
		$out = array();
		foreach ( self::all_types() as $type ) {
			$taxonomies = array();
			foreach ( get_object_taxonomies( $type->name, 'objects' ) as $tax ) {
				if ( $tax->public ) {
					$taxonomies[] = $tax->name;
				}
			}
			$out[] = array(
				'type'         => $type->name,
				'name'         => $type->labels->name,
				'hierarchical' => (bool) $type->hierarchical,
				'taxonomies'   => $taxonomies,
				'templates'    => self::templates( $type->name ),
			);
		}
		return array( 'items' => $out );
	}

	private static function templates( $type ) {
		$out = array( 'default' => 'Default' );
		foreach ( wp_get_theme()->get_page_templates( null, $type ) as $file => $name ) {
			$out[ $file ] = $name;
		}
		return $out;
	}

	public static function format( $post, $with_content = true ) {
		$post  = get_post( $post );
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $tax ) {
			if ( $tax->public ) {
				$ids                 = wp_get_object_terms( $post->ID, $tax->name, array( 'fields' => 'ids' ) );
				$terms[ $tax->name ] = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
			}
		}
		$date = get_post_datetime( $post );
		$out  = array(
			'id'                 => $post->ID,
			'type'               => $post->post_type,
			'title'              => $post->post_title,
			'slug'               => $post->post_name,
			'status'             => $post->post_status,
			'date'               => $date ? $date->format( DATE_RFC3339 ) : '',
			'modified_gmt'       => $post->post_modified_gmt,
			'link'               => get_permalink( $post ),
			'parent'             => (int) $post->post_parent,
			'author'             => (int) $post->post_author,
			'menu_order'         => (int) $post->menu_order,
			'template'           => get_page_template_slug( $post ) ? get_page_template_slug( $post ) : 'default',
			'builder'            => GAM_Builders::of( $post ),
			'featured_media'     => (int) get_post_thumbnail_id( $post ),
			'categories'         => $terms['category'] ?? array(),
			'password_protected' => '' !== $post->post_password,
			'created_by_api'     => '' !== (string) get_post_meta( $post->ID, '_gam_created', true ),
		);
		if ( $with_content ) {
			$out['content']   = $post->post_content;
			$out['excerpt']   = $post->post_excerpt;
			$out['tags']      = 'post' === $post->post_type ? wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ) : array();
			$out['terms']     = $terms ? $terms : new stdClass();
			$out['seo']       = GAM_SEO::read( $post->ID );
			$out['revisions'] = count( wp_get_post_revisions( $post->ID, array( 'fields' => 'ids' ) ) );
		}
		return $out;
	}

	public static function index( $p ) {
		$type = isset( $p['type'] ) ? (string) $p['type'] : 'page';
		if ( ! isset( self::all_types()[ $type ] ) ) {
			return new WP_Error( 'gam_bad_type', 'Unknown content type. GET /types lists them.', array( 'status' => 400 ) );
		}
		$status = self::STATUSES;
		if ( ! empty( $p['status'] ) ) {
			$status = array_values( array_intersect( array_map( 'trim', explode( ',', (string) $p['status'] ) ), array_merge( self::STATUSES, array( 'trash' ) ) ) );
			if ( ! $status ) {
				return new WP_Error( 'gam_bad_status', 'status must be any of: ' . implode( ', ', self::STATUSES ) . ', trash.', array( 'status' => 400 ) );
			}
		}
		$args = array(
			'post_type'        => $type,
			'post_status'      => $status,
			'posts_per_page'   => max( 1, min( 100, (int) ( $p['per_page'] ?? 20 ) ) ),
			'paged'            => max( 1, (int) ( $p['page'] ?? 1 ) ),
			'orderby'          => 'modified',
			'order'            => 'DESC',
			'suppress_filters' => false,
		);
		if ( ! empty( $p['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $p['search'] );
		}
		if ( ! empty( $p['slug'] ) ) {
			$args['name'] = sanitize_title( (string) $p['slug'] );
		}
		if ( isset( $p['parent'] ) && '' !== $p['parent'] ) {
			$args['post_parent'] = absint( $p['parent'] );
		}
		$q     = new WP_Query( $args );
		$items = array();
		foreach ( $q->posts as $post ) {
			$items[] = self::format( $post, false );
		}
		return array(
			'items' => $items,
			'total' => (int) $q->found_posts,
			'pages' => (int) $q->max_num_pages,
		);
	}

	public static function read( $p ) {
		$post = self::find( $p['id'] );
		return is_wp_error( $post ) ? $post : self::format( $post );
	}

	/** Refuse to overwrite a newer version, when the caller says which version it read. */
	public static function check_unmodified( $post, $p ) {
		if ( ! empty( $p['if_modified_gmt'] ) && (string) $p['if_modified_gmt'] !== $post->post_modified_gmt ) {
			return new WP_Error( 'gam_modified', 'Someone changed this since you read it (at ' . $post->post_modified_gmt . ' GMT). Read it again first.', array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Validate the fields that create and update share.
	 *
	 * @param array        $p    request
	 * @param string       $type post type
	 * @param WP_Post|null $post the current version, or null when creating
	 * @return array|WP_Error fields, meta, terms, featured, notes
	 */
	private static function prepare( $p, $type, $post ) {
		$fail   = function ( $code, $message, $status = 400 ) {
			return new WP_Error( $code, $message, array( 'status' => $status ) );
		};
		$id     = $post ? $post->ID : 0;
		$fields = array();
		$meta   = array();
		$terms  = array();
		$notes  = array();
		foreach ( array( 'title', 'content', 'excerpt', 'slug', 'status', 'date', 'template' ) as $f ) {
			if ( isset( $p[ $f ] ) && ! is_scalar( $p[ $f ] ) ) {
				return $fail( 'gam_bad_field', $f . ' must be text.' );
			}
		}

		if ( isset( $p['content'] ) && ( ! $post || ! GAM_Divi::is_layout( $post->post_content ) ) && GAM_Divi::is_layout( (string) $p['content'] ) ) {
			return $fail( 'gam_builder_content', 'This is a Divi layout. ' . ( $id ? 'Send it to /content/' . $id . '/divi with convert: true.' : 'Create the page without content first, then send the layout to /content/{id}/divi.' ), 409 );
		}
		if ( isset( $p['content'] ) && ! $post && preg_match( '/\[(?:et_pb_section|vc_row|vc_section|fusion_builder_container)[\s\]]/', (string) $p['content'] ) ) {
			return $fail( 'gam_builder_content', 'This is a page builder layout. Create the page without content first, then send the layout to /content/{id}/layout.', 409 );
		}
		if ( isset( $p['replace'] ) ) {
			// Change a few words or a link inside the content, and leave the rest of it alone.
			if ( ! $post || isset( $p['content'] ) || ! is_array( $p['replace'] ) || ! $p['replace'] ) {
				return $fail( 'gam_bad_field', 'replace must be a list of {"find": "...", "with": "..."}, on an existing item and without content.' );
			}
			$p['content'] = $post->post_content;
			foreach ( array_values( isset( $p['replace']['find'] ) ? array( $p['replace'] ) : $p['replace'] ) as $i => $swap ) {
				if ( ! is_array( $swap ) || ! isset( $swap['find'], $swap['with'] ) || ! is_string( $swap['find'] ) || ! is_string( $swap['with'] ) || '' === $swap['find'] ) {
					return $fail( 'gam_bad_field', 'replace[' . $i . '] needs find and with.' );
				}
				$count = substr_count( $p['content'], $swap['find'] );
				if ( ! $count || ( $count > 1 && empty( $swap['all'] ) ) ) {
					return $fail( 'gam_text_not_found', 'replace[' . $i . ']: ' . ( $count ? 'this text appears ' . $count . ' times. Send a longer piece, or all: true.' : 'this text is not in the content. Read the item and copy it exactly, tags included.' ), 409 );
				}
				$p['content'] = str_replace( $swap['find'], $swap['with'], $p['content'] );
			}
		}
		if ( isset( $p['author'] ) ) {
			$author = is_scalar( $p['author'] ) ? get_userdata( absint( $p['author'] ) ) : null;
			if ( ! $author || ! user_can( $author, 'edit_posts' ) ) {
				return $fail( 'gam_bad_author', 'author must be the ID of someone who can write posts. GET /authors lists them.' );
			}
			$fields['post_author'] = $author->ID;
		}
		foreach ( array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
		) as $f => $column ) {
			if ( ! isset( $p[ $f ] ) || ( $post && (string) $p[ $f ] === $post->$column ) ) {
				continue; // Not sent, or unchanged.
			}
			$checked = GAM_HTML::check( (string) $p[ $f ], $post ? GAM_HTML::pieces( $post->$column ) : array() );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			if ( GAM_Shortcodes::family( (string) $p[ $f ] ) && GAM_Builders::adds_code( GAM_Shortcodes::texts( (string) $p[ $f ] ), $post ? GAM_Shortcodes::texts( $post->$column ) : array() ) ) {
				return $fail( 'gam_unsafe_html', $f . ': a page builder element in this text holds packed code that WordPress does not consider safe.', 422 );
			}
			$fields[ $column ] = $checked['html'];
			if ( $checked['normalized'] ) {
				$notes[] = $f . ': stored in WordPress\'s own spelling of the same markup.';
			}
		}
		if ( isset( $fields['post_content'] ) && self::other_element( $post ) ) {
			return $fail( 'gam_builder_content', 'Only Elements of the kind "Block" show their content. Change this one in wp-admin, or its fields with an administrator access key (/content/' . $id . '/meta).', 409 );
		}
		if ( isset( $fields['post_content'] ) && $post ) {
			$builder = GAM_Builders::of( $post );
			if ( isset( GAM_Builders::NAMES[ $builder ] ) ) {
				return $fail(
					'gam_builder_content',
					'elementor' === $builder
						? 'This page is made with Elementor, which does not show the normal content. Use /content/' . $id . '/elementor instead.'
						: ( GAM_Divi::is_layout( $post->post_content ) ? 'This page is made with Divi. Use /content/' . $id . '/divi instead.' : 'This page is made with ' . GAM_Builders::NAMES[ $builder ] . '. ' . ( GAM_Layouts::editable( $builder ) ? 'Use /content/' . $id . '/layout instead.' : 'Its content can only be edited in ' . GAM_Builders::NAMES[ $builder ] . ' itself; changing it here could break the page. Title, SEO and other fields can be changed.' ) ),
					409
				);
			}
		}

		if ( isset( $p['slug'] ) ) {
			$fields['post_name'] = sanitize_title( (string) $p['slug'] );
		}
		if ( isset( $p['menu_order'] ) ) {
			$fields['menu_order'] = (int) $p['menu_order'];
		}
		if ( isset( $p['parent'] ) ) {
			$parent = absint( $p['parent'] );
			if ( $parent ) {
				if ( ! is_post_type_hierarchical( $type ) ) {
					return $fail( 'gam_bad_parent', 'This content type cannot have a parent.' );
				}
				$parent_post = get_post( $parent );
				if ( ! $parent_post || $parent_post->post_type !== $type || 'trash' === $parent_post->post_status ) {
					return $fail( 'gam_bad_parent', 'parent must be an existing item of the same type.' );
				}
				if ( $id && ( $parent === $id || in_array( $id, get_post_ancestors( $parent ), true ) ) ) {
					return $fail( 'gam_bad_parent', 'An item cannot be its own parent, directly or further up.' );
				}
			}
			$fields['post_parent'] = $parent;
		}

		// Date and status.
		$ts = 0;
		if ( ! empty( $p['date'] ) ) {
			$ts = rest_parse_date( (string) $p['date'] );
			if ( ! $ts ) {
				return $fail( 'gam_bad_date', 'date must be ISO 8601, e.g. 2027-01-04T09:00:00-05:00.' );
			}
		}
		$was_live = $post && in_array( $post->post_status, array( 'publish', 'private' ), true );
		if ( isset( $p['status'] ) || ! $post ) {
			$status = isset( $p['status'] ) ? (string) $p['status'] : 'draft';
			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return $fail( 'gam_bad_status', 'status must be one of: ' . implode( ', ', self::STATUSES ) . '. To remove something, use /content/{id}/trash.' );
			}
			if ( 'future' === $status && ( ! $ts && ( ! $post || 'future' !== $post->post_status ) || $ts && $ts <= time() ) ) {
				return $fail( 'gam_bad_date', 'status future needs a date in the future.' );
			}
			if ( 'post' === $type && ! $was_live && in_array( $status, array( 'publish', 'future', 'private' ), true ) && 'draft' === GAM_Settings::get( 'publish_mode' ) ) {
				$status  = 'draft';
				$notes[] = 'This site is set to drafts only, so the post is saved as a draft.';
			}
			$fields['post_status'] = $status;
			if ( 'publish' === $status && ! $ts && $post && 'future' === $post->post_status ) {
				$ts = time(); // Publishing a scheduled item now.
			}
		} elseif ( $ts && $ts > time() && 'publish' === $post->post_status ) {
			return $fail( 'gam_bad_date', 'A date in the future would take this off the site until then. Send status: future as well if you mean that.' );
		}
		if ( $ts ) {
			$fields['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $ts );
			$fields['post_date']     = get_date_from_gmt( $fields['post_date_gmt'] );
			$fields['edit_date']     = true;
		}

		if ( isset( $p['template'] ) ) {
			$template = (string) $p['template'];
			$template = '' === $template ? 'default' : $template;
			if ( ! isset( self::templates( $type )[ $template ] ) ) {
				return $fail( 'gam_bad_template', 'This theme has no template "' . sanitize_text_field( $template ) . '" for this type. GET /types lists them.' );
			}
			$meta['_wp_page_template'] = $template;
		}

		// Categories, tags and other taxonomies.
		$wanted = isset( $p['terms'] ) ? $p['terms'] : array();
		if ( ! is_array( $wanted ) ) {
			return $fail( 'gam_bad_terms', 'terms must be an object, e.g. {"category": [3, 7]}.' );
		}
		if ( isset( $p['categories'] ) ) {
			$wanted['category'] = $p['categories'];
		}
		foreach ( $wanted as $tax => $ids ) {
			$tax_object = get_taxonomy( $tax );
			if ( ! $tax_object || ! $tax_object->public || ! is_object_in_taxonomy( $type, $tax ) ) {
				return $fail( 'gam_bad_taxonomy', '"' . sanitize_key( $tax ) . '" cannot be used on this type.' );
			}
			$terms[ $tax ] = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
			foreach ( $terms[ $tax ] as $term_id ) {
				if ( ! term_exists( $term_id, $tax ) ) {
					return $fail( 'gam_bad_term', 'There is no ' . $tax . ' with ID ' . $term_id . '. GET /terms?taxonomy=' . $tax . ' lists them.' );
				}
			}
		}
		if ( isset( $p['tags'] ) ) {
			if ( ! is_object_in_taxonomy( $type, 'post_tag' ) ) {
				return $fail( 'gam_bad_taxonomy', 'This type has no tags.' );
			}
			$terms['post_tag'] = array_map( 'sanitize_text_field', array_filter( (array) $p['tags'], 'is_string' ) );
		}

		// Featured image and SEO.
		$featured = null;
		$seo      = GAM_SEO::normalize( isset( $p['seo'] ) ? $p['seo'] : null );
		if ( is_wp_error( $seo ) ) {
			return $seo;
		}
		if ( isset( $p['featured_media'] ) ) {
			$featured = absint( $p['featured_media'] );
			if ( $featured && ! wp_attachment_is_image( $featured ) ) {
				return $fail( 'gam_bad_featured_media', 'featured_media ' . $featured . ' is not an image in the media library.' );
			}
			if ( $featured && ! $post && ! isset( $seo['og_image_id'] ) ) {
				$seo['og_image_id'] = $featured;
			}
		}
		$meta = array_merge( $meta, $seo ? GAM_SEO::to_meta( $seo ) : array() );

		return compact( 'fields', 'meta', 'terms', 'featured', 'notes' );
	}

	/**
	 * Insert or update through WordPress, so that revisions, hooks and SEO plugins all work.
	 * HTML must already have gone through GAM_HTML::check().
	 *
	 * @param array $fields  unslashed post fields; ID means update
	 * @param bool  $trusted puts back what was there before
	 * @return int|WP_Error
	 */
	public static function save( $fields, $trusted = false ) {
		// WordPress would otherwise reset a template that the current theme does not know.
		$fields['page_template'] = '';
		if ( ! empty( $fields['ID'] ) ) {
			GAM_Trees::ready( $fields['ID'] );
		}
		$keep = ! empty( $fields['ID'] ) && isset( $fields['post_content'] ) && ( $trusted || self::same_dynamic_text( get_post( $fields['ID'] ), $fields['post_content'] ) );
		if ( $keep ) {
			add_filter( 'generateblocks_user_can_author_dynamic_data', '__return_true', 99 );
		}
		try {
			return GAM_HTML::without_filters( function () use ( $fields ) {
				return empty( $fields['ID'] ) ? wp_insert_post( wp_slash( $fields ), true ) : wp_update_post( wp_slash( $fields ), true );
			} );
		} finally {
			if ( $keep ) {
				remove_filter( 'generateblocks_user_can_author_dynamic_data', '__return_true', 99 );
			}
		}
	}

	/**
	 * GenerateBlocks only lets trusted people write dynamic text such as {{post_title}}, because it can show
	 * private data. It would also switch off all dynamic text on a page that an API key has changed. So this
	 * tells it when a change adds none: what is there came from someone it trusted. New dynamic text is still
	 * refused by GenerateBlocks itself.
	 */
	private static function same_dynamic_text( $post, $content ) {
		$guard = 'GenerateBlocks_Dynamic_Tag_Security';
		if ( ! $post || ! is_callable( array( $guard, 'post_has_untrusted_dynamic_content' ) ) || $guard::post_has_untrusted_dynamic_content( $post->ID ) ) {
			return false;
		}
		$find = function ( $text ) {
			$text = preg_replace_callback( '/\\\\u00([0-7][0-9a-f])/i', function ( $m ) {
				return chr( hexdec( $m[1] ) ); // Blocks can spell any character of a setting this way.
			}, $text );
			$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			preg_match_all( '/\{\{.*?\}\}/s', $text, $m );
			preg_match_all( '/<!--\s*wp:(?:block|generateblocks\/\S+)\s.*?-->/s', $text, $blocks );
			$m[0] = array_merge( $m[0], array_filter( $blocks[0], function ( $block ) {
				return preg_match( '/^<!--\s*wp:block\s|dynamic/i', $block );
			} ) );
			return array_merge( $m[0], array_fill( 0, substr_count( $text, '{{' ), '{{' ) );
		};
		$had = array_count_values( $find( $post->post_content ) );
		foreach ( array_count_values( $find( $content ) ) as $piece => $count ) {
			if ( $count > ( $had[ $piece ] ?? 0 ) ) {
				return false;
			}
		}
		return true;
	}

	private static function apply_extras( $id, $prepared ) {
		foreach ( $prepared['terms'] as $tax => $values ) {
			$r = wp_set_object_terms( $id, $values, $tax );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		if ( null !== $prepared['featured'] ) {
			if ( $prepared['featured'] ) {
				set_post_thumbnail( $id, $prepared['featured'] );
			} else {
				delete_post_thumbnail( $id );
			}
		}
		return true;
	}

	/** Names that are public on any blog anyway. No logins, emails or roles. */
	public static function authors() {
		$users = get_users( array(
			'capability' => 'edit_posts',
			'fields'     => array( 'ID', 'display_name' ),
			'orderby'    => 'display_name',
			'number'     => 500,
		) );
		return array( 'items' => array_map( function ( $user ) {
			return array(
				'id'   => (int) $user->ID,
				'name' => $user->display_name,
			);
		}, $users ) );
	}

	/** A new item that starts as a copy of another. SEO fields are left out, because no two pages should share them. */
	public static function copy( $p, $dry ) {
		$from = self::find( $p['id'] );
		if ( is_wp_error( $from ) ) {
			return $from;
		}
		if ( isset( $p['content'] ) || isset( $p['replace'] ) ) {
			return new WP_Error( 'gam_bad_field', 'Copy first, then change the content of the copy.', array( 'status' => 400 ) );
		}
		$builder = GAM_Builders::of( $from );
		if ( isset( GAM_Builders::NAMES[ $builder ] ) && ! isset( GAM_Layouts::FORMATS[ $builder ] ) && 'elementor' !== $builder ) {
			return new WP_Error( 'gam_builder_content', 'This was made with ' . GAM_Builders::NAMES[ $builder ] . ', and a copy would be incomplete. Copy it in wp-admin.', array( 'status' => 409 ) );
		}
		$state = GAM_State::capture( 'post', $from->ID );
		$meta  = GAM_Fields::for_copy( $from->ID );
		foreach ( $state['meta'] as $key => $values ) {
			if ( ! preg_match( '/^(?:_yoast_|rank_math_)/', $key ) ) {
				$meta[ $key ] = $values;
			}
		}
		$out = self::create( array_merge( $p, array( 'type' => $from->post_type ) ), $dry, array(
			'fields' => array_intersect_key( $state['fields'], array_flip( array( 'post_content', 'post_excerpt', 'post_parent', 'menu_order' ) ) ),
			'meta'   => $meta,
			'terms'  => $state['terms'],
		) );
		if ( ! is_wp_error( $out ) ) {
			$out['copied_from'] = $from->ID;
		}
		return $out;
	}

	/** @param array $base raw fields, meta (lists of values) and terms to start from, when copying */
	public static function create( $p, $dry, $base = array() ) {
		$type = isset( $p['type'] ) ? (string) $p['type'] : 'page';
		if ( ! isset( self::all_types()[ $type ] ) ) {
			return new WP_Error( 'gam_bad_type', 'Unknown content type. GET /types lists them.', array( 'status' => 400 ) );
		}
		if ( 'gp_elements' === $type ) {
			return new WP_Error( 'gam_bad_type', 'Make a new Element in wp-admin, where you choose its kind and where it shows. Block Elements can be edited here after that.', array( 'status' => 409 ) );
		}
		$title = isset( $p['title'] ) && is_scalar( $p['title'] ) ? trim( (string) $p['title'] ) : '';
		if ( '' === $title ) {
			return new WP_Error( 'gam_missing_fields', 'title is required.', array( 'status' => 400 ) );
		}
		$new = self::prepare( $p, $type, null );
		if ( is_wp_error( $new ) ) {
			return $new;
		}

		// A retried request must not create the same page twice.
		global $wpdb;
		$slug   = $new['fields']['post_name'] ?? '';
		$parent = $new['fields']['post_parent'] ?? ( $base['fields']['post_parent'] ?? 0 );
		if ( $slug ) {
			$taken = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s AND post_parent = %d AND post_status NOT IN ('trash','auto-draft','inherit') LIMIT 1", $type, $slug, $parent ) );
			if ( $taken ) {
				return new WP_Error( 'gam_duplicate_slug', 'The slug "' . $slug . '" is already used by ' . $type . ' ' . $taken . '.', array( 'status' => 409 ) );
			}
		}
		if ( empty( $p['allow_duplicate_title'] ) ) {
			$taken = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_title = %s AND post_status NOT IN ('trash','auto-draft','inherit') LIMIT 1", $type, $new['fields']['post_title'] ) );
			if ( $taken ) {
				return new WP_Error( 'gam_duplicate_title', 'A ' . $type . ' with this exact title already exists (ID ' . $taken . '). Send allow_duplicate_title: true to override.', array( 'status' => 409 ) );
			}
		}

		if ( $dry ) {
			$suggested = $slug ? $slug : self::suggested_slug( 0, $new['fields']['post_title'], $type, $parent );
			$waits     = ! $slug && in_array( $new['fields']['post_status'], array( 'draft', 'pending' ), true );
			return array(
				'type'   => $type,
				'status' => $new['fields']['post_status'],
				'slug'   => $waits ? '' : $suggested,
				'notes'  => $new['notes'],
			) + ( $waits ? array( 'suggested_slug' => $suggested ) : array() );
		}
		$author = (int) GAM_Settings::get( 'author_id' );
		$id     = self::save( array_merge(
			array(
				'post_content' => '',
				'post_author'  => $author && user_can( $author, 'publish_posts' ) ? $author : get_current_user_id(),
			),
			$base['fields'] ?? array(),
			$new['fields'],
			array(
				'post_type'   => $type,
				'meta_input'  => array_merge( $new['meta'], array( '_gam_created' => GAM_Auth::current_key_id() ) ),
			)
		) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		GAM_State::without_meta_filters( function () use ( $base, $new, $id ) {
			foreach ( $base['meta'] ?? array() as $key => $values ) {
				if ( ! isset( $new['meta'][ $key ] ) ) {
					delete_post_meta( $id, $key );
					foreach ( $values as $value ) {
						add_post_meta( $id, $key, GAM_State::slash( GAM_Trees::unpack( $value ) ) );
					}
				}
			}
		} );
		foreach ( array_merge( array( '_elementor_data', '_elementor_page_settings', '_breakdance_data', '_oxygen_data', '_ct_builder_json', '_ct_builder_shortcodes' ), GAM_Trees::PACKED ) as $key ) {
			if ( isset( $base['meta'][ $key ] ) && GAM_State::packed( $key, get_post_meta( $id, $key, false ) ) !== $base['meta'][ $key ] ) {
				$new['notes'][] = 'Another plugin left out part of the page builder content of the copy. Compare it with the original.';
			}
		}
		if ( isset( $base['meta']['_elementor_data'] ) ) {
			GAM_Elementor::keep_last_editor( $id, $base['meta']['_elementor_data_last_editor'][0] ?? null );
		}
		$new['terms'] += $base['terms'] ?? array();
		$extras        = self::apply_extras( $id, $new );
		if ( $base ) {
			GAM_Builders::clear_cache( $id );
			GAM_Divi::clear_cache( $id );
			if ( 'bricks' === GAM_Builders::of( $id ) ) {
				self::save( array( 'ID' => $id ) ); // Bricks makes a page's CSS when it is saved.
			}
			GAM_Layouts::refresh( $id );
		}
		$change = GAM_Changes::created( 'content.create', 'post', $id, $type . ' "' . $title . '" (' . $new['fields']['post_status'] . ')' );
		if ( is_wp_error( $extras ) ) {
			return $extras;
		}
		$out              = self::format( $id );
		$out['notes']     = $new['notes'];
		$out['change_id'] = is_wp_error( $change ) ? 0 : $change;
		if ( '' === $out['slug'] ) {
			$out['suggested_slug'] = self::suggested_slug( $id, $out['title'], $type, $out['parent'] );
		}
		// Both only work for someone who is signed in to wp-admin.
		$out['edit_link'] = admin_url( 'post.php?post=' . $id . '&action=edit' );
		if ( is_post_type_viewable( $type ) ) {
			$out['preview_link'] = (string) get_preview_post_link( $id );
		}
		return $out;
	}

	/** WordPress gives a draft no slug until it is published. This is the one it would get now. */
	private static function suggested_slug( $id, $title, $type, $parent ) {
		return wp_unique_post_slug( sanitize_title( $title ), $id, 'publish', $type, $parent );
	}

	public static function update( $p, $dry ) {
		$post = self::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new WP_Error( 'gam_in_trash', 'This item is in the trash. Restore it first.', array( 'status' => 409 ) );
		}
		$stale = self::check_unmodified( $post, $p );
		if ( $stale ) {
			return $stale;
		}
		$new = self::prepare( $p, $post->post_type, $post );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		if ( isset( $new['fields']['post_status'] ) && 'publish' !== $new['fields']['post_status'] && 'publish' === $post->post_status && self::is_front( $post->ID ) ) {
			return new WP_Error( 'gam_is_front', 'This page is the homepage or the posts page, so it has to stay published. Choose another homepage in /settings first.', array( 'status' => 409 ) );
		}
		$changes = array_merge(
			array_diff( array_keys( $new['fields'] ), array( 'edit_date', 'post_date_gmt' ) ),
			array_keys( $new['meta'] ),
			array_keys( $new['terms'] ),
			null !== $new['featured'] ? array( 'featured_media' ) : array()
		);
		if ( $dry ) {
			return array(
				'id'      => $post->ID,
				'changes' => $changes,
				'notes'   => $new['notes'],
			);
		}
		if ( ! $changes ) {
			$out          = self::format( $post );
			$out['notes'] = array( 'Nothing to change.' );
			return $out;
		}

		$change = GAM_Changes::begin( 'content.update', 'post', $post->ID, $post->post_type . ' "' . $post->post_title . '": ' . implode( ', ', $changes ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		// Imported content may have no revision yet. Keep one of the original as well.
		if ( post_type_supports( $post->post_type, 'revisions' ) && ! wp_get_post_revisions( $post->ID, array( 'fields' => 'ids' ) ) ) {
			GAM_HTML::without_filters( function () use ( $post ) {
				return wp_save_post_revision( $post->ID );
			} );
		}
		// Template and SEO meta first, terms and image next, so everything is in place when the post is saved.
		foreach ( $new['meta'] as $key => $value ) {
			update_post_meta( $post->ID, $key, wp_slash( $value ) );
		}
		$extras = self::apply_extras( $post->ID, $new );
		$r      = is_wp_error( $extras ) ? $extras : self::save( array_merge( $new['fields'], array( 'ID' => $post->ID ) ) );
		if ( is_wp_error( $r ) ) {
			$back = GAM_State::restore( 'post', $post->ID, json_decode( GAM_Changes::get( $change )['before_state'], true ) );
			GAM_Changes::fail( $change, true === $back ? 'failed' : 'broken', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		$out              = self::format( $post->ID );
		$out['notes']     = $new['notes'];
		$out['change_id'] = $change;
		return $out;
	}

	public static function is_front( $id ) {
		return 'page' === get_option( 'show_on_front' ) && in_array( (int) $id, array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ), true );
	}

	/** @return true|WP_Error */
	public static function to_trash( $id ) {
		if ( ! EMPTY_TRASH_DAYS ) {
			return new WP_Error( 'gam_no_trash', 'The trash is switched off on this site, so this would delete it for good. That is not allowed through the API.', array( 'status' => 409 ) );
		}
		return wp_trash_post( $id ) ? true : new WP_Error( 'gam_trash_failed', 'WordPress could not move this to the trash.', array( 'status' => 500 ) );
	}

	public static function trash( $p, $dry ) {
		$post = self::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new WP_Error( 'gam_in_trash', 'This is already in the trash.', array( 'status' => 409 ) );
		}
		if ( self::is_front( $post->ID ) ) {
			return new WP_Error( 'gam_is_front', 'This page is the homepage or the posts page. Choose another one in /settings first.', array( 'status' => 409 ) );
		}
		if ( ! EMPTY_TRASH_DAYS ) {
			return self::to_trash( 0 );
		}
		$out = array(
			'id'     => $post->ID,
			'status' => 'trash',
			'notes'  => array( 'WordPress empties the trash after ' . (int) EMPTY_TRASH_DAYS . ' days. Until then it can be restored.' ),
		);
		if ( $dry ) {
			return $out;
		}
		$change = GAM_Changes::begin( 'content.trash', 'post', $post->ID, $post->post_type . ' "' . $post->post_title . '" to trash' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = self::to_trash( $post->ID );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		$out['change_id'] = $change;
		return $out;
	}

	public static function restore( $p, $dry ) {
		$post = self::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' !== $post->post_status ) {
			return new WP_Error( 'gam_not_in_trash', 'This is not in the trash.', array( 'status' => 409 ) );
		}
		$status = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );
		$status = in_array( $status, self::STATUSES, true ) ? $status : 'draft';
		if ( ! empty( $p['as_draft'] ) || ( 'post' === $post->post_type && 'draft' === GAM_Settings::get( 'publish_mode' ) ) ) {
			$status = 'draft';
		}
		if ( $dry ) {
			return array(
				'id'     => $post->ID,
				'status' => $status,
			);
		}
		$change = GAM_Changes::begin( 'content.restore', 'post', $post->ID, $post->post_type . ' "' . $post->post_title . '" out of the trash' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$set = function () use ( $status ) {
			return $status;
		};
		add_filter( 'wp_untrash_post_status', $set, 99 );
		$r = GAM_HTML::without_filters( function () use ( $post ) {
			return wp_untrash_post( $post->ID );
		} );
		remove_filter( 'wp_untrash_post_status', $set, 99 );
		if ( ! $r ) {
			GAM_Changes::fail( $change, 'failed' );
			return new WP_Error( 'gam_restore_failed', 'WordPress could not take this out of the trash.', array( 'status' => 500 ) );
		}
		GAM_Changes::done( $change );
		$out              = self::format( $post->ID );
		$out['change_id'] = $change;
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Media details                                                       */
	/* ------------------------------------------------------------------ */

	private static function find_media( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || 'attachment' !== $post->post_type || 'trash' === $post->post_status ) {
			return new WP_Error( 'gam_not_found', 'There is no media item with this ID.', array( 'status' => 404 ) );
		}
		return $post;
	}

	public static function media_index( $p ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => max( 1, min( 100, (int) ( $p['per_page'] ?? 20 ) ) ),
			'paged'          => max( 1, (int) ( $p['page'] ?? 1 ) ),
		);
		if ( ! empty( $p['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $p['search'] );
		}
		if ( ! empty( $p['missing_alt'] ) && rest_sanitize_boolean( $p['missing_alt'] ) ) {
			$args['post_mime_type'] = 'image';
			$args['meta_query']     = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'relation' => 'OR',
				array(
					'key'     => '_wp_attachment_image_alt',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => '_wp_attachment_image_alt',
					'value' => '',
				),
			);
		}
		$by_file = function ( $where ) use ( $args ) {
			global $wpdb;
			return '' === $where ? $where : $wpdb->prepare( " AND ( ( 1=1 $where ) OR {$wpdb->posts}.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s ) )", '%' . $wpdb->esc_like( $args['s'] ) . '%' ); // phpcs:ignore WordPress.DB
		};
		if ( isset( $args['s'] ) ) {
			add_filter( 'posts_search', $by_file );
		}
		$q = new WP_Query( $args );
		remove_filter( 'posts_search', $by_file );
		return array(
			'items' => array_map( array( __CLASS__, 'format_media' ), $q->posts ),
			'total' => (int) $q->found_posts,
			'pages' => (int) $q->max_num_pages,
		);
	}

	public static function format_media( $post ) {
		return GAM_REST::format_media( get_post( $post )->ID );
	}

	public static function media_read( $p ) {
		$post = self::find_media( $p['id'] );
		return is_wp_error( $post ) ? $post : self::format_media( $post );
	}

	public static function media_update( $p, $dry ) {
		$post = self::find_media( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		foreach ( array( 'alt', 'title', 'caption' ) as $f ) {
			if ( isset( $p[ $f ] ) && ! is_scalar( $p[ $f ] ) ) {
				return new WP_Error( 'gam_bad_field', $f . ' must be text.', array( 'status' => 400 ) );
			}
		}
		$changes = array_values( array_intersect( array( 'alt', 'title', 'caption' ), array_keys( $p ) ) );
		if ( ! $changes ) {
			return new WP_Error( 'gam_missing_fields', 'Send alt, title or caption.', array( 'status' => 400 ) );
		}
		if ( $dry ) {
			return array(
				'id'      => $post->ID,
				'changes' => $changes,
			);
		}
		$change = GAM_Changes::begin( 'media.details', 'post', $post->ID, 'Media "' . $post->post_title . '": ' . implode( ', ', $changes ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$fields = array( 'ID' => $post->ID );
		if ( isset( $p['title'] ) ) {
			$fields['post_title'] = sanitize_text_field( (string) $p['title'] );
		}
		if ( isset( $p['caption'] ) ) {
			$fields['post_excerpt'] = sanitize_textarea_field( (string) $p['caption'] );
		}
		if ( isset( $p['alt'] ) ) {
			update_post_meta( $post->ID, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $p['alt'] ) ) );
		}
		$r = self::save( $fields );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'broken', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		$out              = self::format_media( $post );
		$out['change_id'] = $change;
		return $out;
	}
}
