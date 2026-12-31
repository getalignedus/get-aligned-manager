<?php
/**
 * Stand-in for Divi 5, for TEST SITES ONLY. Divi is paid software, so the tests cannot install it.
 *
 * It has the same function, class, option, post type and meta names as Divi 5, taken from Elegant Themes'
 * developer documentation (dev.elegantthemes.com), their d5-dev-tool repository, and free plugins that
 * work with Divi 5.19. It shows layouts in a very simple way. It does not prove that real Divi agrees.
 */
define( 'ET_BUILDER_VERSION', '5.19.1' );
define( 'ET_BUILDER_PRODUCT_VERSION', '5.19.1' );

// phpcs:disable
function et_builder_d5_enabled() {
	return ! get_option( 'gam_test_divi4' );
}
function et_get_option( $name, $default = '', $object = '', $force = false, $global = false, $main = '', $sub = '', $product = false ) {
	if ( $product ) {
		return get_option( 'et_divi_' . $name, $default );
	}
	$all = get_option( 'et_divi', array() );
	return isset( $all[ $name ] ) ? $all[ $name ] : $default;
}
function et_update_option( $name, $value, $global = false, $main = '', $sub = '', $product = false ) {
	if ( $product ) {
		update_option( 'et_divi_' . $name, $value );
		return;
	}
	$all          = get_option( 'et_divi', array() );
	$all[ $name ] = $value;
	update_option( 'et_divi', $all );
}
class ET_Core_PageResource {
	public static function remove_static_resources( $post_id, $owner = 'core', $force = false, $slug = 'all' ) {
		update_option( 'gam_test_divi_cleared', array_merge( get_option( 'gam_test_divi_cleared', array() ), array( $post_id ) ) );
	}
}
eval( 'namespace ET\Builder\Packages\GlobalData; class GlobalData {
	public static $customizer_colors = array( "gcid-primary-color" => array( "option_name" => "accent_color", "default" => "#2ea3f2" ) );
	public static $customizer_fonts  = array( "--et_global_heading_font" => array( "option_name" => "heading_font", "default" => "Open Sans" ) );
}' );

add_action( 'init', function () {
	foreach ( array( 'et_theme_builder', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_pb_layout' ) as $type ) {
		register_post_type( $type, array( 'public' => false, 'supports' => array( 'title', 'editor', 'revisions' ) ) );
	}
	$box = function ( $attrs, $content, $block ) {
		$name = str_replace( 'divi/', '', $block->name );
		$get  = function ( $key ) use ( $attrs ) {
			$v = $attrs[ $key ]['innerContent']['desktop']['value'] ?? '';
			return is_array( $v ) ? ( $v['text'] ?? '' ) : $v;
		};
		return '<div class="et_pb_' . $name . '">' . $get( 'title' ) . $get( 'content' ) . $get( 'button' ) . $content . '</div>';
	};
	foreach ( array( 'placeholder', 'section', 'row', 'row-inner', 'column', 'column-inner', 'group', 'text', 'heading', 'button', 'code', 'image', 'blurb', 'menu', 'fullwidth-header', 'shortcode-module', 'global-layout' ) as $name ) {
		register_block_type( 'divi/' . $name, array( 'title' => $name, 'attributes' => array( 'module' => array( 'type' => 'object' ) ), 'render_callback' => $box ) );
	}
	foreach ( array( 'dipi/hover-box', 'dipi/carousel' ) as $name ) { // Modules of another plugin.
		register_block_type( $name, array( 'title' => $name, 'attributes' => array( 'module' => array( 'type' => 'object' ) ), 'render_callback' => $box ) );
	}
} );

// Divi has its own filter on saving. This one takes scripts out, to test that the plugin notices.
add_filter( 'wp_insert_post_data', function ( $data ) {
	if ( get_option( 'gam_test_divi_filter' ) ) {
		$data['post_content'] = str_replace( 'FILTERME', '', $data['post_content'] );
	}
	return $data;
} );
