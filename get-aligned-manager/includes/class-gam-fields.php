<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Custom fields of a post: Advanced Custom Fields when it is active, and otherwise the plain fields
 * WordPress shows in its own Custom Fields box. Hidden fields (starting with _) and the data of
 * page builders and SEO plugins are never touched here.
 */
class GAM_Fields {

	const NAME     = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/D';
	const RESERVED = '/^(?:ct_|et_|fusion_|tcb_|tve_|brizy|breakdance|bricks|oxygen|panels_data|rank_math_|elementor|wpb_|vcv)/i';

	/** ACF fields that belong on this post: name => field. */
	private static function acf( $id ) {
		$out = array();
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) || ! function_exists( 'update_field' ) ) {
			return $out;
		}
		foreach ( acf_get_field_groups( array( 'post_id' => $id ) ) as $group ) {
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				if ( is_array( $field ) && ! empty( $field['name'] ) ) {
					$out[ $field['name'] ] = $field;
				}
			}
		}
		return $out;
	}

	private static function usable( $name ) {
		return preg_match( self::NAME, (string) $name ) && ! preg_match( self::RESERVED, (string) $name ) && ! is_protected_meta( (string) $name, 'post' );
	}

	/** Plain fields on a post: name => list of values. */
	private static function plain( $id, $acf ) {
		$out = array();
		foreach ( (array) get_post_meta( $id ) as $name => $values ) {
			// A field with a hidden partner that says "field_..." belongs to ACF, such as one row of a repeater.
			if ( ! isset( $acf[ $name ] ) && self::usable( $name ) && 0 !== strpos( (string) get_post_meta( $id, '_' . $name, true ), 'field_' ) ) {
				$out[ $name ] = array_map( 'maybe_unserialize', $values );
			}
		}
		return $out;
	}

	public static function read( $p ) {
		$post = GAM_Content::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$acf   = self::acf( $post->ID );
		$items = array();
		foreach ( $acf as $name => $field ) {
			$items[] = array_filter( array(
				'name'    => $name,
				'label'   => $field['label'],
				'type'    => $field['type'],
				'choices' => $field['choices'] ?? null,
			) ) + array(
				'source' => 'acf',
				'value'  => get_field( $field['key'], $post->ID, false ),
			);
		}
		foreach ( self::plain( $post->ID, $acf ) as $name => $values ) {
			$items[] = array(
				'name'   => $name,
				'source' => 'wordpress',
				'value'  => 1 === count( $values ) ? $values[0] : $values,
			);
		}
		return array(
			'id'    => $post->ID,
			'items' => $items,
		);
	}

	public static function update( $p, $dry ) {
		$post = GAM_Content::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$fields = isset( $p['fields'] ) ? $p['fields'] : null;
		$bad    = function ( $code, $message ) {
			return new WP_Error( $code, $message, array( 'status' => 400 ) );
		};
		if ( ! is_array( $fields ) || ! $fields || isset( $fields[0] ) ) {
			return $bad( 'gam_missing_fields', 'fields must be an object, e.g. {"city": "Denver"}. null empties a field.' );
		}
		$acf    = self::acf( $post->ID );
		$target = $post->ID . ':' . implode( ',', array_keys( $fields ) );
		if ( strlen( $target ) > 250 ) {
			return $bad( 'gam_too_many_fields', 'Send fewer fields at a time.' );
		}
		foreach ( $fields as $name => $value ) {
			if ( ! self::usable( $name ) ) {
				return $bad( 'gam_bad_field', '"' . sanitize_text_field( (string) $name ) . '" cannot be changed here.' );
			}
			if ( ! isset( $acf[ $name ] ) ) {
				if ( 0 === strpos( (string) get_post_meta( $post->ID, '_' . $name, true ), 'field_' ) ) {
					return $bad( 'gam_bad_field', '"' . $name . '" is part of another field. GET this address to see the fields.' );
				}
				if ( null !== $value && ! is_scalar( $value ) ) {
					return $bad( 'gam_bad_field', '"' . $name . '" must be text or a number.' );
				}
				$now = get_post_meta( $post->ID, $name, false );
				if ( count( $now ) > 1 || ( $now && ! is_scalar( $now[0] ) ) ) {
					return $bad( 'gam_bad_field', '"' . $name . '" holds a list that belongs to another plugin, so it cannot be changed here.' );
				}
			} elseif ( ! empty( $acf[ $name ]['choices'] ) && null !== $value && empty( $acf[ $name ]['allow_custom'] ) && empty( $acf[ $name ]['other_choice'] ) && array_diff( array_map( 'strval', (array) $value ), array_map( 'strval', array_keys( $acf[ $name ]['choices'] ) ) ) ) {
				return $bad( 'gam_bad_field', '"' . $name . '" must be one of: ' . implode( ', ', array_keys( $acf[ $name ]['choices'] ) ) . '.' );
			}
		}
		$context = GAM_Builders::context( wp_list_pluck( self::capture( $target ), 'value' ), 'fields' );
		$fields  = GAM_Builders::clean_strings( $fields, $context, 'fields' );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( $dry ) {
			return array(
				'id'      => $post->ID,
				'changes' => array_keys( $fields ),
			);
		}
		$change = GAM_Changes::begin( 'fields.update', 'post_fields', $target, 'Custom fields of "' . $post->post_title . '": ' . implode( ', ', array_keys( $fields ) ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		foreach ( $fields as $name => $value ) {
			self::write( $post->ID, $name, $acf[ $name ]['key'] ?? '', null !== $value, $value );
		}
		self::saved( $post->ID );
		GAM_Changes::done( $change );
		return self::read( array( 'id' => $post->ID ) ) + array( 'change_id' => $change );
	}

	private static function write( $id, $name, $key, $exists, $value ) {
		if ( $key && function_exists( 'update_field' ) ) {
			$exists ? update_field( $key, wp_slash( $value ), $id ) : delete_field( $key, $id );
		} elseif ( $exists ) {
			update_post_meta( $id, $name, is_string( $value ) ? wp_slash( $value ) : $value );
		} else {
			delete_post_meta( $id, $name );
		}
	}

	private static function saved( $id ) {
		clean_post_cache( $id );
		GAM_Builders::clear_cache( $id ); // Elementor widgets can show custom fields.
		GAM_Cache::purge( array( get_permalink( $id ) ) );
	}

	/** @param string $target "post ID:name,name" */
	public static function capture( $target ) {
		list( $id, $names ) = explode( ':', $target, 2 );
		if ( ! get_post( (int) $id ) ) {
			return null;
		}
		wp_cache_delete( (int) $id, 'post_meta' );
		$acf = self::acf( (int) $id );
		$out = array();
		foreach ( explode( ',', $names ) as $name ) {
			$key          = $acf[ $name ]['key'] ?? '';
			$out[ $name ] = array(
				'key'    => $key,
				'exists' => metadata_exists( 'post', (int) $id, $name ),
				'value'  => $key ? get_field( $key, (int) $id, false ) : get_post_meta( (int) $id, $name, true ),
			);
		}
		return $out;
	}

	public static function restore( $target, $state ) {
		$id = (int) $target;
		if ( ! get_post( $id ) || ! is_array( $state ) ) {
			return new WP_Error( 'gam_gone', 'This item has been deleted for good, so its fields cannot be put back.', array( 'status' => 410 ) );
		}
		foreach ( $state as $name => $was ) {
			if ( $was['key'] && ! function_exists( 'update_field' ) ) {
				return new WP_Error( 'gam_no_acf', 'Advanced Custom Fields is not active, so its fields cannot be put back.', array( 'status' => 409 ) );
			}
			self::write( $id, $name, $was['key'], $was['exists'], $was['value'] );
		}
		self::saved( $id );
		return true;
	}

	/** All fields to copy to another post, exactly as stored, with the hidden partners ACF needs. */
	public static function for_copy( $id ) {
		$out = array();
		$all = (array) get_post_meta( $id );
		foreach ( $all as $name => $values ) {
			if ( self::usable( $name ) ) {
				$out[ $name ] = array_map( 'maybe_unserialize', $values );
				if ( 0 === strpos( (string) ( $all[ '_' . $name ][0] ?? '' ), 'field_' ) ) {
					$out[ '_' . $name ] = array( $all[ '_' . $name ][0] );
				}
			}
		}
		return $out;
	}
}
