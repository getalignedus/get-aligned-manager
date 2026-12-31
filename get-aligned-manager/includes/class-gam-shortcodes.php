<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Layouts written as shortcodes in post_content: Divi 4, WPBakery and Avada.
 *
 * Text is hidden in these in several ways (packed as base64, percent codes, backticks), so everything new
 * is unpacked before it is checked for scripts.
 */
class GAM_Shortcodes {

	const PREFIX = array(
		'divi'     => 'et_pb_',
		'wpbakery' => 'vc_',
		'avada'    => 'fusion_',
	);

	// What may stand directly inside what. "" is the page. "*" is any element that is not listed here.
	const INSIDE = array(
		'divi'     => array(
			''                   => array( 'et_pb_section' ),
			'et_pb_section'      => array( 'et_pb_row', 'et_pb_column', '*' ), // Narrowed by the kind of section.
			'et_pb_row'          => array( 'et_pb_column' ),
			'et_pb_row_inner'    => array( 'et_pb_column_inner' ),
			'et_pb_column'       => array( 'et_pb_row_inner', '*' ),
			'et_pb_column_inner' => array( '*' ),
		),
		'wpbakery' => array(
			''                => array( 'vc_section', 'vc_row' ),
			'vc_section'      => array( 'vc_row' ),
			'vc_row'          => array( 'vc_column' ),
			'vc_row_inner'    => array( 'vc_column_inner' ),
			'vc_column'       => array( 'vc_row_inner', '*' ),
			'vc_column_inner' => array( '*' ),
		),
		'avada'    => array(
			''                            => array( 'fusion_builder_container', '*' ),
			'fusion_builder_container'    => array( 'fusion_builder_row' ),
			'fusion_builder_row'          => array( 'fusion_builder_column' ),
			'fusion_builder_row_inner'    => array( 'fusion_builder_column_inner' ),
			'fusion_builder_column'       => array( 'fusion_builder_row_inner', '*' ),
			'fusion_builder_column_inner' => array( '*' ),
		),
	);

	const TOKEN = '/\[(\/?)([A-Za-z][\w-]*)(?![\w-])([^\]\/]*(?:\/(?!\])[^\]\/]*)*)(\/?)\]/';
	const ATTR  = '/([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))(?=\s|$)/';

	// WPBakery grids keep their query in a setting that only its own editor updates.
	const GRIDS = '/^vc_(?:basic|masonry|media|masonry_media)_grid$/';

	private static function bad( $code, $message, $status = 400 ) {
		return GAM_Layouts::bad( $code, $message, $status );
	}

	public static function active( $family ) {
		if ( 'divi' === $family ) {
			return GAM_Divi::classic();
		}
		return defined( 'wpbakery' === $family ? 'WPB_VC_VERSION' : 'FUSION_BUILDER_VERSION' );
	}

	/** Whose shortcodes are in this text? */
	public static function family( $content ) {
		return preg_match( '/\[(et_pb_|vc_|fusion_)[a-z]/', (string) $content, $m ) ? array_search( $m[1], self::PREFIX, true ) : '';
	}

	/* ------------------------------------------------------------------ */
	/* Text to tree and back                                               */
	/* ------------------------------------------------------------------ */

	private static function node( $family, $type, $text = '' ) {
		return (object) array(
			'family'   => $family,
			'type'     => $type,
			'text'     => $text, // The attributes as they were written, or the text between elements.
			'void'     => false, // [name /]
			'closed'   => false, // Has a [/name]. Without one, WordPress takes [name] for a complete element.
			'closer'   => '',
			'children' => array(),
			'fresh'    => false,
			'filled'   => false,
		);
	}

	public static function blank( $family ) {
		return self::node( $family, '' );
	}

	/** Elements made only to hold others. */
	private static function holds( $node ) {
		return isset( self::INSIDE[ $node->family ][ (string) $node->type ] ) || preg_match( '/^vc_(?:tta_section|tab|accordion_tab|tta_tabs|tta_accordion|tta_tour|tabs|accordion)$/', (string) $node->type );
	}

