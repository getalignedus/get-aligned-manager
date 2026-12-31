<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks that the site still loads, by asking it for a few of its own pages over HTTP.
 * Used before and after plugin, theme and file changes, so only new breakage counts.
 */
class GAM_Health {

	const TIMEOUT = 20;

	public static function init() {
		// A tiny page that loads WordPress, every plugin, the theme and the admin files, and prints "gam-ok".
		add_action( 'wp_ajax_nopriv_gam_ping', array( __CLASS__, 'ping' ) );
		add_action( 'wp_ajax_gam_ping', array( __CLASS__, 'ping' ) );
	}

	public static function ping() {
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'gam-ok ' . esc_html( self::site_mark() );
		exit;
	}

	/** Tells this site apart from another one that has this plugin too. */
	public static function site_mark() {
		return substr( hash_hmac( 'sha256', 'gam-site', wp_salt( 'nonce' ) ), 0, 16 );
	}

	/**
	 * Which pages to check: the homepage, a background page, and one published post and page.
	 *
	 * @param string[] $extra more URLs, this site's own only
	 */
	public static function urls( $extra = array() ) {
		$urls = array(
			'home'  => home_url( '/' ),
			'admin' => admin_url( 'admin-ajax.php?action=gam_ping' ),
		);
		foreach ( array( 'post', 'page' ) as $type ) {
			$ids = get_posts( array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'numberposts'  => 1,
				'fields'       => 'ids',
				'has_password' => false,
			) );
			if ( $ids ) {
				$urls[ $type ] = get_permalink( $ids[0] );
			}
		}
		foreach ( array_slice( (array) $extra, 0, 3 ) as $i => $url ) {
			$url = esc_url_raw( (string) $url, array( 'http', 'https' ) );
			if ( $url && self::own_url( $url ) ) {
				$urls[ 'extra' . ( $i + 1 ) ] = $url;
			}
		}
		return $urls;
	}

	private static function own_url( $url ) {
		$home = wp_parse_url( home_url() );
		$u    = wp_parse_url( $url );
		return is_array( $u ) && isset( $u['host'], $home['host'] ) && strtolower( $u['host'] ) === strtolower( $home['host'] )
			&& ( $u['port'] ?? 0 ) === ( $home['port'] ?? 0 ) && empty( $u['user'] );
	}

	/**
	 * Load each URL. Returns array( name => array( url, ok, reachable, status, problem ) ).
	 */
	public static function probe( $urls ) {
		$out = array();
		foreach ( $urls as $name => $url ) {
			$headers = array( 'Cache-Control' => 'no-cache' );
			if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
				// Staging sites behind a browser password.
				$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ); // phpcs:ignore
			}
			$res = wp_remote_get( add_query_arg( 'gam_check', bin2hex( random_bytes( 5 ) ), $url ), array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 3,
				'headers'     => $headers,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			) );
			$row = array(
				'url'       => $url,
				'reachable' => ! is_wp_error( $res ),
				'ok'        => false,
				'complete'  => false,
				'status'    => 0,
				'problem'   => '',
			);
			if ( is_wp_error( $res ) ) {
				$row['problem'] = $res->get_error_message();
			} else {
				$body            = (string) wp_remote_retrieve_body( $res );
				$row['status']   = (int) wp_remote_retrieve_response_code( $res );
				$row['complete'] = 'admin' === $name ? false !== strpos( $body, 'gam-ok' ) : false !== stripos( $body, '</html>' );
				if ( $row['status'] >= 400 ) {
					$row['problem'] = 'HTTP ' . $row['status'];
				} elseif ( preg_match( '#(?:PHP |<b>)?(?:Fatal|Parse) error(?:</b>)?:\s#', $body ) || false !== strpos( $body, 'id="error-page"' ) ) {
					$row['problem'] = 'The page shows a PHP error.';
				} elseif ( '' === trim( $body ) ) {
					$row['problem'] = 'The page is blank.';
				}
				$row['ok'] = '' === $row['problem'];
			}
			$out[ $name ] = $row;
		}
		return $out;
	}

	/**
	 * Was at least the homepage loading, so that a later failure means something?
	 */
	public static function usable( $before ) {
		return ! empty( $before['home']['ok'] );
	}

	/**
	 * Compare with an earlier probe.
	 *
	 * @return array status: ok | broken | unverified, plus the problems found
	 */
	public static function compare( $before ) {
		$urls = array();
		foreach ( $before as $name => $row ) {
			if ( $row['ok'] ) {
				$urls[ $name ] = $row['url'];
			}
		}
		if ( ! $urls ) {
			return array(
				'status'   => 'unverified',
				'checked'  => array(),
				'problems' => array( 'The site could not load its own pages before the change either, so this could not be checked. Look at the site yourself.' ),
			);
		}
		$problems = array();
		foreach ( self::probe( $urls ) as $name => $row ) {
			if ( ! $row['ok'] ) {
				// One retry: a slow first load right after an update is not a broken site.
				$again = self::probe( array( $name => $row['url'] ) );
				$row   = $again[ $name ];
			}
			if ( ! $row['ok'] ) {
				$problems[] = $row['url'] . ': ' . $row['problem'];
			} elseif ( $before[ $name ]['complete'] && ! $row['complete'] ) {
				$problems[] = $row['url'] . ': the page stops half-way.';
			}
		}
		return array(
			'status'   => $problems ? 'broken' : 'ok',
			'checked'  => array_values( $urls ),
			'problems' => $problems,
		);
	}

	/**
	 * Make a risky change, check the site, and put things back if it stopped loading.
	 *
	 * If PHP itself dies half-way (a crashing plugin, a timeout), the rollback still runs at shutdown.
	 *
	 * @param callable $apply    makes the change; may return WP_Error
	 * @param callable $rollback puts things back; returns true or WP_Error
	 * @param array    $args     change_id, extra_urls, must_verify (refuse if the site cannot be checked)
	 * @return array|WP_Error the health report, or an error that says whether the change was rolled back
	 */
	public static function guarded( $apply, $rollback, $args = array() ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$change_id = (int) ( $args['change_id'] ?? 0 );
		if ( ! WP_Upgrader::create_lock( 'gam_site_change', 10 * MINUTE_IN_SECONDS ) ) {
			GAM_Changes::fail( $change_id, 'failed', 'Another change was running.' );
			return new WP_Error( 'gam_busy', 'Another plugin, theme or file change is still running. Try again in a minute.', array( 'status' => 409 ) );
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$pending = false;
		register_shutdown_function( function () use ( &$pending, $rollback, $change_id ) {
			if ( $pending ) {
				$back = call_user_func( $rollback );
				GAM_Changes::fail( $change_id, true === $back ? 'rolled_back' : 'broken', 'PHP stopped during the change.' );
				WP_Upgrader::release_lock( 'gam_site_change' );
			}
		} );

		$before = self::probe( self::urls( $args['extra_urls'] ?? array() ) );
		if ( ! empty( $args['must_verify'] ) && ! self::usable( $before ) ) {
			WP_Upgrader::release_lock( 'gam_site_change' );
			GAM_Changes::fail( $change_id, 'failed', 'The site could not be checked.' );
			return new WP_Error( 'gam_cannot_verify', 'The homepage could not be loaded before the change (' . $before['home']['problem'] . '), so there would be no way to tell if this broke the site. Nothing was changed.', array( 'status' => 409 ) );
		}

		$pending = true;
		$result  = call_user_func( $apply );
		$failed  = is_wp_error( $result );
		$health  = self::compare( $before );
		if ( ! $failed && 'broken' !== $health['status'] ) {
			$pending = false;
			WP_Upgrader::release_lock( 'gam_site_change' );
			return $health;
		}

		$back    = call_user_func( $rollback );
		$pending = false;
		$after   = self::compare( $before );
		$ok      = true === $back && 'broken' !== $after['status'];
		WP_Upgrader::release_lock( 'gam_site_change' );

		$why = $failed ? $result->get_error_message() : 'The site stopped loading after the change: ' . implode( ' ', $health['problems'] );
		GAM_Changes::fail( $change_id, $ok ? ( $failed ? 'failed' : 'rolled_back' ) : 'broken', $why );
		if ( $ok ) {
			return new WP_Error(
				$failed ? 'gam_change_failed' : 'gam_rolled_back',
				$why . ( $failed ? ' Nothing was changed.' : ' The change was rolled back and the site loads again.' ),
				array(
					'status'      => 422,
					'rolled_back' => true,
					'health'      => $after,
				)
			);
		}
		return new WP_Error(
			'gam_site_broken',
			$why . ' Rolling back did not fix it' . ( is_wp_error( $back ) ? ' (' . $back->get_error_message() . ')' : '' ) . '. The site needs attention now: ' . implode( ' ', $after['problems'] ),
			array(
				'status'      => 500,
				'rolled_back' => false,
				'health'      => $after,
			)
		);
	}
}
