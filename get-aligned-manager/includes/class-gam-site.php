<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A short, fixed list of site settings. Anything not in OPTIONS cannot be read or written here.
 */
class GAM_Site {

	const OPTIONS = array( 'blogname', 'blogdescription', 'timezone_string', 'gmt_offset', 'date_format', 'show_on_front', 'page_on_front', 'page_for_posts', 'permalink_structure' );

	const PERMALINKS = array(
		'/%postname%/',
		'/%category%/%postname%/',
		'/%year%/%monthnum%/%postname%/',
		'/%year%/%monthnum%/%day%/%postname%/',
		'/archives/%post_id%',
		'/blog/%postname%/',
	);

	public static function read() {
		return array(
			'title'               => html_entity_decode( (string) get_option( 'blogname' ), ENT_QUOTES, 'UTF-8' ),
			'tagline'             => html_entity_decode( (string) get_option( 'blogdescription' ), ENT_QUOTES, 'UTF-8' ),
			'timezone'            => wp_timezone_string(),
			'date_format'         => get_option( 'date_format' ),
			'homepage'            => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 'posts',
			'posts_page'          => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0,
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
		);
	}

	private static function valid_page( $id ) {
		$page = get_post( $id );
		return $page && 'page' === $page->post_type && 'publish' === $page->post_status;
	}

	/** @return array|WP_Error option => value */
	private static function parse( $p ) {
		$fail = function ( $code, $message, $status = 400 ) {
			return new WP_Error( $code, $message, array( 'status' => $status ) );
		};
		$known   = array( 'title', 'tagline', 'timezone', 'date_format', 'homepage', 'posts_page', 'permalink_structure' );
		$unknown = array_diff( array_keys( $p ), $known, array( 'dry_run' ) );
		if ( $unknown ) {
			return $fail( 'gam_setting_not_allowed', 'Only these settings can be changed: ' . implode( ', ', $known ) . '. Not allowed: ' . sanitize_text_field( implode( ', ', $unknown ) ) . '.', 403 );
		}
		foreach ( $p as $value ) {
			if ( ! is_scalar( $value ) ) {
				return $fail( 'gam_bad_setting', 'Settings must be plain values.' );
			}
		}
		$out = array();
		if ( isset( $p['title'] ) ) {
			$out['blogname'] = sanitize_text_field( (string) $p['title'] );
			if ( '' === $out['blogname'] ) {
				return $fail( 'gam_bad_setting', 'title cannot be empty.' );
			}
		}
		if ( isset( $p['tagline'] ) ) {
			$out['blogdescription'] = sanitize_text_field( (string) $p['tagline'] );
		}
		if ( isset( $p['timezone'] ) ) {
			$tz = (string) $p['timezone'];
			if ( in_array( $tz, timezone_identifiers_list(), true ) ) {
				$out['timezone_string'] = $tz;
				$out['gmt_offset']      = '';
			} else {
				return $fail( 'gam_bad_setting', 'timezone must be a name such as America/New_York.' );
			}
		}
		if ( isset( $p['date_format'] ) ) {
			$format = (string) $p['date_format'];
			if ( ! preg_match( '#^[A-Za-z0-9 ,./:\\\\-]{1,40}$#', $format ) ) {
				return $fail( 'gam_bad_setting', 'date_format must be a PHP date format such as F j, Y.' );
			}
			$out['date_format'] = $format;
		}
		if ( isset( $p['homepage'] ) ) {
			if ( 'posts' === $p['homepage'] ) {
				$out['show_on_front']  = 'posts';
				$out['page_on_front']  = 0;
				$out['page_for_posts'] = 0;
			} else {
				if ( ! self::valid_page( absint( $p['homepage'] ) ) ) {
					return $fail( 'gam_bad_setting', 'homepage must be "posts" or the ID of a published page.' );
				}
				$out['show_on_front'] = 'page';
				$out['page_on_front'] = absint( $p['homepage'] );
			}
		}
		if ( isset( $p['posts_page'] ) ) {
			$id = absint( $p['posts_page'] );
			if ( $id && ! self::valid_page( $id ) ) {
				return $fail( 'gam_bad_setting', 'posts_page must be 0 or the ID of a published page.' );
			}
			if ( $id && 'page' !== ( $out['show_on_front'] ?? get_option( 'show_on_front' ) ) ) {
				return $fail( 'gam_bad_setting', 'A posts page only works when the homepage is a page too. Send homepage as well.' );
			}
			$out['page_for_posts'] = $id;
		}
		$front = (int) ( $out['page_on_front'] ?? get_option( 'page_on_front' ) );
		$blog  = (int) ( $out['page_for_posts'] ?? get_option( 'page_for_posts' ) );
		if ( ( isset( $p['homepage'] ) || isset( $p['posts_page'] ) ) && $front && $front === $blog ) {
			return $fail( 'gam_bad_setting', 'The homepage and the posts page cannot be the same page.' );
		}
		if ( isset( $p['permalink_structure'] ) && (string) $p['permalink_structure'] !== (string) get_option( 'permalink_structure' ) ) {
			if ( ! in_array( $p['permalink_structure'], self::PERMALINKS, true ) ) {
				return $fail( 'gam_bad_setting', 'permalink_structure must be one of: ' . implode( '  ', self::PERMALINKS ) );
			}
			$out['permalink_structure'] = (string) $p['permalink_structure'];
		}
		return $out;
	}

