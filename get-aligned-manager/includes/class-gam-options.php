<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress's own settings screens, the settings that plugins and themes keep, and the hidden fields
 * that plugins keep with a post. Passwords, keys and tokens are never returned: HIDDEN stands in for them.
 */
class GAM_Options {

	const HIDDEN = '(hidden)';

	/** WordPress's settings, and how each is checked. GAM_Site has the rest (title, homepage and so on). */
	const CORE = array(
		'siteurl'                      => 'site_url',
		'home'                         => 'site_url',
		'admin_email'                  => 'email',
		'users_can_register'           => 'bool',
		'default_role'                 => 'role',
		'WPLANG'                       => 'language',
		'time_format'                  => 'text',
		'start_of_week'                => array( 0, 6 ),
		'permalink_structure'          => 'permalink',
		'category_base'                => 'base',
		'tag_base'                     => 'base',
		'use_smilies'                  => 'bool',
		'default_category'             => 'category',
		'posts_per_page'               => array( 1, 500 ),
		'posts_per_rss'                => array( 1, 500 ),
		'rss_use_excerpt'              => 'bool',
		'blog_public'                  => 'bool',
		'default_ping_status'          => array( 'open', 'closed' ),
		'default_comment_status'       => array( 'open', 'closed' ),
		'default_pingback_flag'        => 'bool',
		'comments_notify'              => 'bool',
		'moderation_notify'            => 'bool',
		'comment_moderation'           => 'bool',
		'comment_registration'         => 'bool',
		'comment_previously_approved'  => 'bool',
		'require_name_email'           => 'bool',
		'close_comments_for_old_posts' => 'bool',
		'close_comments_days_old'      => array( 0, 3650 ),
		'thread_comments'              => 'bool',
		'thread_comments_depth'        => array( 2, 10 ),
		'page_comments'                => 'bool',
		'comments_per_page'            => array( 1, 500 ),
		'default_comments_page'        => array( 'newest', 'oldest' ),
		'comment_order'                => array( 'asc', 'desc' ),
		'comment_max_links'            => array( 0, 100 ),
		'moderation_keys'              => 'lines',
		'disallowed_keys'              => 'lines',
		'show_avatars'                 => 'bool',
		'avatar_rating'                => array( 'G', 'PG', 'R', 'X' ),
		'avatar_default'               => array( 'mystery', 'blank', 'gravatar_default', 'identicon', 'wavatar', 'monsterid', 'retro', 'robohash' ),
		'thumbnail_size_w'             => array( 0, 5000 ),
		'thumbnail_size_h'             => array( 0, 5000 ),
		'thumbnail_crop'               => 'bool',
		'medium_size_w'                => array( 0, 5000 ),
		'medium_size_h'                => array( 0, 5000 ),
		'large_size_w'                 => array( 0, 5000 ),
		'large_size_h'                 => array( 0, 5000 ),
		'uploads_use_yearmonth_folders' => 'bool',
		'site_icon'                    => 'image',
		'wp_page_for_privacy_policy'   => 'page',
	);

	/** Options that hold up WordPress or this plugin, or that have their own route. */
	const OFF_LIMITS = '/^(?:_?gam_|_transient|_site_transient|cron$|active_plugins$|active_sitewide|uninstall_plugins$|recently_activated$|rewrite_rules$|theme_mods_|widget_|sidebars_widgets$|template|stylesheet|current_theme|theme_switched|db_version$|initial_db_version$|(?:secure_)?auth_|logged_in_|nonce_|secret_|recovery_|auto_(?:update|core_update)|core_updater|adminhash$|new_admin_email$|mailserver_|using_application_passwords$|upload_path$|upload_url_path$|https_|can_compress|fresh_site$)|user_roles$/i';

	/** Post fields that WordPress or a page builder looks after. */
	const META_OFF_LIMITS = '/^(?:_?gam_|_wp_|_edit_|_encloseme|_pingme|_elementor_|_et_|_fl_builder|_bricks|_ct_|ct_|_oxygen|_breakdance|_wpb_|_fusion|_thumbnail_id$|_menu_item|_customize)/i';

