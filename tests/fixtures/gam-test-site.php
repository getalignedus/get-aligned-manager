<?php
/**
 * Must-use plugin for TEST SITES ONLY. Copy it to wp-content/mu-plugins/ (tests/make-site.sh does this).
 *
 * - Allows plain http, because test sites have no HTTPS.
 * - Stands in for WordPress.org, so installs and updates can be tested offline and with packages
 *   that are broken on purpose. Nothing here ships with the plugin.
 */
add_filter( 'gam_allow_http', '__return_true' );

function gam_test_packages() {
	$plugin = function ( $name, $version, $code = '' ) {
		return "<?php\n/*\nPlugin Name: $name\nVersion: $version\n*/\n$code";
	};
	$theme = function ( $name, $version, $functions ) {
		return array(
			'style.css'     => "/*\nTheme Name: $name\nVersion: $version\n*/\n",
			'index.php'     => '<?php wp_head(); echo "<html><body>' . $name . '</body></html>";',
			'functions.php' => "<?php\n$functions",
		);
	};
	return array(
		'plugin' => array(
			'good-plugin'    => array(
				'1.0' => array( 'good-plugin.php' => $plugin( 'Good Plugin', '1.0' ) ),
				'2.0' => array( 'good-plugin.php' => $plugin( 'Good Plugin', '2.0' ), 'extra/new.txt' => 'new in 2.0' ),
			),
			'broken-update'  => array(
				'1.0' => array( 'broken-update.php' => $plugin( 'Broken Update', '1.0' ) ),
				'2.0' => array( 'broken-update.php' => $plugin( 'Broken Update', '2.0', "add_action( 'init', function () { gam_missing_function(); } );" ) ),
			),
			'crash-on-load'  => array(
				'1.0' => array( 'crash-on-load.php' => $plugin( 'Crash On Load', '1.0', 'gam_missing_function();' ) ),
			),
			'crash-on-front' => array(
				'1.0' => array( 'crash-on-front.php' => $plugin( 'Crash On Front', '1.0', "add_action( 'wp_head', function () { gam_missing_function(); } );" ) ),
			),
			'evil-host'      => array(
				'1.0' => array( 'evil-host.php' => $plugin( 'Evil Host', '1.0' ) ),
			),
		),
		'theme'  => array(
			'good-theme'   => array(
				'1.0' => $theme( 'Good Theme', '1.0', '' ),
				'2.0' => $theme( 'Good Theme', '2.0', '' ),
			),
			'broken-theme' => array(
				'1.0' => $theme( 'Broken Theme', '1.0', 'gam_missing_function();' ),
			),
		),
	);
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$u    = wp_parse_url( $url );
	$host = isset( $u['host'] ) ? $u['host'] : '';
	if ( 'api.wordpress.org' !== $host && 'downloads.wordpress.org' !== $host ) {
		return $pre;
	}
	$reply    = function ( $body, $code = 200 ) {
		return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	$packages = gam_test_packages();

	if ( 'downloads.wordpress.org' === $host && preg_match( '#^/(plugin|theme)/([a-z-]+)\.([0-9.]+)\.zip$#', $u['path'], $m ) && isset( $packages[ $m[1] ][ $m[2] ][ $m[3] ] ) ) {
		$tmp = tempnam( sys_get_temp_dir(), 'gamzip' );
		$zip = new ZipArchive();
		$zip->open( $tmp, ZipArchive::OVERWRITE );
		foreach ( $packages[ $m[1] ][ $m[2] ][ $m[3] ] as $path => $code ) {
			$zip->addFromString( $m[2] . '/' . $path, $code );
		}
		$zip->close();
		$body = file_get_contents( $tmp );
		unlink( $tmp );
		$res = $reply( $body );
		if ( ! empty( $args['stream'] ) ) {
			file_put_contents( $args['filename'], $body );
			$res['filename'] = $args['filename'];
			$res['body']     = '';
		}
		return $res;
	}

	if ( preg_match( '#^/(plugins|themes)/info/#', $u['path'], $m ) ) {
		parse_str( isset( $u['query'] ) ? $u['query'] : '', $q );
		$kind = rtrim( $m[1], 's' );
		$slug = isset( $q['request']['slug'] ) ? $q['request']['slug'] : '';
		if ( ! isset( $packages[ $kind ][ $slug ] ) ) {
			return $reply( '{"error":"Not found."}', 404 );
		}
		$versions = array_keys( $packages[ $kind ][ $slug ] );
		return $reply( wp_json_encode( array(
			'name'          => ucwords( str_replace( '-', ' ', $slug ) ),
			'slug'          => $slug,
			'version'       => (string) $versions[0], // Installs give 1.0, so that 2.0 can be the update.
			'download_link' => 'evil-host' === $slug ? 'https://evil.example/evil-host.1.0.zip' : "https://downloads.wordpress.org/$kind/$slug.{$versions[0]}.zip",
		) ) );
	}

	if ( preg_match( '#^/(plugins|themes)/update-check/#', $u['path'], $m ) ) {
		$kind      = rtrim( $m[1], 's' );
		$installed = json_decode( $args['body'][ $m[1] ], true );
		$list      = isset( $installed[ $m[1] ] ) ? $installed[ $m[1] ] : array();
		$out       = array();
		foreach ( $list as $file => $data ) {
			$slug = strtok( $file, '/' );
			if ( isset( $packages[ $kind ][ $slug ]['2.0'] ) && version_compare( $data['Version'], '2.0', '<' ) ) {
				$out[ $file ] = array(
					'slug'        => $slug,
					$kind         => $file,
					'new_version' => '2.0',
					'package'     => "https://downloads.wordpress.org/$kind/$slug.2.0.zip",
				);
			}
		}
		return $reply( wp_json_encode( array( $m[1] => $out, 'no_update' => array(), 'translations' => array() ) ) );
	}

	/** tests/test_core.py fills this in to offer real WordPress versions. */
	$offer = apply_filters( 'gam_test_core_reply', null, $url, $args );
	return $offer ? $offer : $reply( '{}', 404 );
}, 10, 3 );
