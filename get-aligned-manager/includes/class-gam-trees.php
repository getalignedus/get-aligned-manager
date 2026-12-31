<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Layouts that a builder keeps outside the page content, as a tree of elements: Beaver Builder, Bricks,
 * Breakdance and both generations of Oxygen. A format for GAM_Layouts.
 *
 * In and out, an element is { id, type, label, settings, children }. Everything else a builder keeps with an
 * element stays with it, unseen. Saving always goes through the builder's own functions; without those, a
 * layout can only be read. Code is never added here: these builders run it as PHP or sign it themselves.
 */
class GAM_Trees {

	const BRICKS_AREAS = array(
		'content' => '_bricks_page_content_2',
		'header'  => '_bricks_page_header_2',
		'footer'  => '_bricks_page_footer_2',
	);

	// Meta that holds PHP arrays or objects. GAM_State packs these, because JSON would change them.
	const PACKED = array( '_fl_builder_data', '_fl_builder_draft', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2', '_bricks_page_settings', '_fl_builder_data_settings', '_fl_builder_draft_settings', '_ct_page_settings' );

	const MAX_ELEMENTS = 5000;
	const MAX_DEPTH    = 40;

	private static function bad( $code, $message, $status = 400 ) {
		return GAM_Layouts::bad( $code, $message, $status );
	}

	private static function name( $builder ) {
		return GAM_Builders::NAMES[ $builder ];
	}

	/** Oxygen 6 is built on Breakdance, and shares nothing but its name with the Oxygen before it. */
	private static function modern( $builder ) {
		return 'breakdance' === $builder || ( 'oxygen' === $builder && defined( 'BREAKDANCE_MODE' ) && 'oxygen' === BREAKDANCE_MODE );
	}

	public static function active( $builder ) {
		if ( 'beaver' === $builder ) {
			return class_exists( 'FLBuilderModel' ) && method_exists( 'FLBuilderModel', 'update_layout_data' ) && method_exists( 'FLBuilderModel', 'delete_all_asset_cache' );
		}
		if ( 'bricks' === $builder ) {
			return is_callable( array( '\Bricks\Abilities\Save_Pipeline', 'execute_partial' ) ) && is_callable( array( '\Bricks\Abilities\Save_Pipeline', 'document_digest' ) );
		}
		if ( self::modern( $builder ) ) {
			$mode = defined( 'BREAKDANCE_MODE' ) ? BREAKDANCE_MODE : 'breakdance';
			return $mode === $builder && function_exists( '\Breakdance\Data\set_meta' ) && function_exists( '\Breakdance\Render\generateCacheForPost' );
		}
		return 'oxygen' === $builder && defined( 'CT_VERSION' ) && function_exists( 'components_json_to_shortcodes' ) && function_exists( 'ct_base64_encode_decode_tree' ) && function_exists( 'oxy_update_post_meta' ) && function_exists( 'oxygen_vsb_cache_page_css' );
	}

	/* ------------------------------------------------------------------ */
	/* What is stored                                                      */
	/* ------------------------------------------------------------------ */

	private static function bricks_area( $post ) {
		$type = 'bricks_template' === $post->post_type ? get_post_meta( $post->ID, '_bricks_template_type', true ) : '';
		return isset( self::BRICKS_AREAS[ $type ] ) ? $type : 'content';
	}

	/** Which way of storing: beaver, bricks, tree (Breakdance and Oxygen 6) or classic (Oxygen before 6). */
	private static function kind( $builder, $post = null ) {
		if ( 'oxygen' !== $builder ) {
			return 'breakdance' === $builder ? 'tree' : $builder;
		}
		return ( $post ? '' !== (string) get_post_meta( $post->ID, '_oxygen_data', true ) : false ) || self::modern( $builder ) ? 'tree' : 'classic';
	}

	private static function meta_key( $builder, $kind, $post ) {
		if ( 'beaver' === $kind ) {
			return '_fl_builder_data';
		}
		if ( 'bricks' === $kind ) {
			return self::BRICKS_AREAS[ self::bricks_area( $post ) ];
		}
		if ( 'tree' === $kind ) {
			return '_' . $builder . '_data';
		}
		return '_ct_builder_json';
	}

	/** The JSON text of a layout, for the builders that store it so. */
	private static function json_of( $builder, $kind, $post ) {
		$raw = get_post_meta( $post->ID, self::meta_key( $builder, $kind, $post ), true );
		if ( 'tree' === $kind ) {
			$raw = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			$raw = is_array( $raw ) ? ( $raw['tree_json_string'] ?? '' ) : '';
		}
		return is_string( $raw ) ? $raw : '';
	}

	/* ------------------------------------------------------------------ */
	/* Stored data to tree                                                 */
	/* ------------------------------------------------------------------ */

	private static function node( $builder, $kind, $type, $id = null ) {
		return (object) array(
			'family'   => $builder,
			'kind'     => $kind,
			'type'     => $type,
			'id'       => $id,
			'raw'      => null, // As stored, without settings and children.
			'settings' => new stdClass(),
			'children' => array(),
			'fresh'    => false,
			'was'      => null, // The settings as they were stored.
			'own'      => false, // Is this the shared item itself, and not a page that shows it?
		);
	}

	public static function blank( $builder ) {
		$kind           = self::kind( $builder );
		$root           = self::node( $builder, $kind, '' );
		$root->ids      = array();
		$root->order    = array();
		$root->loose    = array();
		$root->envelope = null;
		if ( 'tree' === $kind ) {
			$root->envelope = json_decode( '{"root":{"id":1,"data":{"type":"root","properties":[]},"children":[]},"_nextNodeId":2,"status":"exported"}' );
			$root->ids[1]   = true;
		} elseif ( 'classic' === $kind ) {
			$root->envelope = json_decode( '{"id":0,"name":"root","depth":0,"children":[]}' );
		}
		return $root;
	}

	public static function open( $builder, $post ) {
		$kind = self::kind( $builder, $post );
		$root = self::blank( $builder );
		$fail = self::bad( 'gam_bad_layout_data', 'The stored ' . self::name( $builder ) . ' layout could not be read, so it is left alone. Open the page in ' . self::name( $builder ) . '.', 409 );
		if ( 'beaver' === $kind || 'bricks' === $kind ) {
			$data = get_post_meta( $post->ID, self::meta_key( $builder, $kind, $post ), true );
			if ( '' === $data || array() === $data ) {
				return $root;
			}
			return is_array( $data ) && self::from_flat( $root, $data, $post ) ? $root : $fail;
		}
		$json = self::json_of( $builder, $kind, $post );
		if ( '' === $json ) {
			return $root;
		}
		$data = json_decode( $json );
		$top  = 'tree' === $kind ? ( $data->root ?? null ) : $data;
		if ( ! $top instanceof stdClass || ! is_array( $top->children ?? null ) ) {
			return $fail;
		}
		$root->envelope = $data;
		if ( isset( $top->id ) && is_scalar( $top->id ) ) {
			$root->ids[ $top->id ] = true;
		}
		$children = self::from_nested( $root, $top->children );
		if ( null === $children ) {
			return $fail;
		}
		$root->children = $children;
		$top->children  = array();
		return $root;
	}

	/** Beaver Builder and Bricks: a flat list, in which every element names its parent. */
	private static function from_flat( $root, $data, $post ) {
		$beaver = 'beaver' === $root->kind;
		$nodes  = array();
		$under  = array();
		foreach ( $data as $key => $el ) {
			$a  = (array) $el;
			$id = $a[ $beaver ? 'node' : 'id' ] ?? '';
			if ( ( $beaver ? ! $el instanceof stdClass : ! is_array( $el ) ) || ! is_scalar( $id ) || '' === (string) $id || isset( $nodes[ $id ] ) ) {
				return false;
			}
			$type = (string) ( $a[ $beaver ? 'type' : 'name' ] ?? '' );
			if ( $beaver && 'module' === $type ) {
				$type = (string) ( $a['settings']->type ?? 'module' );
			}
			$n           = self::node( $root->family, $root->kind, $type, (string) $id );
			$n->settings = $a['settings'] ?? ( $beaver ? '' : array() );
			$n->own      = $beaver && 'fl-builder-template' === $post->post_type;
			if ( $beaver ) {
				$n->raw = clone $el;
				$n->raw->settings = null; // Filled in again when saving; this keeps its place.
				foreach ( $n->settings instanceof stdClass ? get_object_vars( $n->settings ) : array() as $k => $v ) {
					if ( 0 === strpos( $k, 'flrich' ) ) {
						unset( $n->settings->$k ); // Left behind by its text editor. Beaver Builder drops these on every save.
					}
				}
			} else {
				$n->raw = $el;
			}
			$n->was       = self::snapshot( $n->settings );
			$nodes[ $id ] = $n;
			$parent       = $a['parent'] ?? '';
			$under[ $parent ? (string) $parent : '' ][] = $n;
		}
		$root->ids   = array_fill_keys( array_keys( $nodes ), true );
		$root->order = array_keys( $nodes );
		foreach ( $under as $parent => $list ) {
			if ( '' !== (string) $parent && ! isset( $nodes[ $parent ] ) ) {
				$root->loose = array_merge( $root->loose, $list ); // Left over from something deleted. Not shown, but not ours to remove.
				continue;
			}
			$to = '' === (string) $parent ? $root : $nodes[ $parent ];
			if ( $beaver ) {
				usort( $list, function ( $a, $b ) use ( $list ) {
					$by = (int) ( $a->raw->position ?? 0 ) - (int) ( $b->raw->position ?? 0 );
					return $by ? $by : array_search( $a, $list, true ) - array_search( $b, $list, true );
				} );
			} elseif ( $to !== $root ) {
				$want = array_flip( array_map( 'strval', (array) ( $to->raw['children'] ?? array() ) ) );
				if ( count( $want ) !== count( $list ) || array_diff_key( $want, array_flip( wp_list_pluck( $list, 'id' ) ) ) ) {
					return false; // The two ways Bricks notes who belongs where disagree.
				}
				usort( $list, function ( $a, $b ) use ( $want ) {
					return $want[ $a->id ] - $want[ $b->id ];
				} );
			}
			$to->children = $list;
		}
		// Elements that are each other's parents would never be reached.
		return count( GAM_Layouts::flat( $root->children ) ) + count( GAM_Layouts::flat( $root->loose ) ) === count( $nodes );
	}

	/** Breakdance and Oxygen: elements inside elements. */
	private static function from_nested( $root, $list, $depth = 0 ) {
		$out  = array();
		$tree = 'tree' === $root->kind;
		foreach ( $list as $el ) {
			$type = $tree ? ( $el->data->type ?? null ) : ( $el->name ?? null );
			if ( ! $el instanceof stdClass || ! isset( $el->id ) || ! is_scalar( $el->id ) || isset( $root->ids[ $el->id ] ) || ! is_string( $type ) || $depth > self::MAX_DEPTH ) {
				return null;
			}
			$root->ids[ $el->id ] = true;
			$n                    = self::node( $root->family, $root->kind, $type, $el->id );
			$n->settings          = $tree ? ( $el->data->properties ?? null ) : ( $el->options ?? new stdClass() );
			$n->was               = self::snapshot( $n->settings );
			$children             = is_array( $el->children ?? null ) ? self::from_nested( $root, $el->children, $depth + 1 ) : array();
			if ( null === $children ) {
				return null;
			}
			$n->children = $children;
			$n->raw      = $el;
			$out[]       = $n;
		}
		return $out;
	}

	private static function snapshot( $settings ) {
		return serialize( $settings ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	private static function restore_snapshot( $text ) {
		return null === $text ? null : unserialize( $text, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/* ------------------------------------------------------------------ */
	/* Elements as they are read and sent                                  */
	/* ------------------------------------------------------------------ */

	private static function label( $node ) {
		$settings = (array) $node->settings;
		if ( 'beaver' === $node->kind ) {
			$label = $settings['node_label'] ?? '';
		} elseif ( 'bricks' === $node->kind ) {
			$label = $node->raw['label'] ?? '';
		} else {
			$label = $settings['nicename'] ?? '';
		}
		return is_scalar( $label ) ? (string) $label : '';
	}

	private static function export( $node ) {
		$out = array(
			'id'       => $node->id,
			'type'     => $node->type,
			'settings' => $node->settings ? $node->settings : new stdClass(),
		);
		return $out + ( $node->children ? array( 'children' => array_map( array( __CLASS__, 'export' ), $node->children ) ) : array() );
	}

	public static function whole( $root ) {
		return array_map( array( __CLASS__, 'export' ), $root->children );
	}

	private static function strings_in( $value ) {
		$out = array();
		$add = function ( $v ) use ( &$out, &$add ) {
			if ( is_string( $v ) ) {
				$out[] = $v;
			} elseif ( is_array( $v ) || is_object( $v ) ) {
				array_map( $add, array_values( (array) $v ) );
			}
		};
		$add( $value );
		return $out;
	}

	/** The first text a visitor would see in this element. */
	private static function text_in( $value, $depth = 0 ) {
		foreach ( (array) $value as $key => $v ) {
			if ( is_string( $v ) && preg_match( '/^(?:heading|text|content|title|html|label|btn_text|ct_content|caption|name)$/i', (string) $key ) ) {
				$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $v ) ) );
				if ( '' !== $text ) {
					return $text;
				}
			}
		}
		foreach ( $depth < 4 ? (array) $value : array() as $v ) {
			$text = is_array( $v ) || is_object( $v ) ? self::text_in( $v, $depth + 1 ) : '';
			if ( '' !== $text ) {
				return $text;
			}
		}
		return '';
	}

	public static function describe( $node ) {
		$settings = (array) $node->settings;
		$css_id   = $settings['_cssId'] ?? ( 'beaver' === $node->kind ? ( $settings['id'] ?? '' ) : '' );
		return array_filter( array(
			'id'     => $node->id,
			'type'   => $node->type,
			'label'  => self::label( $node ),
			'css_id' => is_scalar( $css_id ) ? (string) $css_id : '',
			'shared' => self::shared( $node ),
			'text'   => mb_substr( self::text_in( $node->settings ), 0, 100 ),
		) );
	}

	public static function settings( $node ) {
		return array(
			'settings' => $node->settings ? $node->settings : new stdClass(),
			'data'     => self::export( $node ),
		);
	}

	public static function own_text( $node ) {
		return self::strings_in( $node->settings );
	}

	/** Shared (global) items show the version from the builder's library. */
	private static function shared( $node ) {
		if ( 'beaver' === $node->kind ) {
			return $node->own || empty( $node->raw->template_id ) ? '' : (string) $node->raw->template_id;
		}
		return 'bricks' === $node->kind ? (string) ( $node->raw['cid'] ?? ( $node->raw['global'] ?? '' ) ) : '';
	}

	public static function fixed( $node ) {
		return '' === self::shared( $node ) ? '' : 'this is part of a shared (global) item, so a change here would not show. Change the item itself: GET /layouts lists it if it can be edited here.';
	}

	/* ------------------------------------------------------------------ */
	/* Changes                                                             */
	/* ------------------------------------------------------------------ */

	private static function is_map( $value ) {
		return is_array( $value ) && $value && array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	/** A value from a request in the kinds of containers this builder uses. $like is what was there before. */
	private static function convert( $kind, $value, $like, $in_list = false ) {
		if ( ! is_array( $value ) && ! $value instanceof stdClass ) {
			return 'beaver' === $kind && ( is_int( $value ) || is_float( $value ) ) ? (string) $value : $value; // Beaver Builder keeps numbers as text.
		}
		$value = (array) $value;
		$old   = is_array( $like ) || $like instanceof stdClass ? (array) $like : array();
		$list  = ! self::is_map( $value );
		$out   = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = self::convert( $kind, $v, $old[ $k ] ?? ( $list ? ( $old[0] ?? null ) : null ), $list );
		}
		if ( 'bricks' === $kind || ( $list && $value ) ) {
			return $out;
		}
		if ( $like instanceof stdClass ) {
			return (object) $out;
		}
		// Beaver Builder: a list of forms holds objects, and a compound field such as typography is an array.
		return ! $value || ( 'beaver' === $kind && ( is_array( $like ) || ! $in_list ) ) ? $out : (object) $out;
	}

	private static function merge( $kind, $old, $new ) {
		$out = (array) $old;
		foreach ( $new as $k => $v ) {
			if ( null === $v ) {
				unset( $out[ $k ] );
				continue;
			}
			$was       = $out[ $k ] ?? null;
			$deep      = self::is_map( $v ) && ( $was instanceof stdClass || self::is_map( $was ) );
			$out[ $k ] = $deep ? self::merge( $kind, $was, $v ) : self::convert( $kind, $v, $was );
		}
		return is_array( $old ) && ( 'bricks' === $kind || ( 'beaver' === $kind && $old ) ) ? $out : (object) $out;
	}

	/** @return WP_Error|null */
	public static function set( $node, $edit ) {
		if ( isset( $edit['content'] ) || ! isset( $edit['settings'] ) || ! is_array( $edit['settings'] ) || ! self::is_map( $edit['settings'] ) ) {
			return self::bad( 'gam_missing_fields', 'send settings: an object with the settings to change (null takes one away). Read the element with path= to see its settings.' );
		}
		if ( 'column-group' === $node->type && 'beaver' === $node->kind ) {
			return self::bad( 'gam_bad_edit', 'a column-group has no settings. Change its row or its columns.' );
		}
		if ( 'beaver' === $node->kind && array_key_exists( 'type', $edit['settings'] ) && $edit['settings']['type'] !== $node->type && ! in_array( $node->type, array( 'row', 'column' ), true ) ) {
			return self::bad( 'gam_bad_edit', 'the type of an element cannot be changed. Use replace.' );
		}
		$node->settings = self::merge( $node->kind, $node->settings, $edit['settings'] );
		return null;
	}

	public static function swap( $node, $find, $with ) {
		$walk = function ( $v ) use ( &$walk, $find, $with ) {
			if ( is_string( $v ) ) {
				return str_replace( $find, $with, $v );
			}
			if ( $v instanceof stdClass ) {
				return (object) array_map( $walk, (array) $v );
			}
			return is_array( $v ) ? array_map( $walk, $v ) : $v;
		};
		$node->settings = $walk( $node->settings );
		return null;
	}

	private static function new_id( $root ) {
		if ( 'tree' === $root->kind || 'classic' === $root->kind ) {
			$ids = array_filter( array_keys( $root->ids ), function ( $id ) {
				return is_int( $id ) && $id < 100000; // Oxygen uses higher numbers itself, while it shows a template.
			} );
			$id  = $ids ? max( $ids ) + 1 : 1;
			$id  = max( $id, (int) ( $root->envelope->_nextNodeId ?? 1 ) );
		} else {
			do {
				$id = substr( str_shuffle( 'abcdefghijklmnopqrstuvwxyz' ), 0, 1 ) . substr( str_shuffle( '0123456789abcdefghijklmnopqrstuvwxyz' ), 0, 'bricks' === $root->kind ? 5 : 11 );
			} while ( isset( $root->ids[ $id ] ) );
		}
		$root->ids[ $id ] = true;
		return $id;
	}

	/** Elements sent with a request. With $whole, those with a known id keep what the builder stored about them. */
	public static function sent( $builder, $data, $root, $whole = false ) {
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		if ( is_array( $data ) && isset( $data['type'] ) ) {
			$data = array( $data );
		}
		if ( ! is_array( $data ) || ! $data || self::is_map( $data ) ) {
			return self::bad( 'gam_missing_fields', 'data (or content) must be a list of elements such as {"type": "...", "settings": {...}, "children": [...]}.' );
		}
		$known = array();
		foreach ( $whole ? GAM_Layouts::flat( $root->children ) : array() as $n ) {
			$known[ $n->id ] = $n;
		}
		$count = 0;
		return self::make( $builder, $data, $root, $known, $count );
	}

	private static function make( $builder, $list, $root, &$known, &$count, $depth = 0 ) {
		$out = array();
		foreach ( $list as $el ) {
			if ( ! is_array( $el ) || ! isset( $el['type'] ) || ! is_string( $el['type'] ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9_\\\\-]{0,150}$/D', $el['type'] ) ) {
				return self::bad( 'gam_bad_layout', 'every element needs a type.' );
			}
			$extra = array_diff( array_keys( $el ), array( 'id', 'type', 'settings', 'children' ) );
			if ( $extra ) {
				return self::bad( 'gam_bad_layout', $el['type'] . ': unknown field "' . reset( $extra ) . '". An element has type, settings, children, and id if it was there before.' );
			}
			if ( ! is_array( $el['settings'] ?? array() ) || ( ! empty( $el['settings'] ) && ! self::is_map( $el['settings'] ) ) || ! is_array( $el['children'] ?? array() ) || self::is_map( $el['children'] ?? array() ) ) {
				return self::bad( 'gam_bad_layout', $el['type'] . ': settings must be an object, and children a list.' );
			}
			if ( ++$count > self::MAX_ELEMENTS || $depth > self::MAX_DEPTH ) {
				return self::bad( 'gam_too_large', 'There are too many elements, or they are nested too deeply.', 413 );
			}
			$id  = isset( $el['id'] ) && is_scalar( $el['id'] ) ? (string) $el['id'] : '';
			$old = $known[ $id ] ?? null;
			if ( $old && $old->type === $el['type'] ) {
				unset( $known[ $id ] ); // A second one with the same id becomes a new element.
				$n = clone $old;
				if ( wp_json_encode( $el['settings'] ?? array() ) !== wp_json_encode( json_decode( (string) wp_json_encode( $old->settings ), true ) ) && ( $old->settings || ! empty( $el['settings'] ) ) ) {
					$n->settings = self::convert( $n->kind, $el['settings'] ?? array(), $old->settings );
				}
			} else {
				$n = self::fresh( $builder, $el, $root );
				if ( is_wp_error( $n ) ) {
					return $n;
				}
			}
			$children = self::make( $builder, $el['children'] ?? array(), $root, $known, $count, $depth + 1 );
			if ( is_wp_error( $children ) ) {
				return $children;
			}
			$n->children = $children;
			$out[]       = $n;
		}
		return $out;
	}

	private static function fresh( $builder, $el, $root ) {
		$type        = $el['type'];
		$n           = self::node( $builder, $root->kind, $type, self::new_id( $root ) );
		$n->fresh    = true;
		$n->settings = self::convert( $n->kind, $el['settings'] ?? array(), 'bricks' === $n->kind ? array() : new stdClass() );
		$unknown     = self::bad( 'gam_unknown_element', self::name( $builder ) . ' has no element called "' . $type . '" on this site.', 422 );
		switch ( $n->kind ) {
			case 'beaver':
				$part   = in_array( $type, array( 'row', 'column-group', 'column' ), true );
				$n->raw = (object) array(
					'node'     => $n->id,
					'type'     => $part ? $type : 'module',
					'parent'   => null,
					'position' => null,
				);
				if ( 'column-group' === $type ) {
					$n->settings = '';
					break;
				}
				if ( ! $part && empty( FLBuilderModel::$modules[ $type ] ) ) {
					return $unknown;
				}
				$n->settings->type = $part ? ( $n->settings->type ?? null ) : $type;
				if ( $part ) {
					unset( $n->settings->type );
				}
				// What the builder itself fills in for a new element.
				$defaults    = 'row' === $type ? FLBuilderModel::get_row_defaults() : ( 'column' === $type ? FLBuilderModel::get_col_defaults() : FLBuilderModel::get_module_defaults( $type ) );
				$n->sized    = isset( $n->settings->size );
				$n->settings = (object) array_merge( (array) self::restore_snapshot( self::snapshot( $defaults ) ), (array) $n->settings );
				$n->base     = self::snapshot( $defaults );
				break;
			case 'bricks':
				if ( class_exists( '\Bricks\Elements' ) && ! empty( \Bricks\Elements::$elements ) && ! isset( \Bricks\Elements::$elements[ $type ] ) ) {
					return $unknown;
				}
				$n->raw = array(
					'id'       => $n->id,
					'name'     => $type,
					'parent'   => 0,
					'children' => array(),
				);
				break;
			case 'tree':
				if ( ! is_callable( array( '\\' . ltrim( $type, '\\' ), 'nestingRule' ) ) ) { // Every element class has this.
					return $unknown;
				}
				$n->raw = (object) array(
					'id'       => $n->id,
					'data'     => (object) array( 'type' => $type ),
					'children' => array(),
				);
				break;
			default:
				if ( ! preg_match( '/^(?:ct_|oxy[_-])/', $type ) ) {
					return $unknown; // It becomes a shortcode, and must not be one of another plugin.
				}
				$n->raw = (object) array(
					'id'      => $n->id,
					'name'    => $type,
					'options' => new stdClass(),
					'depth'   => 0,
				);
				self::renumber( $n );
		}
		return $n;
	}

	/** Oxygen repeats the number of an element in its settings, and in the CSS name made from it. */
	private static function renumber( $node ) {
		$node->settings->ct_id    = $node->id;
		$node->settings->selector = str_replace( array( 'ct_', 'oxy_', 'oxy-' ), array( '', '_', '-' ), $node->type ) . '-' . $node->id . '-gam_post';
		if ( ! isset( $node->settings->nicename ) ) {
			$node->settings->nicename = ucwords( trim( str_replace( array( 'ct_', 'oxy', '_', '-' ), array( '', '', ' ', ' ' ), $node->type ) ) ) . ' (#' . $node->id . ')';
		}
		if ( ! isset( $node->settings->original ) ) {
			$node->settings->original = new stdClass();
		}
	}

	public static function copy( $node, $root ) {
		$copy = unserialize( serialize( $node ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		foreach ( GAM_Layouts::flat( array( $copy ) ) as $n ) {
			if ( '' !== self::shared( $n ) ) {
				return self::bad( 'gam_shared_item', 'a shared (global) item can only be copied in ' . self::name( $n->family ) . ' itself.', 409 );
			}
			if ( 'classic' === $n->kind && false !== strpos( implode( ' ', self::own_text( $n ) ), 'ct-placeholder' ) ) {
				return self::bad( 'gam_bad_edit', 'this text holds other elements inside its sentences, so it can only be copied in Oxygen itself.', 409 );
			}
			$was       = $n->id;
			$n->id     = self::new_id( $root );
			$n->fresh  = true;
			$n->sized  = true;
			if ( 'bricks' === $n->kind ) {
				self::swap( $n, 'brxe-' . $was, 'brxe-' . $n->id ); // Custom CSS can name the element.
				$n->was = self::snapshot( $n->settings );
			} elseif ( 'classic' === $n->kind ) {
				self::renumber( $n );
			}
		}
		return $copy;
	}

	/* ------------------------------------------------------------------ */
	/* Checks                                                              */
	/* ------------------------------------------------------------------ */

	public static function problems( $builder, $parent, $depth = 0 ) {
		$out  = array();
		$type = (string) $parent->type;
		$in   = '' === $type ? 'the page' : $type;
		foreach ( $parent->children as $n ) {
			if ( 'beaver' === $n->kind ) {
				$modules = class_exists( 'FLBuilderModel' ) ? FLBuilderModel::$modules : array();
				$holder  = function ( $slug ) use ( $modules ) {
					return isset( $modules[ $slug ] ) && method_exists( $modules[ $slug ], 'accepts_children' ) && $modules[ $slug ]->accepts_children();
				};
				if ( 'row' === $n->type ) {
					$ok = '' === $type || $parent->own;
				} elseif ( 'column-group' === $n->type ) {
					$ok = in_array( $type, array( 'row', 'column' ), true ) || $parent->own;
				} elseif ( 'column' === $n->type ) {
					$ok = 'column-group' === $type || $n->own;
				} else {
					$ok = 'column' === $type || $n->own || ( '' === $type ? $holder( $n->type ) : $holder( $type ) );
				}
				if ( ! $ok ) {
					$out[] = $n->type . ' cannot be placed directly in ' . $in . '. A page holds row > column-group > column > modules.';
				}
			} elseif ( 'tree' === $n->kind && $n->children && is_callable( array( '\\' . ltrim( $n->type, '\\' ), 'nestingRule' ) ) ) {
				$rule = (array) call_user_func( array( '\\' . ltrim( $n->type, '\\' ), 'nestingRule' ) );
				if ( 'final' === ( $rule['type'] ?? '' ) ) {
					$out[] = $n->type . ' cannot hold other elements.';
				}
			} elseif ( 'classic' === $n->kind && $n->children && preg_match( '/^(?:ct_(?:image|code_block|shortcode|video|fancy_icon|link_button)|oxy_rich_text)$/', $n->type ) ) {
				$out[] = $n->type . ' cannot hold other elements.';
			}
			$out = array_merge( $out, self::problems( $builder, $n, $depth + 1 ) );
		}
		return array_unique( $out );
	}

	/** The settings in a layout, by the type of element. Their text is allowed to stay. */
	public static function strings( $root ) {
		$out = array();
		foreach ( GAM_Layouts::flat( array_merge( $root->children, $root->loose ) ) as $n ) {
			$out[] = array( $n->type => $n->settings );
		}
		return $out;
	}

	/** Settings that would run as code, compared with what was there. */
	private static function code( $node, $new, $old, $key, $path, $context, $place ) {
		if ( is_array( $new ) || $new instanceof stdClass ) {
			foreach ( (array) $new as $k => $v ) {
				$before = is_array( $old ) || $old instanceof stdClass ? ( (array) $old )[ $k ] ?? null : null;
				$error  = self::code( $node, $v, $before, is_int( $k ) ? $key : (string) $k, $path . '.' . $k, $context, GAM_Builders::step( $place, $k ) );
				if ( $error ) {
					return $error;
				}
			}
			return null;
		}
		if ( $new === $old || null === $new || '' === $new || false === $new || ( is_string( $new ) && is_scalar( $old ) && (string) $old === $new ) ) {
			return null;
		}
		$text   = is_string( $new ) ? $new : '';
		$never  = self::bad( 'gam_code_setting', $path . ' holds code that ' . self::name( $node->family ) . ' runs, so it can only be changed in ' . self::name( $node->family ) . ' itself.', 422 );
		$script = ! GAM_Settings::get( 'allow_scripts' );
		if ( preg_match( '/css/i', $key ) && preg_match( '/[{}<]/', $text ) ) {
			$ok = GAM_HTML::check_css( $text );
			return is_wp_error( $ok ) ? $ok : null;
		}
		if ( 'beaver' === $node->kind ) {
			if ( $script && preg_match( '/(?:^|_)js(?:_|$)|javascript/i', $key ) ) {
				return self::bad( 'gam_unsafe_html', $path . ': script code is not allowed.', 422 );
			}
		} elseif ( ! preg_match( '/(?:short|post|zip|area|country|language)[_-]?code$/i', $key ) && preg_match( '/php|javascript|queryeditor|signature|jsfunction|(?:^|[_-])(?:js|code)(?:$|[_-])|[Cc]ode$|Js$/i', $key ) ) {
			return $never;
		}
		$runs = array(
			'bricks'  => '/\{\s*(?:echo|do_action)\b/i',
			'classic' => '/phpfunction|\[\s*oxygen\b[^\]]*custom_|\[\s*(?:ct_|oxy[_-])/i',
			'tree'    => '/_dynamic\b.*php/is',
		);
		if ( isset( $runs[ $node->kind ] ) && ! GAM_Builders::known( $context, $text, $place ) && ( preg_match( $runs[ $node->kind ], $text ) || ( false !== stripos( $path, 'dynamic' ) && false !== stripos( $text, 'php' ) ) ) ) {
			return $never;
		}
		if ( $script && preg_match( '/tag$|^tag|element/i', $key ) && preg_match( '#^[\s</]*(?:script|style|iframe|object|embed|link|meta|base)\b|[<>"\'=]#i', $text ) ) {
			return self::bad( 'gam_unsafe_html', $path . ': this HTML tag is not allowed.', 422 );
		}
		return null;
	}

	/** @return array|WP_Error notes */
	public static function finish( $builder, $root, &$context ) {
		foreach ( GAM_Layouts::flat( $root->children ) as $n ) {
			if ( self::snapshot( $n->settings ) === $n->was ) {
				continue;
			}
			$old   = self::restore_snapshot( $n->was ?? ( $n->base ?? null ) );
			$at    = $n->type;
			$error = self::code( $n, $n->settings, $old, '', $at, $context, GAM_Builders::place( $at ) );
			if ( $error ) {
				return $error;
			}
			GAM_Builders::learn( $context, $old, GAM_Builders::place( $at ) ); // The builder's own default texts.
			$clean = GAM_Builders::clean_strings( $n->settings, $context, $at );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$n->settings = $clean;
		}
		return $context['normalized'] ? array( $context['normalized'] . ' text value(s) were stored in WordPress\'s own spelling of the same markup.' ) : array();
	}

	/* ------------------------------------------------------------------ */
	/* Tree to stored data                                                 */
	/* ------------------------------------------------------------------ */

	private static function to_flat( $root ) {
		$beaver = 'beaver' === $root->kind;
		$out    = array();
		$walk   = function ( $list, $parent ) use ( &$walk, &$out, $beaver ) {
			$last   = -1;
			$sorted = true;
			foreach ( $beaver ? $list : array() as $n ) {
				$sorted = $sorted && isset( $n->raw->position ) && ! $n->fresh && (int) $n->raw->position > $last;
				$last   = (int) ( $n->raw->position ?? 0 );
			}
			foreach ( $list as $i => $n ) {
				$raw = $n->raw;
				if ( $beaver ) {
					$raw       = clone $raw;
					$raw->node = $n->id;
					if ( ( $raw->parent ?? null ) !== $parent && ( $parent || ! empty( $raw->parent ) ) ) {
						$raw->parent = $parent;
					}
					if ( ! $sorted ) {
						$raw->position = $i;
					}
					$raw->settings = $n->settings;
					if ( 'column' === $n->type && $n->fresh && empty( $n->sized ) ) {
						$raw->settings->size = (string) round( 100 / count( $list ), 2 );
					}
				} else {
					$raw['id'] = $n->id;
					if ( (string) ( $raw['parent'] ?? 0 ) !== (string) ( $parent ?? 0 ) ) {
						$raw['parent'] = $parent ?? 0;
					}
					if ( $n->children || isset( $raw['children'] ) ) {
						$raw['children'] = wp_list_pluck( $n->children, 'id' );
					}
					$raw['settings'] = $n->settings;
				}
				$out[ $n->id ] = $raw;
				$walk( $n->children, $n->id );
			}
		};
		$walk( $root->children, null );
		foreach ( GAM_Layouts::flat( $root->loose ) as $n ) {
			$raw = $n->raw;
			if ( $beaver ) {
				$raw->settings = $n->settings;
			} else {
				$raw['settings'] = $n->settings;
			}
			$out[ $n->id ] = $raw;
		}
		// Keep the order of the list if nothing was added, taken away or moved.
		$top = array_values( array_filter( $root->order, function ( $id ) use ( $out, $beaver ) {
			return isset( $out[ $id ] ) && ! ( $beaver ? $out[ $id ]->parent ?? '' : $out[ $id ]['parent'] ?? '' );
		} ) );
		if ( count( $out ) === count( $root->order ) && ! array_diff_key( $out, array_flip( $root->order ) ) && ( $beaver || wp_list_pluck( $root->children, 'id' ) === array_map( 'strval', $top ) ) ) {
			$out = array_replace( array_flip( $root->order ), $out );
		}
		return $beaver ? $out : array_values( $out );
	}

	private static function to_nested( $list, $parent, $post_id, $linked, $above = array() ) {
		$out = array();
		foreach ( $list as $n ) {
			$raw     = clone $n->raw;
			$raw->id = $n->id;
			if ( 'tree' === $n->kind ) {
				$raw->data = clone $raw->data;
				if ( $n->fresh || self::snapshot( $n->settings ) !== $n->was ) {
					$raw->data->properties = $n->settings;
				}
				if ( $linked || isset( $raw->_parentId ) ) {
					$raw->_parentId = $parent;
				}
				$raw->children = self::to_nested( $n->children, $n->id, $post_id, $linked );
			} else {
				$settings = $n->settings;
				if ( $n->fresh ) {
					$settings->selector = str_replace( '-gam_post', '-' . $post_id, (string) $settings->selector );
				}
				if ( $n->fresh || ( isset( $settings->ct_parent ) && (string) $settings->ct_parent !== (string) $parent ) ) {
					$settings->ct_parent = $parent;
				}
				$raw->options = $settings;
				// Oxygen counts how deep an element is inside others of its own kind, or its shortcodes would clash.
				$depth = $above[ $n->type ] ?? 0;
				if ( $n->fresh || (int) ( $raw->depth ?? 0 ) <= $depth ) {
					$raw->depth = $depth + 1;
				}
				$children = self::to_nested( $n->children, $n->id, $post_id, $linked, array( $n->type => (int) $raw->depth ) + $above );
				if ( $children || isset( $raw->children ) ) {
					$raw->children = $children;
				}
			}
			$out[] = $raw;
		}
		return $out;
	}

	public static function close( $builder, $root, $post ) {
		$key = self::meta_key( $builder, $root->kind, $post );
		if ( 'beaver' === $root->kind ) {
			return self::close_beaver( $root, $post, $key );
		}
		if ( 'bricks' === $root->kind ) {
			$was  = get_post_meta( $post->ID, $key, true );
			$was  = is_array( $was ) ? array_values( $was ) : array();
			$data = self::to_flat( $root );
			return array(
				'fields'  => array(),
				'meta'    => array( $key => $data ),
				'changed' => $data !== $was,
				'call'    => function () use ( $post, $key, $data, $was ) {
					self::ready( $post->ID );
					update_post_meta( $post->ID, '_bricks_editor_mode', 'bricks' );
					$pipeline = '\Bricks\Abilities\Save_Pipeline';
					$r        = $pipeline::execute_partial( $post->ID, $data, array_search( $key, self::BRICKS_AREAS, true ), $pipeline::document_digest( $was ) );
					return is_wp_error( $r ) ? self::bad( 'gam_builder_refused', 'Bricks refused this layout: ' . $r->get_error_message(), 422 ) : true;
				},
			);
		}
		$old    = self::json_of( $builder, $root->kind, $post );
		$data   = clone $root->envelope;
		$linked = 'tree' === $root->kind && (bool) array_filter( GAM_Layouts::flat( $root->children ), function ( $n ) {
			return isset( $n->raw->_parentId );
		} );
		if ( 'tree' === $root->kind ) {
			$data->root           = clone $data->root;
			$data->root->children = self::to_nested( $root->children, $data->root->id ?? 1, $post->ID, $linked );
			$numbers              = array_filter( array_keys( $root->ids ), 'is_int' );
			$data->_nextNodeId    = max( (int) ( $data->_nextNodeId ?? 0 ), max( $numbers ? $numbers : array( 1 ) ) + 1 );
			$data->status         = $data->status ?? 'exported';
		} else {
			$data->children = self::to_nested( $root->children, 0, $post->ID, false );
		}
		$json = GAM_Builders::encode_like( $data, $old );
		if ( ! is_string( $json ) ) {
			return self::bad( 'gam_bad_layout', 'This layout holds text that cannot be stored.', 422 );
		}
		return array(
			'fields'  => array(),
			'meta'    => array( $key => $json ),
			'changed' => $json !== $old,
			'call'    => 'tree' === $root->kind ? function () use ( $builder, $post, $json ) {
				\Breakdance\Data\set_meta( $post->ID, '_' . $builder . '_data', array( 'tree_json_string' => $json ) );
				return true;
			} : function () use ( $post, $data, $json ) {
				$packed             = json_decode( (string) wp_json_encode( $data ), true );
				$packed['children'] = ct_base64_encode_decode_tree( $packed['children'] );
				$shortcodes         = components_json_to_shortcodes( (string) wp_json_encode( $packed ) );
				if ( ! is_string( $shortcodes ) || '' === $shortcodes ) {
					return self::bad( 'gam_builder_refused', 'Oxygen could not turn this layout into a page.', 422 );
				}
				oxy_update_post_meta( $post->ID, 'ct_builder_shortcodes', $shortcodes );
				oxy_update_post_meta( $post->ID, 'ct_builder_json', wp_slash( $json ) );
				return true;
			},
		);
	}

	private static function close_beaver( $root, $post, $key ) {
		if ( ! in_array( $post->post_type, (array) FLBuilderModel::get_post_types(), true ) ) {
			return self::bad( 'gam_bad_type', 'Beaver Builder is not switched on for this kind of content. See Settings > Beaver Builder > Post Types.', 409 );
		}
		$read = function ( $key ) use ( $post ) {
			$data = get_post_meta( $post->ID, $key, true );
			return is_array( $data ) ? $data : array();
		};
		$was  = $read( $key );
		$text = function ( $data ) {
			$out = array();
			foreach ( $data as $id => $n ) {
				$out[ $id ] = array( $n->type ?? '', $n->parent ?? '', (int) ( $n->position ?? 0 ), $n->settings ?? '' ); // The builder adds other notes to a draft by itself.
			}
			ksort( $out );
			return wp_json_encode( $out );
		};
		$draft = $read( '_fl_builder_draft' );
		if ( $draft && empty( $root->discard ) && $text( $draft ) !== $text( $was ) ) {
			return self::bad( 'gam_unpublished_changes', 'Someone has changes to this page in Beaver Builder that are not published yet, and their next save would undo this one. Publish or discard them in Beaver Builder first, or send discard_draft: true to drop them.', 409 );
		}
		$data = self::to_flat( $root );
		return array(
			'fields'  => array(),
			'meta'    => array( $key => $data ),
			'changed' => wp_json_encode( $data, JSON_PRESERVE_ZERO_FRACTION ) !== wp_json_encode( $was, JSON_PRESERVE_ZERO_FRACTION ),
			'call'    => function () use ( $post, $data ) {
				foreach ( array( 'published', 'draft' ) as $status ) {
					FLBuilderModel::update_layout_data( self::restore_snapshot( self::snapshot( $data ) ), $status, $post->ID );
				}
				update_post_meta( $post->ID, '_fl_builder_enabled', true );
				return true;
			},
			// A plain copy of the page, for search and for when Beaver Builder is off.
			'text'    => function () use ( $post ) {
				$html  = null;
				$level = ob_get_level();
				FLBuilderModel::set_post_id( $post->ID );
				try {
					$html = FLBuilder::render_editor_content();
				} catch ( \Throwable $e ) {
					$html = null; // A module could not be drawn here. The page itself is not affected.
				}
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				FLBuilderModel::reset_post_id();
				return is_string( $html ) ? array( 'post_content' => $html ) : array();
			},
		);
	}

	/* ------------------------------------------------------------------ */
	/* After saving                                                        */
	/* ------------------------------------------------------------------ */

	private static function essence( $list ) {
		$out = array();
		foreach ( $list as $n ) {
			$text = self::own_text( $n );
			sort( $text );
			$out[] = array( $n->type, $text, self::essence( $n->children ) );
		}
		return $out;
	}

	/** Did the elements and their texts arrive as they were sent? */
	public static function saved( $builder, $post, $save, $root = null ) {
		$have = self::open( $builder, $post );
		if ( is_wp_error( $have ) || ! $root || self::essence( $have->children ) !== self::essence( $root->children ) ) {
			return false;
		}
		return 'classic' !== $root->kind || '' !== (string) get_post_meta( $post->ID, '_ct_builder_shortcodes', true );
	}

	/** Bricks makes a page's CSS whenever the page is saved, but only knows its elements when a page is shown. */
	public static function ready( $id ) {
		static $done = false;
		if ( ! $done && defined( 'BRICKS_VERSION' ) && is_callable( array( '\Bricks\Elements', 'load_elements' ) ) && 'bricks' === GAM_Builders::of( $id ) ) {
			$done = true;
			\Bricks\Elements::load_elements();
		}
	}

	public static function refresh( $builder, $id ) {
		try {
			if ( 'beaver' === $builder ) {
				FLBuilderModel::delete_all_asset_cache( $id );
				if ( 'fl-builder-template' === get_post_type( $id ) && method_exists( 'FLBuilderModel', 'delete_node_template_asset_cache' ) ) {
					FLBuilderModel::delete_node_template_asset_cache( $id );
				}
			} elseif ( self::modern( $builder ) ) {
				\Breakdance\Render\generateCacheForPost( $id );
				do_action( 'breakdance_after_save_document', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
			} elseif ( 'oxygen' === $builder ) {
				oxygen_vsb_cache_page_css( $id );
			}
		} catch ( \Throwable $e ) {
			GAM_Log::add( 'layout.cache', 'error', $e->getMessage(), $id );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                                */
	/* ------------------------------------------------------------------ */

	/** Post meta as GAM_State keeps it. */
	public static function pack( $key, $value ) {
		return in_array( $key, self::PACKED, true ) && ( is_array( $value ) || is_object( $value ) ) ? array( 'gam_packed' => base64_encode( self::snapshot( $value ) ) ) : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function unpack( $value ) {
		return is_array( $value ) && array( 'gam_packed' ) === array_keys( $value ) ? self::restore_snapshot( (string) base64_decode( $value['gam_packed'] ) ) : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}
}