	const SECRET_NAME = '/pass(?:word|wd|phrase|code)?(?:$|[^a-z])|passwd|secret|token|api_?key|apikey|(?:^|[^a-z])key$|_key(?:$|_)|[a-z]key$|private|credential|licen[cs]e|(?:^|_)(?:auth|salt|hash|nonce|signature|bearer|pat|pwd|pin|sid|dsn)(?:$|_)/i';

	const SECRET_VALUE = '/^\s*(?:sk|pk|rk|whsec|ghp|gho|ghs|github_pat|xox[a-z]|key|AIza|AKIA|EAA|SG\.|ya29|shpat|glpat|eyJ)[-_.A-Za-z0-9]{12,}|-----BEGIN [A-Z ]*PRIVATE KEY|^\$(?:P|H|2[aby]|wp|argon2)[a-z0-9]*\$|:\/\/[^\/\s:@]+:[^\/\s@]+@/';

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/* ------------------------------------------------------------------ */
	/* Hiding passwords and keys                                           */
	/* ------------------------------------------------------------------ */

	/** Everything that looks like a password or key, by its name or by its value, replaced. */
	public static function mask( $value, $name = '' ) {
		if ( is_object( $value ) ) {
			$value = json_decode( (string) wp_json_encode( $value ), true );
		}
		if ( is_array( $value ) ) {
			$named = null; // {"name": "smtp_password", "value": "..."} hides the value too.
			foreach ( array( 'name', 'key', 'id', 'field' ) as $k ) {
				$named = null === $named && isset( $value[ $k ] ) && is_string( $value[ $k ] ) && preg_match( self::SECRET_NAME, $value[ $k ] ) ? $value[ $k ] : $named;
			}
			$hide = '' !== $name && preg_match( self::SECRET_NAME, $name );
			foreach ( $value as $k => $v ) {
				$as          = $named && in_array( $k, array( 'value', 'val', 'default' ), true ) ? 'secret' : (string) $k;
				$value[ $k ] = self::mask( $v, $hide ? 'secret' : $as );
			}
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			// Numbers under such a name can be a PIN. True and false cannot be a secret.
			return ( is_int( $value ) || is_float( $value ) ) && $value && '' !== $name && preg_match( self::SECRET_NAME, $name ) ? self::HIDDEN : $value;
		}
		if ( is_serialized( $value ) ) {
			$open = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore
			return is_array( $open ) ? self::mask( $open, $name ) : self::HIDDEN;
		}
		$json = in_array( $value[0], array( '{', '[' ), true ) ? json_decode( $value, true ) : null;
		if ( is_array( $json ) ) {
			$masked = self::mask( $json, $name );
			return $masked === $json ? $value : (string) wp_json_encode( $masked );
		}
		if ( '' !== $name && preg_match( self::SECRET_NAME, $name ) && ! in_array( strtolower( $value ), array( '0', '1', 'yes', 'no', 'on', 'off', 'true', 'false' ), true ) ) {
			return self::HIDDEN;
		}
		if ( preg_match( self::SECRET_VALUE, $value ) ) {
			return self::HIDDEN;
		}
		return preg_replace( '/([?&][^=&#\s]*(?:key|token|secret|pass|auth|sig)[^=&#\s]*=)[^&#\s"\'<>]+/i', '$1' . self::HIDDEN, $value );
	}

	private static function has_hidden( $value ) {
		return false !== strpos( (string) wp_json_encode( $value ), self::HIDDEN );
	}

	/** Checks for a value that is about to be stored, for scripts and PHP. */
	public static function check_value( $value, $current, $path ) {
		if ( self::has_hidden( $value ) ) {
			return self::bad( 'gam_hidden_value', 'The new value contains "' . self::HIDDEN . '", which stands in for a password or key. Use merge and leave that part out.' );
		}
		if ( ! GAM_Settings::get( 'allow_theme_php' ) && preg_match( '/<\?(?:php|=)/i', implode( "\n", self::strings( $value ) ) ) ) {
			return self::bad( 'gam_theme_php_off', 'This contains PHP code, which is switched off on this site.', 403 );
		}
		$context = GAM_Builders::context( $current );
		$context = is_string( $current ) ? GAM_Builders::context( array( $current ) ) : $context;
		return GAM_Builders::clean_strings( $value, $context, $path );
	}