	/**
	 * Write options from the fixed list only.
	 */
	public static function write_options( $values ) {
		global $wp_rewrite;
		foreach ( $values as $option => $value ) {
			if ( ! in_array( $option, self::OPTIONS, true ) ) {
				return new WP_Error( 'gam_setting_not_allowed', 'This setting cannot be changed.', array( 'status' => 403 ) );
			}
			if ( 'permalink_structure' === $option ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				require_once ABSPATH . 'wp-admin/includes/misc.php'; // Writes .htaccess on Apache.
				$wp_rewrite->set_permalink_structure( $value );
				flush_rewrite_rules( true );
			} else {
				update_option( $option, $value );
			}
		}
		GAM_Cache::purge();
		return true;
	}

	public static function update( $p, $dry ) {
		$new = self::parse( $p );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$notes = array();
		if ( isset( $new['permalink_structure'] ) ) {
			$notes[] = 'Changing permalinks changes the address of every post. Links from other sites and search engines may break unless redirects are set up.';
		}
		if ( $dry ) {
			return array(
				'changes' => array_keys( $new ),
				'notes'   => $notes,
			);
		}
		if ( ! $new ) {
			return array_merge( self::read(), array( 'notes' => array( 'Nothing to change.' ) ) );
		}
		$names  = array_keys( $new );
		$change = GAM_Changes::begin( 'settings.update', 'settings', implode( ',', $names ), 'Settings: ' . implode( ', ', array_diff( array_keys( $p ), array( 'dry_run' ) ) ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		if ( isset( $new['permalink_structure'] ) ) {
			// Check that posts still open at their new address. The check looks the addresses up again.
			$before = array();
			foreach ( $names as $name ) {
				$before[ $name ] = get_option( $name );
			}
			$r = self::write_options( $new );
			$h = GAM_Health::probe( GAM_Health::urls() );
			$bad = array();
			foreach ( $h as $name => $row ) {
				if ( 'admin' !== $name && $row['reachable'] && ! $row['ok'] ) {
					$bad[] = $row['url'] . ': ' . $row['problem'];
				}
			}
			if ( $bad ) {
				self::write_options( $before );
				GAM_Changes::fail( $change, 'rolled_back', implode( ' ', $bad ) );
				return new WP_Error( 'gam_rolled_back', 'Pages did not open at their new address, so the old settings were put back. ' . implode( ' ', $bad ), array( 'status' => 422, 'rolled_back' => true ) );
			}
		} else {
			$r = self::write_options( $new );
		}
		if ( is_wp_error( $r ) ) {
			GAM_Changes::fail( $change, 'failed', $r->get_error_message() );
			return $r;
		}
		GAM_Changes::done( $change );
		return array_merge( self::read(), array(
			'notes'     => $notes,
			'change_id' => $change,
		) );
	}
}
