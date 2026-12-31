<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Self-updates from GitHub releases.
 *
 * Each release is tagged vX.Y.Z and has the plugin zip (get-aligned-manager.zip, containing a
 * get-aligned-manager/ folder) attached. WordPress checks the latest release about twice a day and,
 * because auto-updates are on for this plugin, installs a newer version by itself.
 *
 * Turn automatic installs off on one site with: define( 'GAM_DISABLE_AUTO_UPDATE', true ); in wp-config.php.
 * Updates still show under Plugins and can be installed by hand.
 */
class GAM_Updater {

	const CACHE_KEY   = 'gam_update_info';
	const ASSET_NAME  = 'get-aligned-manager.zip';
	const CACHE_TTL   = 6 * HOUR_IN_SECONDS;
	const ERROR_TTL   = HOUR_IN_SECONDS;

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder_name' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_update' ), 10, 2 );
	}

	public static function basename() {
		return plugin_basename( GAM_FILE );
	}

	public static function repo() {
		return (string) apply_filters( 'gam_update_repo', GAM_UPDATE_REPO );
	}

	public static function api_url() {
		return (string) apply_filters( 'gam_update_api_url', 'https://api.github.com/repos/' . self::repo() . '/releases/latest' );
	}

	/**
	 * Hosts a download may come from. GitHub serves release assets from github.com and redirects
	 * to its storage hosts.
	 */
	private static function package_host_allowed( $url ) {
		$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$allowed = (array) apply_filters( 'gam_update_hosts', array( 'github.com', 'api.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com' ) );
		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && in_array( $host, $allowed, true )
			|| (bool) apply_filters( 'gam_update_allow_any_host', false, $url );
	}

	/**
	 * Latest release info, cached. Returns array or null.
	 */
	public static function latest( $force = false ) {
		if ( ! self::repo() || false === strpos( self::repo(), '/' ) ) {
			return null;
		}
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return empty( $cached['version'] ) ? null : $cached;
			}
		}

		$res = wp_remote_get( self::api_url(), array(
			'timeout' => 15,
			'headers' => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'Get-Aligned-Manager/' . GAM_VERSION . '; ' . home_url(),
			),
		) );
		$info = array(
			'checked_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'error'       => '',
		);
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			$info['error'] = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $res );
			set_site_transient( self::CACHE_KEY, $info, self::ERROR_TTL );
			update_option( 'gam_update_status', $info, false );
			return null;
		}

		$body    = json_decode( wp_remote_retrieve_body( $res ), true );
		$tag     = isset( $body['tag_name'] ) ? (string) $body['tag_name'] : '';
		$version = ltrim( $tag, 'vV' );
		$package = '';
		foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
			if ( isset( $asset['name'], $asset['browser_download_url'] ) && self::ASSET_NAME === $asset['name'] ) {
				$package = (string) $asset['browser_download_url'];
			}
		}
		$problem = '';
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			$problem = 'Latest release tag is not in the form vX.Y.Z';
		} elseif ( ! $package ) {
			$problem = 'Latest release has no ' . self::ASSET_NAME . ' file attached';
		} elseif ( ! self::package_host_allowed( $package ) ) {
			$problem = 'Latest release file is not hosted on GitHub, so it was refused';
		} elseif ( ! empty( $body['draft'] ) || ! empty( $body['prerelease'] ) ) {
			$problem = 'Latest release is a draft or pre-release';
		}
		if ( $problem ) {
			$info['error'] = $problem;
			set_site_transient( self::CACHE_KEY, $info, self::ERROR_TTL );
			update_option( 'gam_update_status', $info, false );
			return null;
		}

		$info = array_merge( $info, array(
			'version'   => $version,
			'package'   => $package,
			'url'       => isset( $body['html_url'] ) ? esc_url_raw( $body['html_url'] ) : '',
			'changelog' => isset( $body['body'] ) ? (string) $body['body'] : '',
			'published' => isset( $body['published_at'] ) ? (string) $body['published_at'] : '',
		) );
		set_site_transient( self::CACHE_KEY, $info, self::CACHE_TTL );
		update_option( 'gam_update_status', $info, false );
		return $info;
	}

	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}
		$latest = self::latest();
		if ( ! $latest ) {
			return $transient;
		}
		$item = (object) array(
			'id'            => self::basename(),
			'slug'          => 'get-aligned-manager',
			'plugin'        => self::basename(),
			'new_version'   => $latest['version'],
			'url'           => $latest['url'],
			'package'       => $latest['package'],
			'tested'        => get_bloginfo( 'version' ),
			'requires_php'  => '7.4',
			'icons'         => array(),
			'banners'       => array(),
		);
		if ( version_compare( $latest['version'], GAM_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
			if ( isset( $transient->no_update[ self::basename() ] ) ) {
				unset( $transient->no_update[ self::basename() ] );
			}
		} else {
			// Listing it here makes WordPress show the auto-update control for the plugin.
			$item->new_version                         = GAM_VERSION;
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	/**
	 * The "View details" popup under Plugins.
	 */
	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'get-aligned-manager' !== $args->slug ) {
			return $result;
		}
		$latest = self::latest();
		return (object) array(
			'name'          => 'Get Aligned Manager',
			'slug'          => 'get-aligned-manager',
			'version'       => $latest ? $latest['version'] : GAM_VERSION,
			'author'        => 'Get Aligned',
			'homepage'      => $latest ? $latest['url'] : '',
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'tested'        => get_bloginfo( 'version' ),
			'last_updated'  => $latest ? $latest['published'] : '',
			'download_link' => $latest ? $latest['package'] : '',
			'sections'      => array(
				'description' => esc_html__( 'A key-based API for your automated tools. Blog keys publish posts and images; full access keys, which an administrator has to create and switch on, can manage the whole site.', 'get-aligned-manager' ),
				'changelog'   => $latest && $latest['changelog'] ? wpautop( esc_html( $latest['changelog'] ) ) : esc_html__( 'See the release notes on GitHub.', 'get-aligned-manager' ),
			),
		);
	}

	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && self::basename() === $item->plugin ) {
			if ( defined( 'GAM_DISABLE_AUTO_UPDATE' ) && GAM_DISABLE_AUTO_UPDATE ) {
				return false;
			}
			return true;
		}
		return $update;
	}

	/**
	 * If a zip's top folder is not named get-aligned-manager, rename it so the plugin stays in place.
	 */
	public static function fix_folder_name( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . 'get-aligned-manager/';
		if ( trailingslashit( $source ) === $wanted ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted ) ) {
			return $wanted;
		}
		return new WP_Error( 'gam_bad_package', 'Could not prepare the update package.' );
	}

	public static function after_update( $upgrader, $options ) {
		if ( isset( $options['type'], $options['plugins'] ) && 'plugin' === $options['type'] && in_array( self::basename(), (array) $options['plugins'], true ) ) {
			delete_site_transient( self::CACHE_KEY );
		}
	}

	/**
	 * Clear the cache and check now (the "Check for updates" link on the settings page).
	 */
	public static function check_now() {
		delete_site_transient( self::CACHE_KEY );
		$latest = self::latest( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		return $latest;
	}
}