	private static function strings( $value ) {
		$out  = array();
		$list = is_array( $value ) ? $value : array( $value );
		array_walk_recursive( $list, function ( $v ) use ( &$out ) {
			if ( is_string( $v ) ) {
				$out[] = $v;
			}
		} );
		return $out;
	}

	/** Change parts of a list of settings. null takes a part away. */
	private static function merge( $current, $parts ) {
		foreach ( $parts as $k => $v ) {
			if ( null === $v ) {
				unset( $current[ $k ] );
			} elseif ( is_array( $v ) && ! wp_is_numeric_array( $v ) && isset( $current[ $k ] ) && is_array( $current[ $k ] ) ) {
				$current[ $k ] = self::merge( $current[ $k ], $v );
			} else {
				$current[ $k ] = $v;
			}
		}
		return $current;
	}

	private static function has_object( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				if ( self::has_object( $v ) ) {
					return true;
				}
			}
			return false;
		}
		return is_object( $value );
	}

	/**
	 * The new value from "value" or "merge".
	 *
	 * @return array|WP_Error array( value )
	 */
	private static function new_value( $p, $exists, $current, $path ) {
		if ( array_key_exists( 'value', $p ) === isset( $p['merge'] ) ) {
			return self::bad( 'gam_missing_fields', 'Send either value (all of it) or merge (only the parts to change).' );
		}
		if ( self::has_object( $current ) ) {
			return self::bad( 'gam_not_plain', 'This is stored as program objects, so it can only be changed in the plugin itself.', 409 );
		}
		if ( isset( $p['merge'] ) ) {
			if ( ! is_array( $p['merge'] ) || ! is_array( $current ) ) {
				return self::bad( 'gam_bad_field', 'merge only works on a list of settings. Send value instead.' );
			}
			$value = self::check_value( $p['merge'], $current, $path );
			return is_wp_error( $value ) ? $value : array( self::merge( $current, $value ) );
		}
		if ( null === $p['value'] ) {
			return self::bad( 'gam_bad_field', 'value cannot be null.' );
		}
		if ( $exists && is_array( $current ) !== is_array( $p['value'] ) && '' !== $current && array() !== $current ) {
			return self::bad( 'gam_bad_field', 'The current value is ' . ( is_array( $current ) ? 'a list of settings' : 'a plain value' ) . ', so the new one has to be too.' );
		}
		$value = self::check_value( $p['value'], $current, $path );
		return is_wp_error( $value ) ? $value : array( $value );
	}

	/* ------------------------------------------------------------------ */
	/* WordPress's settings screens                                        */
	/* ------------------------------------------------------------------ */

	public static function read_core() {
		$out = array();
		foreach ( self::CORE as $name => $rule ) {
			$value        = get_option( $name );
			$out[ $name ] = 'bool' === $rule ? (bool) $value : ( is_array( $rule ) && is_int( $rule[0] ) ? (int) $value : $value );
		}
		return array(
			'settings' => $out,
			'more'     => GAM_Site::read(),
			'notes'    => array( '"more" is changed with PATCH /settings.' ),
		);
	}

	/** @return mixed|WP_Error */
	private static function check_core( $name, $rule, $value ) {
		$no = function ( $why ) use ( $name ) {
			return self::bad( 'gam_bad_setting', $name . ': ' . $why );
		};
		if ( ! is_scalar( $value ) ) {
			return $no( 'must be a plain value.' );
		}
		if ( is_array( $rule ) && is_int( $rule[0] ) ) {
			return is_numeric( $value ) && (int) $value >= $rule[0] && (int) $value <= $rule[1] ? (int) $value : $no( 'must be a number from ' . $rule[0] . ' to ' . $rule[1] . '.' );
		}
		if ( is_array( $rule ) ) {
			return in_array( $value, $rule, true ) ? $value : $no( 'must be one of: ' . implode( ', ', $rule ) . '.' );
		}
		switch ( $rule ) {
			case 'bool':
				$value = rest_sanitize_boolean( $value );
				return in_array( $name, array( 'comment_registration', 'comment_moderation' ), true ) ? ( $value ? '1' : '' ) : ( $value ? '1' : '0' );
			case 'site_url':
				if ( defined( 'home' === $name ? 'WP_HOME' : 'WP_SITEURL' ) ) {
					return $no( 'is fixed in wp-config.php.' );
				}
				$value = untrailingslashit( esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) ) );
				$url   = wp_parse_url( $value );
				if ( empty( $url['host'] ) || isset( $url['user'] ) || isset( $url['query'] ) || isset( $url['fragment'] ) ) {
					return $no( 'must be a full address such as https://www.example.com.' );
				}
				return 'http' === $url['scheme'] && is_ssl() ? $no( 'must start with https, because the site does now.' ) : $value;
			case 'email':
				return is_email( $value ) ? sanitize_email( $value ) : $no( 'must be an email address.' );
			case 'role':
				return isset( wp_roles()->roles[ $value ] ) && GAM_ROLE !== $value && ! GAM_Users::is_powerful( $value ) ? $value : $no( 'must be a role that cannot control the site, such as subscriber.' );
			case 'language':
				return '' === $value || 'en_US' === $value || in_array( $value, get_available_languages(), true ) ? ( 'en_US' === $value ? '' : $value ) : $no( 'must be a language that is installed: ' . implode( ', ', array_merge( array( 'en_US' ), get_available_languages() ) ) . '.' );
			case 'permalink':
				return preg_match( '#^/[A-Za-z0-9%_/.-]*%(?:postname|post_id)%[A-Za-z0-9%_/.-]*\z#', $value ) ? $value : $no( 'must start with / and contain %postname% or %post_id%.' );
			case 'base':
				return '' === $value || preg_match( '#^/?[a-z0-9-]+(?:/[a-z0-9-]+)*\z#', $value ) ? $value : $no( 'must be lowercase words and hyphens.' );
			case 'category':
				return term_exists( (int) $value, 'category' ) ? (int) $value : $no( 'must be the ID of a category.' );
			case 'page':
				return 0 === (int) $value || 'page' === get_post_type( (int) $value ) ? (int) $value : $no( 'must be the ID of a page.' );
			case 'image':
				return 0 === (int) $value || wp_attachment_is_image( (int) $value ) ? (int) $value : $no( 'must be the ID of an image.' );
			case 'lines':
				return sanitize_textarea_field( $value );
		}
		return sanitize_text_field( $value );
	}

	public static function update_core( $p, $dry ) {
		unset( $p['dry_run'] );
		$new = array();
		foreach ( $p as $name => $value ) {
			if ( ! isset( self::CORE[ $name ] ) ) {
				return self::bad( 'gam_setting_not_allowed', '"' . sanitize_text_field( $name ) . '" is not one of these settings. GET /settings/all lists them; title, tagline, time zone, date format and homepage are at /settings.', 403 );
			}
			$value = self::check_core( $name, self::CORE[ $name ], $value );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			if ( (string) get_option( $name ) !== (string) $value ) {
				$new[ $name ] = $value;
			}
		}
		if ( ! $new ) {
			return self::bad( 'gam_no_change', 'Nothing to change.', 409 );
		}
		$plan = array( 'changes' => array() );
		foreach ( $new as $name => $value ) {
			$plan['changes'][ $name ] = array(
				'from' => get_option( $name ),
				'to'   => $value,
			);
		}
		$moves = array_intersect_key( $new, array_flip( array( 'home', 'siteurl' ) ) );
		if ( $moves ) {
			$plan['warning'] = 'A wrong site address makes the site and wp-admin unreachable. The new address is tested first, and the old one is put back if this site does not answer there.';
		} elseif ( isset( $new['admin_email'] ) ) {
			$plan['warning'] = 'WordPress sends its notices to the new address from now on, and tells the old address about the change.';
		} elseif ( isset( $new['blog_public'] ) && '0' === $new['blog_public'] ) {
			$plan['warning'] = 'This asks search engines not to list the site.';
		}
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'core_settings.update', 'core_options', implode( ',', array_keys( $new ) ), 'Settings: ' . implode( ', ', array_keys( $new ) ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$before = self::capture( 'core_options', implode( ',', array_keys( $new ) ) );
		self::write_core( $new );
		$problem = $moves ? self::unreachable( $new['siteurl'] ?? get_option( 'siteurl' ), $new['home'] ?? get_option( 'home' ) ) : null;
		if ( $problem ) {
			self::restore( 'core_options', '', $before );
			GAM_Changes::fail( $change, 'rolled_back', $problem );
			return self::bad( 'gam_rolled_back', 'This site did not answer at the new address (' . $problem . '), so the old settings were put back.', 422 );
		}
		GAM_Changes::done( $change );
		if ( isset( $new['admin_email'] ) && ! has_action( 'update_option_admin_email', 'wp_site_admin_email_change_notification' ) ) {
			wp_site_admin_email_change_notification( $plan['changes']['admin_email']['from'], $new['admin_email'], 'admin_email' ); // WordPress only does this inside wp-admin.
		}
		GAM_Cache::purge();
		return $plan + array( 'change_id' => $change );
	}

	private static function write_core( $values ) {
		foreach ( $values as $name => $value ) {
			update_option( $name, $value );
		}
		if ( array_intersect_key( $values, array_flip( array( 'permalink_structure', 'category_base', 'tag_base', 'home', 'siteurl' ) ) ) ) {
			global $wp_rewrite;
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			$wp_rewrite->init();
			flush_rewrite_rules( true );
		}
	}

	/** @return string|null why this site does not answer at the addresses it now has */
	private static function unreachable( $siteurl, $home ) {
		$urls = array( untrailingslashit( $siteurl ) . '/wp-admin/admin-ajax.php?action=gam_ping', untrailingslashit( $home ) . '/' );
		foreach ( $urls as $i => $url ) {
			$res = wp_remote_get( add_query_arg( 'gam_check', bin2hex( random_bytes( 5 ) ), $url ), array(
				'timeout'     => 20,
				'redirection' => 0, // A redirect would mean that another address is the real one.
				'sslverify'   => true,
			) );
			if ( is_wp_error( $res ) ) {
				return $res->get_error_message();
			}
			$status = (int) wp_remote_retrieve_response_code( $res );
			if ( 200 !== $status ) {
				return $url . ' answers with HTTP ' . $status;
			}
			if ( 0 === $i && false === strpos( wp_remote_retrieve_body( $res ), GAM_Health::site_mark() ) ) {
				return 'another site answers at ' . $url;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Settings of plugins and themes                                      */
	/* ------------------------------------------------------------------ */

	/** The database ignores case, accents and spaces at the end of names, so only plain names get through. */
	private static function check_name( $name, $off_limits ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9_:.\/\[\]-]{1,190}\z/', $name ) ) {
			return self::bad( 'gam_bad_name', 'name must be the exact name of an existing setting.' );
		}
		if ( preg_match( $off_limits, $name ) ) {
			return self::bad( 'gam_off_limits', '"' . $name . '" cannot be read or changed here. It belongs to WordPress, to this plugin or to a page builder, or it has its own route (GET /actions).', 403 );
		}
		return null;
	}

	private static function check_option( $name ) {
		$error = self::check_name( $name, self::OFF_LIMITS );
		if ( ! $error && ( isset( array_change_key_case( self::CORE )[ strtolower( $name ) ] ) || in_array( strtolower( $name ), GAM_Site::OPTIONS, true ) ) ) {
			$error = self::bad( 'gam_off_limits', '"' . $name . '" is one of WordPress\'s own settings. Use /settings or /settings/all.', 403 );
		}
		return $error;
	}

	public static function index( $p ) {
		global $wpdb;
		if ( isset( $p['name'] ) ) {
			$error = self::check_option( $p['name'] );
			if ( $error ) {
				return $error;
			}
			$row = self::row( $p['name'] );
			if ( ! $row ) {
				return self::bad( 'gam_not_found', 'There is no setting with this name.', 404 );
			}
			return array(
				'name'  => $p['name'],
				'value' => self::mask( self::open( $row['option_value'] ), $p['name'] ),
			);
		}
		$like = isset( $p['search'] ) && is_string( $p['search'] ) ? '%' . $wpdb->esc_like( $p['search'] ) . '%' : '%';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS size FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_name", $like ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			if ( ! self::check_option( $row['option_name'] ) ) {
				$out[] = array(
					'name'  => $row['option_name'],
					'bytes' => (int) $row['size'],
				);
			}
		}
		return array( 'items' => $out );
	}

	private static function open( $raw ) {
		return is_serialized( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : $raw; // phpcs:ignore
	}

	private static function row( $name ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name = %s", $name ), ARRAY_A );
	}

	public static function update( $p, $dry ) {
		$name  = $p['name'] ?? null;
		$error = self::check_option( $name );
		if ( $error ) {
			return $error;
		}
		$row = self::row( $name );
		if ( $row && $row['option_name'] !== $name ) {
			return self::bad( 'gam_bad_name', 'The exact name is "' . $row['option_name'] . '".' );
		}
		if ( ! $row && empty( $p['new'] ) ) {
			return self::bad( 'gam_not_found', 'There is no setting with this name. If the plugin only makes it when it is first saved, send new: true.', 404 );
		}
		$current = $row ? self::open( $row['option_value'] ) : '';
		$new     = self::new_value( $p, (bool) $row, $current, $name );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$plan = array(
			'name'    => $name,
			'from'    => $row ? self::mask( $current, $name ) : null,
			'to'      => self::mask( $new[0], $name ),
			'warning' => 'The plugin or theme does not check this value itself. A wrong one can break it.',
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'option.update', 'option', $name, 'Setting ' . $name );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$health = GAM_Health::guarded( function () use ( $name, $new ) {
			try {
				update_option( $name, $new[0] );
			} catch ( \Throwable $e ) {
				return self::bad( 'gam_plugin_error', 'A plugin crashed: ' . $e->getMessage() );
			}
			return true;
		}, function () use ( $name, $row ) {
			return self::put( $name, $row ? $row['option_value'] : null );
		}, array( 'change_id' => $change ) );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		GAM_Changes::done( $change );
		GAM_Cache::purge();
		$now = self::row( $name );
		return array(
			'name'      => $name,
			'value'     => self::mask( $now ? self::open( $now['option_value'] ) : null, $name ),
			'health'    => $health,
			'change_id' => $change,
		);
	}

	/** Put an option back exactly as it was in the database. null takes it away. */
	public static function put( $name, $raw ) {
		global $wpdb;
		if ( null === $raw ) {
			delete_option( $name );
			return true;
		}
		update_option( $name, maybe_unserialize( $raw ) );
		$row = self::row( $name );
		if ( ! $row || $row['option_value'] !== $raw ) { // A plugin changed it on the way.
			if ( ! $row ) {
				add_option( $name, '' );
			}
			$wpdb->update( $wpdb->options, array( 'option_value' => $raw ), array( 'option_name' => $name ) );
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Hidden fields of a post                                             */
	/* ------------------------------------------------------------------ */

	public static function read_meta( $p ) {
		$post = GAM_Content::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$out = array();
		foreach ( (array) get_post_meta( $post->ID ) as $name => $values ) {
			if ( ! preg_match( self::META_OFF_LIMITS, $name ) ) {
				$values = array_map( array( __CLASS__, 'open' ), $values );
				$out[]  = array(
					'name'  => $name,
					'value' => self::mask( 1 === count( $values ) ? $values[0] : $values, $name ),
				);
			}
		}
		return array(
			'id'    => $post->ID,
			'items' => $out,
		);
	}

	public static function update_meta( $p, $dry ) {
		$post = GAM_Content::find( $p['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$name  = $p['name'] ?? null;
		$error = self::check_name( $name, self::META_OFF_LIMITS );
		if ( $error ) {
			return $error;
		}
		$all = array_change_key_case( (array) get_post_meta( $post->ID ) );
		$now = get_post_meta( $post->ID, $name, false );
		if ( count( $now ) > 1 || ( ! $now && isset( $all[ strtolower( $name ) ] ) ) ) {
			return self::bad( 'gam_bad_name', $now ? 'This post has several fields with this name, so it cannot be changed here.' : 'Check capitals and small letters in the name.', 409 );
		}
		if ( ! $now && empty( $p['new'] ) ) {
			return self::bad( 'gam_not_found', 'This post has no such field. To add it, send new: true.', 404 );
		}
		$new = self::new_value( $p, (bool) $now, $now ? $now[0] : '', $name );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$plan = array(
			'id'   => $post->ID,
			'name' => $name,
			'from' => $now ? self::mask( $now[0], $name ) : null,
			'to'   => self::mask( $new[0], $name ),
		);
		if ( $dry ) {
			return $plan;
		}
		$change = GAM_Changes::begin( 'meta.update', 'post_meta', $post->ID . ':' . $name, 'Field ' . $name . ' of "' . $post->post_title . '"' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		update_post_meta( $post->ID, $name, wp_slash( $new[0] ) );
		clean_post_cache( $post->ID );
		GAM_Changes::done( $change );
		GAM_Cache::purge( array( get_permalink( $post->ID ) ) );
		return $plan + array( 'change_id' => $change );
	}

	/* ------------------------------------------------------------------ */
	/* Undo. Values are kept as the exact text from the database.           */
	/* ------------------------------------------------------------------ */

	/** @return string[] name => base64 or null */
	public static function save_options( $names ) {
		$out = array();
		foreach ( $names as $name ) {
			$row          = self::row( $name );
			$out[ $name ] = $row ? base64_encode( $row['option_value'] ) : null; // phpcs:ignore
		}
		return $out;
	}

	public static function unpack( $saved ) {
		return is_string( $saved ) ? self::open( base64_decode( $saved ) ) : null; // phpcs:ignore
	}

	public static function capture( $kind, $target ) {
		global $wpdb;
		if ( 'post_meta' !== $kind ) {
			return self::save_options( explode( ',', $target ) );
		}
		list( $id, $name ) = explode( ':', $target, 2 );
		if ( ! get_post( (int) $id ) ) {
			return null;
		}
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s", $id, $name ) );
		return array( $name => null === $raw ? null : base64_encode( $raw ) ); // phpcs:ignore
	}

	public static function restore( $kind, $target, $state ) {
		if ( ! is_array( $state ) ) {
			return self::bad( 'gam_gone', 'This no longer exists.', 410 );
		}
		if ( 'post_meta' === $kind ) {
			$id = (int) $target;
			if ( ! get_post( $id ) ) {
				return self::bad( 'gam_gone', 'This item has been deleted for good.', 410 );
			}
			foreach ( $state as $name => $saved ) {
				if ( null === $saved ) {
					delete_post_meta( $id, $name );
				} else {
					update_post_meta( $id, $name, wp_slash( maybe_unserialize( base64_decode( $saved ) ) ) ); // phpcs:ignore
				}
			}
			clean_post_cache( $id );
			return true;
		}
		foreach ( $state as $name => $saved ) {
			self::put( $name, null === $saved ? null : base64_decode( $saved ) ); // phpcs:ignore
		}
		if ( 'core_options' === $kind ) {
			self::write_core( array_intersect_key( array_map( array( __CLASS__, 'unpack' ), $state ), array_flip( array( 'permalink_structure', 'category_base', 'tag_base', 'home', 'siteurl' ) ) ) );
		}
		GAM_Cache::purge();
		return true;
	}
}
