<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Comments: list, moderate, edit, reply and delete.
 */
class GAM_Comments {

	const STATUSES = array(
		'approve' => '1',
		'hold'    => '0',
		'spam'    => 'spam',
		'trash'   => 'trash',
	);

	private static function bad( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function format( $c ) {
		return array(
			'id'      => (int) $c->comment_ID,
			'post'    => (int) $c->comment_post_ID,
			'parent'  => (int) $c->comment_parent,
			'author'  => $c->comment_author,
			'email'   => $c->comment_author_email,
			'url'     => $c->comment_author_url,
			'date'    => $c->comment_date_gmt,
			'status'  => (string) array_search( (string) $c->comment_approved, self::STATUSES, true ),
			'content' => $c->comment_content,
			'type'    => $c->comment_type,
		);
	}

	public static function index( $p ) {
		$per    = max( 1, min( 100, (int) ( $p['per_page'] ?? 50 ) ) );
		$status = $p['status'] ?? 'all';
		$args   = array(
			'status' => isset( self::STATUSES[ $status ] ) ? $status : 'all',
			'number' => $per,
			'offset' => $per * ( max( 1, (int) ( $p['page'] ?? 1 ) ) - 1 ),
		);
		if ( ! empty( $p['post'] ) ) {
			$args['post_id'] = absint( $p['post'] );
		}
		if ( ! empty( $p['search'] ) && is_string( $p['search'] ) ) {
			$args['search'] = sanitize_text_field( $p['search'] );
		}
		return array(
			'items'  => array_map( array( __CLASS__, 'format' ), get_comments( $args ) ),
			'counts' => get_comment_count(),
		);
	}

	/** @return string|WP_Error */
	private static function text( $p ) {
		if ( ! isset( $p['content'] ) || ! is_string( $p['content'] ) || '' === trim( $p['content'] ) ) {
			return self::bad( 'gam_missing_fields', 'content must be text.' );
		}
		if ( ! GAM_Settings::get( 'allow_scripts' ) && trim( wp_kses( $p['content'], 'post' ) ) !== trim( $p['content'] ) ) {
			return self::bad( 'gam_unsafe_html', 'The comment contains markup that WordPress does not consider safe.', 422 );
		}
		return $p['content'];
	}

	public static function create( $p, $dry ) {
		$parent = ! empty( $p['parent'] ) ? get_comment( absint( $p['parent'] ) ) : null;
		$post   = get_post( $parent ? $parent->comment_post_ID : absint( $p['post'] ?? 0 ) );
		$text   = self::text( $p );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		if ( ! $post || ( ! empty( $p['parent'] ) && ! $parent ) ) {
			return self::bad( 'gam_not_found', 'post or parent must be the ID of an existing post or comment.', 404 );
		}
		$author = isset( $p['author'] ) ? get_userdata( absint( $p['author'] ) ) : wp_get_current_user();
		if ( ! $author ) {
			return self::bad( 'gam_bad_author', 'author must be the ID of a user.' );
		}
		if ( $dry ) {
			return array( 'post' => $post->ID );
		}
		$id = wp_insert_comment( wp_slash( array(
			'comment_post_ID'      => $post->ID,
			'comment_parent'       => $parent ? (int) $parent->comment_ID : 0,
			'comment_content'      => $text,
			'user_id'              => $author->ID,
			'comment_author'       => $author->display_name,
			'comment_author_email' => $author->user_email,
			'comment_author_url'   => $author->user_url,
			'comment_approved'     => 1,
		) ) );
		if ( ! $id ) {
			return self::bad( 'gam_save_failed', 'WordPress could not save the comment.', 500 );
		}
		$change = GAM_Changes::created( 'comment.create', 'comment', $id, 'Comment on "' . $post->post_title . '"' );
		return self::format( get_comment( $id ) ) + array( 'change_id' => is_wp_error( $change ) ? 0 : $change );
	}

	public static function update( $p, $dry ) {
		$c = get_comment( (int) $p['id'] );
		if ( ! $c ) {
			return self::bad( 'gam_not_found', 'There is no comment with this ID.', 404 );
		}
		$text = isset( $p['content'] ) ? self::text( $p ) : null;
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		if ( isset( $p['status'] ) && ( ! is_string( $p['status'] ) || ! isset( self::STATUSES[ $p['status'] ] ) ) ) {
			return self::bad( 'gam_bad_status', 'status must be approve, hold, spam or trash.' );
		}
		if ( null === $text && ! isset( $p['status'] ) ) {
			return self::bad( 'gam_missing_fields', 'Send status, content or both.' );
		}
		if ( $dry ) {
			return self::format( $c );
		}
		$change = GAM_Changes::begin( 'comment.update', 'comment', $c->comment_ID, 'Comment ' . $c->comment_ID . ' by ' . $c->comment_author );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		self::put( $c->comment_ID, $text, $p['status'] ?? null );
		GAM_Changes::done( $change );
		return self::format( get_comment( $c->comment_ID ) ) + array( 'change_id' => $change );
	}

	private static function put( $id, $text, $status ) {
		if ( null !== $text ) {
			wp_update_comment( wp_slash( array(
				'comment_ID'      => (int) $id,
				'comment_content' => $text,
			) ) );
		}
		if ( null !== $status && self::format( get_comment( $id ) )['status'] !== $status ) {
			wp_set_comment_status( $id, $status );
		}
	}

	public static function delete( $p, $dry ) {
		$c = get_comment( (int) $p['id'] );
		if ( ! $c ) {
			return self::bad( 'gam_not_found', 'There is no comment with this ID.', 404 );
		}
		if ( $dry ) {
			return self::format( $c );
		}
		$change = GAM_Changes::begin_final( 'comment.delete', $c->comment_ID, 'Deleted comment ' . $c->comment_ID . ' by ' . $c->comment_author, 'A deleted comment cannot be brought back.' );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		if ( ! wp_delete_comment( $c, true ) ) {
			GAM_Changes::fail( $change, 'failed' );
			return self::bad( 'gam_delete_failed', 'WordPress could not delete this comment.', 500 );
		}
		GAM_Changes::done( $change );
		return array(
			'id'        => (int) $p['id'],
			'deleted'   => true,
			'change_id' => $change,
		);
	}

	public static function capture( $kind, $id ) {
		clean_comment_cache( (int) $id );
		$c = get_comment( (int) $id );
		return $c ? array_intersect_key( self::format( $c ), array_flip( array( 'status', 'content' ) ) ) : null;
	}

	public static function restore( $kind, $id, $state ) {
		if ( ! get_comment( (int) $id ) ) {
			return null === $state ? true : self::bad( 'gam_gone', 'This comment has been deleted for good.', 410 );
		}
		if ( null === $state ) {
			return wp_set_comment_status( (int) $id, 'trash' ) ? true : self::bad( 'gam_undo_failed', 'The comment could not be moved to the trash.', 500 );
		}
		self::put( (int) $id, $state['content'], $state['status'] ? $state['status'] : null );
		return true;
	}
}
