<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Action log in its own table. Entries older than 180 days are pruned daily.
 */
class GAM_Log {

	const KEEP_DAYS = 180;

	// The actions a blog key can see in GET /log. Everything a full key does stays out of its view.
	const BLOG_ACTIONS = array( 'auth', 'key.create', 'key.revoke', 'post.create', 'post.update', 'media.upload', 'media.update', 'cache.purge' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'gam_log';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_gmt datetime NOT NULL,
			key_id varchar(32) NOT NULL DEFAULT '',
			action varchar(40) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			result varchar(12) NOT NULL DEFAULT '',
			message text NOT NULL,
			ip varchar(64) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created_gmt (created_gmt),
			KEY action_result (action,result)
		) $charset;";
		dbDelta( $sql );
	}

	public static function add( $action, $result, $message = '', $object_id = 0, $key_id = '' ) {
		global $wpdb;
		if ( '' === $key_id ) {
			$key_id = GAM_Auth::current_key_id();
		}
		$wpdb->insert(
			self::table(),
			array(
				'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				'key_id'      => substr( (string) $key_id, 0, 32 ),
				'action'      => substr( (string) $action, 0, 40 ),
				'object_id'   => (int) $object_id,
				'result'      => substr( (string) $result, 0, 12 ),
				'message'     => substr( wp_strip_all_tags( (string) $message ), 0, 1000 ),
				'ip'          => substr( GAM_Auth::client_ip(), 0, 64 ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	public static function recent( $limit = 100, $offset = 0 ) {
		global $wpdb;
		$limit  = max( 1, min( 500, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		$table  = self::table();
		$where  = '' === GAM_Auth::current_key_id() || GAM_Auth::is_admin_key() ? '1 = 1' : "action NOT IN ('" . implode( "','", array_keys( GAM_Admin_Actions::all() ) ) . "')";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A );
	}

	/**
	 * What a blog key sees: the same entries as before full access existed.
	 */
	public static function recent_blog( $limit = 100 ) {
		global $wpdb;
		$limit = max( 1, min( 500, (int) $limit ) );
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( self::BLOG_ACTIONS ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE action IN ($in) ORDER BY id DESC LIMIT %d", array_merge( self::BLOG_ACTIONS, array( $limit ) ) ), ARRAY_A );
	}

	/**
	 * Posts created successfully since the start of today in the site's time zone.
	 */
	public static function posts_created_today() {
		global $wpdb;
		$tz    = wp_timezone();
		$start = new DateTime( 'today', $tz );
		$start->setTimezone( new DateTimeZone( 'UTC' ) );
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE action = 'post.create' AND result = 'ok' AND created_gmt >= %s", $start->format( 'Y-m-d H:i:s' ) ) );
	}

	public static function prune() {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_gmt < %s", $cutoff ) );
	}
}
