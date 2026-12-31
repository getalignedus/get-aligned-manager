<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether HTML sent by a full key may be saved.
 *
 * WordPress normally strips unsafe markup silently, which would quietly break pages that already hold
 * a map, a form or an icon. Here nothing is stripped behind the caller's back:
 *  - markup WordPress considers safe is saved exactly as sent;
 *  - unsafe pieces that are already in the current version, character for character, may stay;
 *  - anything else unsafe is refused, unless the administrator ticked "Allow scripts and embeds".
 */
class GAM_HTML {

	// Kept only as a whole element, never as a lone opening tag that new contents could follow.
	const WHOLE_ELEMENTS = 'script|style|iframe|svg|math|object|noscript|template|title|textarea|select|xmp|form|video|audio';

	/**
	 * @param string   $new  the HTML to save
	 * @param string[] $keep unsafe pieces that may stay, from pieces()
	 * @return array|WP_Error array( 'html' => string to store, 'normalized' => bool )
	 */
	public static function check( $new, $keep = array() ) {
		$new = (string) $new;
		if ( GAM_Settings::get( 'allow_scripts' ) || false === strpos( $new, '<' ) ) {
			return array(
				'html'       => $new,
				'normalized' => false,
			);
		}

		// Swap the pieces that may stay for plain-text markers, then judge what is left.
		$markers = array();
		$rest    = $new;
		foreach ( $keep as $piece ) {
			if ( false !== strpos( $rest, $piece ) ) {
				$marker             = 'gamkeep' . bin2hex( random_bytes( 12 ) ) . 'x';
				$markers[ $marker ] = $piece;
				$rest               = str_replace( $piece, $marker, $rest );
			}
		}
		$clean = wp_kses_post( $rest );
		$same  = self::compare( $rest, $clean );
		if ( 'exact' === $same ) {
			return array(
				'html'       => $new,
				'normalized' => false,
			);
		}
		if ( 'similar' === $same ) {
			// The same markup in a looser spelling. Store WordPress's own version of it.
			return array(
				'html'       => strtr( $clean, $markers ),
				'normalized' => true,
			);
		}

		return new WP_Error(
			'gam_unsafe_html',
			'This contains markup that WordPress does not consider safe, so nothing was saved. Remove it, or ask an administrator to tick "Allow scripts and embeds" under Settings > Get Aligned Manager. Not accepted: ' . implode( ' ', $same ),
			array( 'status' => 422 )
		);
	}

