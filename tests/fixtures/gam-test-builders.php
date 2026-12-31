<?php
/**
 * Stand-ins for WPBakery and Avada, for TEST SITES ONLY. Both are paid software, so the tests cannot install
 * them. They have the same constant, shortcode, meta and function names as the real ones, taken from free
 * plugins that work with them. They show layouts in a very simple way, and prove nothing about the real builders.
 */
// phpcs:disable
$gam_test_builder = get_option( 'gam_test_builder' );
$gam_test_tags    = array();
if ( 'wpbakery' === $gam_test_builder ) {
	define( 'WPB_VC_VERSION', '9.2' );
	$gam_test_tags = array( 'vc_section', 'vc_row', 'vc_row_inner', 'vc_column', 'vc_column_inner', 'vc_column_text', 'vc_custom_heading', 'vc_btn', 'vc_single_image', 'vc_raw_html', 'vc_raw_js', 'vc_tta_tabs', 'vc_tta_section', 'vc_empty_space' );
	// The real one prints the design options from this setting, not from the layout.
	add_action( 'wp_head', function () {
		echo '<style>' . get_post_meta( get_queried_object_id(), '_wpb_shortcodes_custom_css', true ) . '</style>';
	} );
} elseif ( 'avada' === $gam_test_builder ) {
	define( 'FUSION_BUILDER_VERSION', '3.15.0' );
	$gam_test_tags = array( 'fusion_builder_container', 'fusion_builder_row', 'fusion_builder_row_inner', 'fusion_builder_column', 'fusion_builder_column_inner', 'fusion_text', 'fusion_title', 'fusion_button', 'fusion_code' );
	function fusion_reset_all_caches() {
		update_option( 'gam_test_avada_cleared', 1 + (int) get_option( 'gam_test_avada_cleared' ) );
	}
}
foreach ( $gam_test_tags as $tag ) {
	add_shortcode( $tag, function ( $atts, $content = '', $tag = '' ) {
		if ( in_array( $tag, array( 'vc_raw_html', 'vc_raw_js' ), true ) ) {
			return rawurldecode( base64_decode( wp_strip_all_tags( $content ) ) );
		}
		if ( 'fusion_code' === $tag ) {
			return base64_decode( $content );
		}
		$text = is_array( $atts ) ? ( $atts['text'] ?? ( $atts['title'] ?? '' ) ) : '';
		return '<div class="' . $tag . '">' . str_replace( array( '`{`', '`}`', '``' ), array( '[', ']', '"' ), $text ) . do_shortcode( (string) $content ) . '</div>';
	} );
}
