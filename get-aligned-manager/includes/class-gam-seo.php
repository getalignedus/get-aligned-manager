<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO fields for Yoast SEO and Rank Math. The fields are passed to wp_insert_post / wp_update_post
 * as meta_input, so they are saved before save_post runs and the SEO plugin's own index sees them.
 */
class GAM_SEO {

	public static function active_plugins() {
		$out = array();
		if ( defined( 'WPSEO_VERSION' ) ) {
			$out[] = 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$out[] = 'rankmath';
		}
		return $out;
	}

	/**
	 * Validate the "seo" object from a request.
	 *
	 * @param mixed $seo keys: title, description, focus_keyword, og_image_id
	 * @return array|WP_Error normalized fields (only the ones given)
	 */
	public static function normalize( $seo ) {
		if ( null === $seo || '' === $seo ) {
			return array();
		}
		if ( ! is_array( $seo ) ) {
			return new WP_Error( 'gam_bad_seo', 'seo must be an object', array( 'status' => 400 ) );
		}
		$out = array();
		if ( isset( $seo['title'] ) ) {
			$out['title'] = sanitize_text_field( $seo['title'] );
		}
		if ( isset( $seo['description'] ) ) {
			$out['description'] = sanitize_textarea_field( $seo['description'] );
		}
		if ( isset( $seo['focus_keyword'] ) ) {
			$out['focus_keyword'] = sanitize_text_field( $seo['focus_keyword'] );
		}
		if ( isset( $seo['og_image_id'] ) ) {
			$id = absint( $seo['og_image_id'] );
			if ( $id && ! wp_attachment_is_image( $id ) ) {
				return new WP_Error( 'gam_bad_og_image', 'seo.og_image_id is not an image in the media library', array( 'status' => 400 ) );
			}
			$out['og_image_id'] = $id;
		}
		return $out;
	}

	/**
	 * Turn normalized fields into post meta for whichever SEO plugins are active.
	 * With neither active, Yoast-style meta is stored so it is there if Yoast is turned on later.
	 */
	public static function to_meta( $seo ) {
		$meta    = array();
		$plugins = self::active_plugins();
		$og_url  = ! empty( $seo['og_image_id'] ) ? wp_get_attachment_url( $seo['og_image_id'] ) : '';

		if ( in_array( 'yoast', $plugins, true ) || empty( $plugins ) ) {
			if ( isset( $seo['title'] ) ) {
				$meta['_yoast_wpseo_title'] = $seo['title'];
			}
			if ( isset( $seo['description'] ) ) {
				$meta['_yoast_wpseo_metadesc'] = $seo['description'];
			}
			if ( isset( $seo['focus_keyword'] ) ) {
				$meta['_yoast_wpseo_focuskw'] = $seo['focus_keyword'];
			}
			if ( $og_url ) {
				$meta['_yoast_wpseo_opengraph-image']    = esc_url_raw( $og_url );
				$meta['_yoast_wpseo_opengraph-image-id'] = (string) $seo['og_image_id'];
			}
		}
		if ( in_array( 'rankmath', $plugins, true ) ) {
			if ( isset( $seo['title'] ) ) {
				$meta['rank_math_title'] = $seo['title'];
			}
			if ( isset( $seo['description'] ) ) {
				$meta['rank_math_description'] = $seo['description'];
			}
			if ( isset( $seo['focus_keyword'] ) ) {
				$meta['rank_math_focus_keyword'] = $seo['focus_keyword'];
			}
			if ( $og_url ) {
				$meta['rank_math_facebook_image']    = esc_url_raw( $og_url );
				$meta['rank_math_facebook_image_id'] = (string) $seo['og_image_id'];
			}
		}
		return $meta;
	}

	public static function read( $post_id ) {
		if ( in_array( 'rankmath', self::active_plugins(), true ) && ! defined( 'WPSEO_VERSION' ) ) {
			return array(
				'title'         => (string) get_post_meta( $post_id, 'rank_math_title', true ),
				'description'   => (string) get_post_meta( $post_id, 'rank_math_description', true ),
				'focus_keyword' => (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ),
				'og_image_id'   => (int) get_post_meta( $post_id, 'rank_math_facebook_image_id', true ),
			);
		}
		return array(
			'title'         => (string) get_post_meta( $post_id, '_yoast_wpseo_title', true ),
			'description'   => (string) get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ),
			'focus_keyword' => (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ),
			'og_image_id'   => (int) get_post_meta( $post_id, '_yoast_wpseo_opengraph-image-id', true ),
		);
	}
}
