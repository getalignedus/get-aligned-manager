<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finding and changing single Elementor elements, so that the rest of a page stays exactly as it is.
 * GAM_Builders reads and saves the data as a whole.
 *
 * Elements are handled as objects here. Elementor 4 has two kinds: the classic ones, with plain settings,
 * and the new "atomic" ones (e-heading, e-div-block...), whose settings carry a type:
 * {"$$type": "string", "value": "..."}.
 */
class GAM_Elementor {

	// The settings that hold an element's own text, in the order to look for them.
	const TEXT_KEYS = array( 'title', 'editor', 'text', 'paragraph', 'html', 'heading', 'title_text', 'description_text', 'caption', 'content' );

	/** The plain value inside a typed one. */
	private static function plain( $value ) {
		$value = json_decode( (string) wp_json_encode( $value ), true );
		while ( is_array( $value ) && isset( $value['$$type'] ) && array_key_exists( 'value', $value ) ) {
			$value = $value['value'];
		}
		return is_array( $value ) && isset( $value['content'] ) ? self::plain( $value['content'] ) : $value;
	}

	private static function setting( $el, $key ) {
		$settings = (array) ( $el->settings ?? array() );
		return isset( $settings[ $key ] ) ? self::plain( $settings[ $key ] ) : null;
	}

	public static function css_id( $el ) {
		$id = self::setting( $el, '_element_id' );
		$id = $id ? $id : self::setting( $el, '_cssid' );
		return is_string( $id ) ? $id : '';
	}

	public static function css_classes( $el ) {
		$out = array();
		foreach ( array( '_css_classes', 'css_classes', 'classes' ) as $key ) {
			$value = self::setting( $el, $key );
			$out   = array_merge( $out, is_array( $value ) ? array_filter( $value, 'is_string' ) : preg_split( '/\s+/', is_string( $value ) ? $value : '', -1, PREG_SPLIT_NO_EMPTY ) );
		}
		return array_values( array_unique( $out ) );
	}

	private static function hidden_on( $el ) {
		$out = array();
		foreach ( (array) ( $el->settings ?? array() ) as $key => $value ) {
			if ( 0 === strpos( $key, 'hide_' ) && 'hidden-' . substr( $key, 5 ) === $value ) {
				$out[] = substr( $key, 5 );
			}
		}
		return $out;
	}

