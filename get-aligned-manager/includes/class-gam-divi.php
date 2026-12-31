<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Divi 5: page layouts, the Theme Builder, and global colours, variables, fonts and presets.
 * The Theme Builder part also serves Divi 4, whose layouts themselves are handled by GAM_Shortcodes.
 *
 * Divi 5 keeps a layout as block comments in post_content (wp:divi/section > row > column > modules)
 * with each module's settings as JSON. Blocks that are not edited are written back byte for byte.
 * Global data is read and written with Divi's own functions, so that it stays where Divi expects it.
 */
class GAM_Divi {

	const LAYOUTS = array( 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_pb_layout' );
	const AREAS   = array( 'header', 'body', 'footer' );
	const DATA    = '\ET\Builder\Packages\GlobalData\GlobalData';

	const MAX_BYTES = 8388608;
	const TOKEN     = '/<!--\s+(?P<closer>\/)?wp:(?P<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	const VARIABLE_TYPES = array( 'numbers', 'strings', 'images', 'links', 'colors', 'fonts', 'gradients' );
	const PRESET_FIELDS  = array( 'name', 'attrs', 'styleAttrs', 'renderAttrs', 'groupPresets', 'priority', 'order', 'groupId', 'groupName', 'primaryAttrName' );

	public static function active() {
		return function_exists( 'et_builder_d5_enabled' ) && et_builder_d5_enabled() && function_exists( 'et_get_option' ) && function_exists( 'et_update_option' );
	}

	public static function version() {
		return defined( 'ET_BUILDER_PRODUCT_VERSION' ) ? ET_BUILDER_PRODUCT_VERSION : ( defined( 'ET_BUILDER_VERSION' ) ? ET_BUILDER_VERSION : '' );
	}

	/** Divi 4, whose layouts are shortcodes. Its Theme Builder is stored the same way as in Divi 5. */
	public static function classic() {
		return defined( 'ET_BUILDER_VERSION' ) && ! self::active();
	}

	private static function need_theme_builder() {
		return self::active() || self::classic() ? null : new WP_Error( 'gam_no_divi', 'Divi is not active on this site.', array( 'status' => 409 ) );
	}

	private static function need_divi() {
		return self::active() ? null : new WP_Error( 'gam_no_divi', 'Divi 5 is not active on this site.', array( 'status' => 409 ) );
	}

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	public static function is_layout( $content ) {
		return false !== strpos( $content, '<!-- wp:divi/' ) && ! preg_match( '/^\s*\[et_pb_/', $content );
	}

	/* ------------------------------------------------------------------ */
	/* Block tree                                                          */
	/* ------------------------------------------------------------------ */

	/** A node is a block, or (with name null) the text between blocks. */
	private static function node( $name, $text = '' ) {
		return (object) array(
			'name'     => $name,
			'text'     => $text, // The opening comment as it was written, or the text itself.
			'closer'   => '',
			'void'     => false,
			'attrs'    => new stdClass(),
			'children' => array(),
			'dirty'    => false,
		);
	}

	/** @return array|WP_Error list of nodes */
	public static function parse( $content ) {
		$root  = self::node( '' );
		$stack = array( $root );
		$at    = 0;
		if ( false === preg_match_all( self::TOKEN, $content, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return self::bad( 'gam_bad_blocks', 'This could not be read as block markup.' );
		}
		foreach ( $found as $m ) {
			$top = end( $stack );
			if ( $m[0][1] > $at ) {
				$top->children[] = self::node( null, substr( $content, $at, $m[0][1] - $at ) );
			}
			$at   = $m[0][1] + strlen( $m[0][0] );
			$name = $m['name'][0];
			if ( '' !== ( $m['closer'][0] ?? '' ) ) {
				if ( $top->name !== $name ) {
					return self::bad( 'gam_bad_blocks', 'The blocks are not closed properly: found the end of "' . $name . '" inside "' . ( $top->name ? $top->name : 'the page' ) . '".' );
				}
				$top->closer = $m[0][0];
				array_pop( $stack );
				continue;
			}
			$node       = self::node( $name, $m[0][0] );
			$node->void = '' !== ( $m['void'][0] ?? '' );
			$json       = trim( $m['attrs'][0] ?? '' );
			if ( '' !== $json ) {
				$node->attrs = json_decode( $json );
				if ( ! $node->attrs instanceof stdClass ) {
					return self::bad( 'gam_bad_blocks', 'The settings of a "' . $name . '" block are not valid JSON.' );
				}
			}
			$top->children[] = $node;
			if ( ! $node->void ) {
				$stack[] = $node;
				if ( count( $stack ) > 40 ) {
					return self::bad( 'gam_bad_blocks', 'The blocks are nested too deeply.' );
				}
			}
		}
		if ( count( $stack ) > 1 ) {
			return self::bad( 'gam_bad_blocks', 'A "' . end( $stack )->name . '" block is not closed.' );
		}
		$rest = substr( $content, $at );
		if ( false !== strpos( $rest, '<!-- wp:' ) || preg_match( '/<!--\s*\/?wp:/', implode( '', array_map( function ( $n ) {
			return null === $n->name ? $n->text : '';
		}, self::flat( $root->children ) ) ) ) ) {
			return self::bad( 'gam_bad_blocks', 'A block comment is not written correctly.' );
		}
		if ( '' !== $rest ) {
			$root->children[] = self::node( null, $rest );
		}
		return $root->children;
	}

	public static function serialize( $nodes ) {
		$out = '';
		foreach ( $nodes as $n ) {
			if ( null === $n->name ) {
				$out .= $n->text;
				continue;
			}
			$void = $n->void && ! $n->children;
			if ( $n->dirty || $void !== $n->void || '' === $n->text ) {
				$json = get_object_vars( $n->attrs ) ? serialize_block_attributes( $n->attrs ) . ' ' : '';
				$out .= '<!-- wp:' . $n->name . ' ' . $json . ( $void ? '/' : '' ) . '-->';
			} else {
				$out .= $n->text;
			}
			if ( ! $void ) {
				$out .= self::serialize( $n->children ) . ( $n->closer ? $n->closer : '<!-- /wp:' . $n->name . ' -->' );
			}
		}
		return $out;
	}

	private static function flat( $nodes ) {
		$out = array();
		foreach ( $nodes as $n ) {
			$out[] = $n;
			if ( $n->children ) {
				$out = array_merge( $out, self::flat( $n->children ) );
			}
		}
		return $out;
	}

	private static function blocks( $nodes ) {
		return array_values( array_filter( $nodes, function ( $n ) {
			return null !== $n->name;
		} ) );
	}

	/** Divi puts a whole page inside one divi/placeholder block. Everything here works on what is inside it. */
	private static function wrap( $nodes ) {
		$blocks = self::blocks( $nodes );
		if ( 1 === count( $blocks ) && 'divi/placeholder' === $blocks[0]->name ) {
			$blocks[0]->void = false;
			return $blocks[0];
		}
		$page           = self::node( 'divi/placeholder' );
		$page->children = $nodes;
		return $page;
	}

	private static function plain( $attrs ) {
		return json_decode( wp_json_encode( $attrs ), true );
	}

	/** What the layout looks like, with the path of every block. */
	private static function outline( $nodes, $prefix = '' ) {
		$out = array();
		foreach ( self::blocks( $nodes ) as $i => $n ) {
			$path  = $prefix . $i;
			$attrs = self::plain( $n->attrs );
			$item  = array(
				'path' => $path,
				'name' => $n->name,
			);
			if ( 'divi/global-layout' === $n->name ) { // What this page changes about the shared item is all there is to show here.
				$local = $attrs['localAttrs'] ?? array();
				$local = is_string( $local ) ? json_decode( $local, true ) : $local;
				$attrs = array_merge( is_array( $local ) ? $local : array(), $attrs );
			}
			$label = $attrs['module']['meta']['adminLabel']['desktop']['value'] ?? ( $attrs['localAttrs']['module']['meta']['adminLabel']['desktop']['value'] ?? '' );
			if ( is_string( $label ) && '' !== $label ) {
				$item['label'] = $label;
			}
			foreach ( array( 'title', 'content', 'button', 'name', 'image' ) as $key ) {
				$text = $attrs[ $key ]['innerContent']['desktop']['value'] ?? '';
				$text = is_array( $text ) ? ( $text['text'] ?? ( $text['src'] ?? '' ) ) : $text;
				if ( is_string( $text ) && 0 !== strpos( $text, 'data:' ) && '' !== trim( wp_strip_all_tags( $text ) ) ) {
					$item['text'] = mb_substr( trim( wp_strip_all_tags( $text ) ), 0, 100 );
					break;
				}
			}
			$text = isset( $item['text'] ) ? '' : self::first_text( $attrs );
			if ( '' !== $text ) {
				$item['text'] = mb_substr( $text, 0, 100 );
			}
			if ( isset( $attrs['globalModule'] ) ) {
				$item['global_layout'] = $attrs['globalModule'];
			}
			$children = self::outline( $n->children, $path . '.' );
			if ( $children ) {
				$item['children'] = $children;
			}
			$out[] = $item;
		}
		return $out;
	}

	/** The first setting that is named like a text and holds one. Modules of other plugins use names of their own. */
	private static function first_text( $attrs, $name = '', $depth = 0 ) {
		foreach ( $depth < 8 ? $attrs : array() as $key => $v ) {
			$key = (string) $key;
			if ( in_array( $key, array( 'module', 'decoration', 'css', 'meta', 'localAttrs' ), true ) ) {
				continue;
			}
			$own = in_array( $key, array( 'innerContent', 'advanced', 'desktop', 'value' ), true ) ? $name : $key;
			if ( is_array( $v ) ) {
				$text = self::first_text( $v, $own, $depth + 1 );
			} else {
				$text = is_string( $v ) && $depth && preg_match( '/title|heading|text|content|body|name|label|description|quote|author/i', $own ) && ! preg_match( '/color|font|align|size|style|tag|level|position|anim|show|use|icon|type|orient|width|class|url|link/i', $own ) ? trim( wp_strip_all_tags( $v ) ) : '';
				$text = preg_match( '/^(?:on|off|none|true|false|[\\d.]+(?:px|em|rem|%|vw|vh)?|\\$variable\\(.*)$/is', $text ) ? '' : $text;
			}
			if ( '' !== $text ) {
				return $text;
			}
		}
		return '';
	}

	/** Rules Divi's own editor keeps to. Returned as sentences, so that old ones on a page can be told from new ones. */
	private static function problems( $nodes, $parent = null ) {
		$out  = array();
		$in   = $parent ? $parent->name : 'the page';
		$kind = $parent && 'divi/section' === $parent->name ? ( self::plain( $parent->attrs )['module']['advanced']['type']['desktop']['value'] ?? '' ) : '';
		foreach ( $nodes as $n ) {
			if ( null === $n->name ) {
				if ( '' !== trim( $n->text ) && ( ! $parent || in_array( $in, array( 'divi/section', 'divi/row', 'divi/row-inner', 'divi/column', 'divi/column-inner' ), true ) ) ) {
					$out[] = 'There is loose text in ' . $in . '. Text belongs in a module, such as divi/text.';
				}
				continue;
			}
			$name = $n->name;
			$ok   = true;
			if ( 'divi/placeholder' === $name ) {
				$ok = false;
			} elseif ( 'divi/global-layout' === $name ) {
				$ok = true; // Stands for a section, row or module from the Divi Library.
			} elseif ( ! $parent ) {
				$ok = 'divi/section' === $name;
			} elseif ( 'divi/section' === $name ) {
				$ok = false;
			} elseif ( 'divi/section' === $in ) {
				$ok = 'fullwidth' === $kind ? 0 !== strpos( $name, 'divi/row' ) && 0 !== strpos( $name, 'divi/column' ) : ( 'specialty' === $kind ? 'divi/column' === $name : 'divi/row' === $name );
			} elseif ( 'divi/row' === $in || 'divi/row-inner' === $in ) {
				$ok = 'divi/column' . ( 'divi/row-inner' === $in ? '-inner' : '' ) === $name;
			} elseif ( in_array( $name, array( 'divi/column', 'divi/column-inner' ), true ) ) {
				$ok = false;
			}
			if ( ! $ok ) {
				$out[] = $name . ' cannot be placed directly in ' . ( $kind ? 'a ' . $kind . ' section' : $in ) . '.';
			}
			$out = array_merge( $out, self::problems( $n->children, $n ) );
		}
		return array_unique( $out );
	}

	/** Every piece of text in a layout, by the kind of block it is in. */
	public static function strings( $content ) {
		$nodes = self::parse( (string) $content );
		if ( is_wp_error( $nodes ) ) {
			return array( array( 'text' => (string) $content ) );
		}
		$out = array();
		foreach ( self::flat( $nodes ) as $n ) {
			$out[] = null === $n->name ? array( 'text' => $n->text ) : array( $n->name => self::plain( $n->attrs ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Reading and writing a layout                                        */
	/* ------------------------------------------------------------------ */

	/** Pages and other content, and the layouts of the Theme Builder and the Divi Library. */
	public static function find( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || ! in_array( $post->post_type, self::LAYOUTS, true ) ) {
			$post = GAM_Content::find( $id );
		}
		if ( ! is_wp_error( $post ) && 'trash' === $post->post_status ) {
			return self::bad( 'gam_in_trash', 'This item is in the trash. Restore it first.', 409 );
		}
		return $post;
	}

	public static function read( $p ) {
		$post = self::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! self::is_layout( $post->post_content ) ) {
			return self::bad( 'gam_not_divi', '' === trim( $post->post_content ) ? 'This page is empty. Send a layout with PATCH to start one.' : 'This page does not hold a Divi 5 layout.', 409 );
		}
		$nodes = self::parse( $post->post_content );
		if ( is_wp_error( $nodes ) ) {
			return self::bad( 'gam_bad_blocks', 'The stored layout is damaged: ' . $nodes->get_error_message(), 409 );
		}
		$page = self::wrap( $nodes );
		$out  = array(
			'id'           => $post->ID,
			'type'         => $post->post_type,
			'title'        => $post->post_title,
			'divi'         => self::active() ? self::version() : false,
			'modified_gmt' => $post->post_modified_gmt,
		);
		if ( isset( $p['path'] ) && '' !== (string) $p['path'] ) {
			$spot = self::locate( $page, (string) $p['path'] );
			if ( is_wp_error( $spot ) ) {
				return $spot;
			}
			return $out + array(
				'path'    => (string) $p['path'],
				'name'    => $spot['node']->name,
				'attrs'   => $spot['node']->attrs,
				'content' => self::serialize( array( $spot['node'] ) ),
			);
		}
		$out['outline'] = self::outline( $page->children );
		if ( empty( $p['outline_only'] ) ) {
			$out['content'] = $post->post_content;
		}
		return $out;
	}

	/** @return array|WP_Error node, parent, and the position among the parent's children */
	private static function locate( $page, $path ) {
		if ( ! preg_match( '/^\d+(\.\d+)*$/D', $path ) ) {
			return self::bad( 'gam_bad_path', 'A path looks like "0.1.0". GET this page to see them.' );
		}
		$node = $page;
		foreach ( explode( '.', $path ) as $i ) {
			$parent = $node;
			$blocks = self::blocks( $parent->children );
			if ( ! isset( $blocks[ (int) $i ] ) ) {
				return self::bad( 'gam_bad_path', 'There is no block at path "' . $path . '".' );
			}
			$node = $blocks[ (int) $i ];
		}
		return array(
			'node'     => $node,
			'parent'   => $parent,
			'position' => array_search( $node, $parent->children, true ),
		);
	}

	/** Merge new settings into old ones. null removes a setting. Lists are replaced as a whole. */
	private static function merge( $old, $new ) {
		if ( $new instanceof stdClass ) {
			$new = get_object_vars( $new );
		} elseif ( ! is_array( $new ) || ( $new && array_keys( $new ) === range( 0, count( $new ) - 1 ) ) ) {
			return $new;
		}
		if ( ! $new ) {
			return $old instanceof stdClass ? $old : array();
		}
		$old = $old instanceof stdClass ? $old : new stdClass();
		foreach ( $new as $key => $value ) {
			if ( null === $value ) {
				unset( $old->{$key} );
			} else {
				$old->{$key} = self::merge( $old->{$key} ?? null, $value );
				if ( $value && $old->{$key} instanceof stdClass && ! get_object_vars( $old->{$key} ) ) {
					unset( $old->{$key} ); // Its last setting was just removed.
				}
			}
		}
		return $old;
	}

	private static function piece( $edit, $whole = false ) {
		if ( ! isset( $edit['content'] ) || ! is_string( $edit['content'] ) ) {
			return self::bad( 'gam_missing_fields', 'content must be block markup.' );
		}
		$nodes = self::parse( trim( $edit['content'] ) );
		if ( is_wp_error( $nodes ) ) {
			return $nodes;
		}
		$nodes = self::wrap( $nodes )->children;
		if ( ! self::blocks( $nodes ) ) {
			return self::bad( 'gam_missing_fields', 'content holds no blocks.' );
		}
		foreach ( self::flat( $nodes ) as $n ) {
			$n->fresh = true;
		}
		while ( ! $whole && self::is_space( $nodes[0] ) ) {
			array_shift( $nodes );
		}
		while ( ! $whole && self::is_space( end( $nodes ) ) ) {
			array_pop( $nodes );
		}
		return $nodes;
	}

	private static function is_space( $node ) {
		return $node && null === $node->name && '' === trim( $node->text );
	}

	/** The line break (or nothing) that stands between two blocks: here if possible, or else elsewhere on the page. */
	private static function gap( $page, $parent ) {
		foreach ( array_merge( array( $parent, $page ), self::flat( $page->children ) ) as $n ) {
			$list = $n->children;
			foreach ( $list as $i => $child ) {
				if ( null === $child->name || ! isset( $list[ $i + 1 ] ) ) {
					continue;
				}
				if ( null !== $list[ $i + 1 ]->name ) {
					return '';
				}
				if ( isset( $list[ $i + 2 ] ) && null !== $list[ $i + 2 ]->name && self::is_space( $list[ $i + 1 ] ) ) {
					return $list[ $i + 1 ]->text;
				}
			}
		}
		foreach ( array_merge( array( $parent, $page ), self::flat( $page->children ) ) as $n ) {
			if ( $n->children && self::is_space( $n->children[0] ) ) {
				return $n->children[0]->text;
			}
		}
		return '';
	}

	/** Put blocks in a parent, with the same line breaks as between the others. */
	private static function place( $parent, $index, $nodes, $gap ) {
		$blocks = self::blocks( $parent->children );
		$space  = function () use ( $gap ) {
			return '' === $gap ? array() : array( self::node( null, $gap ) );
		};
		if ( isset( $blocks[ $index ] ) ) {
			array_splice( $parent->children, array_search( $blocks[ $index ], $parent->children, true ), 0, array_merge( $nodes, $space() ) );
		} elseif ( $blocks ) {
			array_splice( $parent->children, array_search( end( $blocks ), $parent->children, true ) + 1, 0, array_merge( $space(), $nodes ) );
		} else {
			$text             = array_filter( $parent->children, function ( $n ) {
				return ! self::is_space( $n );
			} );
			$parent->children = array_merge( array_values( $text ), $space(), $nodes, $space() );
		}
	}

	/** Take a block out, and one of the two line breaks around it. */
	private static function take( $parent, $node ) {
		$at     = array_search( $node, $parent->children, true );
		$before = $at && self::is_space( $parent->children[ $at - 1 ] );
		$after  = isset( $parent->children[ $at + 1 ] ) && self::is_space( $parent->children[ $at + 1 ] );
		$first  = self::blocks( $parent->children )[0] === $node;
		if ( $before && ( ! $first || $after ) ) {
			// The first block shares the line break at the start with its parent, so the one after it goes.
			array_splice( $parent->children, $first ? $at : $at - 1, 2 );
		} else {
			array_splice( $parent->children, $at, $after && $first ? 2 : 1 );
		}
	}

	private static function insert( $page, $edit, $nodes ) {
		$parent = $page;
		if ( isset( $edit['parent'] ) && '' !== (string) $edit['parent'] ) {
			$spot = self::locate( $page, (string) $edit['parent'] );
			if ( is_wp_error( $spot ) ) {
				return $spot;
			}
			$parent = $spot['node'];
		}
		$blocks = self::blocks( $parent->children );
		$index  = isset( $edit['index'] ) ? (int) $edit['index'] : count( $blocks );
		if ( $index < 0 || $index > count( $blocks ) ) {
			return self::bad( 'gam_bad_path', 'index must be between 0 and ' . count( $blocks ) . '.' );
		}
		self::place( $parent, $index, $nodes, self::gap( $page, $parent ) );
		return null;
	}

	/** @return WP_Error|null */
	private static function edit( $page, $edit ) {
		$op = is_array( $edit ) && isset( $edit['op'] ) ? $edit['op'] : '';
		if ( 'insert' === $op ) {
			$nodes = self::piece( $edit );
			return is_wp_error( $nodes ) ? $nodes : self::insert( $page, $edit, $nodes );
		}
		if ( ! in_array( $op, array( 'set', 'replace', 'remove', 'move', 'copy' ), true ) ) {
			return self::bad( 'gam_bad_edit', 'op must be set, insert, replace, remove, move or copy.' );
		}
		$spot = self::locate( $page, isset( $edit['path'] ) && is_scalar( $edit['path'] ) ? (string) $edit['path'] : '' );
		if ( is_wp_error( $spot ) ) {
			return $spot;
		}
		if ( 'set' === $op ) {
			if ( empty( $edit['attrs'] ) || ! is_array( $edit['attrs'] ) || isset( $edit['attrs'][0] ) ) {
				return self::bad( 'gam_missing_fields', 'attrs must be an object with the settings to change.' );
			}
			$spot['node']->attrs = self::merge( $spot['node']->attrs, $edit['attrs'] );
			$spot['node']->dirty = true;
			return null;
		}
		if ( 'replace' === $op ) {
			$nodes = self::piece( $edit );
			if ( is_wp_error( $nodes ) ) {
				return $nodes;
			}
			array_splice( $spot['parent']->children, $spot['position'], 1, $nodes );
			return null;
		}
		if ( 'copy' === $op ) {
			if ( ! isset( $edit['parent'] ) ) {
				$up             = strrpos( (string) $edit['path'], '.' );
				$edit['parent'] = false === $up ? '' : substr( (string) $edit['path'], 0, $up );
				$edit['index']  = $edit['index'] ?? (int) substr( (string) $edit['path'], false === $up ? 0 : $up + 1 ) + 1;
			}
			return self::insert( $page, $edit, unserialize( serialize( array( $spot['node'] ) ) ) ); // phpcs:ignore -- a deep copy of our own objects.
		}
		$moving = 'move' === $op && isset( $edit['parent'] ) && '' !== (string) $edit['parent'] ? self::locate( $page, (string) $edit['parent'] ) : null;
		if ( is_wp_error( $moving ) ) {
			return $moving;
		}
		if ( $moving && in_array( $moving['node'], self::flat( array( $spot['node'] ) ), true ) ) {
			return self::bad( 'gam_bad_edit', 'A block cannot be moved into itself.' );
		}
		$parent = $moving ? $moving['node'] : $page;
		$gap    = self::gap( $page, $parent );
		self::take( $spot['parent'], $spot['node'] );
		if ( 'remove' === $op ) {
			return null;
		}
		$blocks = self::blocks( $parent->children );
		$index  = isset( $edit['index'] ) ? (int) $edit['index'] : count( $blocks );
		if ( $index < 0 || $index > count( $blocks ) ) {
			return self::bad( 'gam_bad_path', 'index must be between 0 and ' . count( $blocks ) . '.' );
		}
		self::place( $parent, $index, array( $spot['node'] ), $gap );
		return null;
	}

	/**
	 * Turn a request into the layout to store.
	 *
	 * @param string $old the current layout, or ''
	 * @return array|WP_Error content and notes
	 */
	private static function plan( $p, $old ) {
		$before = self::parse( $old );
		if ( is_wp_error( $before ) ) {
			return self::bad( 'gam_bad_blocks', 'The stored layout is damaged, so it cannot be edited here: ' . $before->get_error_message(), 409 );
		}
		$before = self::wrap( $before );
		$known  = self::problems( $before->children );
		$has    = isset( $p['content'] );
		if ( $has === isset( $p['edits'] ) ) {
			return self::bad( 'gam_missing_fields', 'Send content (the whole layout as block markup) or edits (a list of changes).' );
		}
		if ( $has ) {
			$nodes = self::piece( $p, true );
			if ( is_wp_error( $nodes ) ) {
				return $nodes;
			}
			$page = self::wrap( self::parse( trim( $p['content'] ) ) );

			$page->children = $nodes;
		} else {
			$page = $before;
			if ( ! is_array( $p['edits'] ) || ! $p['edits'] || count( $p['edits'] ) > 200 ) {
				return self::bad( 'gam_bad_edit', 'edits must be a list of 1 to 200 changes.' );
			}
			foreach ( array_values( $p['edits'] ) as $i => $edit ) {
				$error = self::edit( $page, $edit );
				if ( $error ) {
					return new WP_Error( $error->get_error_code(), 'edits[' . $i . ']: ' . $error->get_error_message(), $error->get_error_data() );
				}
			}
		}

		$new = array_diff( self::problems( $page->children ), $known );
		if ( $new ) {
			return self::bad( 'gam_bad_layout', implode( ' ', array_slice( $new, 0, 5 ) ), 422 );
		}
		if ( ! self::blocks( $page->children ) ) {
			return self::bad( 'gam_bad_layout', 'This would leave the page without any sections.', 422 );
		}
		$registered = array_flip( self::module_names() );
		$notes      = array();
		$context    = GAM_Builders::context();
		foreach ( self::strings( $old ) as $piece ) {
			GAM_Builders::learn( $context, reset( $piece ), GAM_Builders::place( key( $piece ) ) );
		}
		foreach ( self::flat( array( $page ) ) as $n ) {
			if ( null === $n->name ) {
				$r = '' === trim( $n->text ) ? $n->text : GAM_Builders::clean_strings( $n->text, $context, 'text' );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				$n->text = $r;
				continue;
			}
			if ( ! empty( $n->fresh ) && 0 === strpos( $n->name, 'divi/' ) && ! in_array( $n->name, array( 'divi/placeholder', 'divi/global-layout' ), true ) && empty( $n->attrs->builderVersion ) && self::version() ) {
				$n->attrs->builderVersion = self::version(); // Without it, Divi takes the block for an old one and converts it.
				$n->dirty                 = true;
			}
			$count = $context['normalized'];
			$clean = GAM_Builders::clean_strings( $n->attrs, $context, $n->name );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			if ( $context['normalized'] > $count ) {
				$n->attrs = $clean;
				$n->dirty = true;
			}
			if ( $registered && ! empty( $n->fresh ) && 0 === strpos( $n->name, 'divi/' ) && ! isset( $registered[ $n->name ] ) && ! in_array( $n->name, array( 'divi/placeholder', 'divi/global-layout', 'divi/global-slot' ), true ) ) {
				$notes[ $n->name ] = 'Divi does not list a module named ' . $n->name . '. If the name is wrong, nothing will show.';
			}
		}
		if ( $context['normalized'] ) {
			$notes[] = $context['normalized'] . ' text value(s) were stored in WordPress\'s own spelling of the same markup.';
		}
		$content = self::serialize( array( $page ) );
		if ( strlen( $content ) > self::MAX_BYTES ) {
			return self::bad( 'gam_too_large', 'The layout is too large.', 413 );
		}
		return array(
			'content' => $content,
			'notes'   => array_values( $notes ),
		);
	}

	public static function write( $p, $dry ) {
		$error = self::need_divi();
		$post  = $error ? $error : self::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$stale = GAM_Content::check_unmodified( $post, $p );
		if ( $stale ) {
			return $stale;
		}
		$old = $post->post_content;
		if ( '' !== trim( $old ) && ! self::is_layout( $old ) ) {
			$builder = GAM_Builders::of( $post );
			if ( isset( GAM_Builders::NAMES[ $builder ] ) ) {
				return self::bad( 'gam_not_divi', 'divi' === $builder ? 'This page still uses the Divi 4 format. Open and save it once in Divi 5 to convert it.' : 'This page was made with ' . GAM_Builders::NAMES[ $builder ] . ', not Divi.', 409 );
			}
			if ( empty( $p['convert'] ) || ! isset( $p['content'] ) ) {
				return self::bad( 'gam_not_divi', 'This page is not a Divi page yet, and its current content would be replaced. Send the new layout as content, with convert: true.', 409 );
			}
			$old = '';
		}
		$locked = $dry ? null : GAM_Builders::locked( $post->ID );
		if ( $locked ) {
			return $locked;
		}
		$plan = self::plan( $p, $old );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$out = array(
			'id'    => $post->ID,
			'notes' => $plan['notes'],
		);
		if ( $dry || $plan['content'] === $post->post_content ) {
			return $out + array( 'changed' => $plan['content'] !== $post->post_content );
		}
		$change = GAM_Changes::begin( 'divi.update', 'post', $post->ID, 'Divi layout of "' . $post->post_title . '"' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		self::flag( $post->ID, $post->post_type );
		$r = self::store( $post->ID, $plan['content'] );
		if ( is_wp_error( $r ) ) {
			$back = GAM_State::restore( 'post', $post->ID, json_decode( GAM_Changes::get( $change )['before_state'], true ) );
			GAM_Changes::fail( $change, true === $back ? 'failed' : 'broken', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		$link = in_array( $post->post_type, self::LAYOUTS, true ) ? '' : get_permalink( $post->ID );
		GAM_Cache::purge( $link ? array( $link ) : array() );
		return $out + array(
			'changed'   => true,
			'outline'   => self::read( array( 'id' => $post->ID, 'outline_only' => true ) )['outline'],
			'link'      => $link,
			'change_id' => $change,
		);
	}

	/** Mark a post as a Divi layout, the way Divi does. */
	private static function flag( $id, $type ) {
		update_post_meta( $id, '_et_pb_use_builder', 'on' );
		if ( self::active() ) {
			update_post_meta( $id, '_et_pb_use_divi_5', 'on' );
		}
		if ( 'page' === $type && '' === (string) get_post_meta( $id, '_et_pb_page_layout', true ) ) {
			update_post_meta( $id, '_et_pb_page_layout', 'et_full_width_page' );
		}
	}

	/** Save, and make sure that no filter (Divi has its own) changed the layout on the way. */
	private static function store( $id, $content ) {
		$r = GAM_Content::save( array(
			'ID'           => $id,
			'post_content' => $content,
		) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		clean_post_cache( $id );
		$stored = get_post( $id )->post_content;
		if ( $stored !== $content && ( self::classic() ? GAM_Shortcodes::texts( $stored ) !== GAM_Shortcodes::texts( $content ) : self::strings( $stored ) !== self::strings( $content ) ) ) {
			return self::bad( 'gam_save_failed', 'Divi or another plugin changed the layout while it was being saved, so the page was put back as it was. Scripts, embeds or unusual HTML in the layout are the usual cause.', 422 );
		}
		self::clear_cache( $id );
		return true;
	}

	/** Make Divi rebuild its CSS: for one page, or for the whole site when a shared layout or global data changed. */
	public static function clear_cache( $id = 0 ) {
		if ( self::need_theme_builder() ) {
			return;
		}
		if ( $id ) {
			foreach ( array( '_et_dynamic_cached_shortcodes', '_et_dynamic_cached_attributes', '_et_builder_module_features_cache' ) as $key ) {
				delete_post_meta( $id, $key );
			}
		}
		if ( is_callable( array( 'ET_Core_PageResource', 'remove_static_resources' ) ) ) {
			try {
				ET_Core_PageResource::remove_static_resources( $id && ! in_array( get_post_type( $id ), self::LAYOUTS, true ) ? $id : 'all', 'all' );
			} catch ( \Throwable $e ) {
				GAM_Log::add( 'divi.cache', 'error', $e->getMessage(), $id );
			}
		}
	}

	private static function module_names() {
		return array_values( array_filter( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ), function ( $name ) {
			return 0 === strpos( $name, 'divi/' );
		} ) );
	}

	/** Settings per module in the layouts of this site. Modules don't register all of theirs, such as css. */
	private static function settings_in_use() {
		global $wpdb;
		$out   = array();
		$types = array_merge( array_keys( GAM_Content::types() ), self::LAYOUTS );
		$ids   = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB
			"SELECT ID FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND post_content LIKE %s AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY post_modified_gmt DESC LIMIT 200', // phpcs:ignore WordPress.DB
			array_merge( array( '%<!-- wp:divi/%' ), $types )
		) );
		foreach ( $ids as $id ) {
			$content = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB
			preg_match_all( self::TOKEN, (string) $content, $found, PREG_SET_ORDER );
			foreach ( $found as $m ) {
				$attrs = json_decode( trim( $m['attrs'] ?? '' ), true );
				$out[ $m['name'] ] = ( $out[ $m['name'] ] ?? array() ) + ( is_array( $attrs ) ? array_diff_key( $attrs, array( 'builderVersion' => 1 ) ) : array() );
			}
		}
		return $out;
	}

	/** Every module on this site, other plugins' included. */
	public static function modules() {
		$error = self::need_divi();
		if ( $error ) {
			return $error;
		}
		$items = array();
		$own   = self::module_names();
		$used  = self::settings_in_use();
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			$attrs = is_array( $type->attributes ) ? array_keys( $type->attributes ) : array();
			if ( in_array( $name, $own, true ) || in_array( 'module', $attrs, true ) ) {
				$items[] = array(
					'name'  => $name,
					'title' => (string) $type->title,
					'attrs' => array_values( array_unique( array_merge( $attrs, array_keys( $used[ $name ] ?? array() ) ) ) ),
				);
			}
		}
		return array(
			'divi'  => self::version(),
			'items' => $items,
			'note'  => $items ? 'attrs holds the settings a module registers, and any others that pages on this site use. To see their exact form, read a page that uses the module.' : 'Divi does not list its modules here. Read a page that uses the module you need.',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Theme Builder                                                       */
	/* ------------------------------------------------------------------ */

	/** The Theme Builder's own post, which holds the list of templates that are in use. */
	private static function builder_post() {
		$q = get_posts( array(
			'post_type'        => 'et_theme_builder',
			'post_status'      => 'publish',
			'numberposts'      => 1,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'fields'           => 'ids',
			'suppress_filters' => false,
			'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'key'     => '_et_library_theme_builder',
					'compare' => 'NOT EXISTS',
				),
			),
		) );
		return $q ? (int) $q[0] : 0;
	}

	private static function template_ids() {
		$master = self::builder_post();
		$ids    = $master ? array_map( 'intval', get_post_meta( $master, '_et_template', false ) ) : array();
		return array_values( array_filter( $ids, function ( $id ) {
			return 'et_template' === get_post_type( $id ) && 'publish' === get_post_status( $id );
		} ) );
	}

	private static function format_template( $id ) {
		$out = array(
			'id'           => $id,
			'title'        => get_the_title( $id ),
			'default'      => '1' === (string) get_post_meta( $id, '_et_default', true ),
			'enabled'      => '1' === (string) get_post_meta( $id, '_et_enabled', true ),
			'use_on'       => array_values( array_filter( get_post_meta( $id, '_et_use_on', false ), 'is_string' ) ),
			'exclude_from' => array_values( array_filter( get_post_meta( $id, '_et_exclude_from', false ), 'is_string' ) ),
		);
		foreach ( self::AREAS as $area ) {
			$out[ $area ] = array(
				'layout_id' => (int) get_post_meta( $id, "_et_{$area}_layout_id", true ),
				'enabled'   => '0' !== (string) get_post_meta( $id, "_et_{$area}_layout_enabled", true ),
			);
		}
		return $out;
	}

	public static function templates() {
		$error = self::need_theme_builder();
		return $error ? $error : array( 'items' => array_map( array( __CLASS__, 'format_template' ), self::template_ids() ) );
	}

	/** The same as plan(), for a new Divi 4 layout. */
	private static function classic_plan( $content ) {
		$plan = GAM_Layouts::plan( 'divi', array( 'content' => $content ), GAM_Shortcodes::blank( 'divi' ) );
		return is_wp_error( $plan ) ? $plan : array(
			'content' => GAM_Shortcodes::whole( $plan['root'] ),
			'notes'   => $plan['notes'],
		);
	}

	/** @return array|WP_Error meta to write and layouts to create */
	private static function prepare_template( $p, $id ) {
		$out  = array(
			'title'   => null,
			'meta'    => array(),
			'layouts' => array(),
			'notes'   => array(),
		);
		if ( isset( $p['title'] ) ) {
			$out['title'] = sanitize_text_field( (string) $p['title'] );
		}
		if ( ! $id && ! $out['title'] ) {
			return self::bad( 'gam_missing_fields', 'title is required.' );
		}
		$others  = array_diff( self::template_ids(), array( $id ) );
		$default = $id ? '1' === (string) get_post_meta( $id, '_et_default', true ) : ! empty( $p['default'] );
		if ( ! $id ) {
			foreach ( $others as $other ) {
				if ( $default && '1' === (string) get_post_meta( $other, '_et_default', true ) ) {
					return self::bad( 'gam_default_exists', 'There is already a default template (' . $other . '). Edit that one.', 409 );
				}
			}
			$out['meta']['_et_default'] = array( $default ? '1' : '0' );
			$out['meta']['_et_enabled'] = array( '1' );
		}
		if ( isset( $p['enabled'] ) ) {
			$out['meta']['_et_enabled'] = array( rest_sanitize_boolean( $p['enabled'] ) ? '1' : '0' );
		}
		foreach ( array(
			'use_on'       => '_et_use_on',
			'exclude_from' => '_et_exclude_from',
		) as $field => $key ) {
			if ( ! isset( $p[ $field ] ) ) {
				continue;
			}
			foreach ( (array) $p[ $field ] as $where ) {
				if ( ! is_string( $where ) || ! preg_match( '/^[a-z0-9_-]+(:[a-z0-9_-]+)*$/iD', $where ) ) {
					return self::bad( 'gam_bad_condition', $field . ' must be a list of Divi conditions, such as "singular:post_type:page:all", "singular:post_type:page:id:12", "homepage", "archive:all" or "404".' );
				}
				foreach ( 'use_on' === $field ? $others : array() as $other ) {
					if ( in_array( $where, get_post_meta( $other, '_et_use_on', false ), true ) ) {
						return self::bad( 'gam_condition_taken', '"' . $where . '" is already used by template ' . $other . ' ("' . get_the_title( $other ) . '").', 409 );
					}
				}
			}
			$out['meta'][ $key ] = array_values( array_unique( (array) $p[ $field ] ) );
		}
		if ( ! $id && ! $default && empty( $out['meta']['_et_use_on'] ) ) {
			return self::bad( 'gam_missing_fields', 'Say where the template applies with use_on, or send default: true for the whole site.' );
		}
		if ( $default && ! empty( $out['meta']['_et_use_on'] ) ) {
			return self::bad( 'gam_bad_condition', 'The default template applies everywhere, so it takes no use_on.' );
		}
		foreach ( self::AREAS as $area ) {
			$ask = isset( $p[ $area ] ) ? $p[ $area ] : array();
			if ( ! is_array( $ask ) ) {
				return self::bad( 'gam_bad_field', $area . ' must be an object with content, layout_id or enabled.' );
			}
			$current = $id ? (int) get_post_meta( $id, "_et_{$area}_layout_id", true ) : 0;
			if ( isset( $ask['content'] ) ) {
				if ( $current && empty( $ask['separate'] ) ) {
					return self::bad( 'gam_layout_exists', 'This template already has a ' . $area . '. Edit it with /content/' . $current . ( self::classic() ? '/layout' : '/divi' ) . ', or send separate: true to give this template its own new one.', 409 );
				}
				$plan = self::classic() ? self::classic_plan( $ask['content'] ) : self::plan( array( 'content' => $ask['content'] ), '' );
				if ( is_wp_error( $plan ) ) {
					return new WP_Error( $plan->get_error_code(), $area . ': ' . $plan->get_error_message(), $plan->get_error_data() );
				}
				$out['layouts'][ $area ] = $plan['content'];
				$out['notes']            = array_merge( $out['notes'], $plan['notes'] );
			} elseif ( isset( $ask['layout_id'] ) ) {
				$layout = get_post( absint( $ask['layout_id'] ) );
				if ( absint( $ask['layout_id'] ) && ( ! $layout || "et_{$area}_layout" !== $layout->post_type || 'publish' !== $layout->post_status ) ) {
					return self::bad( 'gam_bad_layout_id', 'layout_id must be an existing ' . $area . ' layout, or 0 for the theme\'s own ' . $area . '.' );
				}
				$out['meta'][ "_et_{$area}_layout_id" ] = array( (string) absint( $ask['layout_id'] ) );
			} elseif ( ! $id ) {
				// As in the Theme Builder, a new template starts with the header and footer of the default one.
				$from = array( 0, '1' );
				foreach ( $default || 'body' === $area ? array() : $others as $other ) {
					$t = self::format_template( $other );
					if ( $t['default'] && $t['enabled'] ) {
						$from = array( $t[ $area ]['layout_id'], $t[ $area ]['enabled'] ? '1' : '0' );
					}
				}
				$out['meta'][ "_et_{$area}_layout_id" ]      = array( (string) $from[0] );
				$out['meta'][ "_et_{$area}_layout_enabled" ] = array( $from[1] );
			}
			if ( isset( $ask['enabled'] ) || isset( $ask['content'] ) ) {
				$out['meta'][ "_et_{$area}_layout_enabled" ] = array( ! isset( $ask['enabled'] ) || rest_sanitize_boolean( $ask['enabled'] ) ? '1' : '0' );
			}
		}
		if ( $id && null === $out['title'] && ! $out['meta'] && ! $out['layouts'] ) {
			return self::bad( 'gam_missing_fields', 'Nothing to change. Send title, enabled, use_on, exclude_from, header, body or footer.' );
		}
		return $out;
	}

	public static function create_template( $p, $dry ) {
		return self::save_template( $p, 0, $dry );
	}

	public static function update_template( $p, $dry ) {
		return self::save_template( $p, (int) $p['id'], $dry );
	}

	private static function save_template( $p, $id, $dry ) {
		$error = self::need_theme_builder();
		if ( $error ) {
			return $error;
		}
		if ( ! post_type_exists( 'et_template' ) || ! post_type_exists( 'et_theme_builder' ) ) {
			return self::bad( 'gam_no_divi', 'Divi\'s Theme Builder is not available on this site.', 409 );
		}
		if ( $id && ! in_array( $id, self::template_ids(), true ) ) {
			return self::bad( 'gam_not_found', 'There is no such template. GET /divi/templates lists them.', 404 );
		}
		$plan = self::prepare_template( $p, $id );
		if ( is_wp_error( $plan ) || $dry ) {
			return is_wp_error( $plan ) ? $plan : array(
				'new_layouts' => array_keys( $plan['layouts'] ),
				'notes'       => $plan['notes'],
			);
		}
		$title = null === $plan['title'] ? get_the_title( $id ) : $plan['title'];

		$change = $id ? GAM_Changes::begin( 'divi.template.update', 'divi_template', $id, 'Divi template "' . $title . '"' ) : 0;
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$made = array();
		$stop = function ( $error ) use ( &$made, $change ) {
			foreach ( $made as $post_id ) {
				wp_trash_post( $post_id );
			}
			if ( $change ) {
				GAM_Changes::fail( $change, 'failed', $error->get_error_message() );
			}
			return $error;
		};
		foreach ( $plan['layouts'] as $area => $content ) {
			$layout = GAM_Content::save( array(
				'post_type'   => "et_{$area}_layout",
				'post_status' => 'publish',
				'post_title'  => $title . ' ' . $area,
			) );
			if ( is_wp_error( $layout ) ) {
				return $stop( $layout );
			}
			$made[] = $layout;
			self::flag( $layout, "et_{$area}_layout" );
			$r = self::store( $layout, $content );
			if ( is_wp_error( $r ) ) {
				return $stop( $r );
			}
			$plan['meta'][ "_et_{$area}_layout_id" ] = array( (string) $layout );
		}
		if ( ! $id ) {
			$id = GAM_Content::save( array(
				'post_type'   => 'et_template',
				'post_status' => 'publish',
				'post_title'  => $title,
			) );
			if ( is_wp_error( $id ) ) {
				return $stop( $id );
			}
		} elseif ( null !== $plan['title'] ) {
			GAM_Content::save( array(
				'ID'         => $id,
				'post_title' => $title,
			) );
		}
		foreach ( $plan['meta'] as $key => $values ) {
			delete_post_meta( $id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $id, $key, $value );
			}
		}
		if ( $change ) {
			GAM_Changes::done( $change );
		} else {
			$r = self::link_template( $id );
			if ( is_wp_error( $r ) ) {
				$made[] = $id;
				return $stop( $r );
			}
			$change = GAM_Changes::created( 'divi.template.create', 'divi_template', $id, 'Divi template "' . $title . '"' );
			$change = is_wp_error( $change ) ? 0 : $change;
		}
		self::clear_cache();
		GAM_Cache::purge();
		return self::format_template( $id ) + array(
			'notes'     => $plan['notes'],
			'change_id' => $change,
		);
	}

	private static function link_template( $id ) {
		$master = self::builder_post();
		if ( ! $master ) {
			$master = GAM_Content::save( array(
				'post_type'   => 'et_theme_builder',
				'post_status' => 'publish',
				'post_title'  => 'Theme Builder',
			) );
		}
		if ( ! is_wp_error( $master ) && ! in_array( (string) $id, array_map( 'strval', get_post_meta( $master, '_et_template', false ) ), true ) ) {
			add_post_meta( $master, '_et_template', $id );
		}
		return $master;
	}

	public static function trash_template( $p, $dry ) {
		$id = (int) $p['id'];
		if ( self::need_theme_builder() || ! in_array( $id, self::template_ids(), true ) ) {
			return self::bad( 'gam_not_found', 'There is no such template.', 404 );
		}
		if ( $dry ) {
			return array( 'id' => $id );
		}
		$change = GAM_Changes::begin( 'divi.template.trash', 'divi_template', $id, 'Divi template "' . get_the_title( $id ) . '" (its layouts are kept)' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = self::restore_template( $id, null );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		return array(
			'id'        => $id,
			'trashed'   => true,
			'change_id' => $change,
		);
	}

	public static function capture_template( $id ) {
		return in_array( $id, self::template_ids(), true ) ? GAM_State::capture( 'post', $id ) : null;
	}

	/** null takes the template out of the Theme Builder. */
	public static function restore_template( $id, $state ) {
		if ( null === $state ) {
			$master = self::builder_post();
			if ( $master ) {
				delete_post_meta( $master, '_et_template', $id );
			}
			$r = 'trash' === get_post_status( $id ) || ! EMPTY_TRASH_DAYS || wp_trash_post( $id ); // Unlinked is enough when there is no trash.
		} else {
			$r = GAM_State::restore( 'post', $id, $state );
			$r = is_wp_error( $r ) ? $r : self::link_template( $id );
		}
		self::clear_cache();
		GAM_Cache::purge();
		return is_wp_error( $r ) ? $r : ( $r ? true : self::bad( 'gam_undo_failed', 'The template could not be moved to the trash.', 500 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Global colours, variables, fonts and presets                        */
	/* ------------------------------------------------------------------ */

	/** Divi's own list of the colours or fonts that are kept as theme settings: id => option name. */
	private static function theme_options( $which ) {
		$property = 'fonts' === $which ? 'customizer_fonts' : 'customizer_colors';
		$out      = array();
		if ( class_exists( self::DATA ) && property_exists( self::DATA, $property ) ) {
			foreach ( (array) get_class_vars( self::DATA )[ $property ] as $id => $row ) {
				if ( is_array( $row ) && ! empty( $row['option_name'] ) ) {
					$out[ $id ] = array( $row['option_name'], $row['default'] ?? '' );
				}
			}
		}
		return $out;
	}

	/** One part of the global data exactly as stored: colors, variables, presets, or theme (colours and fonts). */
	public static function capture_design( $part ) {
		if ( 'colors' === $part ) {
			return array( 'value' => self::plain( maybe_unserialize( et_get_option( 'et_global_data', array() ) ) ) );
		}
		if ( 'theme' === $part ) {
			$out = array();
			foreach ( array_merge( self::theme_options( 'colors' ), self::theme_options( 'fonts' ) ) as $row ) {
				$out[ $row[0] ] = et_get_option( $row[0], $row[1] );
			}
			return array( 'value' => $out );
		}
		$name = 'presets' === $part ? 'builder_global_presets_d5' : 'global_variables';
		return array( 'value' => self::plain( maybe_unserialize( et_get_option( $name, array(), '', true, false, '', '', true ) ) ) );
	}

	public static function restore_design( $part, $state ) {
		if ( ! self::active() ) {
			return self::need_divi();
		}
		$value = is_array( $state['value'] ?? null ) ? $state['value'] : array();
		if ( 'colors' === $part ) {
			et_update_option( 'et_global_data', is_string( et_get_option( 'et_global_data' ) ) ? maybe_serialize( $value ) : $value );
		} elseif ( 'theme' === $part ) {
			foreach ( $value as $option => $v ) {
				et_update_option( $option, $v );
			}
		} else {
			et_update_option( 'presets' === $part ? 'builder_global_presets_d5' : 'global_variables', $value, false, '', '', true );
		}
		self::clear_cache();
		GAM_Cache::purge();
		$now = self::capture_design( $part )['value'];
		return $now == $value ? true : self::bad( 'gam_save_failed', 'Divi did not store the change as sent.', 500 ); // phpcs:ignore Universal.Operators.StrictComparisons -- numbers may come back as text.
	}

	public static function read_design( $p ) {
		$error = self::need_divi();
		if ( $error ) {
			return $error;
		}
		$theme  = self::capture_design( 'theme' )['value'];
		$values = function ( $which ) use ( $theme ) {
			$out = array();
			foreach ( self::theme_options( $which ) as $id => $row ) {
				$out[ $id ] = $theme[ $row[0] ];
			}
			return $out ? $out : new stdClass();
		};
		$out = array(
			'colors'       => self::capture_design( 'colors' )['value']['global_colors'] ?? array(),
			'variables'    => self::capture_design( 'variables' )['value'],
			'theme_colors' => $values( 'colors' ),
			'theme_fonts'  => $values( 'fonts' ),
		);
		$presets = self::capture_design( 'presets' )['value'];
		if ( empty( $p['full'] ) ) { // Presets can be very large. List them, unless asked for all of it.
			foreach ( $presets as $kind => $groups ) {
				foreach ( is_array( $groups ) ? $groups : array() as $name => $group ) {
					foreach ( is_array( $group ) && ! empty( $group['items'] ) ? $group['items'] : array() as $id => $item ) {
						$presets[ $kind ][ $name ]['items'][ $id ] = array( 'name' => $item['name'] ?? '' );
					}
				}
			}
		}
		$out['presets'] = $presets;
		foreach ( $out as $key => $value ) {
			$out[ $key ] = $value ? $value : new stdClass();
		}
		return $out;
	}

	private static function color_ok( $value ) {
		return is_string( $value ) && ( preg_match( '/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/iD', $value ) || preg_match( '/^(?:rgb|hsl)a?\([0-9.,%\/ ]+\)$/iD', $value ) || self::reference_ok( $value ) );
	}

	/** Divi writes a reference to another colour or variable as $variable({...})$. */
	private static function reference_ok( $value ) {
		return is_string( $value ) && preg_match( '/^\$variable\((\{.*\})\)\$$/sD', $value, $m ) && is_array( json_decode( $m[1], true ) ) && false === strpos( $value, '<' );
	}

	public static function update_design( $p, $dry ) {
		$error = self::need_divi();
		if ( $error ) {
			return $error;
		}
		$new   = array();
		$old   = array();
		$stamp = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		foreach ( array( 'colors', 'variables', 'presets', 'theme_colors', 'theme_fonts' ) as $field ) {
			if ( ! isset( $p[ $field ] ) ) {
				continue;
			}
			if ( ! is_array( $p[ $field ] ) || ! $p[ $field ] ) {
				return self::bad( 'gam_bad_field', $field . ' must be an object.' );
			}
			$part = 0 === strpos( $field, 'theme_' ) ? 'theme' : $field;

			$old[ $part ] = $old[ $part ] ?? self::capture_design( $part )['value'];
			$value        = self::$field( $new[ $part ] ?? $old[ $part ], $p[ $field ], $stamp );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			$new[ $part ] = $value;
		}
		if ( ! $new ) {
			return self::bad( 'gam_missing_fields', 'Send colors, variables, theme_colors, theme_fonts or presets.' );
		}
		$context = GAM_Builders::context( $old, 'design' );
		$new     = GAM_Builders::clean_strings( $new, $context, 'design' );
		if ( is_wp_error( $new ) || $dry ) {
			return is_wp_error( $new ) ? $new : array( 'changes' => array_keys( $new ) );
		}
		$ids = array();
		foreach ( $new as $part => $value ) {
			$change = GAM_Changes::begin( 'divi.design', 'divi_design', $part, 'Divi global ' . ( 'theme' === $part ? 'theme colors and fonts' : $part ) );
			if ( is_wp_error( $change ) ) {
				return $change;
			}
			$r = self::restore_design( $part, array( 'value' => $value ) );
			if ( is_wp_error( $r ) ) {
				$back = self::restore_design( $part, array( 'value' => $old[ $part ] ) );
				GAM_Changes::fail( $change, true === $back ? 'failed' : 'broken', $r->get_error_message() );
				return $r;
			}
			GAM_Changes::done( $change );
			$ids[ $part ] = $change;
		}
		return self::read_design( array() ) + array(
			'change_id'  => end( $ids ),
			'change_ids' => $ids,
		);
	}

	/** Add or change items by id. null hides an item from the editor; pages that use it keep working. */
	private static function items( $items, $sent, $prefix, $hidden, $check, $stamp ) {
		$items = is_array( $items ) ? $items : array();
		$order = array_reduce( $items, function ( $max, $item ) {
			return max( $max, (int) ( $item['order'] ?? 0 ) );
		}, 0 );
		foreach ( $sent as $id => $row ) {
			if ( ! preg_match( '/^' . $prefix . '[a-z0-9_-]+$/D', (string) $id ) ) {
				return self::bad( 'gam_bad_id', 'The id "' . $id . '" must start with ' . $prefix . ' followed by small letters, digits, - or _.' );
			}
			if ( null === $row ) {
				if ( ! isset( $items[ $id ] ) ) {
					return self::bad( 'gam_not_found', 'There is no "' . $id . '".', 404 );
				}
				$row = array( 'status' => $hidden );
			} else {
				$row   = is_array( $row ) ? array_intersect_key( $row, array_flip( array( 'label', 'color', 'value' ) ) ) : array();
				$error = $check( $row, isset( $items[ $id ] ) );
				if ( $error ) {
					return self::bad( 'gam_bad_value', $id . ': ' . $error );
				}
				if ( isset( $row['label'] ) ) {
					$row['label'] = sanitize_text_field( (string) $row['label'] );
				}
				$row['status'] = 'active';
			}
			$row['lastUpdated'] = $stamp;
			$items[ $id ]       = array_merge( isset( $items[ $id ] ) ? $items[ $id ] : array( 'order' => (string) ++$order ), $row );
		}
		return $items;
	}

	private static function colors( $data, $sent, $stamp ) {
		foreach ( array_keys( self::theme_options( 'colors' ) ) as $id ) {
			if ( isset( $sent[ $id ] ) ) {
				return self::bad( 'gam_bad_id', '"' . $id . '" is a theme setting. Send it in theme_colors.' );
			}
		}
		$items = self::items( $data['global_colors'] ?? array(), $sent, 'gcid-', 'inactive', function ( $row, $exists ) {
			return ( isset( $row['color'] ) ? self::color_ok( $row['color'] ) : $exists ) ? '' : 'color must be a color such as #1a2b3c or rgba(0,0,0,0.5).';
		}, $stamp );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$data                  = is_array( $data ) ? $data : array();
		$data['global_colors'] = $items;
		return $data;
	}

	private static function variables( $data, $sent, $stamp ) {
		$data = is_array( $data ) ? $data : array();
		foreach ( $sent as $type => $items ) {
			if ( ! in_array( $type, self::VARIABLE_TYPES, true ) || ! is_array( $items ) ) {
				return self::bad( 'gam_bad_field', 'variables must be grouped by type: ' . implode( ', ', self::VARIABLE_TYPES ) . '.' );
			}
			$items = self::items( $data[ $type ] ?? array(), $items, 'gvid-', 'archived', function ( $row, $exists ) {
				return ( isset( $row['value'] ) ? is_scalar( $row['value'] ) && '' !== (string) $row['value'] : $exists ) ? '' : 'value must be text.';
			}, $stamp );
			if ( is_wp_error( $items ) ) {
				return $items;
			}
			foreach ( $items as $id => $item ) {
				$items[ $id ] = array_merge( array(
					'id'   => $id,
					'type' => $type,
				), $item );
			}
			$data[ $type ] = $items;
		}
		return $data;
	}

	private static function theme_colors( $data, $sent ) {
		$known = self::theme_options( 'colors' );
		foreach ( $sent as $id => $value ) {
			if ( ! isset( $known[ $id ] ) || ! self::color_ok( $value ) ) {
				return self::bad( 'gam_bad_value', 'theme_colors: "' . $id . '" is not a known id with a valid color. Known: ' . implode( ', ', array_keys( $known ) ) . '.' );
			}
			$data[ $known[ $id ][0] ] = $value;
		}
		return $data;
	}

	private static function theme_fonts( $data, $sent ) {
		$known = self::theme_options( 'fonts' );
		foreach ( $sent as $id => $value ) {
			if ( ! isset( $known[ $id ] ) || ! is_string( $value ) || ! preg_match( '/^[A-Za-z0-9 _-]{1,80}$/D', $value ) ) {
				return self::bad( 'gam_bad_value', 'theme_fonts: "' . $id . '" is not a known id with a font name such as "Open Sans". Known: ' . implode( ', ', array_keys( $known ) ) . '.' );
			}
			$data[ $known[ $id ][0] ] = $value;
		}
		return $data;
	}

	private static function presets( $data, $sent ) {
		$data = is_array( $data ) ? $data : array();
		foreach ( $sent as $kind => $groups ) {
			if ( ! in_array( $kind, array( 'module', 'group' ), true ) || ! is_array( $groups ) ) {
				return self::bad( 'gam_bad_field', 'presets must be grouped under module or group.' );
			}
			foreach ( $groups as $name => $group ) {
				if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#D', (string) $name ) || ! is_array( $group ) ) {
					return self::bad( 'gam_bad_field', 'presets.' . $kind . ': "' . $name . '" must be a name such as divi/button.' );
				}
				$old   = $data[ $kind ][ $name ] ?? array();
				$old   = array(
					'default' => (string) ( $old['default'] ?? '' ),
					'items'   => is_array( $old['items'] ?? null ) ? $old['items'] : array(),
				) + $old;
				$where = 'presets.' . $kind . '.' . $name;
				foreach ( isset( $group['items'] ) && is_array( $group['items'] ) ? $group['items'] : array() as $id => $item ) {
					if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', (string) $id ) ) {
						return self::bad( 'gam_bad_id', $where . ': "' . $id . '" is not a usable id.' );
					}
					$had = $old['items'][ $id ] ?? null;
					if ( null === $item ) {
						if ( ! $had || $id === $old['default'] ) {
							return self::bad( 'gam_bad_id', $where . ': "' . $id . '" ' . ( $had ? 'is the default preset, so it cannot be removed.' : 'does not exist.' ) );
						}
						unset( $old['items'][ $id ] );
						continue;
					}
					$item = is_array( $item ) ? array_intersect_key( $item, array_flip( self::PRESET_FIELDS ) ) : array();
					foreach ( array( 'attrs', 'styleAttrs', 'renderAttrs', 'groupPresets' ) as $f ) {
						if ( isset( $item[ $f ] ) && ( ! is_array( $item[ $f ] ) || isset( $item[ $f ][0] ) ) ) {
							return self::bad( 'gam_bad_field', $where . '.' . $id . ': ' . $f . ' must be an object.' );
						}
					}
					if ( ! $had && ( empty( $item['name'] ) || empty( $item['attrs'] ) || ( 'group' === $kind && ( empty( $item['groupId'] ) || empty( $item['groupName'] ) ) ) ) ) {
						return self::bad( 'gam_missing_fields', $where . '.' . $id . ': a new preset needs a name and attrs' . ( 'group' === $kind ? ', groupId and groupName (copy them from an existing preset of this group)' : '' ) . '.' );
					}
					if ( isset( $item['attrs'] ) ) {
						$item += array( // Divi keeps the same settings in all three.
							'styleAttrs'  => $item['attrs'],
							'renderAttrs' => $item['attrs'],
						);
					}
					$now = (int) round( microtime( true ) * 1000 );

					$old['items'][ $id ] = array_merge(
						$had ? $had : array(
							'id'         => (string) $id,
							'type'       => $kind,
							'moduleName' => $name,
							'created'    => $now,
							'version'    => self::version(),
						),
						$item,
						array( 'updated' => $now )
					);
				}
				if ( isset( $group['default'] ) ) {
					if ( ! is_string( $group['default'] ) || ! isset( $old['items'][ $group['default'] ] ) ) {
						return self::bad( 'gam_bad_id', $where . ': default must be the id of a preset in this group.' );
					}
					$old['default'] = $group['default'];
				}
				$data[ $kind ][ $name ] = $old;
			}
		}
		return $data;
	}
}
