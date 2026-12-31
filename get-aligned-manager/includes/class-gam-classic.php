<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What classic themes keep outside their pages: widgets and Customizer settings.
 */
class GAM_Classic {

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/* ------------------------------------------------------------------ */
	/* Widgets                                                             */
	/* ------------------------------------------------------------------ */

	/** @return array area => list of widget IDs */
	private static function placed() {
		$placed = get_option( 'sidebars_widgets', array() );
		$placed = is_array( $placed ) ? $placed : array();
		unset( $placed['array_version'] );
		return array_map( function ( $ids ) {
			return array_values( array_filter( (array) $ids, 'is_string' ) );
		}, $placed );
	}

	/** @return WP_Widget[] type => widget */
	private static function types() {
		global $wp_widget_factory;
		$out = array();
		foreach ( $wp_widget_factory->widgets as $widget ) {
			$out[ $widget->id_base ] = $widget;
		}
		return $out;
	}

	private static function settings( $type ) {
		$all = get_option( 'widget_' . $type, array() );
		return is_array( $all ) ? $all : array();
	}

	private static function split( $id ) {
		return preg_match( '/^(.+)-(\d+)\z/', $id, $m ) ? array( $m[1], (int) $m[2] ) : array( $id, 0 );
	}

	private static function format( $id, $types ) {
		list( $type, $number ) = self::split( $id );
		return array(
			'id'       => $id,
			'type'     => $type,
			'name'     => isset( $types[ $type ] ) ? $types[ $type ]->name : null,
			'settings' => GAM_Options::mask( self::settings( $type )[ $number ] ?? array() ),
		);
	}

	public static function read_widgets() {
		global $wp_registered_sidebars;
		$types = self::types();
		$areas = array();
		$known = $wp_registered_sidebars + array( 'wp_inactive_widgets' => array( 'name' => 'Inactive widgets' ) );
		foreach ( self::placed() + array_fill_keys( array_keys( $wp_registered_sidebars ), array() ) as $area => $ids ) {
			$areas[] = array(
				'sidebar' => (string) $area,
				'name'    => $known[ $area ]['name'] ?? null,
				'in_use'  => isset( $known[ $area ] ) && 'wp_inactive_widgets' !== $area,
				'items'   => array_map( function ( $id ) use ( $types ) {
					return self::format( $id, $types );
				}, $ids ),
			);
		}
		return array(
			'items' => $areas,
			'types' => array_map( function ( $widget ) {
				return $widget->name;
			}, $types ),
		);
	}

