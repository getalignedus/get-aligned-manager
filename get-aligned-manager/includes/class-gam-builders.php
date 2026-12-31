<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page builders. Elementor pages can be read and written. Pages made with any other builder are
 * recognised, so that their content is never overwritten by mistake.
 */
class GAM_Builders {

	const MAX_BYTES = 8388608; // 8 MB of Elementor data for one page.
	const MAX_DEPTH = 30;

	const NAMES = array(
		'elementor'  => 'Elementor',
		'divi'       => 'Divi',
		'wpbakery'   => 'WPBakery',
		'beaver'     => 'Beaver Builder',
		'bricks'     => 'Bricks',
		'oxygen'     => 'Oxygen',
		'breakdance' => 'Breakdance',
		'siteorigin' => 'SiteOrigin',
		'brizy'      => 'Brizy',
		'avada'      => 'Avada',
		'thrive'     => 'Thrive Architect',
	);

	/** Builders active on this site. */
	public static function active() {
		$six   = defined( '__BREAKDANCE_VERSION' ) && defined( 'BREAKDANCE_MODE' ) && 'oxygen' === BREAKDANCE_MODE; // Oxygen 6 is built on Breakdance.
		$found = array(
			'elementor'  => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '',
			'divi'       => defined( 'ET_BUILDER_VERSION' ) ? ET_BUILDER_VERSION : ( in_array( get_template(), array( 'Divi', 'Extra' ), true ) ? wp_get_theme( get_template() )->get( 'Version' ) : '' ),
			'wpbakery'   => defined( 'WPB_VC_VERSION' ) ? WPB_VC_VERSION : '',
			'beaver'     => defined( 'FL_BUILDER_VERSION' ) ? FL_BUILDER_VERSION : '',
			'bricks'     => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : '',
			'oxygen'     => defined( 'CT_VERSION' ) ? CT_VERSION : ( $six ? constant( '__BREAKDANCE_VERSION' ) : '' ),
			'breakdance' => defined( '__BREAKDANCE_VERSION' ) && ! $six ? constant( '__BREAKDANCE_VERSION' ) : '',
			'siteorigin' => defined( 'SITEORIGIN_PANELS_VERSION' ) ? SITEORIGIN_PANELS_VERSION : '',
			'brizy'      => defined( 'BRIZY_VERSION' ) ? BRIZY_VERSION : '',
			'avada'      => defined( 'FUSION_BUILDER_VERSION' ) ? FUSION_BUILDER_VERSION : '',
			'thrive'     => defined( 'TVE_VERSION' ) ? TVE_VERSION : '',
		);
		$out = array();
		foreach ( array_filter( $found ) as $id => $version ) {
			$out[] = array(
				'id'       => $id,
				'name'     => self::NAMES[ $id ],
				'version'  => (string) $version,
				'editable' => 'elementor' === $id || ( 'divi' === $id && GAM_Divi::active() ) || GAM_Layouts::editable( $id ), // Content of the others can only be edited in the builder itself.
				'tested'   => 'elementor' === $id || ( 'beaver' === $id && GAM_Layouts::editable( $id ) ) ? 'with the real builder' : ( ( 'divi' === $id && GAM_Divi::active() ) || GAM_Layouts::editable( $id ) ? 'with sample data only' : 'read-only' ),
				'route'    => 'elementor' === $id ? '/content/{id}/elementor' : ( 'divi' === $id && GAM_Divi::active() ? '/content/{id}/divi' : ( GAM_Layouts::editable( $id ) ? '/content/{id}/layout' : null ) ),
			);
		}
		return $out;
	}

