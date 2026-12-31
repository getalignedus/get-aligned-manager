<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Categories, tags and other public taxonomies, and navigation menus.
 */
class GAM_Structure {

	/* ------------------------------------------------------------------ */
	/* Terms                                                               */
	/* ------------------------------------------------------------------ */

	private static function taxonomy( $name ) {
		$tax = get_taxonomy( (string) $name );
		if ( ! $tax || ! $tax->public || 'post_format' === $tax->name ) {
			return new WP_Error( 'gam_bad_taxonomy', 'Unknown taxonomy. GET /types lists the ones in use.', array( 'status' => 400 ) );
		}
		return $tax;
	}

	private static function format_term( $t ) {
		return array(
			'id'          => $t->term_id,
			'taxonomy'    => $t->taxonomy,
			'name'        => $t->name,
			'slug'        => $t->slug,
			'description' => $t->description,
			'parent'      => (int) $t->parent,
			'count'       => (int) $t->count,
		);
	}

	public static function list_terms( $p ) {
		$tax = self::taxonomy( isset( $p['taxonomy'] ) ? $p['taxonomy'] : 'category' );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$per  = max( 1, min( 500, (int) ( $p['per_page'] ?? 100 ) ) );
		$args = array(
			'taxonomy'   => $tax->name,
			'hide_empty' => false,
			'number'     => $per,
			'offset'     => $per * ( max( 1, (int) ( $p['page'] ?? 1 ) ) - 1 ),
			'search'     => isset( $p['search'] ) ? sanitize_text_field( (string) $p['search'] ) : '',
		);
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		return array(
			'items' => array_map( array( __CLASS__, 'format_term' ), $terms ),
			'total' => (int) wp_count_terms( array(
				'taxonomy'   => $tax->name,
				'hide_empty' => false,
				'search'     => $args['search'],
			) ),
		);
	}

	private static function term_fields( $p, $tax, $id = 0 ) {
		$out = array();
		foreach ( array( 'name', 'slug', 'description' ) as $f ) {
			if ( isset( $p[ $f ] ) ) {
				if ( ! is_scalar( $p[ $f ] ) ) {
					return new WP_Error( 'gam_bad_field', $f . ' must be text.', array( 'status' => 400 ) );
				}
				$out[ $f ] = 'description' === $f ? wp_kses_data( (string) $p[ $f ] ) : ( 'slug' === $f ? sanitize_title( (string) $p[ $f ] ) : sanitize_text_field( (string) $p[ $f ] ) );
			}
		}
		if ( isset( $out['name'] ) && '' === $out['name'] ) {
			return new WP_Error( 'gam_missing_fields', 'name cannot be empty.', array( 'status' => 400 ) );
		}
		if ( isset( $p['parent'] ) ) {
			$parent = absint( $p['parent'] );
			if ( $parent && ( ! $tax->hierarchical || ! term_exists( $parent, $tax->name ) || $parent === $id || in_array( $id, get_ancestors( $parent, $tax->name, 'taxonomy' ), true ) ) ) {
				return new WP_Error( 'gam_bad_parent', 'parent is not possible here.', array( 'status' => 400 ) );
			}
			$out['parent'] = $parent;
		}
		return $out;
	}