	/**
	 * The unsafe pieces already present in some existing HTML.
	 *
	 * @param string|string[] $existing
	 * @return string[] longest first
	 */
	public static function pieces( $existing ) {
		$out = array();
		foreach ( (array) $existing as $html ) {
			$html = (string) $html;
			if ( false === strpos( $html, '<' ) ) {
				continue;
			}
			$found = array();
			if ( preg_match_all( '#<(' . self::WHOLE_ELEMENTS . ')\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>.*?</\1\s*>#is', $html, $m ) ) {
				$found = $m[0];
			}
			if ( preg_match_all( '#</?([a-z][a-z0-9:-]*)(?:"[^"]*"|\'[^\']*\'|[^\'">])*>#i', $html, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $tag ) {
					if ( ! preg_match( '/^(?:' . self::WHOLE_ELEMENTS . ')$/i', $tag[1] ) || 'form' === strtolower( $tag[1] ) ) {
						$found[] = $tag[0];
					}
				}
			}
			if ( preg_match_all( '#<!--.*?-->#s', $html, $m ) ) {
				$found = array_merge( $found, $m[0] );
			}
			foreach ( array_unique( $found ) as $piece ) {
				if ( ! isset( $out[ $piece ] ) && 'exact' !== self::compare( $piece, wp_kses_post( $piece ) ) ) {
					$out[ $piece ] = strlen( $piece );
				}
			}
		}
		arsort( $out );
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Save something without WordPress's own HTML filter. Only for content that went through check(),
	 * or a previous state being put back. Without this, changing just the title of a page would strip
	 * maps and forms from its content.
	 */
	public static function without_filters( $callback ) {
		$had = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $had ) {
			kses_remove_filters();
		}
		try {
			return call_user_func( $callback );
		} finally {
			if ( $had ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * CSS that ends up inside a <style> element must not be able to close it.
	 */
	public static function check_css( $css ) {
		if ( ! is_string( $css ) ) {
			return new WP_Error( 'gam_bad_css', 'CSS must be a string.', array( 'status' => 400 ) );
		}
		if ( preg_match( '#</|<!--|<script|javascript\s*:#i', $css ) ) {
			return new WP_Error( 'gam_unsafe_css', 'CSS must not contain HTML tags or script.', array( 'status' => 422 ) );
		}
		// A missing brace can blank out the rest of a stylesheet, so count them outside comments and strings.
		$bare = preg_replace( array( '#/\*.*?\*/#s', '#"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'#s' ), '', $css );
		if ( null !== $bare && substr_count( $bare, '{' ) !== substr_count( $bare, '}' ) ) {
			return new WP_Error( 'gam_bad_css', 'The CSS has a different number of { and }.', array( 'status' => 422 ) );
		}
		return true;
	}

	const SVG_TAGS = 'svg|g|defs|symbol|use|path|rect|circle|ellipse|line|polyline|polygon|text|tspan|title|desc|linearGradient|radialGradient|stop|clipPath|mask|pattern';

	/**
	 * Is this a complete data:image/svg+xml address that holds a drawing and nothing else?
	 *
	 * Divi writes such an address wherever a picture is still missing. The whole drawing has to consist of
	 * known elements and attributes in their plainest spelling; there is no list of things to look out for.
	 * So no scripts, events, styles, animation, foreign HTML, entities, or links to anything outside it.
	 */
	public static function safe_svg_address( $value ) {
		if ( strlen( $value ) > 200000 || ! preg_match( '#^data:image/svg\+xml(?:;charset=utf-?8)?(;base64)?,([A-Za-z0-9+/=%._~:?!*;@-]+)$#iD', $value, $m ) ) {
			return false;
		}
		$svg = '' !== $m[1] ? base64_decode( $m[2], true ) : rawurldecode( $m[2] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! is_string( $svg ) || ! preg_match( '//u', $svg ) || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $svg ) ) {
			return false;
		}
		$svg = preg_replace( '/^\s*<\?xml version="1\.0"(?: encoding="utf-8")?(?: standalone="(?:yes|no)")?\s*\?>/i', '', $svg );
		$svg = trim( $svg );
		if ( ! preg_match( '#^<svg[\s>]#', $svg ) || ! preg_match( '#(?:</svg>|/>)$#D', $svg ) ) {
			return false;
		}
		foreach ( preg_split( '#(<[^<>]*>)#', $svg, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $token ) {
			if ( 0 === $i % 2 ) {
				if ( preg_match( '/[<>&]/', $token ) ) {
					return false;
				}
				continue;
			}
			if ( preg_match( '#^</(?:' . self::SVG_TAGS . ')\s*>$#D', $token ) ) {
				continue;
			}
			if ( ! preg_match( '#^<(?:' . self::SVG_TAGS . ')((?:\s+[A-Za-z][A-Za-z:-]*[0-9]*\s*=\s*(?:"[^"&]*"|\'[^\'&]*\'))*)\s*/?>$#D', $token, $tag ) ) {
				return false;
			}
			preg_match_all( '#([A-Za-z][A-Za-z:-]*[0-9]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#', $tag[1], $attributes, PREG_SET_ORDER );
			foreach ( $attributes as $a ) {
				$name = strtolower( $a[1] );
				$text = $a[3] ?? $a[2];
				if ( 'xmlns' === $name || 'xmlns:xlink' === $name ) {
					$ok = ( 'xmlns' === $name ? 'http://www.w3.org/2000/svg' : 'http://www.w3.org/1999/xlink' ) === $text;
				} elseif ( 'href' === $name || 'xlink:href' === $name ) {
					$ok = (bool) preg_match( '/^#[\w-]+$/D', $text );
				} else {
					$bare = preg_replace( '/url\(\s*#[\w-]+\s*\)/i', '', $text );
					$ok   = 0 !== strpos( $name, 'on' ) && 'style' !== $name && ( false === strpos( $name, ':' ) || 'xml:space' === $name ) && ! preg_match( '/url|(?:java|vb)script|\\\\|data:|import|expression/i', $bare );
				}
				if ( ! $ok ) {
					return false;
				}
			}
		}
		return true;
	}

	const TOKEN = '#(<!--.*?-->|</?[a-z](?:"[^"]*"|\'[^\']*\'|[^\'">])*>)#is';

	/**
	 * Is $clean, which WordPress's filter made out of $raw, still the same markup?
	 *
	 * The filter also changes harmless things: it reorders attributes, and rewrites quotes and & signs.
	 * "exact" means every tag in $raw is written in one plain, unambiguous way and says precisely what
	 * the approved version says, so $raw itself may be stored. "similar" means the approved version may
	 * be stored in its place. Otherwise the list of what was lost comes back.
	 *
	 * @return string|string[]
	 */
	private static function compare( $raw, $clean ) {
		if ( $raw === $clean ) {
			return 'exact';
		}
		if ( false !== strpos( $raw, '<!-- wp:' ) ) {
			$raw = serialize_blocks( parse_blocks( $raw ) ); // Only the spelling of block settings can differ.
		}
		$a      = preg_split( self::TOKEN, $raw, -1, PREG_SPLIT_DELIM_CAPTURE );
		$b      = preg_split( self::TOKEN, $clean, -1, PREG_SPLIT_DELIM_CAPTURE );
		$result = 'exact';
		if ( ! $a || ! $b ) {
			return array( '(this could not be read as HTML)' );
		}
		foreach ( count( $a ) === count( $b ) ? $a : array() as $i => $token ) {
			if ( $token === $b[ $i ] && ( $i % 2 || false === strpos( $token, '<' ) ) ) {
				continue;
			}
			if ( $i % 2 && self::same_block( $token, $b[ $i ] ) ) {
				continue;
			}
			if ( $i % 2 && '<!' !== substr( $token, 0, 2 ) ) {
				$x = self::parse_tag( $token );
				$y = self::parse_tag( $b[ $i ] );
				if ( $x['tag'] !== $y['tag'] || $x['attributes'] !== $y['attributes'] ) {
					$result = false;
				} elseif ( ! $x['plain'] && $result ) {
					$result = 'similar';
				}
			} elseif ( $i % 2 || preg_match( '#<[a-z!/?]#i', $token ) || self::plain_text( $token ) !== self::plain_text( $b[ $i ] ) ) {
				$result = false;
			} elseif ( $result && false !== strpos( $token, '<' ) ) {
				$result = 'similar'; // Text such as "5 < 6". Text without < cannot become a tag, so it stays as sent.
			}
			if ( ! $result ) {
				break;
			}
		}
		if ( $result && count( $a ) === count( $b ) ) {
			return $result;
		}

		$list = function ( $tokens ) {
			$out = array();
			foreach ( $tokens as $i => $token ) {
				if ( $i % 2 ) {
					$out[ $token ] = '<!' === substr( $token, 0, 2 ) ? $token : wp_json_encode( array_slice( self::parse_tag( $token ), 0, 2 ) );
				} elseif ( preg_match( '#<[a-z!/?][^<]{0,80}#i', $token, $m ) ) {
					$out[ $m[0] ] = $m[0];
				}
			}
			return $out;
		};
		$lost = array_keys( array_diff( $list( $a ), $list( $b ) ) );
		$lost = array_map( function ( $tag ) {
			return '[' . trim( substr( $tag, 0, 120 ), '<>' ) . ']';
		}, array_slice( $lost, 0, 5 ) );
		return $lost ? $lost : array( '(text that looks like markup)' );
	}

	/**
	 * Are these the same block comment? The filter turns & in a block's settings into &amp;, which breaks
	 * links there. A setting without < holds no markup, so that difference is harmless.
	 */
	private static function same_block( $raw, $clean ) {
		$pattern = '#^<!-- wp:([a-z][a-z0-9/_-]*) (\{.*\}) (/?)-->$#sD';
		if ( ! preg_match( $pattern, $raw, $x ) || ! preg_match( $pattern, $clean, $y ) || $x[1] !== $y[1] || $x[3] !== $y[3] ) {
			return false;
		}
		$x = json_decode( $x[2], true );
		$y = json_decode( $y[2], true );
		return is_array( $x ) && is_array( $y ) && self::same_settings( $x, $y );
	}

	private static function same_settings( $x, $y ) {
		if ( is_array( $x ) && is_array( $y ) ) {
			if ( array_keys( $x ) !== array_keys( $y ) ) {
				return false;
			}
			foreach ( $x as $key => $value ) {
				if ( ! self::same_settings( $value, $y[ $key ] ) ) {
					return false;
				}
			}
			return true;
		}
		return $x === $y || ( is_string( $x ) && is_string( $y ) && false === strpos( $x, '<' ) && self::plain_text( $x ) === self::plain_text( $y ) );
	}

	private static function plain_text( $text ) {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * @return array tag, attributes (by name, sorted), and whether it is written so plainly that every
	 *               browser reads it the same way: quoted values without < or >, no repeats, no odd characters
	 */
	private static function parse_tag( $token ) {
		$plain = (bool) preg_match( '#^</?[a-z][a-z0-9-]*(?:\s+[a-z_][a-z0-9_:.-]*(?:="[^"<>]*"|=\'[^\'<>]*\')?)*\s*/?>$#iD', $token );
		preg_match( '#^</?([a-z][^\s/>]*)(.*?)/?>$#isD', $token, $m );
		$attributes = array();
		preg_match_all( '#([^\s=/"\'>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?#s', $m[2] ?? '', $found, PREG_SET_ORDER );
		foreach ( $found as $f ) {
			$name  = strtolower( $f[1] );
			$value = isset( $f[4] ) ? $f[4] : ( isset( $f[3] ) && '' !== $f[3] ? $f[3] : ( $f[2] ?? '' ) );
			if ( preg_match( '/&\#(?!0*38;|0*39;|x0*2[67];)/i', $value ) ) {
				$plain = false; // Browsers also read codes without a semicolon, which could hide "javascript:".
			}
			$value = str_replace( array( '&#038;', '&#38;', '&amp;', '&#039;', '&#39;', '&quot;' ), array( '&', '&', '&', "'", "'", '"' ), $value );
			if ( 'style' === $name ) {
				$value = implode( ';', array_filter( array_map( function ( $rule ) {
					return preg_replace( '/^([a-z-]+)\s*:\s*/i', '$1:', trim( $rule ) );
				}, explode( ';', $value ) ), 'strlen' ) );
			}
			if ( isset( $attributes[ $name ] ) ) {
				$plain = false;
				continue;
			}
			$attributes[ $name ] = $value;
		}
		ksort( $attributes );
		return array(
			'tag'        => ( '/' === $token[1] ? '/' : '' ) . strtolower( $m[1] ?? '' ),
			'attributes' => $attributes,
			'plain'      => $plain,
		);
	}
}
