<?php
// Part of gam-test-trees.php: only loaded when the test asks for Breakdance or Oxygen 6.
// phpcs:disable
namespace Breakdance\Data {
	function set_meta( $id, $key, $value ) {
		update_post_meta( $id, $key, wp_slash( wp_json_encode( $value ) ) );
	}
}
namespace Breakdance\Render {
	function generateCacheForPost( $id ) {
		\gam_test_note( 'css ' . $id );
		return array( 'x' );
	}
}