	/** @return object|WP_Error the parent, now with children */
	private static function parse( $content, $parent ) {
		$content = (string) $content;
		$prefix  = self::PREFIX[ $parent->family ];
		$stack   = array( $parent );
		$at      = 0;
		$add     = function ( $upto ) use ( &$stack, &$at, $content, $parent ) {
			if ( $upto > $at ) {
				end( $stack )->children[] = self::node( $parent->family, null, substr( $content, $at, $upto - $at ) );
			}
		};
		// An element that turns out to have no end stands on its own, and what followed it is beside it.
		$release = function () use ( &$stack ) {
			$open = array_pop( $stack );
			$top  = end( $stack );

			$top->children  = array_merge( $top->children, $open->children );
			$open->children = array();
		};
		if ( false === preg_match_all( self::TOKEN, $content, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return self::bad( 'gam_bad_shortcodes', 'This could not be read as shortcodes.' );
		}
		foreach ( $found as $m ) {
			$start = $m[0][1];
			$end   = $start + strlen( $m[0][0] );
			$name  = $m[2][0];
			$ours  = 0 === strpos( $name, $prefix );
			if ( $start && '[' === $content[ $start - 1 ] && ']' === substr( $content, $end, 1 ) ) {
				continue; // [[name]] is WordPress's way to show a shortcode as text.
			}
			if ( '' !== $m[1][0] ) {
				$open = array_keys( array_filter( $stack, function ( $n ) use ( $name ) {
					return $n->type === $name;
				} ) );
				$open = array_diff( $open, array( 0 ) );
				if ( ! $open ) {
					if ( $ours ) {
						return self::bad( 'gam_bad_shortcodes', '[/' . $name . '] has no beginning.' );
					}
					continue;
				}
				$add( $start );
				while ( count( $stack ) - 1 > end( $open ) ) {
					$release();
				}
				$node         = array_pop( $stack );
				$node->closed = true;
				$node->closer = $m[0][0];
				$at           = $end;
				continue;
			}
			if ( ! $ours && ! self::holds( end( $stack ) ) ) {
				continue; // Another plugin's shortcode inside a text. It is part of that text.
			}
			$add( $start );
			$at         = $end;
			$node       = self::node( $parent->family, $name, $m[3][0] );
			$node->void = '' !== $m[4][0];

			end( $stack )->children[] = $node;
			if ( ! $node->void ) {
				$stack[] = $node;
			}
		}
		$add( strlen( $content ) );
		while ( count( $stack ) > 1 ) {
			$release();
		}
		return $parent;
	}

	private static function serialize( $nodes ) {
		$out = '';
		foreach ( $nodes as $n ) {
			if ( null === $n->type ) {
				$out .= $n->text;
				continue;
			}
			$inside = self::serialize( $n->children );
			$void   = $n->void && '' === $inside && ! $n->filled;
			$out   .= '[' . $n->type . $n->text . ( $void ? '/' : '' ) . ']' . $inside;
			$out   .= $void || ( ! $n->closed && ! $n->void && ! $n->filled && '' === $inside ) ? '' : ( $n->closer ? $n->closer : '[/' . $n->type . ']' );
		}
		return $out;
	}

	public static function open( $family, $post ) {
		$root = self::parse( $post->post_content, self::blank( $family ) );
		return is_wp_error( $root ) ? self::bad( 'gam_bad_shortcodes', 'The stored layout is damaged: ' . $root->get_error_message(), 409 ) : $root;
	}

	public static function whole( $root ) {
		return self::serialize( $root->children );
	}

	/** Markup sent with a request. */
	public static function sent( $family, $data, $root ) {
		if ( ! is_string( $data ) || '' === trim( $data ) ) {
			return self::bad( 'gam_missing_fields', 'data (or content) must be the shortcodes of one or more elements, as text.' );
		}
		$new = self::parse( trim( $data ), self::blank( $family ) );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		foreach ( GAM_Layouts::flat( $new->children ) as $n ) {
			$n->fresh = true;
			if ( $n->type && ! $n->void && ! $n->closed && ( 'divi' === $family || self::holds( $n ) ) ) {
				return self::bad( 'gam_bad_shortcodes', '[' . $n->type . '] has no end.' );
			}
			if ( $n->type && preg_match( self::GRIDS, $n->type ) ) {
				return self::bad( 'gam_bad_edit', $n->type . ' can only be added in WPBakery itself, which keeps its query elsewhere.', 409 );
			}
		}
		return $new->children;
	}

	/* ------------------------------------------------------------------ */
	/* Attributes and their hidden forms                                   */
	/* ------------------------------------------------------------------ */

	/** name => array( value as stored, position, length ) */
	private static function raw_attrs( $node ) {
		$out = array();
		preg_match_all( self::ATTR, $node->text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $found as $m ) {
			$value = end( $m );
			$out[ strtolower( $m[1][0] ) ] = array( $value[0], $m[0][1], strlen( $m[0][0] ) );
		}
		return $out;
	}

	private static function decode( $family, $value ) {
		if ( 'divi' === $family ) {
			return str_replace( array( '%22', '%92', '%91', '%93', '%5c' ), array( '"', '\\', '[', ']', '\\' ), $value );
		}
		if ( 'avada' === $family ) {
			return str_replace( '&quot;', '"', $value );
		}
		if ( 0 === strpos( $value, '#E-8_' ) ) {
			$value = rawurldecode( (string) base64_decode( substr( $value, 5 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		return str_replace( array( '`{`', '`}`', '``' ), array( '[', ']', '"' ), $value );
	}

	/** @return string|WP_Error */
	private static function encode( $family, $name, $value, $was ) {
		if ( 'divi' === $family ) {
			$link = preg_match( '/(?:url|link|src)$/', $name );
			$out  = $link ? str_replace( array( '"', '[', ']', '\\' ), array( '%22', '%5B', '%5D', '%5C' ), $value ) : str_replace( array( '\\', '"', '[', ']' ), array( '%92', '%22', '%91', '%93' ), $value );
			$out  = 0 === strpos( $name, 'custom_css' ) ? preg_replace( '/\s*\R\s*/', ' ', $out ) : $out;
			if ( $link || 0 === strpos( $name, 'custom_css' ) ) {
				return $out;
			}
		} elseif ( 'avada' === $family ) {
			if ( preg_match( '/[\[\]]/', $value ) ) {
				return self::bad( 'gam_bad_edit', $name . ': square brackets in a setting can only be entered in Avada itself.' );
			}
			$out = str_replace( '"', '&quot;', $value );
		} elseif ( 0 === strpos( $was, '#E-8_' ) ) {
			return '#E-8_' . base64_encode( rawurlencode( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		} else {
			$out = str_replace( array( '"', '[', ']' ), array( '``', '`{`', '`}`' ), $value );
		}
		if ( self::decode( $family, $out ) !== $value ) {
			return self::bad( 'gam_bad_edit', $name . ': this value holds characters that ' . GAM_Builders::NAMES[ $family ] . ' would read as something else.' );
		}
		return $out;
	}

	private static function attrs( $node ) {
		return array_map( function ( $a ) use ( $node ) {
			return self::decode( $node->family, $a[0] );
		}, self::raw_attrs( $node ) );
	}

	/** @return WP_Error|null */
	private static function set_attr( $node, $name, $value ) {
		if ( ! preg_match( '/^[a-z_][a-z0-9_-]*$/iD', (string) $name ) || ( null !== $value && ! is_scalar( $value ) ) ) {
			return self::bad( 'gam_bad_edit', 'settings must be plain names with text values (null takes one away).' );
		}
		$name = strtolower( $name );
		$raw  = self::raw_attrs( $node );
		$was  = $raw[ $name ] ?? null;
		if ( null === $value ) {
			if ( $was ) {
				$node->text = rtrim( substr( $node->text, 0, $was[1] ) ) . substr( $node->text, $was[1] + $was[2] );
			}
			return null;
		}
		$value = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value;
		if ( $was && self::decode( $node->family, $was[0] ) === $value ) {
			return null;
		}
		$value = self::encode( $node->family, $name, $value, $was ? $was[0] : '' );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		if ( $was ) {
			$node->text = substr( $node->text, 0, $was[1] ) . $name . '="' . $value . '"' . substr( $node->text, $was[1] + $was[2] );
		} else {
			$end        = rtrim( $node->text );
			$node->text = $end . ' ' . $name . '="' . $value . '"' . substr( $node->text, strlen( $end ) );
		}
		return null;
	}

	/** Code elements keep their contents packed. */
	private static function packed( $node ) {
		if ( in_array( $node->type, array( 'vc_raw_html', 'vc_raw_js' ), true ) ) {
			return 'url';
		}
		$text = 'fusion_code' === $node->type ? trim( self::own_content( $node ) ) : '';
		return '' !== $text && base64_encode( (string) base64_decode( $text ) ) === $text ? 'plain' : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	private static function own_content( $node ) {
		return implode( '', array_map( function ( $n ) {
			return null === $n->type ? $n->text : '';
		}, $node->children ) );
	}

	/** The text in an element as a person would read it. */
	private static function content( $node ) {
		$text = self::own_content( $node );
		$how  = self::packed( $node );
		if ( ! $how ) {
			return $text;
		}
		$text = (string) base64_decode( wp_strip_all_tags( $text ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return 'url' === $how ? rawurldecode( $text ) : $text;
	}

	/** @return WP_Error|null */
	private static function set_content( $node, $value ) {
		$how = self::packed( $node );
		if ( $how ) {
			$value          = base64_encode( 'url' === $how ? rawurlencode( $value ) : $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$node->children = array( self::node( $node->family, null, $value ) );
		} else {
			$fresh = self::parse( $value, self::node( $node->family, $node->type ) );
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			$node->children = $fresh->children;
		}
		$node->filled = true;
		return null;
	}

	public static function describe( $node ) {
		$attrs = self::attrs( $node );
		$text  = '';
		foreach ( array( 'title', 'heading', 'button_text', 'text', 'name', 'h2', 'src', 'image' ) as $key ) {
			$text = '' === $text && ! empty( $attrs[ $key ] ) ? $attrs[ $key ] : $text;
		}
		$own = self::holds( $node ) ? '' : trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( self::content( $node ) ) ) );
		return array_filter( array(
			'type'      => $node->type,
			'label'     => (string) ( $attrs['admin_label'] ?? '' ),
			'css_id'    => (string) ( $attrs['module_id'] ?? ( $attrs['el_id'] ?? ( $attrs['id'] ?? '' ) ) ),
			'css_class' => (string) ( $attrs['module_class'] ?? ( $attrs['el_class'] ?? ( $attrs['class'] ?? '' ) ) ),
			'shared'    => (string) ( $attrs['global_module'] ?? '' ),
			'text'      => mb_substr( '' !== $text ? wp_strip_all_tags( $text ) : $own, 0, 100 ),
		) );
	}

	/** Everything about one element. */
	public static function settings( $node ) {
		$attrs = self::attrs( $node );
		return array(
			'settings' => $attrs ? $attrs : new stdClass(),
			'content'  => GAM_Layouts::elements( $node->children ) ? '' : self::content( $node ),
			'data'     => self::serialize( array( $node ) ),
		);
	}

	public static function own_text( $node ) {
		$out = array_values( self::attrs( $node ) );
		if ( self::packed( $node ) ) {
			$out[] = self::content( $node );
		} else {
			foreach ( $node->children as $child ) {
				if ( null === $child->type ) {
					$out[] = $child->text;
				}
			}
		}
		return $out;
	}

	public static function swap( $node, $find, $with ) {
		foreach ( self::attrs( $node ) as $name => $value ) {
			$error = false !== strpos( $value, $find ) ? self::set_attr( $node, $name, str_replace( $find, $with, $value ) ) : null;
			if ( $error ) {
				return $error;
			}
		}
		if ( self::packed( $node ) ) {
			return self::set_content( $node, str_replace( $find, $with, self::content( $node ) ) );
		}
		foreach ( $node->children as $child ) {
			$child->text = null === $child->type ? str_replace( $find, $with, $child->text ) : $child->text;
		}
		return null;
	}

	/** Why an element cannot be changed here, or ''. */
	public static function fixed( $node ) {
		$attrs = self::raw_attrs( $node );
		if ( ! empty( $attrs['global_module'][0] ) ) {
			return 'this is part of a shared (global) item. Divi shows the version from its library, so change that one: /content/' . (int) $attrs['global_module'][0] . '/layout.';
		}
		return preg_match( self::GRIDS, (string) $node->type ) ? $node->type . ' keeps its query in a place only WPBakery itself updates. Change it there.' : '';
	}

	/** @return WP_Error|null */
	public static function set( $node, $edit ) {
		if ( ! isset( $edit['settings'] ) && ! isset( $edit['content'] ) ) {
			return self::bad( 'gam_missing_fields', 'send settings, content or both.' );
		}
		if ( isset( $edit['settings'] ) && ( ! is_array( $edit['settings'] ) || isset( $edit['settings'][0] ) ) ) {
			return self::bad( 'gam_bad_edit', 'settings must be an object with the settings to change.' );
		}
		foreach ( $edit['settings'] ?? array() as $name => $value ) {
			$error = self::set_attr( $node, $name, $value );
			if ( $error ) {
				return $error;
			}
		}
		if ( ! isset( $edit['content'] ) ) {
			return null;
		}
		if ( ! is_string( $edit['content'] ) || self::holds( $node ) || GAM_Layouts::elements( $node->children ) ) {
			return self::bad( 'gam_bad_edit', 'content is only for elements that hold text. Change the elements inside this one, or use replace.' );
		}
		return self::set_content( $node, $edit['content'] );
	}

	public static function copy( $node, $root ) {
		foreach ( GAM_Layouts::flat( array( $node ) ) as $n ) {
			if ( preg_match( self::GRIDS, (string) $n->type ) ) {
				return self::bad( 'gam_bad_edit', $n->type . ' can only be copied in WPBakery itself.', 409 );
			}
		}
		return unserialize( serialize( $node ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/* ------------------------------------------------------------------ */
	/* Checks                                                              */
	/* ------------------------------------------------------------------ */

	/** Rules the builder's own editor keeps to, as sentences. */
	public static function problems( $family, $parent ) {
		$rules = self::INSIDE[ $family ];
		$type  = (string) $parent->type;
		$in    = '' === $type ? 'the page' : $type;
		$out   = array();
		$kind  = '';
		if ( 'et_pb_section' === $type ) {
			$attrs = self::attrs( $parent );
			$kind  = 'on' === ( $attrs['fullwidth'] ?? '' ) ? 'fullwidth' : ( 'on' === ( $attrs['specialty'] ?? '' ) ? 'specialty' : 'regular' );
		}
		foreach ( $parent->children as $n ) {
			if ( null === $n->type ) {
				// Editors leave paragraph tags between shortcodes.
				if ( isset( $rules[ $type ] ) && '' !== trim( preg_replace( '#</?p>|<br\s*/?>|&nbsp;#', '', $n->text ) ) ) {
					$out[] = 'There is loose text in ' . $in . '. Text belongs in an element.';
				}
				continue;
			}
			$known = isset( $rules[ $n->type ] );
			if ( $kind ) {
				$ok = 'fullwidth' === $kind ? ! $known : ( 'specialty' === $kind ? 'et_pb_column' : 'et_pb_row' ) === $n->type;
			} elseif ( isset( $rules[ $type ] ) ) {
				$ok = in_array( $n->type, $rules[ $type ], true ) || ( ! $known && in_array( '*', $rules[ $type ], true ) );
			} else {
				$ok = ! $known || 'wpbakery' === $family; // WPBakery's tabs and similar can hold rows.
			}
			if ( ! $ok ) {
				$out[] = $n->type . ' cannot be placed directly in ' . ( $kind ? 'a ' . $kind . ' section' : $in ) . '.';
			}
			$out = array_merge( $out, self::problems( $family, $n ) );
		}
		return array_unique( $out );
	}

	/** Other ways to read a value: percent codes, base64, packed links, and JSON inside those. */
	private static function views( $value ) {
		$out = array();
		$add = function ( $text ) use ( &$out, $value ) {
			if ( is_string( $text ) && '' !== $text && $text !== $value && preg_match( '#<\s*[a-z!/?]|script\s*:|data\s*:|\bon[a-z]+\s*[=|]#i', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) ) {
				$out[ $text ] = $text;
			}
		};
		$packed = array( $value );
		if ( preg_match_all( '/@ET-DC@([^@]+)@/', $value, $m ) ) { // Divi's dynamic content.
			$packed = array_merge( $packed, $m[1] );
		}
		foreach ( explode( '|', $value ) as $part ) { // url:https%3A%2F%2F...|title:...
			$packed[] = $part;
			$packed[] = false !== strpos( $part, ':' ) ? substr( $part, strpos( $part, ':' ) + 1 ) : '';
		}
		foreach ( array_unique( $packed ) as $part ) {
			$part   = (string) preg_replace( '/^#E-8_/', '', trim( wp_strip_all_tags( $part ) ) );
			$plain  = preg_match( '#^[A-Za-z0-9+/\s]{4,}={0,2}$#D', $part ) ? (string) base64_decode( $part ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$ways   = array( $part, rawurldecode( $part ), urldecode( $part ), $plain, rawurldecode( $plain ) );
			foreach ( array_unique( $ways ) as $text ) {
				$add( $text );
				$json = in_array( substr( $text, 0, 1 ), array( '[', '{' ), true ) ? json_decode( $text, true ) : null;
				if ( is_array( $json ) ) {
					array_walk_recursive( $json, $add );
				}
			}
		}
		return array_values( $out );
	}

	/** Every piece of text in a layout, also as it reads once unpacked. */
	public static function strings( $root ) {
		$out = array();
		foreach ( self::with_owners( $root ) as $n ) {
			$values = null === $n->type ? array( self::TEXT => $n->text ) : self::attrs( $n );
			$type   = null === $n->type ? $n->owner : $n->type;
			foreach ( $values as $name => $value ) {
				$out[] = array( $type => array( $name => array_merge( array( $value ), self::views( $value ) ) ) );
			}
			if ( $n->type && self::packed( $n ) ) {
				$value = self::content( $n );
				$out[] = array( $type => array( self::TEXT => array_merge( array( $value ), self::views( $value ) ) ) );
			}
		}
		return $out;
	}

	const TEXT = '(text)'; // Stands for the text in an element, next to the names of its settings.

	/** All nodes, with the type of the element that each text is in. */
	private static function with_owners( $root ) {
		$all = GAM_Layouts::flat( $root->children );
		foreach ( $all as $n ) {
			$n->owner = $n->owner ?? '';
			foreach ( $n->type ? $n->children : array() as $child ) {
				$child->owner = $n->type;
			}
		}
		return $all;
	}

	/** The same for text that may hold shortcodes. */
	public static function texts( $content ) {
		$family = self::family( $content );
		$root   = $family ? self::parse( $content, self::blank( $family ) ) : null;
		return $root && ! is_wp_error( $root ) ? self::strings( $root ) : array( array( '' => array( self::TEXT => array( $content ) ) ) );
	}

	/** Check a value and everything hidden in it. */
	private static function clean( $value, &$context, $at, $place ) {
		$clean = GAM_Builders::clean_strings( $value, $context, $at, $place );
		if ( is_wp_error( $clean ) || GAM_Builders::known( $context, $value, $place ) || GAM_Settings::get( 'allow_scripts' ) || GAM_HTML::safe_svg_address( $value ) ) {
			return $clean;
		}
		foreach ( self::views( $value ) as $view ) {
			$r = GAM_Builders::clean_strings( $view, $context, $at, $place );
			if ( is_wp_error( $r ) || $r !== $view ) {
				return is_wp_error( $r ) ? $r : self::bad( 'gam_unsafe_html', $at . ': write the markup in this value in a plainer way (quoted attributes, no odd characters).', 422 );
			}
		}
		return $clean;
	}

	/** @return array|WP_Error notes */
	public static function finish( $family, $root, &$context ) {
		$notes = array();
		foreach ( self::with_owners( $root ) as $n ) {
			if ( null === $n->type ) {
				$r = '' === trim( $n->text ) ? $n->text : self::clean( $n->text, $context, $n->owner ? $n->owner . ' text' : 'text', GAM_Builders::place( $n->owner, self::TEXT, 0 ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				$n->text = $r;
				continue;
			}
			foreach ( self::attrs( $n ) as $name => $value ) {
				$at    = $n->type . '.' . $name;
				$place = GAM_Builders::place( $n->type, $name, 0 );
				if ( preg_match( '/onclick|^on[a-z]+$/', $name ) && ! in_array( $value, array( '', 'true', 'false', 'yes', 'no', 'on', 'off' ), true ) && ! GAM_Builders::known( $context, $value, $place ) && ! GAM_Settings::get( 'allow_scripts' ) ) {
					return self::bad( 'gam_unsafe_html', $at . ': script code is not allowed.', 422 );
				}
				$r = self::clean( $value, $context, $at, $place );
				$r = is_wp_error( $r ) || $r === $value ? $r : self::set_attr( $n, $name, $r );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			}
			if ( $n->fresh && 'divi' === $family && ! isset( self::raw_attrs( $n )['_builder_version'] ) ) {
				self::set_attr( $n, '_builder_version', GAM_Divi::version() ); // Without it, Divi takes the element for an old one.
			}
			if ( $n->fresh && ! shortcode_exists( $n->type ) && self::listed( $family ) ) {
				$notes[ $n->type ] = $n->type . ' is not known on this site. If the name is wrong, it will not show.';
			}
		}
		// Read the result again: no value may have turned into an element, or cut one off.
		$again = self::parse( self::whole( $root ), self::blank( $family ) );
		if ( is_wp_error( $again ) || self::types( $again ) !== self::types( $root ) ) {
			return self::bad( 'gam_bad_layout', 'A text in this change would be read as a page builder element. Use insert or replace to add elements.', 422 );
		}
		if ( $context['normalized'] ) {
			$notes[] = $context['normalized'] . ' text value(s) were stored in WordPress\'s own spelling of the same markup.';
		}
		return array_values( $notes );
	}

	private static function types( $root ) {
		return implode( ' ', array_filter( wp_list_pluck( GAM_Layouts::flat( $root->children ), 'type' ) ) );
	}

	/** Does the builder register its shortcodes during API requests? Divi only does when a page is shown. */
	private static function listed( $family ) {
		return shortcode_exists( key( array_slice( self::INSIDE[ $family ], 1, 1 ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Saving                                                              */
	/* ------------------------------------------------------------------ */

	public static function close( $family, $root, $post ) {
		$content = self::whole( $root );
		$meta    = array();
		if ( 'divi' === $family ) {
			$meta['_et_pb_use_builder'] = 'on';
			if ( 'page' === $post->post_type && '' === (string) get_post_meta( $post->ID, '_et_pb_page_layout', true ) ) {
				$meta['_et_pb_page_layout'] = 'et_full_width_page';
			}
		} elseif ( 'wpbakery' === $family ) {
			$css = '';
			foreach ( GAM_Layouts::flat( $root->children ) as $n ) {
				$css .= $n->type ? ( self::attrs( $n )['css'] ?? '' ) : '';
			}
			$ok = GAM_HTML::check_css( $css );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$meta['_wpb_vc_js_status'] = 'true';
			if ( '' !== $css || '' !== (string) get_post_meta( $post->ID, '_wpb_shortcodes_custom_css', true ) ) {
				$meta['_wpb_shortcodes_custom_css'] = $css; // Design options: WPBakery prints these from here, not from the layout.
			}
		} else {
			$meta['fusion_builder_status'] = 'active';
		}
		return array(
			'fields' => array( 'post_content' => $content ),
			'meta'   => $meta,
		);
	}

	/** Did the layout arrive as it was sent? Another spelling of the same elements and texts is fine. */
	public static function saved( $family, $post, $save ) {
		$want = self::parse( $save['fields']['post_content'], self::blank( $family ) );
		$have = self::parse( $post->post_content, self::blank( $family ) );
		return $post->post_content === $save['fields']['post_content'] || ( ! is_wp_error( $have ) && self::strings( $have ) === self::strings( $want ) && self::types( $have ) === self::types( $want ) );
	}

	public static function refresh( $family, $id ) {
		try {
			if ( 'divi' === $family ) {
				GAM_Divi::clear_cache( $id );
			} elseif ( 'avada' === $family && function_exists( 'fusion_reset_all_caches' ) ) {
				fusion_reset_all_caches();
			} elseif ( 'wpbakery' === $family ) {
				$wpb = function_exists( 'wpbakery' ) ? wpbakery() : ( function_exists( 'visual_composer' ) ? visual_composer() : null );
				if ( is_object( $wpb ) && method_exists( $wpb, 'buildShortcodesCss' ) ) {
					$wpb->buildShortcodesCss( $id, 'custom' );
					$wpb->buildShortcodesCss( $id, 'default' );
				}
			}
		} catch ( \Throwable $e ) {
			GAM_Log::add( 'layout.cache', 'error', $e->getMessage(), $id );
		}
	}
}