	private static function text( $el ) {
		foreach ( self::TEXT_KEYS as $key ) {
			$text = self::setting( $el, $key );
			$text = is_string( $text ) ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) ) : '';
			if ( '' !== $text ) {
				return $text;
			}
		}
		return '';
	}

	private static function children( $el ) {
		return isset( $el->elements ) && is_array( $el->elements ) ? array_filter( $el->elements, 'is_object' ) : array();
	}

	private static function describe( $el ) {
		$label = self::setting( $el, '_title' );
		$label = $label ? $label : ( $el->editor_settings->title ?? '' );
		return array_filter( array(
			'id'          => (string) ( $el->id ?? '' ),
			'type'        => (string) ( $el->widgetType ?? ( $el->elType ?? '' ) ),
			'label'       => is_string( $label ) ? $label : '',
			'css_id'      => self::css_id( $el ),
			'css_classes' => self::css_classes( $el ),
			'hidden_on'   => self::hidden_on( $el ),
			'text'        => mb_substr( self::text( $el ), 0, 100 ),
		) );
	}

	public static function outline( $list ) {
		$out = array();
		foreach ( $list as $el ) {
			$children = self::outline( self::children( $el ) );
			$out[]    = self::describe( $el ) + ( $children ? array( 'children' => $children ) : array() );
		}
		return $out;
	}

	/** Every element as array( element, parent object, ids of the elements around it ). */
	private static function flat( $parent, $around = array() ) {
		$out = array();
		foreach ( self::children( $parent ) as $el ) {
			$out[] = array( $el, $parent, $around );
			$out   = array_merge( $out, self::flat( $el, array_merge( $around, array( (string) ( $el->id ?? '' ) ) ) ) );
		}
		return $out;
	}

	private static function matches( $el, $by ) {
		return ( ! isset( $by['element'] ) || (string) ( $el->id ?? '' ) === (string) $by['element'] )
			&& ( ! isset( $by['css_id'] ) || self::css_id( $el ) === (string) $by['css_id'] )
			&& ( ! isset( $by['css_class'] ) || in_array( ltrim( (string) $by['css_class'], '.' ), self::css_classes( $el ), true ) )
			&& ( ! isset( $by['widget'] ) || (string) ( $el->widgetType ?? ( $el->elType ?? '' ) ) === (string) $by['widget'] )
			&& ( ! isset( $by['text'] ) || false !== mb_stripos( (string) wp_json_encode( self::plain_settings( $el ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), (string) $by['text'] ) );
	}

	private static function plain_settings( $el ) {
		return array_values( array_filter( self::strings( $el->settings ?? array() ), 'is_string' ) );
	}

	private static function strings( $value ) {
		$out   = array();
		$value = json_decode( (string) wp_json_encode( $value ), true );
		if ( is_array( $value ) ) {
			array_walk_recursive( $value, function ( $v ) use ( &$out ) {
				$out[] = $v;
			} );
		}
		return $out;
	}

	/** What a request asks to find, or an empty array. */
	public static function wanted( $p, $keys = array( 'element', 'css_id', 'css_class', 'widget', 'text' ) ) {
		return array_filter( array_intersect_key( $p, array_flip( $keys ) ), function ( $v ) {
			return is_scalar( $v ) && '' !== (string) $v;
		} );
	}

	public static function find( $list, $by ) {
		$out = array();
		foreach ( self::flat( (object) array( 'elements' => $list ) ) as $row ) {
			if ( self::matches( $row[0], $by ) ) {
				$own = clone $row[0];
				unset( $own->elements );
				$out[] = self::describe( $row[0] ) + array(
					'inside'  => $row[2],
					'element' => $own,
				);
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Edits                                                               */
	/* ------------------------------------------------------------------ */

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** The one element an edit is about: array( element, parent, around ). */
	private static function target( $root, $edit ) {
		$by = self::wanted( $edit, array( 'element', 'css_id', 'css_class' ) );
		if ( ! $by ) {
			return self::bad( 'gam_missing_fields', 'say which element, with element (its id), css_id or css_class.' );
		}
		$found = array_values( array_filter( self::flat( $root ), function ( $row ) use ( $by ) {
			return self::matches( $row[0], $by );
		} ) );
		if ( 1 !== count( $found ) ) {
			return $found
				? self::bad( 'gam_not_unique', count( $found ) . ' elements match ' . wp_json_encode( $by ) . ', so nothing was changed. Use the id of one of them.', 409 )
				: self::bad( 'gam_not_found', 'no element matches ' . wp_json_encode( $by ) . '.', 404 );
		}
		return $found[0];
	}

	private static function position( $parent, $el ) {
		return array_search( $el, $parent->elements, true );
	}

	private static function used_ids( $root ) {
		$out = array();
		foreach ( self::flat( $root ) as $row ) {
			$out[ (string) ( $row[0]->id ?? '' ) ] = true;
		}
		return $out;
	}

	/** Give a copy, and everything in it, ids of its own. */
	private static function renew( $el, &$used ) {
		do {
			$id = substr( bin2hex( random_bytes( 4 ) ), 0, 7 );
		} while ( isset( $used[ $id ] ) );
		$used[ $id ] = true;
		// The styles of an atomic element have an id too, which its settings refer to.
		foreach ( array_keys( (array) ( $el->styles ?? array() ) ) as $style ) {
			$new = 'e-' . $id . '-' . substr( bin2hex( random_bytes( 4 ) ), 0, 7 );
			foreach ( array( 'styles', 'settings' ) as $part ) {
				$el->$part = json_decode( str_replace( wp_json_encode( (string) $style ), wp_json_encode( $new ), wp_json_encode( $el->$part ) ) );
			}
		}
		$el->id = $id;
		foreach ( self::children( $el ) as $child ) {
			self::renew( $child, $used );
		}
	}

	/** New elements sent with an edit. */
	private static function sent( $data, $root ) {
		$list = is_array( $data ) && isset( $data['elType'] ) ? array( $data ) : $data;
		if ( ! is_array( $list ) || ! $list ) {
			return self::bad( 'gam_missing_fields', 'data must be an element or a list of elements.' );
		}
		$ids   = self::used_ids( $root );
		$error = GAM_Builders::check_elements( $list, 'data', 0, $ids );
		return $error ? $error : json_decode( wp_json_encode( $list ) );
	}

	/** Put elements into the parent an edit names, at its index. */
	private static function place( $root, $edit, $elements, $default = null ) {
		$parent = $default ? $default[0] : $root;
		$index  = $default ? $default[1] : null;
		if ( isset( $edit['parent'] ) ) {
			$parent = $root;
			$index  = null;
			if ( '' !== (string) $edit['parent'] ) {
				$row = self::target( $root, array( 'element' => $edit['parent'] ) );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				$parent = $row[0];
				if ( isset( $parent->widgetType ) && empty( $parent->elements ) ) {
					return self::bad( 'gam_bad_edit', 'elements cannot be put inside a widget.' );
				}
			}
		}
		if ( ! isset( $parent->elements ) || ! is_array( $parent->elements ) ) {
			$parent->elements = array();
		}
		$count = count( $parent->elements );
		$index = isset( $edit['index'] ) ? (int) $edit['index'] : ( null === $index ? $count : min( $index, $count ) );
		if ( $index < 0 || $index > $count ) {
			return self::bad( 'gam_bad_edit', 'index must be between 0 and ' . $count . '.' );
		}
		array_splice( $parent->elements, $index, 0, $elements );
		return null;
	}

	/** Replace text in the strings of a settings value. Counts the places in $count. */
	private static function swap( $value, $find, $with, &$count ) {
		if ( is_string( $value ) ) {
			$n      = substr_count( $value, $find );
			$count += $n;
			return $n ? str_replace( $find, $with, $value ) : $value;
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( $value as $k => $v ) {
				if ( '$$type' === $k ) {
					continue;
				}
				$v = self::swap( $v, $find, $with, $count );
				if ( is_object( $value ) ) {
					$value->$k = $v;
				} else {
					$value[ $k ] = $v;
				}
			}
		}
		return $value;
	}

	private static function devices() {
		$out = array( 'desktop', 'tablet', 'mobile' );
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->breakpoints ) && method_exists( \Elementor\Plugin::$instance->breakpoints, 'get_active_devices_list' ) ) {
			$out = array_values( \Elementor\Plugin::$instance->breakpoints->get_active_devices_list() );
		}
		return $out;
	}

	/**
	 * @param object $root an object whose "elements" are the page. Changed in place.
	 * @return array|WP_Error ids of the elements that were changed
	 */
	public static function edit( $root, $edits ) {
		if ( ! is_array( $edits ) || ! $edits || count( $edits ) > 200 ) {
			return self::bad( 'gam_bad_edit', 'edits must be a list of 1 to 200 changes.' );
		}
		$changed = array();
		foreach ( array_values( $edits ) as $i => $edit ) {
			$r = is_array( $edit ) ? self::edit_one( $root, $edit ) : self::bad( 'gam_bad_edit', 'must be an object.' );
			if ( is_wp_error( $r ) ) {
				return new WP_Error( $r->get_error_code(), 'edits[' . $i . ']: ' . $r->get_error_message(), $r->get_error_data() );
			}
			$changed = array_merge( $changed, $r );
		}
		return array_values( array_unique( $changed ) );
	}

	private static function edit_one( $root, $edit ) {
		$op  = isset( $edit['op'] ) ? $edit['op'] : '';
		$ids = function ( $elements ) {
			return array_map( function ( $el ) {
				return (string) $el->id;
			}, $elements );
		};
		if ( 'insert' === $op ) {
			$new   = self::sent( $edit['data'] ?? null, $root );
			$error = is_wp_error( $new ) ? $new : self::place( $root, $edit, $new );
			return $error ? $error : $ids( $new );
		}
		if ( ! in_array( $op, array( 'set', 'replace_text', 'hide', 'show', 'replace', 'copy', 'move', 'remove' ), true ) ) {
			return self::bad( 'gam_bad_edit', 'op must be set, replace_text, hide, show, insert, replace, copy, move or remove.' );
		}
		$row = self::target( $root, $edit );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		list( $el, $parent ) = $row;

		$at = self::position( $parent, $el );
		switch ( $op ) {
			case 'set':
				if ( empty( $edit['settings'] ) || ! is_array( $edit['settings'] ) || isset( $edit['settings'][0] ) ) {
					return self::bad( 'gam_missing_fields', 'settings must be an object with the settings to change.' );
				}
				$settings = (object) (array) ( $el->settings ?? array() );
				foreach ( $edit['settings'] as $key => $value ) {
					if ( null === $value ) {
						unset( $settings->$key );
					} else {
						$settings->$key = is_array( $value ) ? json_decode( wp_json_encode( $value ) ) : $value;
					}
				}
				$el->settings = get_object_vars( $settings ) ? $settings : array();
				return $ids( array( $el ) );

			case 'replace_text':
				if ( ! isset( $edit['find'], $edit['with'] ) || ! is_string( $edit['find'] ) || ! is_string( $edit['with'] ) || '' === $edit['find'] ) {
					return self::bad( 'gam_missing_fields', 'send find and with.' );
				}
				$count    = 0;
				$settings = self::swap( json_decode( wp_json_encode( $el->settings ?? array() ) ), $edit['find'], $edit['with'], $count );
				if ( ! $count || ( $count > 1 && empty( $edit['all'] ) ) ) {
					return self::bad( 'gam_text_not_found', $count ? 'the text appears ' . $count . ' times in this element. Send a longer piece, or all: true.' : 'this element does not contain that text.', 409 );
				}
				$el->settings = $settings;
				return $ids( array( $el ) );

			case 'hide':
			case 'show':
				if ( 0 === strpos( (string) ( $el->widgetType ?? $el->elType ), 'e-' ) ) {
					return self::bad( 'gam_bad_edit', 'Elementor\'s new elements have no hide setting. Hide a classic container around it, or remove it.', 409 );
				}
				$on = isset( $edit['on'] ) ? (array) $edit['on'] : self::devices();
				if ( ! $on || array_diff( $on, self::devices() ) ) {
					return self::bad( 'gam_bad_edit', 'on must be any of: ' . implode( ', ', self::devices() ) . '.' );
				}
				$settings = (object) (array) ( $el->settings ?? array() );
				foreach ( $on as $device ) {
					if ( 'hide' === $op ) {
						$settings->{ 'hide_' . $device } = 'hidden-' . $device;
					} else {
						unset( $settings->{ 'hide_' . $device } );
					}
				}
				$el->settings = get_object_vars( $settings ) ? $settings : array();
				return $ids( array( $el ) );

			case 'remove':
				array_splice( $parent->elements, $at, 1 );
				return array();

			case 'replace':
				array_splice( $parent->elements, $at, 1 ); // First, so that the new one may keep the id.
				$new = self::sent( $edit['data'] ?? null, $root );
				if ( ! is_wp_error( $new ) ) {
					array_splice( $parent->elements, $at, 0, $new );
				}
				return is_wp_error( $new ) ? $new : $ids( $new );

			case 'copy':
				$copy = json_decode( wp_json_encode( $el ) );
				$used = self::used_ids( $root );
				self::renew( $copy, $used );
				$error = self::place( $root, $edit, array( $copy ), array( $parent, $at + 1 ) );
				return $error ? $error : $ids( array( $copy ) );
		}
		// Move.
		if ( ! isset( $edit['parent'] ) && ! isset( $edit['index'] ) ) {
			return self::bad( 'gam_missing_fields', 'send parent, index or both.' );
		}
		array_splice( $parent->elements, $at, 1 ); // Its own children are gone from the page now, so it cannot end up inside itself.
		$error = self::place( $root, $edit, array( $el ), array( $parent, $at ) );
		return $error ? $error : $ids( array( $el ) );
	}

	/* ------------------------------------------------------------------ */
	/* Elementor's own rules and events                                    */
	/* ------------------------------------------------------------------ */

	/** Every element without its children: id => array. */
	private static function by_id( $list ) {
		$out = array();
		foreach ( is_array( $list ) ? self::flat( (object) array( 'elements' => json_decode( (string) wp_json_encode( $list ) ) ) ) : array() as $row ) {
			$el             = json_decode( wp_json_encode( $row[0] ), true );
			$el['elements'] = array();

			$out[ (string) ( $el['id'] ?? '' ) ] = $el;
		}
		return $out;
	}

	/** What Elementor has against an element, '' for nothing, or null if it does not know the element. */
	private static function objection( $el ) {
		try {
			$object = \Elementor\Plugin::$instance->elements_manager->create_element_instance( $el );
			if ( ! $object ) {
				return null;
			}
			if ( ! method_exists( $object, 'get_props_schema' ) || ! method_exists( $object, 'get_data_for_save' ) ) {
				return '';
			}
			$saved = $object->get_data_for_save();
		} catch ( \Throwable $e ) {
			return wp_strip_all_tags( $e->getMessage() );
		}
		return array_diff_key( (array) ( $el['styles'] ?? array() ), (array) ( $saved['styles'] ?? array() ) ) ? 'Styles are not valid.' : '';
	}

	/**
	 * Atomic elements have strict types. Elementor refuses to save a page that breaks them, so
	 * someone who opens the page later would be stuck. Ask Elementor before saving.
	 *
	 * @return array|WP_Error notes
	 */
	public static function validate( $old, $new ) {
		$notes = array();
		if ( ! class_exists( '\Elementor\Plugin' ) || empty( \Elementor\Plugin::$instance->elements_manager ) ) {
			return $notes;
		}
		$before = self::by_id( $old );
		foreach ( self::by_id( $new ) as $id => $el ) {
			$was = $before[ $id ] ?? null;
			if ( $was === $el ) {
				continue;
			}
			$type = (string) ( $el['widgetType'] ?? $el['elType'] );
			$why  = self::objection( $el );
			if ( null === $why ) {
				$notes[] = $id . ': "' . $type . '" is not an element Elementor knows on this site, so it will not show.';
			} elseif ( '' !== $why && ( ! $was || self::objection( $was ) !== $why ) ) {
				// The same objection as before means an older format, which Elementor converts when it loads the page.
				return self::bad( 'gam_bad_elementor_data', $id . ' (' . $type . '): ' . $why . ' Read an existing element of this type to see how its settings are written.', 422 );
			}
		}
		return $notes;
	}

	/**
	 * Elementor 4 remembers who last saved a page, and leaves out some custom attributes if that user is
	 * not trusted with raw HTML. The automation user never is. New attributes were checked before saving,
	 * so keep the record of the last human editor. Otherwise an edit would change other parts of the page.
	 */
	public static function last_editor( $post_id ) {
		return metadata_exists( 'post', $post_id, '_elementor_data_last_editor' ) ? get_post_meta( $post_id, '_elementor_data_last_editor', true ) : null;
	}

	public static function keep_last_editor( $post_id, $was ) {
		if ( null === $was ) {
			delete_post_meta( $post_id, '_elementor_data_last_editor' );
		} else {
			update_post_meta( $post_id, '_elementor_data_last_editor', $was );
		}
	}

	/** Tell Elementor's modules that the page was saved: they keep lists of the interactions and classes in use. */
	public static function announce( $post_id ) {
		$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		if ( $document && defined( 'ELEMENTOR_VERSION' ) && version_compare( ELEMENTOR_VERSION, '4.0', '>=' ) ) {
			do_action( 'elementor/document/after_save', $document, array( 'elements' => $document->get_elements_data() ) );
		}
	}
}