	public static function update_widgets( $p, $dry ) {
		global $wp_registered_sidebars;
		$area = $p['sidebar'] ?? '';
		if ( ! is_string( $area ) || ( ! isset( $wp_registered_sidebars[ $area ] ) && 'wp_inactive_widgets' !== $area ) ) {
			return self::bad( 'gam_bad_sidebar', 'sidebar must be the ID of a widget area of this theme. GET /widgets lists them.' );
		}
		if ( ! isset( $p['items'] ) || ! is_array( $p['items'] ) || array_filter( $p['items'], function ( $i ) {
			return ! is_array( $i );
		} ) ) {
			return self::bad( 'gam_missing_fields', 'items must be a list of widgets: {"id": "text-2"} for one that exists, or {"type": "text", "settings": {...}} for a new one.' );
		}
		$placed = self::placed();
		$types  = self::types();
		$where  = array();
		foreach ( $placed as $a => $ids ) {
			foreach ( $ids as $id ) {
				$where[ $id ] = $a;
			}
		}
		$list  = array();
		$write = array(); // type => number => settings
		$added = array();
		foreach ( array_values( $p['items'] ) as $i => $item ) {
			$at = 'items[' . $i . ']';
			if ( isset( $item['id'] ) ) {
				if ( ! is_string( $item['id'] ) || ! isset( $where[ $item['id'] ] ) || in_array( $item['id'], $list, true ) ) {
					return self::bad( 'gam_bad_widget', $at . ': there is no such widget, or it is in the list twice.' );
				}
				list( $type, $number ) = self::split( $item['id'] );
				$id                    = $item['id'];
				$old                   = self::settings( $type )[ $number ] ?? array();
			} else {
				$type = isset( $item['type'] ) && is_string( $item['type'] ) ? $item['type'] : '';
				if ( ! isset( $types[ $type ] ) ) {
					return self::bad( 'gam_bad_widget', $at . ': type must be one of: ' . implode( ', ', array_keys( $types ) ) . '.' );
				}
				$numbers = array_filter( array_merge( array( 1 ), array_keys( self::settings( $type ) ), array_keys( $write[ $type ] ?? array() ), array_map( function ( $id ) use ( $type ) {
					$s = self::split( $id );
					return $s[0] === $type ? $s[1] : 0;
				}, array_keys( $where ) ) ), 'is_int' );
				$number  = max( $numbers ) + 1;
				$id      = $type . '-' . $number;
				$old     = array();
				$added[] = $id;
			}
			if ( isset( $item['settings'] ) || ! isset( $item['id'] ) ) {
				if ( ! isset( $types[ $type ] ) || ! $number || ! is_array( $item['settings'] ?? array() ) ) {
					return self::bad( 'gam_bad_widget', $at . ': the settings of this widget cannot be changed here.' );
				}
				$new = GAM_Options::check_value( $item['settings'] ?? array(), $old, $at . '.settings' );
				if ( is_wp_error( $new ) ) {
					return $new;
				}
				// The widget's own check, the same as in wp-admin.
				$new = $types[ $type ]->update( $new + $old, $old );
				if ( ! is_array( $new ) ) {
					return self::bad( 'gam_bad_widget', $at . ': the widget did not accept these settings.', 422 );
				}
				$write[ $type ][ $number ] = $new;
			}
			$list[] = $id;
		}
		$dropped = array_values( array_diff( $placed[ $area ] ?? array(), $list ) );
		$plan    = array(
			'sidebar'      => $area,
			'items'        => $list,
			'new'          => $added,
			'now_inactive' => 'wp_inactive_widgets' === $area ? array() : $dropped,
		);
		if ( 'wp_inactive_widgets' === $area && $dropped ) {
			return self::bad( 'gam_bad_widget', 'Inactive widgets are not thrown away here. Keep them all in the list, or add them to a widget area.' );
		}
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'widgets.update', 'widgets', 'widgets', 'Widgets in "' . ( $wp_registered_sidebars[ $area ]['name'] ?? $area ) . '"' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		foreach ( $write as $type => $numbers ) {
			update_option( 'widget_' . $type, $numbers + self::settings( $type ) + array( '_multiwidget' => 1 ) );
		}
		foreach ( $placed as $a => $ids ) {
			$placed[ $a ] = array_values( array_diff( $ids, $list ) );
		}
		$placed[ $area ] = $list;
		if ( $dropped ) {
			$placed['wp_inactive_widgets'] = array_merge( $placed['wp_inactive_widgets'] ?? array(), $dropped );
		}
		wp_set_sidebars_widgets( $placed );
		GAM_Changes::done( $change );
		GAM_Cache::purge();
		return $plan + array( 'change_id' => $change );
	}

	/* ------------------------------------------------------------------ */
	/* Customizer                                                          */
	/* ------------------------------------------------------------------ */

	/** The settings the theme shows in the Customizer, asked from the theme itself. */
	private static function customizer() {
		static $manager = null;
		if ( null === $manager ) {
			$manager = false;
			ob_start();
			try {
				require_once ABSPATH . 'wp-admin/includes/theme.php';
				require_once ABSPATH . 'wp-admin/includes/template.php';
				require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
				$m = new WP_Customize_Manager();
				$m->register_controls();
				do_action( 'customize_register', $m );
				$manager = $m;
			} catch ( \Throwable $e ) {
				$manager = false; // Some themes only do this inside wp-admin.
			} finally {
				ob_end_clean();
			}
		}
		return $manager;
	}

	/** Customizer settings with their own route, or that do not belong to the theme. */
	private static function elsewhere( $name ) {
		return (bool) preg_match( '/^(?:active_theme$|nav_menu|custom_css|sidebars_widgets|widget_|external_header_video$)/', $name ) || ! preg_match( '/^[A-Za-z0-9_.:\/\[\]-]{1,190}\z/', $name );
	}