	/** Which builder made this post: an id from NAMES, "blocks" or "classic". */
	public static function of( $post ) {
		$post = get_post( $post );
		$has  = function ( $key ) use ( $post ) {
			return '' !== (string) maybe_serialize( get_post_meta( $post->ID, $key, true ) );
		};
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			return 'elementor';
		}
		if ( 'on' === get_post_meta( $post->ID, '_et_pb_use_builder', true ) || false !== strpos( $post->post_content, '[et_pb_' ) || false !== strpos( $post->post_content, '<!-- wp:divi/' ) ) {
			return 'divi';
		}
		if ( get_post_meta( $post->ID, '_fl_builder_enabled', true ) ) {
			return 'beaver';
		}
		if ( ( $has( '_bricks_page_content_2' ) || $has( '_bricks_page_header_2' ) || $has( '_bricks_page_footer_2' ) ) && 'wordpress' !== get_post_meta( $post->ID, '_bricks_editor_mode', true ) ) {
			return 'bricks';
		}
		if ( $has( 'ct_builder_shortcodes' ) || $has( '_ct_builder_shortcodes' ) || $has( 'ct_builder_json' ) || $has( '_ct_builder_json' ) || $has( '_oxygen_data' ) ) {
			return 'oxygen';
		}
		if ( $has( '_breakdance_data' ) || $has( 'breakdance_data' ) ) {
			return 'breakdance';
		}
		if ( $has( 'panels_data' ) ) {
			return 'siteorigin';
		}
		if ( $has( 'brizy_post_uid' ) || $has( 'brizy' ) ) {
			return 'brizy';
		}
		if ( 'active' === get_post_meta( $post->ID, 'fusion_builder_status', true ) || false !== strpos( $post->post_content, '[fusion_' ) ) {
			return 'avada';
		}
		if ( get_post_meta( $post->ID, 'tcb_editor_enabled', true ) ) {
			return 'thrive';
		}
		if ( false !== strpos( $post->post_content, '[vc_row' ) ) {
			return 'wpbakery';
		}
		return has_blocks( $post ) ? 'blocks' : 'classic';
	}

	/* ------------------------------------------------------------------ */
	/* Elementor                                                           */
	/* ------------------------------------------------------------------ */

	private static function elementor_post( $id ) {
		$post = GAM_Content::find( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new WP_Error( 'gam_in_trash', 'This item is in the trash. Restore it first.', array( 'status' => 409 ) );
		}
		return $post;
	}

	public static function read_elementor( $p ) {
		$post = self::elementor_post( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$raw  = get_post_meta( $post->ID, '_elementor_data', true );
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : array() );
		if ( null === $data ) {
			return new WP_Error( 'gam_bad_elementor_data', 'The Elementor data stored for this page is damaged (not valid JSON).', array( 'status' => 500 ) );
		}
		$settings = get_post_meta( $post->ID, '_elementor_page_settings', true );
		$objects  = json_decode( (string) wp_json_encode( $data ) );
		$by       = GAM_Elementor::wanted( $p );
		if ( $by || ! empty( $p['outline_only'] ) ) {
			return array(
				'id'           => $post->ID,
				'title'        => $post->post_title,
				'modified_gmt' => $post->post_modified_gmt,
			) + ( $by ? array( 'matches' => GAM_Elementor::find( $objects, $by ) ) : array( 'outline' => GAM_Elementor::outline( $objects ) ) );
		}
		return array(
			'id'               => $post->ID,
			'title'            => $post->post_title,
			'builder'          => self::of( $post ),
			'elementor_active' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : false,
			'saved_with'       => (string) get_post_meta( $post->ID, '_elementor_version', true ),
			'template_type'    => (string) get_post_meta( $post->ID, '_elementor_template_type', true ),
			'page_settings'    => is_array( $settings ) && $settings ? $settings : new stdClass(),
			'modified_gmt'     => $post->post_modified_gmt,
			'data'             => $data,
		);
	}

	public static function write_elementor( $p, $dry ) {
		$post = self::elementor_post( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			return new WP_Error( 'gam_no_elementor', 'Elementor is not active on this site.', array( 'status' => 409 ) );
		}
		$stale = GAM_Content::check_unmodified( $post, $p );
		if ( $stale ) {
			return $stale;
		}
		$builder = self::of( $post );
		if ( 'elementor' !== $builder && ( isset( self::NAMES[ $builder ] ) || ( '' !== trim( $post->post_content ) && empty( $p['convert'] ) ) ) ) {
			return new WP_Error(
				'gam_not_elementor',
				isset( self::NAMES[ $builder ] )
					? 'This page was made with ' . self::NAMES[ $builder ] . ', not Elementor.'
					: 'This page is not an Elementor page yet, and its current content would no longer show. Send convert: true to turn it into one.',
				array( 'status' => 409 )
			);
		}
		if ( ! isset( $p['edits'] ) && ! array_key_exists( 'data', $p ) && ! array_key_exists( 'page_settings', $p ) ) {
			return new WP_Error( 'gam_missing_fields', 'Send edits, data or page_settings.', array( 'status' => 400 ) );
		}
		if ( isset( $p['edits'] ) && array_key_exists( 'data', $p ) ) {
			return new WP_Error( 'gam_bad_edit', 'Send edits or data, not both.', array( 'status' => 400 ) );
		}
		$locked = $dry ? null : self::locked( $post->ID );
		if ( $locked ) {
			return $locked;
		}

		$old_raw  = get_post_meta( $post->ID, '_elementor_data', true );
		$old      = is_string( $old_raw ) ? json_decode( $old_raw, true ) : $old_raw;
		$old_set  = get_post_meta( $post->ID, '_elementor_page_settings', true );
		$context  = self::context( $old, 'data' );
		self::learn( $context, $old_set, 'page_settings' );

		$meta    = array();
		$count   = 0;
		$changed = null;
		$notes   = array();
		if ( isset( $p['edits'] ) ) {
			$root    = (object) array( 'elements' => is_array( $old ) ? ( is_string( $old_raw ) ? json_decode( $old_raw ) : json_decode( wp_json_encode( $old ) ) ) : array() );
			$changed = GAM_Elementor::edit( $root, $p['edits'] );
			$data    = is_wp_error( $changed ) ? $changed : self::clean_strings( $root->elements, $context, 'data' );
			$notes   = is_wp_error( $data ) ? $data : GAM_Elementor::validate( $old, $data );
			if ( is_wp_error( $notes ) ) {
				return $notes;
			}
			$json = self::encode_like( $data, $old_raw );
			if ( strlen( $json ) > self::MAX_BYTES ) {
				return new WP_Error( 'gam_too_large', 'The Elementor data is too large.', array( 'status' => 413 ) );
			}
			$count                   = count( $changed );
			$meta['_elementor_data'] = $json;
		}
		if ( array_key_exists( 'data', $p ) ) {
			$data = $p['data'];
			if ( is_string( $data ) ) {
				$data = json_decode( $data, true );
				if ( null === $data ) {
					return new WP_Error( 'gam_bad_json', 'data is not valid JSON: ' . json_last_error_msg(), array( 'status' => 400 ) );
				}
			}
			$ids   = array();
			$error = self::check_elements( $data, 'data', 0, $ids );
			if ( $error ) {
				return $error;
			}
			$count = count( $ids );
			$data  = self::clean_strings( $data, $context, 'data' );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$notes = GAM_Elementor::validate( $old, $data );
			if ( is_wp_error( $notes ) ) {
				return $notes;
			}
			$json = wp_json_encode( $data );
			if ( false === $json || strlen( $json ) > self::MAX_BYTES ) {
				return new WP_Error( 'gam_too_large', 'The Elementor data is too large or could not be encoded.', array( 'status' => 413 ) );
			}
			$meta['_elementor_data'] = $json;
		}
		if ( array_key_exists( 'page_settings', $p ) ) {
			if ( ! is_array( $p['page_settings'] ) ) {
				return new WP_Error( 'gam_bad_settings', 'page_settings must be an object.', array( 'status' => 400 ) );
			}
			$settings = self::clean_strings( $p['page_settings'], $context, 'page_settings' );
			if ( is_wp_error( $settings ) ) {
				return $settings;
			}
			$meta['_elementor_page_settings'] = $settings;
		}

		$plan = array(
			'id'       => $post->ID,
			'elements' => $count,
			'notes'    => $context['normalized'] ? array_merge( $notes, array( $context['normalized'] . ' text value(s) were stored in WordPress\'s own spelling of the same markup.' ) ) : $notes,
		);
		if ( null !== $changed ) {
			$plan['changed'] = $changed;
		}
		if ( $dry ) {
			return $plan;
		}

		$change = GAM_Changes::begin( 'elementor.update', 'post', $post->ID, 'Elementor content of "' . $post->post_title . '"' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		if ( 'elementor' !== $builder ) {
			$meta['_elementor_edit_mode'] = 'builder';
			if ( ! get_post_meta( $post->ID, '_elementor_template_type', true ) ) {
				$meta['_elementor_template_type'] = 'page' === $post->post_type ? 'wp-page' : 'wp-post';
			}
		}
		$meta['_elementor_version'] = ELEMENTOR_VERSION;
		$editor = GAM_Elementor::last_editor( $post->ID );
		GAM_State::without_meta_filters( function () use ( $post, $meta ) {
			foreach ( $meta as $key => $value ) {
				update_post_meta( $post->ID, $key, wp_slash( $value ) );
			}
		} );
		if ( $old || null !== $editor ) {
			GAM_Elementor::keep_last_editor( $post->ID, $editor );
		}
		if ( isset( $meta['_elementor_data'] ) && get_post_meta( $post->ID, '_elementor_data', true ) !== $meta['_elementor_data'] ) {
			$back = GAM_State::restore( 'post', $post->ID, json_decode( GAM_Changes::get( $change )['before_state'], true ) );
			GAM_Changes::fail( $change, true === $back ? 'failed' : 'broken', 'The data did not save correctly.' );
			return new WP_Error( 'gam_save_failed', 'The Elementor data did not save correctly, so the page was put back as it was.', array( 'status' => 500 ) );
		}
		self::clear_cache( $post->ID );
		self::refresh_text( $post->ID );
		GAM_Changes::done( $change );
		GAM_Cache::purge( array( get_permalink( $post->ID ) ) );
		$plan['change_id'] = $change;
		$plan['link']      = get_permalink( $post->ID );
		return $plan;
	}

	/** Encode in the same style as the current data, so that untouched elements stay the same to the letter. */
	public static function encode_like( $data, $raw ) {
		foreach ( array( 0, JSON_PRESERVE_ZERO_FRACTION, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) as $flags ) {
			if ( is_string( $raw ) && wp_json_encode( json_decode( $raw ), $flags ) === $raw ) {
				return wp_json_encode( $data, $flags );
			}
		}
		return wp_json_encode( $data );
	}

	/** Someone with the page open in an editor would overwrite this change with their next save. */
	public static function locked( $id ) {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$user = wp_check_post_lock( $id );
		$user = $user ? get_userdata( $user ) : null;
		return $user ? new WP_Error( 'gam_being_edited', $user->display_name . ' has this open in the editor, and their next save would undo this change. Try again when they have closed it.', array( 'status' => 409 ) ) : null;
	}

	/**
	 * What clean_strings() needs to know about the text that is already there.
	 *
	 * Text may stay in the kind of place where it is: the same setting of the same type of element. Text that is
	 * harmless in one place can be code in another, so being somewhere else on the page counts for nothing.
	 *
	 * @param mixed  $known what is stored now
	 * @param string $root  the $path that clean_strings() will get for the same data
	 */
	public static function context( $known = null, $root = '' ) {
		$context = array(
			'known'      => array(), // By place, then by text.
			'pairs'      => array(), // Attributes: by place and name, then by value.
			'pieces'     => array(),
			'normalized' => 0,
		);
		self::learn( $context, $known, self::place( $root ) );
		return $context;
	}

	/** Add more text that is already there. */
	public static function learn( &$context, $value, $place ) {
		$walk = function ( $value, $place ) use ( &$walk, &$context ) {
			if ( is_string( $value ) ) {
				$context['known'][ $place ][ $value ] = true;
				unset( $context['pieces'][ $place ] );
				return;
			}
			if ( ! is_array( $value ) ) {
				return;
			}
			$place = self::enter( $place, $value );
			if ( self::attribute( $value ) ) {
				$context['pairs'][ $place ][ wp_json_encode( $value['value'] ) ] = true;
			}
			foreach ( $value as $k => $v ) {
				$walk( $v, self::step( $place, $k ) );
			}
		};
		$walk( is_string( $value ) ? $value : json_decode( (string) wp_json_encode( $value ), true ), $place ); // Objects count too.
	}

	public static function known( $context, $value, $place ) {
		return isset( $context['known'][ $place ][ $value ] );
	}

	/** The kind of place that a path such as type.setting stands for, without positions and ids. */
	public static function place( ...$path ) {
		$place = rawurlencode( (string) array_shift( $path ) );
		foreach ( $path as $key ) {
			$place = self::step( $place, $key );
		}
		return $place;
	}

	public static function step( $place, $key ) {
		if ( is_int( $key ) || preg_match( '/^(?:\d+|g[cv]id-.*)$/sD', $key ) || preg_match( '/^(?:design\.presets\.[^.]+\.[^.]+\.items|state\..*\.(?:items|_fl_builder_(?:data|draft)\.\*)|el:[^.]+\.styles)$/D', $place ) ) {
			$key = '*'; // A position or an id.
		} elseif ( preg_match( '/^(?:desktop|tablet|phone|desktopAbove|tabletWide|phoneWide|widescreen|ultraWide)$/D', $key ) ) {
			$key = '~'; // The same setting for another screen.
		} else {
			$key = rawurlencode( $key );
		}
		return preg_replace( '/(?:\.children\.\*){2,}$/D', '.children.*', $place . '.' . $key );
	}

	/** The place of what is inside an array. */
	private static function enter( $place, $value ) {
		// An Elementor element counts by its type, wherever it stands.
		if ( isset( $value['elType'] ) && is_string( $value['elType'] ) && preg_match( '/^(?:data|state\.meta\._elementor_data\.\*|el:[^.]+\.elements)\.\*$/D', $place ) ) {
			$widget = 'widget' === $value['elType'] && isset( $value['widgetType'] ) && is_string( $value['widgetType'] ) ? '/' . $value['widgetType'] : '';
			$place  = 'el:' . rawurlencode( $value['elType'] . $widget );
		}
		$names = self::attribute( $value );
		return $names ? $place . '(' . rawurlencode( strtolower( implode( ' ', array_map( 'trim', $names ) ) ) ) . ')' : $place;
	}

	/** Builders keep extra HTML attributes as name (or key) and value. Elementor 4 wraps both in a type. */
	private static function attribute( $value ) {
		$names = array();
		foreach ( array_key_exists( 'value', $value ) ? array( 'name', 'key' ) : array() as $k ) {
			$name = $value[ $k ] ?? null;
			$name = is_array( $name ) || $name instanceof stdClass ? ( (array) $name )['value'] ?? null : $name;
			if ( is_string( $name ) && '' !== $name ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/** Does any text in $new hold scripts or other unsafe markup that is not in $current? */
	public static function adds_code( $new, $current ) {
		$context = self::context( $current, 'state' );
		return is_wp_error( self::clean_strings( $new, $context, 'state' ) );
	}

	/**
	 * Check the shape Elementor expects: a list of elements, each with a unique id, a type,
	 * settings and child elements. Extra keys are left alone.
	 */
	public static function check_elements( $list, $path, $depth, &$ids ) {
		$bad = function ( $why, $at ) {
			return new WP_Error( 'gam_bad_elementor_data', $at . ': ' . $why, array( 'status' => 400 ) );
		};
		if ( ! is_array( $list ) || ( $list && array_keys( $list ) !== range( 0, count( $list ) - 1 ) ) ) {
			return $bad( 'must be a list of elements.', $path );
		}
		if ( $depth > self::MAX_DEPTH ) {
			return $bad( 'elements are nested too deeply.', $path );
		}
		foreach ( $list as $i => $el ) {
			$at = $path . '[' . $i . ']';
			if ( ! is_array( $el ) ) {
				return $bad( 'must be an object.', $at );
			}
			if ( empty( $el['id'] ) || ! is_scalar( $el['id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string) $el['id'] ) ) {
				return $bad( 'needs an id made of letters and digits.', $at );
			}
			if ( isset( $ids[ (string) $el['id'] ] ) ) {
				return $bad( 'the id "' . $el['id'] . '" is used twice.', $at );
			}
			$ids[ (string) $el['id'] ] = true;
			if ( empty( $el['elType'] ) || ! is_string( $el['elType'] ) || ! preg_match( '/^[a-z0-9_-]{1,64}$/', $el['elType'] ) ) {
				return $bad( 'needs an elType, such as container, section, column or widget.', $at );
			}
			if ( 'widget' === $el['elType'] && ( empty( $el['widgetType'] ) || ! is_string( $el['widgetType'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $el['widgetType'] ) ) ) {
				return $bad( 'a widget needs a widgetType.', $at );
			}
			if ( isset( $el['settings'] ) && ! is_array( $el['settings'] ) ) {
				return $bad( 'settings must be an object.', $at );
			}
			if ( isset( $el['elements'] ) ) {
				$error = self::check_elements( $el['elements'], $at . '.elements', $depth + 1, $ids );
				if ( $error ) {
					return $error;
				}
			}
		}
		return null;
	}

	/**
	 * Run every new piece of text through the HTML rules. Text that is already in this kind of place is left alone.
	 *
	 * @param string      $path  where it is, for error messages
	 * @param string|null $place the kind of place, from place(); worked out from $path if left out
	 */
	public static function clean_strings( $value, &$context, $path, $place = null ) {
		$place = $place ?? self::place( $path );
		if ( $value instanceof stdClass ) {
			$clean = self::clean_strings( get_object_vars( $value ), $context, $path, $place );
			return is_wp_error( $clean ) ? $clean : (object) $clean;
		}
		$free = GAM_Settings::get( 'allow_scripts' );
		if ( is_array( $value ) ) {
			$place = self::enter( $place, $value );
			$names = $free ? array() : preg_grep( '/^\s*(?:on[a-z]+|srcdoc)\s*$/i', self::attribute( $value ) );
			// Name and value together: neither has to look like code by itself.
			if ( $names && ! isset( $context['pairs'][ $place ][ wp_json_encode( json_decode( (string) wp_json_encode( $value['value'] ), true ) ) ] ) ) {
				return new WP_Error( 'gam_unsafe_html', $path . ': the attribute "' . reset( $names ) . '" is not allowed.', array( 'status' => 422 ) );
			}
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && false !== strpos( $k, '<' ) ) {
					return new WP_Error( 'gam_unsafe_html', $path . ': a key contains markup.', array( 'status' => 422 ) );
				}
				$at = self::step( $place, $k );
				// Elementor 4 keeps custom CSS packed as base64.
				if ( 'raw' === $k && is_string( $v ) && ! $free && ! self::known( $context, $v, $at ) && false !== strpos( (string) base64_decode( $v ), '<' ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
					return new WP_Error( 'gam_unsafe_html', $path . ': custom CSS must not contain HTML.', array( 'status' => 422 ) );
				}
				$v = self::clean_strings( $v, $context, $path . '.' . $k, $at );
				if ( is_wp_error( $v ) ) {
					return $v;
				}
				$value[ $k ] = $v;
			}
			return $value;
		}
		if ( ! is_string( $value ) || $free || self::known( $context, $value, $place ) ) {
			return $value;
		}
		// Browsers ignore control characters and spaces inside "javascript:".
		$bare = preg_replace( '/[\x00-\x20\x7f]+/', '', html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
		if ( 0 === stripos( $bare, 'data:image/svg' ) ) {
			// Fine as a picture, but never as the address of a link.
			return ! preg_match( '/link|href|button\w*url|^\.(?:original\.)?url(?:\.|$)/i', (string) strstr( $place, '.' ) ) && GAM_HTML::safe_svg_address( $value ) ? $value : new WP_Error( 'gam_unsafe_html', $path . ': an SVG address is only allowed for a picture, and only if it holds a plain drawing without scripts, styles or outside links. Upload the picture instead.', array( 'status' => 422 ) );
		}
		if ( preg_match( '#^(?:javascript:|vbscript:|data:[a-z]+/(?!(?:png|jpe?g|gif|webp)[;,]))#i', $bare ) ) {
			return new WP_Error( 'gam_unsafe_html', $path . ': script links are not allowed.', array( 'status' => 422 ) );
		}
		// Elementor's "custom attributes" are written as name|value lines.
		if ( preg_match( '/(?:^|[\s,"\'\/])on[a-z]{3,}\s*(?:\||=)/i', $value ) ) {
			return new WP_Error( 'gam_unsafe_html', $path . ': event attributes such as onclick are not allowed.', array( 'status' => 422 ) );
		}
		if ( false === strpos( $value, '<' ) ) {
			return $value;
		}
		if ( ! isset( $context['pieces'][ $place ] ) ) {
			$context['pieces'][ $place ] = GAM_HTML::pieces( array_map( 'strval', array_keys( $context['known'][ $place ] ?? array() ) ) );
		}
		$r = GAM_HTML::check( $value, $context['pieces'][ $place ] );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( $r->get_error_code(), $path . ': ' . $r->get_error_message(), $r->get_error_data() );
		}
		$context['normalized'] += $r['normalized'] ? 1 : 0;
		return $r['html'];
	}

	/**
	 * Make Elementor rebuild its CSS and cached HTML for a post. Harmless on other posts.
	 */
	public static function clear_cache( $post_id ) {
		if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return;
		}
		foreach ( array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_inline_svg' ) as $key ) {
			delete_post_meta( $post_id, $key );
		}
		if ( ! class_exists( '\Elementor\Plugin' ) || empty( \Elementor\Plugin::$instance->files_manager ) ) {
			return;
		}
		try {
			// Clears the generated files of the whole site: headers, footers and shared parts can be used anywhere.
			\Elementor\Plugin::$instance->files_manager->clear_cache();
			GAM_Elementor::announce( $post_id );
		} catch ( \Throwable $e ) {
			GAM_Log::add( 'elementor.cache', 'error', $e->getMessage(), $post_id );
		}
	}

	/**
	 * Elementor keeps a plain copy of the page in post_content, for search and for when Elementor is off.
	 * Saving it also updates the modified date and makes a revision.
	 */
	private static function refresh_text( $post_id ) {
		$text = null;
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->db ) && method_exists( \Elementor\Plugin::$instance->db, 'get_plain_text' ) ) {
			try {
				ob_start();
				$text = \Elementor\Plugin::$instance->db->get_plain_text( $post_id );
			} catch ( \Throwable $e ) {
				$text = null; // A widget could not be drawn here. The page itself is not affected.
			} finally {
				ob_end_clean();
			}
		}
		$fields = array( 'ID' => $post_id );
		if ( is_string( $text ) ) {
			$fields['post_content'] = $text;
		}
		GAM_Content::save( $fields );
	}
}
