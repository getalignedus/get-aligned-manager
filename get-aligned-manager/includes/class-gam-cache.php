<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Purge page caches after publishing. Supports SiteGround Speed Optimizer and a few common cache plugins.
 */
class GAM_Cache {

	/**
	 * @param string[] $urls Optional URLs to purge. Empty = purge everything the cache plugin allows.
	 * @return string[] the caches that were purged
	 */
	public static function purge( $urls = array() ) {
		$done = array();

		// SiteGround Speed Optimizer (formerly SG Optimizer).
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			if ( $urls ) {
				foreach ( $urls as $u ) {
					sg_cachepress_purge_cache( $u );
				}
			} else {
				sg_cachepress_purge_cache();
			}
			$done[] = 'siteground';
		} elseif ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			sg_cachepress_purge_everything();
			$done[] = 'siteground';
		}

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$done[] = 'wp-rocket';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$done[] = 'w3-total-cache';
		}
		if ( has_action( 'litespeed_purge_all' ) || defined( 'LSCWP_V' ) ) {
			do_action( 'litespeed_purge_all' );
			$done[] = 'litespeed';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$done[] = 'wp-super-cache';
		}

		wp_cache_flush();
		$done[] = 'object-cache';

		/**
		 * Let hosts or other plugins purge their own caches.
		 */
		do_action( 'gam_purge_cache', $urls );
		return $done;
	}
}