	public static function read_mods( $p = array() ) {
		$mods    = (array) get_theme_mods();
		$manager = self::customizer();
		$items   = array();
		if ( $manager ) {
			$controls = array();
			foreach ( $manager->controls() as $control ) {
				foreach ( $control->settings as $setting ) {
					if ( is_object( $setting ) && ! isset( $controls[ $setting->id ] ) ) {
						$controls[ $setting->id ] = $control;
					}
				}
			}
			foreach ( $manager->settings() as $setting ) {
				if ( 'theme_mod' !== $setting->type || self::elsewhere( $setting->id ) ) {
					continue;
				}
				$control                = $controls[ $setting->id ] ?? null;
				$items[ $setting->id ] = array_filter( array(
					'name'    => $setting->id,
					'label'   => $control ? wp_strip_all_tags( (string) $control->label ) : '',
					'type'    => $control ? $control->type : '',
					'section' => $control ? (string) $control->section : '',
					'choices' => $control && $control->choices ? $control->choices : null,
				) ) + array(
					'value'   => GAM_Options::mask( $mods[ $setting->id ] ?? $setting->default, $setting->id ),
					'default' => $setting->default,
				);
			}
		}
		foreach ( $mods as $name => $value ) {
			if ( ! isset( $items[ $name ] ) && ! self::elsewhere( (string) $name ) && false === strpos( (string) $name, '[' ) ) {
				$items[ $name ] = array(
					'name'  => (string) $name,
					'value' => GAM_Options::mask( $value, (string) $name ),
				);
			}
		}
		if ( ! empty( $p['search'] ) && is_string( $p['search'] ) ) { // Some themes have thousands.
			$items = array_filter( $items, function ( $item ) use ( $p ) {
				return false !== stripos( $item['name'] . ' ' . ( $item['label'] ?? '' ) . ' ' . ( $item['section'] ?? '' ), $p['search'] );
			} );
		}
		return array(
			'theme' => get_stylesheet(),
			'items' => array_values( $items ),
			'notes' => $manager ? array() : array( 'This theme only lists its settings inside wp-admin, so only the ones that were changed before are shown.' ),
		);
	}

	public static function update_mods( $p, $dry ) {
		$settings = $p['settings'] ?? null;
		if ( ! is_array( $settings ) || ! $settings || isset( $settings[0] ) ) {
			return self::bad( 'gam_missing_fields', 'settings must be an object, e.g. {"header_textcolor": "222222"}. null puts one back to its default.' );
		}
		$mods    = (array) get_theme_mods();
		$manager = self::customizer();
		$new     = array();
		foreach ( $settings as $name => $value ) {
			$setting = $manager ? $manager->get_setting( (string) $name ) : null;
			if ( self::elsewhere( (string) $name ) || ( $setting && 'theme_mod' !== $setting->type ) || ( ! $setting && ! array_key_exists( $name, $mods ) ) ) {
				return self::bad( 'gam_bad_setting', '"' . sanitize_text_field( (string) $name ) . '" is not one of the settings in GET /customizer.' );
			}
			if ( null !== $value ) {
				$value = GAM_Options::check_value( $value, $mods[ $name ] ?? ( $setting ? $setting->default : '' ), (string) $name );
				if ( is_wp_error( $value ) ) {
					return $value;
				}
				if ( $setting ) {
					$valid = $setting->validate( $value );
					$value = is_wp_error( $valid ) ? $valid : $setting->sanitize( $value );
					if ( null === $value || is_wp_error( $value ) ) {
						return self::bad( 'gam_bad_setting', $name . ': ' . ( is_wp_error( $value ) ? $value->get_error_message() : 'the theme does not accept this value.' ), 422 );
					}
				}
			}
			$new[ $name ] = $value;
		}
		$plan = array(
			'theme'    => get_stylesheet(),
			'settings' => GAM_Options::mask( $new ),
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'customizer.update', 'theme_mods', get_stylesheet(), 'Customizer: ' . implode( ', ', array_keys( $new ) ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		foreach ( $new as $name => $value ) {
			$setting = $manager ? $manager->get_setting( (string) $name ) : null;
			$parts   = $setting ? $setting->id_data() : array( 'base' => $name, 'keys' => array() );
			$base    = $parts['base'];
			if ( ! $parts['keys'] ) {
				null === $value ? remove_theme_mod( $base ) : set_theme_mod( $base, $value );
				continue;
			}
			// A setting such as "footer[color]" is one part of a longer list.
			$root = (array) get_theme_mod( $base, array() );
			$node = &$root;
			$last = array_pop( $parts['keys'] );
			foreach ( $parts['keys'] as $key ) {
				if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) {
					$node[ $key ] = array();
				}
				$node = &$node[ $key ];
			}
			if ( null === $value ) {
				unset( $node[ $last ] );
			} else {
				$node[ $last ] = $value;
			}
			unset( $node );
			set_theme_mod( $base, $root );
		}
		GAM_Changes::done( $change );
		GAM_Cache::purge();
		return $plan + array( 'change_id' => $change );
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                                */
	/* ------------------------------------------------------------------ */

	public static function capture( $kind, $target ) {
		if ( 'theme_mods' === $kind ) {
			return GAM_Options::save_options( array( 'theme_mods_' . $target ) );
		}
		$names = array( 'sidebars_widgets' );
		foreach ( array_keys( self::types() ) as $type ) {
			$names[] = 'widget_' . $type;
		}
		return GAM_Options::save_options( $names );
	}

	public static function restore( $kind, $target, $state ) {
		return is_array( $state ) ? GAM_Options::restore( 'option', $target, $state ) : self::bad( 'gam_gone', 'There is nothing to put back.', 410 );
	}
}
