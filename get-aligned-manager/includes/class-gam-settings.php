<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site settings for automation, stored in one option.
 */
class GAM_Settings {

	const OPTION = 'gam_settings';

	// Switches that only someone who may create full keys can change.
	const FULL_SWITCHES = array( 'allow_full', 'allow_scripts', 'allow_theme_php', 'allow_admin' );

	public static function defaults() {
		return array(
			'enabled'          => true,      // Master switch. Off = every API call is refused.
			'publish_mode'     => 'publish', // 'publish' or 'draft' (draft forces every new post to draft).
			'daily_post_limit' => 3,         // Posts created per site day. 0 = no new posts.
			'allow_own_edits'  => true,      // May the API update posts that the API itself created?
			'allowed_hosts'    => '',        // Optional: image download hosts allowed, one per line. Empty = any public https host.
			'max_image_mb'     => 10,
			'author_id'        => 0,         // Byline for new posts. 0 = the Automation user.
			'allow_full'       => false,     // May full access keys use the full-site routes? Off = they work like blog keys.
			'allow_scripts'    => false,     // May full access keys add scripts, iframes, forms and other raw HTML?
			'allow_theme_php'  => false,     // May full access keys edit PHP files in a child theme?
			'allow_admin'      => false,     // May administrator access keys use the administrator routes? Off = they work like full keys.
			'scripts_off_gmt'  => '',        // When allow_scripts was last switched off. Set by sanitize(); see GAM_Changes::blocked().
		);
	}

	public static function install() {
		$current = get_option( self::OPTION );
		if ( ! is_array( $current ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		} else {
			update_option( self::OPTION, wp_parse_args( $current, self::defaults() ), false );
		}
	}

	public static function all() {
		$s = get_option( self::OPTION );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	public static function get( $key ) {
		$s = self::all();
		return isset( $s[ $key ] ) ? $s[ $key ] : null;
	}

	public static function sanitize( $input ) {
		$d   = self::defaults();
		$out = array();
		$out['enabled']          = ! empty( $input['enabled'] );
		$out['publish_mode']     = ( isset( $input['publish_mode'] ) && 'draft' === $input['publish_mode'] ) ? 'draft' : 'publish';
		$out['daily_post_limit'] = isset( $input['daily_post_limit'] ) ? max( 0, min( 50, (int) $input['daily_post_limit'] ) ) : $d['daily_post_limit'];
		$out['allow_own_edits']  = ! empty( $input['allow_own_edits'] );
		$out['author_id']        = isset( $input['author_id'] ) ? absint( $input['author_id'] ) : 0;
		if ( $out['author_id'] && ! user_can( $out['author_id'], 'publish_posts' ) ) {
			$out['author_id'] = 0;
		}
		$out['max_image_mb']     = isset( $input['max_image_mb'] ) ? max( 1, min( 50, (int) $input['max_image_mb'] ) ) : $d['max_image_mb'];

		foreach ( self::FULL_SWITCHES as $switch ) {
			$out[ $switch ] = GAM_Keys::can_manage_full() ? ! empty( $input[ $switch ] ) : (bool) self::get( $switch );
		}

		// Turning this one on takes a second tick, in the same form.
		if ( $out['allow_admin'] && ! self::get( 'allow_admin' ) && empty( $input['confirm_admin'] ) ) {
			$out['allow_admin'] = false;
			add_settings_error( 'gam_settings', 'gam_confirm_admin', __( 'Full administrator access was not switched on. Tick the box below it as well, to say that you understand what it can do.', 'get-aligned-manager' ) );
		}

		$out['scripts_off_gmt'] = self::get( 'allow_scripts' ) && ! $out['allow_scripts'] ? gmdate( 'Y-m-d H:i:s' ) : (string) self::get( 'scripts_off_gmt' );

		$hosts = array();
		if ( ! empty( $input['allowed_hosts'] ) ) {
			foreach ( preg_split( '/[\r\n,]+/', (string) $input['allowed_hosts'] ) as $h ) {
				$h = strtolower( trim( $h ) );
				$h = preg_replace( '#^https?://#', '', $h );
				$h = preg_replace( '#/.*$#', '', $h );
				if ( '' !== $h && preg_match( '/^[a-z0-9.*-]+$/', $h ) ) {
					$hosts[] = $h;
				}
			}
		}
		$out['allowed_hosts'] = implode( "\n", array_unique( $hosts ) );
		return $out;
	}

	/**
	 * Does a download URL's host pass the allowed-hosts list? "*.fbcdn.net" matches subdomains.
	 */
	public static function host_allowed( $host ) {
		$list = trim( (string) self::get( 'allowed_hosts' ) );
		if ( '' === $list ) {
			return true;
		}
		$host = strtolower( $host );
		foreach ( explode( "\n", $list ) as $rule ) {
			$rule = trim( $rule );
			if ( '' === $rule ) {
				continue;
			}
			if ( 0 === strpos( $rule, '*.' ) ) {
				$base = substr( $rule, 2 );
				if ( $host === $base || substr( $host, -strlen( '.' . $base ) ) === '.' . $base ) {
					return true;
				}
			} elseif ( $host === $rule ) {
				return true;
			}
		}
		return false;
	}
}
