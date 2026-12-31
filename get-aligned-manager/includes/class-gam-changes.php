<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The undo history. Every change by a full key gets a row here with the state from just before it,
 * saved before the change is made, so that even an interrupted change can be put back.
 */
class GAM_Changes {

	const KEEP_DAYS = 90;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'gam_changes';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_gmt datetime NOT NULL,
			actor varchar(40) NOT NULL DEFAULT '',
			action varchar(40) NOT NULL DEFAULT '',
			kind varchar(20) NOT NULL DEFAULT '',
			target varchar(255) NOT NULL DEFAULT '',
			summary text NOT NULL,
			status varchar(12) NOT NULL DEFAULT '',
			undo_note text NOT NULL,
			before_state longtext NOT NULL,
			after_hash varchar(32) NOT NULL DEFAULT '',
			undone_gmt datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY created_gmt (created_gmt),
			KEY kind_target (kind,target(100))
		) $charset;" );
	}

	/** Who is making the change: a key id, or a wp-admin user. */
	private static function actor() {
		$key = GAM_Auth::current_key_id();
		return '' !== $key ? $key : 'user:' . get_current_user_id();
	}

	/**
	 * Save the current state of something that is about to change.
	 *
	 * @return int|WP_Error change id
	 */
	public static function begin( $action, $kind, $target, $summary ) {
		$state = GAM_State::capture( $kind, $target );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		return self::insert( $action, $kind, $target, $summary, 'started', wp_json_encode( $state ), '' );
	}

	/**
	 * Record something that was just created. Undoing it takes it away again.
	 */
	public static function created( $action, $kind, $target, $summary ) {
		$id = self::insert( $action, $kind, $target, $summary, 'started', 'null', '' );
		if ( ! is_wp_error( $id ) ) {
			self::done( $id );
		}
		return $id;
	}

	/**
	 * Record a change that has no undo, with the reason in plain words.
	 */
	public static function begin_final( $action, $target, $summary, $note ) {
		return self::insert( $action, '', $target, $summary, 'started', '', $note );
	}

	private static function insert( $action, $kind, $target, $summary, $status, $state, $note ) {
		global $wpdb;
		if ( false === $state ) {
			return new WP_Error( 'gam_no_backup', 'The current state could not be saved for undo, so nothing was changed.', array( 'status' => 500 ) );
		}
		$ok = $wpdb->insert( self::table(), array(
			'created_gmt'  => gmdate( 'Y-m-d H:i:s' ),
			'actor'        => substr( self::actor(), 0, 40 ),
			'action'       => substr( $action, 0, 40 ),
			'kind'         => $kind,
			'target'       => substr( (string) $target, 0, 255 ),
			'summary'      => substr( wp_strip_all_tags( $summary ), 0, 1000 ),
			'status'       => $status,
			'undo_note'    => $note,
			'before_state' => $state,
			'after_hash'   => '',
		) );
		if ( ! $ok ) {
			return new WP_Error( 'gam_no_backup', 'The current state could not be saved for undo, so nothing was changed.', array( 'status' => 500 ) );
		}
		return (int) $wpdb->insert_id;
	}

	public static function done( $id, $summary = null ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return;
		}
		$data = array( 'status' => 'done' );
		if ( $row['kind'] ) {
			$data['after_hash'] = GAM_State::hash( $row['kind'], $row['target'] );
		}
		if ( null !== $summary ) {
			$data['summary'] = substr( wp_strip_all_tags( $summary ), 0, 1000 );
		}
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * @param string $status failed (nothing changed), rolled_back, or broken
	 */
	public static function fail( $id, $status, $why = '' ) {
		global $wpdb;
		$row = $id ? self::get( $id ) : null;
		if ( $row ) {
			$wpdb->update( self::table(), array(
				'status'  => $status,
				'summary' => substr( $row['summary'] . ' - ' . wp_strip_all_tags( $why ), 0, 1000 ),
			), array( 'id' => (int) $id ) );
		}
	}

	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
	}

	/** A full access key does not see what administrator access was used for, such as people's names. */
	private static function visible() {
		if ( '' === GAM_Auth::current_key_id() || GAM_Auth::is_admin_key() ) {
			return '1 = 1';
		}
		return "action NOT IN ('" . implode( "','", array_keys( GAM_Admin_Actions::all() ) ) . "') AND kind NOT IN ('" . implode( "','", array_keys( GAM_State::ADMIN_KINDS ) ) . "')";
	}

	public static function recent( $limit = 50, $offset = 0 ) {
		global $wpdb;
		$table = self::table();
		// The saved state can be large, so it is left out here.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_gmt, actor, action, kind, target, summary, status, undo_note, undone_gmt FROM $table WHERE " . self::visible() . ' ORDER BY id DESC LIMIT %d OFFSET %d', max( 1, min( 200, (int) $limit ) ), max( 0, (int) $offset ) ), ARRAY_A );
		return array_map( array( __CLASS__, 'format' ), (array) $rows );
	}

	public static function format( $row ) {
		$can = self::can_undo( $row );
		return array(
			'id'       => (int) $row['id'],
			'date'     => mysql_to_rfc3339( $row['created_gmt'] ) . 'Z',
			'by'       => $row['actor'],
			'action'   => $row['action'],
			'target'   => $row['target'],
			'summary'  => $row['summary'],
			'status'   => $row['undone_gmt'] ? 'undone' : $row['status'],
			'can_undo' => true === $can,
			'note'     => true === $can ? '' : $can,
		);
	}

	/** @return true|string true, or why not in plain words */
	private static function can_undo( $row ) {
		if ( $row['undone_gmt'] ) {
			return 'Already undone.';
		}
		if ( in_array( $row['status'], array( 'failed', 'rolled_back' ), true ) ) {
			return 'Nothing to undo: the change did not go through.';
		}
		if ( '' === $row['kind'] ) {
			return $row['undo_note'];
		}
		return true;
	}

	/**
	 * Put back the state from before a change. The undo is itself recorded, so it can be undone too.
	 *
	 * @param bool $force overwrite changes that were made to the same thing since
	 */
	public static function undo( $id, $force = false, $dry = false ) {
		global $wpdb;
		$row = self::get( (int) $id );
		if ( ! $row ) {
			return new WP_Error( 'gam_not_found', 'There is no change with this number.', array( 'status' => 404 ) );
		}
		$can = self::can_undo( $row );
		if ( true !== $can ) {
			return new WP_Error( 'gam_cannot_undo', $can, array( 'status' => 409 ) );
		}
		if ( 'undo' === $row['action'] && 0 === strpos( $row['actor'], 'user:' ) && '' !== GAM_Auth::current_key_id() ) {
			return new WP_Error( 'gam_admin_undo', 'An administrator undid this in wp-admin, so it can only be reversed there.', array( 'status' => 403 ) );
		}
		$state = json_decode( $row['before_state'], true );
		if ( null === $state && 'null' !== $row['before_state'] ) {
			return new WP_Error( 'gam_cannot_undo', 'The saved state for this change is damaged.', array( 'status' => 500 ) );
		}
		$changed_since = '' === $row['after_hash'] || GAM_State::hash( $row['kind'], $row['target'] ) !== $row['after_hash'];
		if ( $changed_since && ! $force ) {
			return new WP_Error( 'gam_changed_since', 'This has been changed again since, so undoing would also lose the later change. Undo the later change first, or send force: true to overwrite it.', array( 'status' => 409 ) );
		}
		$allowed = GAM_State::allowed( $row['kind'], $row['target'] );
		if ( ! is_wp_error( $allowed ) ) {
			$allowed = self::blocked( $row, $state, $changed_since );
		}
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$plan = array(
			'change' => self::format( $row ),
			'result' => null === $state ? 'Would take away what this change created.' : 'Would put back the state from before this change.',
		);
		if ( $dry ) {
			return $plan;
		}

		$new = self::begin( 'undo', $row['kind'], $row['target'], 'Undo of change ' . $row['id'] . ': ' . $row['summary'] );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$r = GAM_State::restore( $row['kind'], $row['target'], $state, $new );
		if ( is_wp_error( $r ) ) {
			$now = self::get( $new );
			if ( 'started' === $now['status'] ) {
				self::fail( $new, 'failed', $r->get_error_message() );
			}
			return $r;
		}
		self::done( $new );
		$wpdb->update( self::table(), array( 'undone_gmt' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row['id'] ) );
		GAM_Log::add( 'undo', 'ok', 'Change ' . $row['id'] . ' (' . $row['action'] . ' ' . $row['target'] . ')', 0, self::actor() );
		return array(
			'undone'    => (int) $row['id'],
			'change_id' => $new,
			'result'    => null === $state ? 'What this change created was taken away.' : 'The state from before this change was put back.',
			'health'    => is_array( $r ) ? $r : null,
		);
	}

	/**
	 * A key must not use undo to bring back code that it may no longer write. Putting back a map or form
	 * that a key removed by mistake stays possible, as long as scripts were not switched off in between
	 * and nobody changed the same thing since. In wp-admin an administrator can undo anything.
	 *
	 * @return WP_Error|null
	 */
	private static function blocked( $row, $state, $changed_since ) {
		if ( '' === GAM_Auth::current_key_id() || ! is_array( $state ) ) {
			return null;
		}
		$ask = ' An administrator can undo this under Settings > Get Aligned Manager.';
		if ( 'theme_file' === $row['kind'] ) {
			$ext = strtolower( pathinfo( $row['target'], PATHINFO_EXTENSION ) );
			if ( 'php' === $ext && ! GAM_Settings::get( 'allow_theme_php' ) ) {
				return new WP_Error( 'gam_theme_php_off', 'Editing PHP files is switched off on this site.' . $ask, array( 'status' => 403 ) );
			}
			if ( 'js' === $ext && ! GAM_Settings::get( 'allow_scripts' ) ) {
				return new WP_Error( 'gam_scripts_off', 'Editing JavaScript is switched off on this site.' . $ask, array( 'status' => 403 ) );
			}
		}
		if ( GAM_Settings::get( 'allow_scripts' ) || ( ! $changed_since && $row['created_gmt'] > GAM_Settings::get( 'scripts_off_gmt' ) ) ) {
			return null;
		}
		if ( GAM_Builders::adds_code( GAM_State::texts( $row['kind'], $state ), GAM_State::texts( $row['kind'], GAM_State::capture( $row['kind'], $row['target'] ) ) ) ) {
			return new WP_Error( 'gam_scripts_off', 'This would bring back scripts or embeds, which are switched off on this site.' . $ask, array( 'status' => 403 ) );
		}
		return null;
	}

	public static function prune() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_gmt < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}
}
