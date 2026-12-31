<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One way to read and change the layouts of page builders other than Elementor and Divi 5.
 *
 * A layout becomes a tree of nodes, each with a path such as "0.0.1". An edit changes one node, and
 * everything else is written back exactly as it was. How a builder stores its layouts is up to a format
 * class (GAM_Shortcodes, GAM_Trees), so this class knows nothing about any one builder.
 *
 * A node is an object with "type" (null for the text between nodes) and "children".
 */
class GAM_Layouts {

	const FORMATS = array(
		'divi'       => 'GAM_Shortcodes', // Divi 4. Divi 5 has its own class.
		'wpbakery'   => 'GAM_Shortcodes',
		'avada'      => 'GAM_Shortcodes',
		'beaver'     => 'GAM_Trees',
		'bricks'     => 'GAM_Trees',
		'oxygen'     => 'GAM_Trees',
		'breakdance' => 'GAM_Trees',
	);

	// Where builders keep headers, footers and other shared parts. Visitors cannot open these on their own.
	const PARTS = array(
		'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_pb_layout', 'fl-builder-template', 'bricks_template', 'ct_template', 'oxy_user_library',
		'breakdance_template', 'breakdance_header', 'breakdance_footer', 'breakdance_popup', 'breakdance_block',
		'oxygen_template', 'oxygen_header', 'oxygen_footer', 'oxygen_popup', 'oxygen_block',
	);

	const MAX_BYTES = 8388608;

	public static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** Can layouts of this builder be changed on this site? */
	public static function editable( $builder ) {
		return isset( self::FORMATS[ $builder ] ) && call_user_func( array( self::FORMATS[ $builder ], 'active' ), $builder );
	}

