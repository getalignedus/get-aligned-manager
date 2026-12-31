<?php
/**
 * Stand-ins for Bricks, Breakdance, Oxygen 6 and the older Oxygen, for TEST SITES ONLY. All are paid software, so
 * the tests cannot install them. They have the same constants, functions and meta names as the real ones, taken
 * from free plugins that work with them. They show layouts in a very simple way, and prove nothing about the
 * real builders.
 */
// phpcs:disable
namespace {
	$gam_test_tree = get_option( 'gam_test_tree' );
	function gam_test_note( $what ) {
		update_option( 'gam_test_trees_log', array_merge( (array) get_option( 'gam_test_trees_log', array() ), array( $what ) ) );
	}
	if ( 'bricks' === $gam_test_tree ) {
		define( 'BRICKS_VERSION', '2.4.6' );
		class_alias( 'GAM_Test_Pipeline', 'Bricks\Abilities\Save_Pipeline' );
		class_alias( 'GAM_Test_Elements', 'Bricks\Elements' );
		add_action( 'init', function () {
			register_post_type( 'bricks_template', array( 'public' => false ) );
		} );
	} elseif ( 'breakdance' === $gam_test_tree || 'oxygen6' === $gam_test_tree ) {
		define( '__BREAKDANCE_VERSION', 'oxygen6' === $gam_test_tree ? '6.2.3' : '3.0.2' );
		define( 'BREAKDANCE_MODE', 'oxygen6' === $gam_test_tree ? 'oxygen' : 'breakdance' );
		class_alias( 'GAM_Test_Section', 'EssentialElements\Section' );
		class_alias( 'GAM_Test_Heading', 'EssentialElements\Heading' );
		require __DIR__ . '/gam-test-trees/breakdance.php';
	} elseif ( 'oxygen' === $gam_test_tree ) {
		define( 'CT_VERSION', '4.9.8' );
		function ct_base64_encode_decode_tree( $children ) {
			foreach ( $children as &$c ) {
				if ( isset( $c['options']['original']['code-php'] ) ) {
					$c['options']['original']['code-php'] = base64_encode( $c['options']['original']['code-php'] );
				}
				$c['children'] = ct_base64_encode_decode_tree( $c['children'] ?? array() );
			}
			return $children;
		}
		function components_json_to_shortcodes( $json ) {
			$build = function ( $list ) use ( &$build ) {
				$out = '';
				foreach ( $list as $c ) {
					$tag  = $c['name'] . ( ( $c['depth'] ?? 1 ) > 1 ? '_' . $c['depth'] : '' );
					$out .= '[' . $tag . " ct_sign_sha256='x' ct_options='" . wp_json_encode( array_diff_key( $c['options'], array( 'ct_content' => 1 ) ) ) . "']" . ( $c['options']['ct_content'] ?? '' ) . $build( $c['children'] ?? array() ) . '[/' . $tag . ']';
				}
				return $out;
			};
			return $build( json_decode( $json, true )['children'] );
		}
		function oxy_update_post_meta( $id, $key, $value ) {
			update_post_meta( $id, '_' . $key, $value );
		}
		function oxygen_vsb_cache_page_css( $id ) {
			gam_test_note( 'css ' . $id );
		}
		add_action( 'init', function () {
			register_post_type( 'ct_template', array( 'public' => false ) );
		} );
	}

	class GAM_Test_Elements {
		public static $elements = array( 'section' => array(), 'container' => array(), 'heading' => array(), 'text-basic' => array(), 'code' => array(), 'button' => array() );
		public static function load_elements() {
			gam_test_note( 'load' );
		}
	}
	class GAM_Test_Pipeline {
		public static function document_digest( $elements ) {
			return md5( wp_json_encode( $elements ) );
		}
		public static function execute_partial( $id, $elements, $area, $digest ) {
			$key    = '_bricks_page_' . $area . '_2';
			$stored = get_post_meta( $id, $key, true );
			if ( self::document_digest( is_array( $stored ) ? $stored : array() ) !== $digest ) {
				return new WP_Error( 'document_digest_mismatch', 'Changed meanwhile.' );
			}
			foreach ( $elements as $e ) {
				if ( 'Refuse me' === ( $e['settings']['text'] ?? '' ) ) {
					return new WP_Error( 'no', 'Not this one.' );
				}
				if ( 'Break me' === ( $e['settings']['text'] ?? '' ) ) {
					$elements = array_slice( $elements, 1 );
				}
			}
			gam_test_note( 'save ' . $area );
			update_post_meta( $id, $key, wp_slash( $elements ) );
			return array( 'elements' => $elements );
		}
	}
	class GAM_Test_Section {
		public static function nestingRule() {
			return array( 'type' => 'section' );
		}
	}
	class GAM_Test_Heading {
		public static function nestingRule() {
			return array( 'type' => 'final' );
		}
	}
}
