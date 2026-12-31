<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deleting for good, scheduled events, other plugins' own APIs, and import and export.
 */
class GAM_System {

	/** Not reachable through /rest: WordPress's own API, this plugin, and anything that hands out sign-ins. */
	const REST_OFF_LIMITS = '#^/(?:wp|wp-[^/]*|batch|oembed|get-aligned[^/]*|gam[^/]*|mcp|[^/]*(?:jwt|oauth|login|two-factor|application-pass)[^/]*)(?:/|\z)#i';

	/** These run code or change files, so they need the PHP switch too. */
	const REST_CODE = '#snippet|wpcode|file-?manager|php|sql|adminer|database|backup|migrat|restore|updraft|duplicator|wpvivid#i';

	const MAX_EXPORT_MB = 30;
	const MAX_IMPORT    = 100;

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/* ------------------------------------------------------------------ */
	/* Deleting for good                                                   */
	/* ------------------------------------------------------------------ */

	private static function delete( $action, $target, $plan, $dry, $delete ) {
		$plan += array( 'undo' => 'Not possible.' );
		if ( $dry ) {
			return $plan;
		}
		$name   = $plan['title'] ?? $plan['name'];
		$change = GAM_Changes::begin_final( $action, $target, 'Deleted for good: ' . $plan['type'] . ' "' . $name . '"', 'Something that is deleted for good cannot be brought back.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = $delete();
		if ( ! $r || is_wp_error( $r ) ) {
			$why = is_wp_error( $r ) ? $r->get_error_message() : 'WordPress could not delete this.';
			GAM_Changes::fail( $change, 'failed', $why );
			return self::bad( 'gam_delete_failed', $why, 500 );
		}
		GAM_Changes::done( $change );
		GAM_Cache::purge();
		return $plan + array(
			'deleted'   => true,
			'change_id' => $change,
		);
	}

	public static function delete_content( $p, $dry ) {
		$post = GAM_Content::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( GAM_Content::is_front( $post->ID ) ) {
			return self::bad( 'gam_is_front', 'This page is the homepage or the posts page. Choose another one in /settings first.', 409 );
		}
		return self::delete( 'content.delete', $post->ID, array(
			'id'     => $post->ID,
			'type'   => $post->post_type,
			'title'  => $post->post_title,
			'status' => $post->post_status,
			'link'   => get_permalink( $post ),
		) + ( 'trash' !== $post->post_status ? array( 'warning' => 'This is not in the trash. /content/' . $post->ID . '/trash would keep a way back.' ) : array() ), $dry, function () use ( $post ) {
			return wp_delete_post( $post->ID, true );
		} );
	}

	public static function delete_media( $p, $dry ) {
		global $wpdb;
		$post = get_post( (int) $p['id'] );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return self::bad( 'gam_not_found', 'There is no media item with this ID.', 404 );
		}
		$file = wp_basename( (string) get_attached_file( $post->ID ) );
		$used = '' === $file ? array() : array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT p.ID FROM $wpdb->posts p LEFT JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '_thumbnail_id' WHERE p.post_type NOT IN ('revision','attachment') AND p.post_status <> 'trash' AND (m.meta_value = %s OR p.post_content LIKE %s) LIMIT 20",
			$post->ID,
			'%' . $wpdb->esc_like( preg_replace( '/\.[a-z0-9]+$/i', '', $file ) ) . '%'
		) ) );
		return self::delete( 'library.delete', $post->ID, array(
			'id'      => $post->ID,
			'type'    => 'file',
			'title'   => $file ? $file : $post->post_title,
			'used_on' => $used,
			'warning' => ( $used ? 'This file seems to be in use on the items in used_on.' : 'No use was found in normal content. Page builders and theme settings were not searched.' ),
		), $dry, function () use ( $post ) {
			return wp_delete_attachment( $post->ID, true );
		} );
	}

	public static function delete_term( $p, $dry ) {
		$term = get_term( (int) $p['id'] );
		$tax  = $term instanceof WP_Term ? get_taxonomy( $term->taxonomy ) : null;
		if ( ! $tax || ! $tax->public ) {
			return self::bad( 'gam_not_found', 'There is no category, tag or term with this ID.', 404 );
		}
		if ( (int) get_option( 'default_' . $term->taxonomy ) === $term->term_id ) {
			return self::bad( 'gam_needed', 'This is the default, so it cannot be deleted. Choose another default first.', 409 );
		}
		return self::delete( 'term.delete', $term->term_id, array(
			'id'    => $term->term_id,
			'type'  => $term->taxonomy,
			'name'  => $term->name,
			'items' => (int) $term->count,
		), $dry, function () use ( $term ) {
			return wp_delete_term( $term->term_id, $term->taxonomy );
		} );
	}

	public static function delete_menu( $p, $dry ) {
		$menu = wp_get_nav_menu_object( (int) $p['id'] );
		if ( ! $menu ) {
			return self::bad( 'gam_not_found', 'There is no menu with this ID.', 404 );
		}
		return self::delete( 'menu.delete', $menu->term_id, array(
			'id'        => $menu->term_id,
			'type'      => 'menu',
			'name'      => $menu->name,
			'items'     => (int) $menu->count,
			'locations' => array_keys( get_nav_menu_locations(), $menu->term_id, false ),
		), $dry, function () use ( $menu ) {
			return wp_delete_nav_menu( $menu->term_id );
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Scheduled events                                                    */
	/* ------------------------------------------------------------------ */

	private static function events( $hook = null ) {
		$out = array();
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( (array) $hooks as $name => $events ) {
				foreach ( null === $hook || $hook === $name ? (array) $events : array() as $id => $e ) {
					$out[] = array(
						'hook'       => (string) $name,
						'id'         => (string) $id,
						'time'       => (int) $time,
						'recurrence' => $e['schedule'] ? $e['schedule'] : null,
						'args'       => $e['args'],
					);
				}
			}
		}
		return $out;
	}

	public static function cron() {
		return array(
			'items'       => array_map( function ( $e ) {
				$e['next'] = gmdate( 'Y-m-d\TH:i:s\Z', $e['time'] );
				$e['args'] = GAM_Options::mask( $e['args'] );
				unset( $e['time'] );
				return $e;
			}, self::events() ),
			'recurrences' => wp_list_pluck( wp_get_schedules(), 'display' ),
		);
	}

	private static function event( $p ) {
		$hook = $p['hook'] ?? '';
		if ( ! is_string( $hook ) || 0 === stripos( $hook, 'gam_' ) ) {
			return self::bad( 'gam_off_limits', 'This event cannot be changed or run through the API.', 403 );
		}
		foreach ( self::events( $hook ) as $e ) {
			if ( ! isset( $p['id'] ) || $p['id'] === $e['id'] ) {
				return $e;
			}
		}
		return self::bad( 'gam_not_found', 'There is no such event. GET /cron lists hook and id.', 404 );
	}

	public static function update_cron( $p, $dry ) {
		$e = self::event( $p );
		if ( is_wp_error( $e ) ) {
			return $e;
		}
		$remove = ! empty( $p['remove'] ) && rest_sanitize_boolean( $p['remove'] );
		$time   = isset( $p['next'] ) ? rest_parse_date( is_string( $p['next'] ) ? $p['next'] : '' ) : $e['time'];
		$every  = array_key_exists( 'recurrence', $p ) ? $p['recurrence'] : $e['recurrence'];
		if ( ! $time || $time < time() - DAY_IN_SECONDS && $time !== $e['time'] ) {
			return self::bad( 'gam_bad_date', 'next must be a time in the future, e.g. 2027-01-04T09:00:00-05:00.' );
		}
		if ( $every && ( ! is_string( $every ) || ! isset( wp_get_schedules()[ $every ] ) ) ) {
			return self::bad( 'gam_bad_field', 'recurrence must be null (once) or one of: ' . implode( ', ', array_keys( wp_get_schedules() ) ) . '.' );
		}
		if ( ! $remove && $time === $e['time'] && $every === $e['recurrence'] ) {
			return self::bad( 'gam_no_change', 'Nothing to change. Send next, recurrence or remove: true.', 409 );
		}
		$plan = array(
			'hook'       => $e['hook'],
			'id'         => $e['id'],
			'removed'    => $remove,
			'next'       => $remove ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time ),
			'recurrence' => $remove ? null : $every,
			'notes'      => array( 'A plugin can schedule its event again by itself.' ),
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'cron.update', 'cron_event', $e['hook'] . '|' . $e['id'], 'Scheduled event ' . $e['hook'] . ( $remove ? ' taken off' : '' ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		wp_unschedule_event( $e['time'], $e['hook'], $e['args'] );
		$ok = $remove ? true : ( $every ? wp_schedule_event( $time, $every, $e['hook'], $e['args'], true ) : wp_schedule_single_event( $time, $e['hook'], $e['args'], true ) );
		if ( is_wp_error( $ok ) || ! $ok ) {
			$e['recurrence'] ? wp_schedule_event( $e['time'], $e['recurrence'], $e['hook'], $e['args'] ) : wp_schedule_single_event( $e['time'], $e['hook'], $e['args'] );
			GAM_Changes::fail( $change, 'failed', 'WordPress refused.' );
			return self::bad( 'gam_save_failed', 'WordPress could not schedule this' . ( is_wp_error( $ok ) ? ': ' . $ok->get_error_message() : '.' ), 422 );
		}
		GAM_Changes::done( $change );
		return $plan + array( 'change_id' => $change );
	}

	public static function run_cron( $p, $dry ) {
		$e = self::event( $p );
		if ( is_wp_error( $e ) ) {
			return $e;
		}
		$plan = array(
			'hook'    => $e['hook'],
			'id'      => $e['id'],
			'args'    => GAM_Options::mask( $e['args'] ),
			'warning' => 'This does now whatever the plugin planned for later, such as sending email.',
		);
		if ( ! has_action( $e['hook'] ) ) {
			return self::bad( 'gam_no_change', 'Nothing on the site listens to this event, so running it would do nothing.', 409 );
		}
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'cron.run', $e['hook'], 'Ran scheduled event ' . $e['hook'], 'What an event did cannot be undone from here.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = self::contained( function () use ( $e ) {
			do_action_ref_array( $e['hook'], $e['args'] );
			return true;
		}, true );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		return $plan + array( 'change_id' => $change );
	}

	/** Run another plugin's code without letting it print, crash the request or stay signed in. */
	private static function contained( $callback, $signed_out = false ) {
		$user = get_current_user_id();
		if ( $signed_out ) {
			wp_set_current_user( 0 ); // As in WordPress's own scheduler.
		}
		ob_start();
		try {
			return $callback();
		} catch ( \Throwable $e ) {
			return self::bad( 'gam_plugin_error', 'The plugin stopped with an error: ' . wp_strip_all_tags( $e->getMessage() ), 502 );
		} finally {
			ob_end_clean();
			wp_set_current_user( $user );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Other plugins' own APIs                                             */
	/* ------------------------------------------------------------------ */

	/** @return array|WP_Error route, params */
	private static function rest_target( $p ) {
		$route = $p['route'] ?? '';
		if ( ! is_string( $route ) || ! preg_match( '#^/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.,:@-]+)*\z#', $route ) || false !== strpos( $route, '..' ) ) {
			return self::bad( 'gam_bad_route', 'route must be an address such as /plugin/v1/things, without a question mark. Send the rest as params.' );
		}
		if ( preg_match( self::REST_OFF_LIMITS, $route ) ) {
			return self::bad( 'gam_off_limits', 'Only the APIs of other plugins can be used here, not WordPress\'s own, this plugin\'s or one for signing in.', 403 );
		}
		if ( preg_match( self::REST_CODE, $route ) && ! GAM_Settings::get( 'allow_theme_php' ) ) {
			return self::bad( 'gam_theme_php_off', 'This API can probably run code or replace files, so an administrator also has to tick "Allow PHP code" under Settings > Get Aligned Manager.', 403 );
		}
		$params = $p['params'] ?? array();
		return is_array( $params ) ? array( $route, $params ) : self::bad( 'gam_bad_field', 'params must be an object.' );
	}

	private static function rest_send( $method, $route, $params ) {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
			$request->set_body_params( $params );
		}
		// Users, plugins and themes have their own routes here, with their own limits.
		$caps     = array_filter( GAM_Auth::admin_caps(), function ( $cap ) {
			return ! preg_match( '/_(?:users?|plugins|themes|core|files)\z|^update_languages\z/', $cap );
		} );
		$response = self::contained( function () use ( $request, $caps ) {
			return GAM_Auth::with_caps( $caps, function () use ( $request ) {
				return rest_do_request( $request );
			}, true );
		} );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( $response->is_error() ) {
			$e = $response->as_error();
			return new WP_Error( 'gam_rest_error', 'The plugin answered: ' . $e->get_error_code() . ': ' . wp_strip_all_tags( $e->get_error_message() ), array( 'status' => 404 === $response->get_status() ? 404 : 422 ) );
		}
		return array(
			'status' => $response->get_status(),
			'data'   => GAM_Options::mask( rest_get_server()->response_to_data( $response, false ) ),
		);
	}

	public static function rest_read( $p ) {
		if ( ! isset( $p['route'] ) ) {
			$out = array();
			foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
				if ( ! preg_match( self::REST_OFF_LIMITS, $route ) && '/' !== $route ) {
					$methods = array();
					foreach ( $handlers as $handler ) {
						$methods += (array) $handler['methods'];
					}
					$out[] = array(
						'route'   => $route,
						'methods' => array_keys( $methods ),
					);
				}
			}
			return array( 'items' => $out );
		}
		$target = self::rest_target( $p );
		return is_wp_error( $target ) ? $target : self::rest_send( 'GET', $target[0], $target[1] );
	}

	public static function rest_call( $p, $dry ) {
		$target = self::rest_target( $p );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$method = $p['method'] ?? '';
		if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			return self::bad( 'gam_bad_field', 'method must be POST, PUT, PATCH or DELETE. For GET, use GET /rest.' );
		}
		$params = GAM_Options::check_value( $target[1], array(), 'params' );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		$plan = array(
			'method'  => $method,
			'route'   => $target[0],
			'params'  => GAM_Options::mask( $params ),
			'warning' => 'Another plugin does this in its own way. It cannot be undone from here.',
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin_final( 'rest.call', $target[0], $method . ' ' . $target[0], 'What another plugin did through its own API cannot be undone from here.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$r = self::rest_send( $method, $target[0], $params );
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		GAM_Cache::purge();
		return $r + array( 'change_id' => $change );
	}

	/* ------------------------------------------------------------------ */
	/* Export and import                                                   */
	/* ------------------------------------------------------------------ */

	public static function export( $p ) {
		$type = $p['type'] ?? 'all';
		if ( ! is_string( $type ) || ( 'all' !== $type && ! ( get_post_type_object( $type ) && get_post_type_object( $type )->can_export ) ) ) {
			return self::bad( 'gam_bad_type', 'type must be "all" or a content type such as page.' );
		}
		require_once ABSPATH . 'wp-admin/includes/export.php';
		ob_start();
		export_wp( array( 'content' => $type ) );
		$xml = (string) ob_get_clean();
		foreach ( array( 'Content-Description', 'Content-Disposition', 'Content-Type' ) as $header ) {
			header_remove( $header );
		}
		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		if ( strlen( $xml ) > self::MAX_EXPORT_MB * MB_IN_BYTES ) {
			return self::bad( 'gam_too_large', 'The export is too large to send. Export one type at a time, or use Tools > Export in wp-admin.', 413 );
		}
		// Passwords of protected pages, and keys that plugins keep with a post, stay on the site.
		$xml = preg_replace( '#<wp:post_password><!\[CDATA\[.*?\]\]></wp:post_password>#s', '<wp:post_password><![CDATA[]]></wp:post_password>', $xml );
		$xml = preg_replace_callback( '#(<wp:meta_key><!\[CDATA\[)(.*?)(\]\]></wp:meta_key>\s*<wp:meta_value><!\[CDATA\[)(.*?)(\]\]></wp:meta_value>)#s', function ( $m ) {
			$masked = GAM_Options::mask( $m[4], $m[2] );
			return $m[1] . $m[2] . $m[3] . ( is_string( $masked ) ? $masked : maybe_serialize( $masked ) ) . $m[5];
		}, (string) $xml );
		if ( ! $xml ) {
			return self::bad( 'gam_export_failed', 'The export could not be made.', 500 );
		}
		return array(
			'filename' => sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) . '-' . $type . '-' . gmdate( 'Y-m-d' ) . '.xml' ),
			'content'  => $xml,
			'notes'    => array( 'Passwords and keys were left out. The images themselves are not in this file.' ),
		);
	}

	/**
	 * Every item goes through the same checks as a page made with POST /content, and can be undone
	 * by itself. Items come in as drafts. Page builder layouts, images and hidden fields are left out.
	 */
	public static function import( $p, $dry ) {
		$xml = $p['content'] ?? '';
		if ( ! is_string( $xml ) || '' === trim( $xml ) || strlen( $xml ) > self::MAX_EXPORT_MB * MB_IN_BYTES ) {
			return self::bad( 'gam_missing_fields', 'content must be the text of a WordPress export file.' );
		}
		if ( preg_match( '/<!(?:DOCTYPE|ENTITY)/i', $xml ) || ! function_exists( 'simplexml_load_string' ) ) {
			return self::bad( 'gam_bad_file', 'This file cannot be read safely.', 422 );
		}
		$before = libxml_use_internal_errors( true );
		$doc    = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $before );
		$ns = $doc ? $doc->getDocNamespaces( true ) : array();
		if ( ! $doc || ! isset( $doc->channel, $ns['wp'], $ns['content'] ) ) {
			return self::bad( 'gam_bad_file', 'This is not a WordPress export file.', 422 );
		}
		$todo    = array();
		$skipped = array();
		$types   = GAM_Content::types();
		foreach ( $doc->channel->item as $item ) {
			$wp    = $item->children( $ns['wp'] );
			$type  = (string) $wp->post_type;
			$title = (string) $item->title;
			$row   = array(
				'type'    => $type,
				'title'   => $title,
				'content' => (string) $item->children( $ns['content'] )->encoded,
				'excerpt' => isset( $ns['excerpt'] ) ? (string) $item->children( $ns['excerpt'] )->encoded : '',
				'slug'    => (string) $wp->post_name,
				'status'  => 'draft',
			);
			if ( ! isset( $types[ $type ] ) || in_array( (string) $wp->status, array( 'trash', 'auto-draft' ), true ) ) {
				$skipped[] = $type . ' "' . $title . '": this type is not imported.';
				continue;
			}
			$check = GAM_Content::create( $row, true );
			if ( is_wp_error( $check ) && 'gam_duplicate_slug' === $check->get_error_code() ) {
				unset( $row['slug'] ); // WordPress gives it a new address when it is published.
				$check = GAM_Content::create( $row, true );
			}
			if ( is_wp_error( $check ) ) {
				$skipped[] = $type . ' "' . $title . '": ' . $check->get_error_message();
				continue;
			}
			$todo[] = $row;
		}
		if ( count( $todo ) > self::MAX_IMPORT ) {
			return self::bad( 'gam_too_large', 'At most ' . self::MAX_IMPORT . ' items at a time. This file has ' . count( $todo ) . '.', 413 );
		}
		if ( ! $todo ) {
			return self::bad( 'gam_no_change', 'Nothing in this file can be imported. ' . implode( ' ', array_slice( $skipped, 0, 5 ) ), 422 );
		}
		$plan = array(
			'items'   => array_map( function ( $row ) {
				return $row['type'] . ' "' . $row['title'] . '"';
			}, $todo ),
			'skipped' => $skipped,
			'notes'   => array( 'Everything comes in as a draft. Images, page builder layouts, categories and hidden fields are not imported.' ),
		);
		if ( $dry ) {
			return $plan;
		}
		$made = array();
		foreach ( $todo as $row ) {
			$r      = GAM_Content::create( $row, false );
			$made[] = is_wp_error( $r ) ? array(
				'title' => $row['title'],
				'error' => $r->get_error_message(),
			) : array(
				'id'        => $r['id'],
				'title'     => $row['title'],
				'change_id' => $r['change_id'],
			);
			GAM_Log::add( 'import', is_wp_error( $r ) ? 'error' : 'ok', $row['type'] . ' "' . $row['title'] . '"', is_wp_error( $r ) ? 0 : $r['id'] );
		}
		$plan['items'] = $made;
		return $plan;
	}

	/* ------------------------------------------------------------------ */
	/* Undo of a scheduled event                                           */
	/* ------------------------------------------------------------------ */

	public static function capture( $kind, $target ) {
		list( $hook, $id ) = explode( '|', $target, 2 );
		$out               = array();
		foreach ( self::events( $hook ) as $e ) {
			if ( $e['id'] === $id ) {
				$out[] = array( $e['time'], $e['recurrence'], base64_encode( serialize( $e['args'] ) ) ); // phpcs:ignore
			}
		}
		return $out;
	}

	public static function restore( $kind, $target, $state ) {
		list( $hook, $id ) = explode( '|', $target, 2 );
		foreach ( self::events( $hook ) as $e ) {
			if ( $e['id'] === $id ) {
				wp_unschedule_event( $e['time'], $hook, $e['args'] );
			}
		}
		foreach ( (array) $state as $e ) {
			$args = unserialize( base64_decode( $e[2] ) ); // phpcs:ignore
			$e[1] ? wp_schedule_event( $e[0], $e[1], $hook, $args ) : wp_schedule_single_event( $e[0], $hook, $args );
		}
		return true;
	}
}