	/** Pages and other content, and the parts of the Theme Builder and of builder libraries. */
	private static function find( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || ! in_array( $post->post_type, self::PARTS, true ) || 'trash' === $post->post_status ) {
			$post = GAM_Divi::find( $id );
		}
		if ( ! is_wp_error( $post ) && GAM_Divi::is_layout( $post->post_content ) ) {
			return self::bad( 'gam_divi_5', 'This is a Divi 5 layout. Use /content/' . $post->ID . '/divi.', 409 );
		}
		return $post;
	}

	/* ------------------------------------------------------------------ */
	/* The tree                                                            */
	/* ------------------------------------------------------------------ */

	public static function flat( $nodes ) {
		$out = array();
		foreach ( $nodes as $n ) {
			$out[] = $n;
			$out   = array_merge( $out, self::flat( $n->children ) );
		}
		return $out;
	}

	/** The nodes that are elements, without the text between them. */
	public static function elements( $nodes ) {
		return array_values( array_filter( $nodes, function ( $n ) {
			return null !== $n->type;
		} ) );
	}

	private static function outline( $format, $nodes, $prefix = '' ) {
		$out = array();
		foreach ( self::elements( $nodes ) as $i => $n ) {
			$item     = array( 'path' => $prefix . $i ) + $format::describe( $n );
			$children = self::outline( $format, $n->children, $prefix . $i . '.' );
			$out[]    = $item + ( $children ? array( 'children' => $children ) : array() );
		}
		return $out;
	}

	private static function matches( $format, $nodes, $text, $prefix = '' ) {
		$out = array();
		foreach ( self::elements( $nodes ) as $i => $n ) {
			if ( false !== mb_stripos( implode( "\n", $format::own_text( $n ) ), $text ) ) {
				$out[] = array( 'path' => $prefix . $i ) + $format::describe( $n ) + $format::settings( $n );
			}
			$out = array_merge( $out, self::matches( $format, $n->children, $text, $prefix . $i . '.' ) );
		}
		return $out;
	}

	/** @return array|WP_Error node, parent, and the nodes around it */
	private static function locate( $root, $path ) {
		$node   = $root;
		$around = array();
		if ( ! is_scalar( $path ) || ! preg_match( '/^\d+(\.\d+)*$/D', (string) $path ) ) {
			return self::bad( 'gam_bad_path', 'path must look like 0.0.1. Read the layout for the path of each element.' );
		}
		foreach ( explode( '.', (string) $path ) as $i ) {
			$children = self::elements( $node->children );
			if ( ! isset( $children[ (int) $i ] ) ) {
				return self::bad( 'gam_not_found', 'There is no element at path ' . $path . '.', 404 );
			}
			$around[] = $node;
			$node     = $children[ (int) $i ];
		}
		return array(
			'node'   => $node,
			'parent' => end( $around ),
			'around' => $around,
		);
	}

	/** Put nodes into the parent an edit names, at its index (counted in elements). */
	private static function place( $root, $edit, $nodes, $default = null ) {
		$parent = $default ? $default[0] : $root;
		$around = array();
		if ( isset( $edit['parent'] ) && '' !== (string) $edit['parent'] ) {
			$spot = self::locate( $root, $edit['parent'] );
			if ( is_wp_error( $spot ) ) {
				return $spot;
			}
			$parent = $spot['node'];
			$around = array_merge( $spot['around'], array( $parent ) );
		} elseif ( isset( $edit['parent'] ) ) {
			$parent = $root;
		}
		$elements = self::elements( $parent->children );
		$count    = count( $elements );
		$index    = isset( $edit['index'] ) ? (int) $edit['index'] : ( $default && $parent === $default[0] ? $default[1] : $count );
		if ( $index < 0 || $index > $count ) {
			return self::bad( 'gam_bad_edit', 'index must be between 0 and ' . $count . '.' );
		}
		$at = $index < $count ? array_search( $elements[ $index ], $parent->children, true ) : ( $count ? array_search( $elements[ $count - 1 ], $parent->children, true ) + 1 : count( $parent->children ) );
		array_splice( $parent->children, $at, 0, $nodes );
		$parent->filled = true; // So that the format can close a node that had nothing in it.
		return $around;
	}

	/** @return WP_Error|null */
	private static function edit( $format, $builder, $root, $edit ) {
		$op = is_array( $edit ) && isset( $edit['op'] ) ? $edit['op'] : '';
		if ( ! in_array( $op, array( 'set', 'replace_text', 'insert', 'replace', 'copy', 'move', 'remove' ), true ) ) {
			return self::bad( 'gam_bad_edit', 'op must be set, replace_text, insert, replace, copy, move or remove.' );
		}
		$fixed = function ( $nodes ) use ( $format ) {
			foreach ( $nodes as $n ) {
				$why = $n->type ? $format::fixed( $n ) : '';
				if ( $why ) {
					return self::bad( 'gam_shared_item', $why, 409 );
				}
			}
			return null;
		};
		if ( 'insert' === $op ) {
			$new    = $format::sent( $builder, $edit['data'] ?? null, $root );
			$around = is_wp_error( $new ) ? $new : self::place( $root, $edit, $new );
			return is_wp_error( $around ) ? $around : $fixed( $around );
		}
		$spot = self::locate( $root, $edit['path'] ?? '' );
		if ( is_wp_error( $spot ) ) {
			return $spot;
		}
		$node = $spot['node'];
		if ( isset( $edit['type'] ) && $edit['type'] !== $node->type ) {
			return self::bad( 'gam_wrong_element', 'the element at ' . $edit['path'] . ' is a ' . $node->type . '. Read the layout again.', 409 );
		}
		$error = $fixed( $spot['around'] );
		if ( $error ) {
			return $error;
		}
		$parent = $spot['parent'];
		$at     = array_search( $node, $parent->children, true );
		$index  = array_search( $node, self::elements( $parent->children ), true );
		switch ( $op ) {
			case 'set':
			case 'replace_text':
				$error = $fixed( array( $node ) );
				return $error ? $error : ( 'set' === $op ? $format::set( $node, $edit ) : self::replace_text( $format, $node, $edit ) );

			case 'remove':
				array_splice( $parent->children, $at, 1 );
				return null;

			case 'replace':
				array_splice( $parent->children, $at, 1 );
				$new = $format::sent( $builder, $edit['data'] ?? null, $root );
				if ( is_wp_error( $new ) ) {
					return $new;
				}
				array_splice( $parent->children, $at, 0, $new );
				return null;

			case 'copy':
				$copy  = $format::copy( $node, $root );
				$error = is_wp_error( $copy ) ? $copy : self::place( $root, $edit, array( $copy ), array( $parent, $index + 1 ) );
				return is_wp_error( $error ) ? $error : $fixed( $error );
		}
		if ( ! isset( $edit['parent'] ) && ! isset( $edit['index'] ) ) {
			return self::bad( 'gam_missing_fields', 'send parent, index or both.' );
		}
		// The new parent is named by its path before the move, so look it up before taking the node out.
		$to = array( $parent, $index );
		if ( isset( $edit['parent'] ) ) {
			$target = '' === (string) $edit['parent'] ? array(
				'node'   => $root,
				'around' => array(),
			) : self::locate( $root, $edit['parent'] );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			$around = array_merge( $target['around'], array( $target['node'] ) );
			if ( in_array( $node, $around, true ) ) {
				return self::bad( 'gam_bad_edit', 'an element cannot be moved into itself.' );
			}
			$error = $fixed( $around );
			if ( $error ) {
				return $error;
			}
			$to = array( $target['node'], null );
		}
		array_splice( $parent->children, $at, 1 );
		unset( $edit['parent'] );
		$to[1] = null === $to[1] ? count( self::elements( $to[0]->children ) ) : $to[1];
		$r     = self::place( $root, $edit, array( $node ), $to );
		return is_wp_error( $r ) ? $r : null;
	}

	private static function replace_text( $format, $node, $edit ) {
		if ( ! isset( $edit['find'], $edit['with'] ) || ! is_string( $edit['find'] ) || ! is_string( $edit['with'] ) || '' === $edit['find'] ) {
			return self::bad( 'gam_missing_fields', 'send find and with.' );
		}
		$count = substr_count( implode( "\n", $format::own_text( $node ) ), $edit['find'] );
		if ( ! $count || ( $count > 1 && empty( $edit['all'] ) ) ) {
			return self::bad( 'gam_text_not_found', $count ? 'the text appears ' . $count . ' times in this element. Send a longer piece, or all: true.' : 'this element does not contain that text. Text of elements inside it does not count.', 409 );
		}
		return $format::swap( $node, $edit['find'], $edit['with'] );
	}

	/**
	 * Work out the new layout, without saving anything.
	 *
	 * @param object $before the layout as it is, as a tree
	 * @return array|WP_Error root and notes
	 */
	public static function plan( $builder, $p, $before ) {
		$format = self::FORMATS[ $builder ];
		$has    = isset( $p['content'] );
		if ( $has === isset( $p['edits'] ) ) {
			return self::bad( 'gam_missing_fields', 'Send content (the whole layout) or edits (a list of changes).' );
		}
		$known   = $format::problems( $builder, $before );
		$context = GAM_Builders::context();
		foreach ( $format::strings( $before ) as $piece ) {
			GAM_Builders::learn( $context, reset( $piece ), GAM_Builders::place( key( $piece ) ) );
		}
		if ( $has ) {
			$nodes = $format::sent( $builder, $p['content'], $before, true );
			if ( is_wp_error( $nodes ) ) {
				return $nodes;
			}
			$root           = clone $before;
			$root->children = $nodes;
		} else {
			$root = $before;
			if ( ! is_array( $p['edits'] ) || ! $p['edits'] || count( $p['edits'] ) > 200 ) {
				return self::bad( 'gam_bad_edit', 'edits must be a list of 1 to 200 changes.' );
			}
			foreach ( array_values( $p['edits'] ) as $i => $edit ) {
				$error = self::edit( $format, $builder, $root, $edit );
				if ( is_wp_error( $error ) ) {
					return new WP_Error( $error->get_error_code(), 'edits[' . $i . ']: ' . $error->get_error_message(), $error->get_error_data() );
				}
			}
		}
		$new = array_diff( $format::problems( $builder, $root ), $known );
		if ( $new ) {
			return self::bad( 'gam_bad_layout', implode( ' ', array_slice( $new, 0, 5 ) ), 422 );
		}
		if ( ! self::elements( $root->children ) ) {
			return self::bad( 'gam_bad_layout', 'This would leave the page empty.', 422 );
		}
		$notes = $format::finish( $builder, $root, $context );
		return is_wp_error( $notes ) ? $notes : array(
			'root'  => $root,
			'notes' => $notes,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Routes                                                              */
	/* ------------------------------------------------------------------ */

	public static function read( $p ) {
		$post = self::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$builder = GAM_Builders::of( $post );
		if ( ! isset( self::FORMATS[ $builder ] ) ) {
			return self::bad( 'gam_no_layout', self::not_here( $builder, $post->ID ), 409 );
		}
		$format = self::FORMATS[ $builder ];
		$root   = $format::open( $builder, $post );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$out = array(
			'id'           => $post->ID,
			'type'         => $post->post_type,
			'title'        => $post->post_title,
			'builder'      => $builder,
			'editable'     => self::editable( $builder ),
			'modified_gmt' => $post->post_modified_gmt,
		);
		if ( isset( $p['path'] ) && '' !== (string) $p['path'] ) {
			$spot = self::locate( $root, (string) $p['path'] );
			return is_wp_error( $spot ) ? $spot : $out + array( 'element' => array( 'path' => (string) $p['path'] ) + $format::describe( $spot['node'] ) + $format::settings( $spot['node'] ) );
		}
		if ( isset( $p['text'] ) && is_scalar( $p['text'] ) && '' !== (string) $p['text'] ) {
			return $out + array( 'matches' => self::matches( $format, $root->children, (string) $p['text'] ) );
		}
		$out['outline'] = self::outline( $format, $root->children );
		return empty( $p['outline_only'] ) ? $out + array( 'content' => $format::whole( $root ) ) : $out;
	}

	/** Headers, footers, templates and library items that builders keep apart from the pages. */
	public static function parts( $p ) {
		$types = array_values( array_filter( self::PARTS, 'post_type_exists' ) );
		$out   = array();
		foreach ( $types ? get_posts( array(
			'post_type'   => $types,
			'post_status' => array( 'publish', 'draft', 'private', 'pending', 'future' ),
			'numberposts' => 200,
			'orderby'     => 'title',
			'order'       => 'ASC',
		) ) : array() as $post ) {
			$builder = GAM_Builders::of( $post );
			$out[]   = array(
				'id'       => $post->ID,
				'type'     => $post->post_type,
				'kind'     => (string) get_post_meta( $post->ID, '_bricks_template_type', true ),
				'title'    => $post->post_title,
				'status'   => $post->post_status,
				'builder'  => $builder,
				'editable' => GAM_Divi::is_layout( $post->post_content ) || self::editable( $builder ),
			);
		}
		return array( 'items' => $out );
	}

	private static function not_here( $builder, $id ) {
		if ( 'elementor' === $builder ) {
			return 'This page is made with Elementor. Use /content/' . $id . '/elementor.';
		}
		return isset( GAM_Builders::NAMES[ $builder ] )
			? 'This page is made with ' . GAM_Builders::NAMES[ $builder ] . ', whose layouts cannot be changed here.'
			: 'This page is not made with a page builder. Its content is in /content/' . $id . '.';
	}

	public static function write( $p, $dry ) {
		$post = self::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$stale = GAM_Content::check_unmodified( $post, $p );
		if ( $stale ) {
			return $stale;
		}
		$builder = GAM_Builders::of( $post );
		$start   = ! isset( self::FORMATS[ $builder ] );
		if ( $start ) {
			$sent = isset( $p['builder'] ) && is_string( $p['builder'] ) ? $p['builder'] : GAM_Shortcodes::family( isset( $p['content'] ) && is_string( $p['content'] ) ? $p['content'] : '' );
			if ( isset( GAM_Builders::NAMES[ $builder ] ) || ! isset( self::FORMATS[ $sent ] ) || ! isset( $p['content'] ) ) {
				return self::bad( 'gam_no_layout', self::not_here( $builder, $post->ID ) . ( isset( GAM_Builders::NAMES[ $builder ] ) ? '' : ' To turn it into a builder page, send the whole layout as content.' ), 409 );
			}
			if ( '' !== trim( $post->post_content ) && empty( $p['convert'] ) ) {
				return self::bad( 'gam_no_layout', 'This page is not a builder page yet, and its current content would be replaced. Send convert: true if that is what you want.', 409 );
			}
			$builder = $sent;
		}
		$format = self::FORMATS[ $builder ];
		if ( ! self::editable( $builder ) ) {
			return self::bad( 'gam_builder_inactive', 'divi' === $builder && GAM_Divi::active() ? 'This page still uses the Divi 4 format. Open and save it once in Divi 5 to convert it, then use /content/' . $post->ID . '/divi.' : GAM_Builders::NAMES[ $builder ] . ' is not active on this site, or its version is not supported.', 409 );
		}
		$locked = $dry ? null : GAM_Builders::locked( $post->ID );
		if ( $locked ) {
			return $locked;
		}
		$before = $start ? $format::blank( $builder ) : $format::open( $builder, $post );
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$plan = self::plan( $builder, $p, $before );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$plan['root']->discard = ! empty( $p['discard_draft'] );

		$save = $format::close( $builder, $plan['root'], $post );
		if ( is_wp_error( $save ) ) {
			return $save;
		}
		if ( strlen( (string) wp_json_encode( $save ) ) > self::MAX_BYTES ) {
			return self::bad( 'gam_too_large', 'The layout is too large.', 413 );
		}
		$changed = $start || ( $save['changed'] ?? self::differs( $post, $save ) );
		$out     = array(
			'id'      => $post->ID,
			'builder' => $builder,
			'changed' => $changed,
			'notes'   => $plan['notes'],
		);
		if ( $dry || ! $changed ) {
			return $out;
		}
		$change = GAM_Changes::begin( 'layout.update', 'post', $post->ID, GAM_Builders::NAMES[ $builder ] . ' layout of "' . $post->post_title . '"' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = self::store( $format, $builder, $post->ID, $save, $plan['root'] );
		if ( is_wp_error( $r ) ) {
			$back = GAM_State::restore( 'post', $post->ID, json_decode( GAM_Changes::get( $change )['before_state'], true ) );
			GAM_Changes::fail( $change, true === $back ? 'failed' : 'broken', $r->get_error_message() );
			return $r;
		}
		$format::refresh( $builder, $post->ID );
		GAM_Changes::done( $change );
		$link = in_array( $post->post_type, self::PARTS, true ) ? '' : get_permalink( $post->ID );
		GAM_Cache::purge( $link ? array( $link ) : array() );
		return $out + array(
			'outline'   => self::outline( $format, $format::open( $builder, get_post( $post->ID ) )->children ),
			'link'      => $link,
			'change_id' => $change,
		);
	}

	/** Is anything in $save (fields and meta) different from what the post has now? */
	private static function differs( $post, $save ) {
		foreach ( $save['fields'] as $field => $value ) {
			if ( $post->$field !== $value ) {
				return true;
			}
		}
		foreach ( $save['meta'] as $key => $value ) {
			if ( maybe_serialize( get_post_meta( $post->ID, $key, true ) ) !== maybe_serialize( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/** Save, and make sure that nothing changed the layout on the way. */
	private static function store( $format, $builder, $id, $save, $root ) {
		$call = $save['call'] ?? null; // The builder's own way of saving.
		try {
			$r = $call ? $call() : true;
		} catch ( \Throwable $e ) {
			$r = self::bad( 'gam_save_failed', 'The page builder stopped with an error, so the page was put back as it was: ' . $e->getMessage(), 500 );
		}
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		GAM_State::without_meta_filters( function () use ( $id, $save, $call ) {
			foreach ( $call ? array() : $save['meta'] as $key => $value ) {
				update_post_meta( $id, $key, wp_slash( $value ) );
			}
		} );
		$r = GAM_Content::save( array( 'ID' => $id ) + ( isset( $save['text'] ) ? $save['text']() : $save['fields'] ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		clean_post_cache( $id );
		return ! $format::saved( $builder, get_post( $id ), $save, $root ) ? self::bad( 'gam_save_failed', 'The page builder or another plugin changed the layout while it was being saved, so the page was put back as it was. Scripts, embeds or unusual HTML in the layout are the usual cause.', 422 ) : true;
	}

	/** After an undo or a copy, make the builder rebuild what it keeps about a page. */
	public static function refresh( $id ) {
		$builder = GAM_Builders::of( $id );
		if ( self::editable( $builder ) && ! GAM_Divi::is_layout( get_post( $id )->post_content ) ) {
			call_user_func( array( self::FORMATS[ $builder ], 'refresh' ), $builder, $id );
		}
	}
}