	public static function create_term( $p, $dry ) {
		$tax = self::taxonomy( isset( $p['taxonomy'] ) ? $p['taxonomy'] : 'category' );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$fields = self::term_fields( $p, $tax );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( empty( $fields['name'] ) ) {
			return new WP_Error( 'gam_missing_fields', 'name is required.', array( 'status' => 400 ) );
		}
		$exists = term_exists( $fields['name'], $tax->name, $fields['parent'] ?? 0 );
		if ( $exists ) {
			return new WP_Error( 'gam_duplicate_term', 'This already exists (ID ' . (int) $exists['term_id'] . ').', array( 'status' => 409 ) );
		}
		if ( $dry ) {
			return array_merge( array( 'taxonomy' => $tax->name ), $fields );
		}
		$r = wp_insert_term( wp_slash( $fields['name'] ), $tax->name, wp_slash( array_diff_key( $fields, array( 'name' => 1 ) ) ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$change           = GAM_Changes::created( 'term.create', 'term', $r['term_id'], $tax->name . ' "' . $fields['name'] . '"' );
		$out              = self::format_term( get_term( $r['term_id'], $tax->name ) );
		$out['change_id'] = is_wp_error( $change ) ? 0 : $change;
		return $out;
	}

	public static function update_term( $p, $dry ) {
		$term = get_term( (int) $p['id'] );
		$tax  = $term instanceof WP_Term ? self::taxonomy( $term->taxonomy ) : null;
		if ( ! $tax || is_wp_error( $tax ) ) {
			return new WP_Error( 'gam_not_found', 'There is no category, tag or term with this ID.', array( 'status' => 404 ) );
		}
		$fields = self::term_fields( $p, $tax, $term->term_id );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( ! $fields ) {
			return new WP_Error( 'gam_missing_fields', 'Send name, slug, description or parent.', array( 'status' => 400 ) );
		}
		if ( $dry ) {
			return array(
				'id'      => $term->term_id,
				'changes' => array_keys( $fields ),
			);
		}
		$change = GAM_Changes::begin( 'term.update', 'term', $term->term_id, $term->taxonomy . ' "' . $term->name . '": ' . implode( ', ', array_keys( $fields ) ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = wp_update_term( $term->term_id, $term->taxonomy, wp_slash( $fields ) );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		$out              = self::format_term( get_term( $term->term_id, $term->taxonomy ) );
		$out['change_id'] = $change;
		return $out;
	}

	public static function restore_term( $id, $state ) {
		$term = get_term( $id );
		if ( null === $state ) {
			if ( ! $term instanceof WP_Term ) {
				return true;
			}
			if ( $term->count > 0 || get_term_children( $id, $term->taxonomy ) ) {
				return new WP_Error( 'gam_in_use', '"' . $term->name . '" is in use, so it was not removed. Take it off its posts first.', array( 'status' => 409 ) );
			}
			$r = wp_delete_term( $id, $term->taxonomy );
			return true === $r ? true : new WP_Error( 'gam_undo_failed', 'WordPress could not remove it.', array( 'status' => 500 ) );
		}
		if ( ! $term instanceof WP_Term ) {
			return new WP_Error( 'gam_gone', 'This term has been deleted, so it cannot be put back.', array( 'status' => 410 ) );
		}
		$r = wp_update_term( $id, $term->taxonomy, wp_slash( array_diff_key( $state, array( 'taxonomy' => 1 ) ) ) );
		return is_wp_error( $r ) ? $r : true;
	}

	/* ------------------------------------------------------------------ */
	/* Menus                                                               */
	/* ------------------------------------------------------------------ */

	const ITEM_META = array( '_menu_item_type', '_menu_item_menu_item_parent', '_menu_item_object_id', '_menu_item_object', '_menu_item_target', '_menu_item_classes', '_menu_item_xfn', '_menu_item_url', '_menu_item_orphaned' );

	/** All items of a menu, flat and in order, as stored. */
	private static function read_items( $menu_id ) {
		$posts = get_posts( array(
			'post_type'        => 'nav_menu_item',
			'post_status'      => array( 'publish', 'draft' ),
			'numberposts'      => -1,
			'orderby'          => 'menu_order',
			'order'            => 'ASC',
			'suppress_filters' => true,
			'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'taxonomy' => 'nav_menu',
					'field'    => 'term_id',
					'terms'    => $menu_id,
				),
			),
		) );
		$out   = array();
		foreach ( $posts as $post ) {
			$extra = array();
			foreach ( get_post_meta( $post->ID ) as $key => $values ) {
				if ( ! in_array( $key, self::ITEM_META, true ) ) {
					$extra[ $key ] = array_map( 'maybe_unserialize', $values ); // E.g. icons or mega menu settings.
				}
			}
			$type  = (string) get_post_meta( $post->ID, '_menu_item_type', true );
			$out[] = array(
				'id'          => $post->ID,
				'parent'      => (int) get_post_meta( $post->ID, '_menu_item_menu_item_parent', true ),
				'title'       => $post->post_title,
				'description' => $post->post_content,
				'attr_title'  => $post->post_excerpt,
				'type'        => $type,
				'object'      => (string) get_post_meta( $post->ID, '_menu_item_object', true ),
				'object_id'   => 'custom' === $type ? 0 : (int) get_post_meta( $post->ID, '_menu_item_object_id', true ),
				'url'         => (string) get_post_meta( $post->ID, '_menu_item_url', true ),
				'target'      => (string) get_post_meta( $post->ID, '_menu_item_target', true ),
				'classes'     => implode( ' ', array_filter( (array) get_post_meta( $post->ID, '_menu_item_classes', true ) ) ),
				'xfn'         => (string) get_post_meta( $post->ID, '_menu_item_xfn', true ),
				'extra_meta'  => $extra,
			);
		}
		return $out;
	}

	public static function capture_menu( $menu_id ) {
		$menu = wp_get_nav_menu_object( $menu_id );
		if ( ! $menu ) {
			return null;
		}
		return array(
			'name'       => $menu->name,
			'items'      => self::read_items( $menu->term_id ),
			'stylesheet' => get_stylesheet(),
			'locations'  => array_map( 'intval', get_nav_menu_locations() ),
		);
	}

	/** For comparing two states: items that were put back have new IDs. */
	public static function without_ids( $state ) {
		$position = array();
		foreach ( $state['items'] as $i => $item ) {
			$position[ $item['id'] ] = $i + 1;
		}
		foreach ( $state['items'] as &$item ) {
			$item['parent'] = $position[ $item['parent'] ] ?? 0;
			unset( $item['id'] );
		}
		return $state;
	}

	/**
	 * Make a menu consist of exactly these items. Items with an id already in the menu are updated in
	 * place, others are added, and items that are not listed are taken out.
	 *
	 * @param array $items flat, parents before children; "parent" refers to another item's "id"
	 */
	private static function write_items( $menu_id, $items ) {
		$existing = wp_list_pluck( self::read_items( $menu_id ), 'id' );
		$new_ids  = array();
		foreach ( $items as $i => $item ) {
			$keep = in_array( $item['id'], $existing, true ) ? (int) $item['id'] : 0;
			$args = array(
				'menu-item-object-id'   => $item['object_id'],
				'menu-item-object'      => $item['object'],
				'menu-item-parent-id'   => $new_ids[ $item['parent'] ] ?? 0,
				'menu-item-position'    => $i + 1,
				'menu-item-type'        => $item['type'],
				'menu-item-title'       => $item['title'],
				'menu-item-url'         => $item['url'],
				'menu-item-description' => $item['description'],
				'menu-item-attr-title'  => $item['attr_title'],
				'menu-item-target'      => $item['target'],
				'menu-item-classes'     => $item['classes'],
				'menu-item-xfn'         => $item['xfn'],
				'menu-item-status'      => 'publish',
			);
			$id   = GAM_HTML::without_filters( function () use ( $menu_id, $keep, $args ) {
				return wp_update_nav_menu_item( $menu_id, $keep, wp_slash( $args ) );
			} );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			if ( ! $keep ) {
				foreach ( $item['extra_meta'] ?? array() as $key => $values ) {
					delete_post_meta( $id, $key );
					foreach ( $values as $value ) {
						add_post_meta( $id, $key, wp_slash( $value ) );
					}
				}
			}
			$new_ids[ $item['id'] ] = (int) $id;
		}
		foreach ( array_diff( $existing, $new_ids ) as $gone ) {
			wp_delete_post( $gone, true );
		}
		return true;
	}

	public static function restore_menu( $menu_id, $state ) {
		if ( null === $state ) {
			$r = wp_delete_nav_menu( $menu_id );
			return is_wp_error( $r ) ? $r : true;
		}
		if ( ! wp_get_nav_menu_object( $menu_id ) ) {
			return new WP_Error( 'gam_gone', 'This menu has been deleted, so it cannot be put back.', array( 'status' => 410 ) );
		}
		$r = wp_update_nav_menu_object( $menu_id, array( 'menu-name' => wp_slash( $state['name'] ) ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$r = self::write_items( $menu_id, $state['items'] );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( get_stylesheet() === $state['stylesheet'] ) {
			set_theme_mod( 'nav_menu_locations', $state['locations'] );
		}
		GAM_Cache::purge();
		return true;
	}

	private static function format_menu( $menu ) {
		$items = self::read_items( $menu->term_id );
		$tree  = function ( $parent ) use ( &$tree, $items ) {
			$out = array();
			foreach ( $items as $item ) {
				if ( $item['parent'] !== $parent ) {
					continue;
				}
				$row          = array_diff_key( $item, array( 'parent' => 1, 'extra_meta' => 1 ) );
				$row['label'] = $item['title'];
				$row['link']  = $item['url'];
				if ( 'post_type' === $item['type'] ) {
					$row['label'] = '' !== $item['title'] ? $item['title'] : get_the_title( $item['object_id'] );
					$row['link']  = (string) get_permalink( $item['object_id'] );
				} elseif ( 'taxonomy' === $item['type'] ) {
					$term         = get_term( $item['object_id'], $item['object'] );
					$link         = $term instanceof WP_Term ? get_term_link( $term ) : '';
					$row['label'] = '' !== $item['title'] ? $item['title'] : ( $term instanceof WP_Term ? $term->name : '' );
					$row['link']  = is_wp_error( $link ) ? '' : $link;
				}
				$row['children'] = $item['id'] ? $tree( $item['id'] ) : array();
				$out[]           = $row;
			}
			return $out;
		};
		return array(
			'id'        => $menu->term_id,
			'name'      => $menu->name,
			'locations' => array_keys( get_nav_menu_locations(), $menu->term_id ),
			'items'     => $tree( 0 ),
		);
	}

	public static function list_menus() {
		return array(
			'items'       => array_map( array( __CLASS__, 'format_menu' ), wp_get_nav_menus() ),
			'locations'   => (object) get_registered_nav_menus(),
			'block_theme' => wp_is_block_theme(),
			'notes'       => wp_is_block_theme() ? array( 'This is a block theme. Its menus are usually Navigation blocks: see GET /design/templates?type=wp_navigation.' ) : array(),
		);
	}

	/**
	 * Turn the nested items of a request into the flat list write_items() wants, checking everything first.
	 */
	private static function parse_items( $items, $current, $parent, $depth, &$out, &$counter, $at = 'items' ) {
		if ( ! is_array( $items ) || $depth > 10 || count( $out ) > 500 ) {
			return new WP_Error( 'gam_bad_items', $at . ' must be a list of menu items, at most 10 levels deep.', array( 'status' => 400 ) );
		}
		foreach ( array_values( $items ) as $i => $in ) {
			$where = $at . '[' . $i . ']';
			$fail  = function ( $why ) use ( $where ) {
				return new WP_Error( 'gam_bad_items', $where . ': ' . $why, array( 'status' => 400 ) );
			};
			if ( ! is_array( $in ) ) {
				return $fail( 'must be an object.' );
			}
			$id = absint( $in['id'] ?? 0 );
			if ( $id && ! isset( $current[ $id ] ) ) {
				return $fail( 'item ' . $id . ' is not in this menu. Leave id out for a new item.' );
			}
			if ( $id && isset( $out[ $id ] ) ) {
				return $fail( 'item ' . $id . ' is listed twice.' );
			}
			$old  = $id ? $current[ $id ] : null;
			$item = $old ? $old : array(
				'title'       => '',
				'description' => '',
				'attr_title'  => '',
				'type'        => 'custom',
				'object'      => 'custom',
				'object_id'   => 0,
				'url'         => '',
				'target'      => '',
				'classes'     => '',
				'xfn'         => '',
				'extra_meta'  => array(),
			);
			foreach ( array( 'title', 'description', 'attr_title', 'type', 'object', 'url', 'target', 'classes', 'xfn' ) as $f ) {
				if ( isset( $in[ $f ] ) ) {
					if ( ! is_scalar( $in[ $f ] ) ) {
						return $fail( $f . ' must be text.' );
					}
					$item[ $f ] = (string) $in[ $f ];
				}
			}
			if ( isset( $in['object_id'] ) ) {
				$item['object_id'] = absint( $in['object_id'] );
			}
			foreach ( array( 'title', 'description' ) as $f ) {
				if ( $old && $old[ $f ] === $item[ $f ] ) {
					continue;
				}
				$checked = GAM_HTML::check( $item[ $f ], $old ? GAM_HTML::pieces( $old[ $f ] ) : array() );
				if ( is_wp_error( $checked ) ) {
					return $checked;
				}
				$item[ $f ] = $checked['html'];
			}
			$item['attr_title'] = sanitize_text_field( $item['attr_title'] );
			$item['target']     = '_blank' === $item['target'] ? '_blank' : '';
			$item['classes']    = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $item['classes'] ) ) ) );
			$item['xfn']        = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $item['xfn'] ) ) ) );

			switch ( $item['type'] ) {
				case 'custom':
					$url = esc_url_raw( trim( $item['url'] ) );
					if ( '' === $url || '' === trim( $item['title'] ) ) {
						return $fail( 'a custom link needs a title and a valid url.' );
					}
					$item['url']       = $url;
					$item['object']    = 'custom';
					$item['object_id'] = 0;
					break;
				case 'post_type':
					$target = get_post( $item['object_id'] );
					if ( ! $target || 'trash' === $target->post_status || ! isset( GAM_Content::types()[ $target->post_type ] ) ) {
						return $fail( 'object_id must be an existing page or post.' );
					}
					$item['object'] = $target->post_type;
					$item['url']    = '';
					break;
				case 'taxonomy':
					$target = get_term( $item['object_id'] );
					if ( ! $target instanceof WP_Term || is_wp_error( self::taxonomy( $target->taxonomy ) ) ) {
						return $fail( 'object_id must be an existing category, tag or term.' );
					}
					$item['object'] = $target->taxonomy;
					$item['url']    = '';
					break;
				case 'post_type_archive':
					if ( ! isset( GAM_Content::types()[ $item['object'] ] ) || ! get_post_type_archive_link( $item['object'] ) ) {
						return $fail( 'object must be a content type with an archive page.' );
					}
					break;
				default:
					if ( ! $old || $old['type'] !== $item['type'] ) { // E.g. an item type added by a plugin may stay.
						return $fail( 'type must be custom, post_type, taxonomy or post_type_archive.' );
					}
			}
			$ref            = $id ? $id : --$counter; // Negative numbers stand for new items.
			$item['id']     = $ref;
			$item['parent'] = $parent;
			$out[ $ref ]    = $item;
			if ( ! empty( $in['children'] ) ) {
				$error = self::parse_items( $in['children'], $current, $ref, $depth + 1, $out, $counter, $where . '.children' );
				if ( $error ) {
					return $error;
				}
			}
		}
		return null;
	}

	private static function parse_menu( $p, $menu_id ) {
		$out = array();
		if ( isset( $p['name'] ) ) {
			$out['name'] = is_scalar( $p['name'] ) ? sanitize_text_field( (string) $p['name'] ) : '';
			if ( '' === $out['name'] ) {
				return new WP_Error( 'gam_missing_fields', 'name cannot be empty.', array( 'status' => 400 ) );
			}
			$same = get_term_by( 'name', $out['name'], 'nav_menu' );
			if ( $same && $same->term_id !== $menu_id ) {
				return new WP_Error( 'gam_duplicate_menu', 'A menu with this name already exists (ID ' . $same->term_id . ').', array( 'status' => 409 ) );
			}
		}
		if ( isset( $p['items'] ) ) {
			$current = array();
			foreach ( $menu_id ? self::read_items( $menu_id ) : array() as $item ) {
				$current[ $item['id'] ] = $item;
			}
			$flat    = array();
			$counter = 0;
			$error   = self::parse_items( $p['items'], $current, 0, 1, $flat, $counter );
			if ( $error ) {
				return $error;
			}
			$out['items']   = array_values( $flat );
			$out['removed'] = array_values( array_diff( array_keys( $current ), array_keys( $flat ) ) );
		}
		if ( isset( $p['locations'] ) ) {
			$out['locations'] = array_values( array_filter( (array) $p['locations'], 'is_string' ) );
			$unknown          = array_diff( $out['locations'], array_keys( get_registered_nav_menus() ) );
			if ( $unknown ) {
				return new WP_Error( 'gam_bad_location', 'This theme has no menu location "' . sanitize_text_field( reset( $unknown ) ) . '". GET /menus lists them.', array( 'status' => 400 ) );
			}
		}
		return $out;
	}

	private static function apply_menu( $menu_id, $new ) {
		if ( isset( $new['name'] ) ) {
			$r = wp_update_nav_menu_object( $menu_id, array( 'menu-name' => wp_slash( $new['name'] ) ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		if ( isset( $new['items'] ) ) {
			$r = self::write_items( $menu_id, $new['items'] );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		if ( isset( $new['locations'] ) ) {
			$map = get_nav_menu_locations();
			foreach ( $map as $location => $id ) {
				if ( (int) $id === $menu_id ) {
					unset( $map[ $location ] );
				}
			}
			foreach ( $new['locations'] as $location ) {
				$map[ $location ] = $menu_id;
			}
			set_theme_mod( 'nav_menu_locations', $map );
		}
		GAM_Cache::purge();
		return true;
	}

	public static function create_menu( $p, $dry ) {
		if ( empty( $p['name'] ) ) {
			return new WP_Error( 'gam_missing_fields', 'name is required.', array( 'status' => 400 ) );
		}
		$new = self::parse_menu( $p, 0 );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		if ( ! empty( $new['locations'] ) && array_intersect_key( array_filter( get_nav_menu_locations() ), array_flip( $new['locations'] ) ) ) {
			return new WP_Error( 'gam_location_taken', 'That location already shows another menu. Create the menu first, then assign it with PATCH /menus/{id}, which can be undone.', array( 'status' => 409 ) );
		}
		if ( $dry ) {
			return array(
				'name'      => $new['name'],
				'items'     => count( $new['items'] ?? array() ),
				'locations' => $new['locations'] ?? array(),
			);
		}
		$id = wp_create_nav_menu( wp_slash( $new['name'] ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		unset( $new['name'] );
		$r = self::apply_menu( $id, $new );
		if ( is_wp_error( $r ) ) {
			wp_delete_nav_menu( $id );
			return $r;
		}
		$change           = GAM_Changes::created( 'menu.create', 'menu', $id, 'Menu "' . sanitize_text_field( (string) $p['name'] ) . '"' );
		$out              = self::format_menu( wp_get_nav_menu_object( $id ) );
		$out['change_id'] = is_wp_error( $change ) ? 0 : $change;
		return $out;
	}

	public static function update_menu( $p, $dry ) {
		$menu = wp_get_nav_menu_object( (int) $p['id'] );
		if ( ! $menu ) {
			return new WP_Error( 'gam_not_found', 'There is no menu with this ID.', array( 'status' => 404 ) );
		}
		$new = self::parse_menu( $p, $menu->term_id );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		if ( ! $new ) {
			return new WP_Error( 'gam_missing_fields', 'Send name, items or locations.', array( 'status' => 400 ) );
		}
		if ( $dry ) {
			return array(
				'id'            => $menu->term_id,
				'changes'       => array_values( array_diff( array_keys( $new ), array( 'removed' ) ) ),
				'items_removed' => $new['removed'] ?? array(),
			);
		}
		$change = GAM_Changes::begin( 'menu.update', 'menu', $menu->term_id, 'Menu "' . $menu->name . '": ' . implode( ', ', array_diff( array_keys( $new ), array( 'removed' ) ) ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = self::apply_menu( $menu->term_id, $new );
		if ( is_wp_error( $r ) ) {
			$back = self::restore_menu( $menu->term_id, json_decode( GAM_Changes::get( $change )['before_state'], true ) );
			GAM_Changes::fail( $change, true === $back ? 'failed' : 'broken', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		$out              = self::format_menu( wp_get_nav_menu_object( $menu->term_id ) );
		$out['change_id'] = $change;
		return $out;
	}
}
