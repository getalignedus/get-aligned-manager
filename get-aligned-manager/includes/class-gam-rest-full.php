<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP routes for full keys. Only turns requests into GAM_Actions::run() calls and back.
 */
class GAM_REST_Full {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$routes = array();
		foreach ( GAM_Actions::all() as $name => $action ) {
			$method = $action[0];
			if ( 'PATCH' === $method || 'PUT' === $method ) {
				$method = 'PATCH, PUT, POST'; // Some hosts block PATCH and PUT.
			}
			$routes[ $action[1] ][] = array(
				'methods'             => $method,
				'permission_callback' => array( 'GAM_Auth', 'check_full' ),
				'show_in_index'       => false, // No need to tell visitors what this site can do. See GET /actions.
				'callback'            => function ( WP_REST_Request $request ) use ( $name ) {
					return self::respond( $name, GAM_Actions::run( $name, self::params( $request ) ) );
				},
			);
		}
		foreach ( $routes as $path => $handlers ) {
			register_rest_route( GAM_NS, $path, $handlers );
		}
	}

	/** The ID in the address always wins over one in the body. */
	private static function params( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		return array_merge(
			$request->get_query_params(),
			is_array( $body ) ? $body : (array) $request->get_body_params(),
			$request->get_url_params()
		);
	}

	private static function respond( $name, $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( $result );
		if ( empty( $result['dry_run'] ) && preg_match( '/\.(create|copy|install)$/', $name ) ) {
			$response->set_status( 201 );
		}
		$response->header( 'Cache-Control', 'no-store' ); // Drafts and site details must not end up in a cache.
		return $response;
	}

	/** A shared route (such as PATCH /posts/{id}) called with a full key does the full version of the action. */
	public static function forward( $name, WP_REST_Request $request ) {
		return self::respond( $name, GAM_Actions::run( $name, self::params( $request ) ) );
	}
}
