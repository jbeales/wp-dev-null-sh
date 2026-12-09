<?php
/**
 * Sends newly published posts to dev-null.sh.
 *
 * @package WP_Dev_Null_SH
 */

namespace WP_Dev_Null_SH;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Queues a post when it is first published and sends it in the background,
 * and deletes its commit from dev-null.sh when the post is trashed or deleted.
 *
 * There is no endpoint on dev-null.sh to edit a commit, so a post is sent once:
 * later edits to it in WordPress are not sent again.
 */
class Syndicator {

	const CRON_HOOK = 'wp_dev_null_sh_syndicate';

	const DELETE_CRON_HOOK = 'wp_dev_null_sh_delete_commit';

	const META_COMMIT_ID = '_wp_dev_null_sh_commit_id';

	const META_URL = '_wp_dev_null_sh_url';

	const META_ERROR = '_wp_dev_null_sh_error';

	const META_LOCK = '_wp_dev_null_sh_lock';

	const LAST_ERROR_OPTION = 'wp_dev_null_sh_last_error';

	/**
	 * Seconds to wait before the second and third attempts.
	 */
	const RETRY_DELAYS = array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS );

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'syndicate' ), 10, 2 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_remove' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_remove' ) );
		add_action( self::DELETE_CRON_HOOK, array( __CLASS__, 'delete_commit' ), 10, 3 );
	}

	/**
	 * Queues a post the moment it becomes published.
	 *
	 * The request is sent from a scheduled event rather than here, so that
	 * publishing never waits on dev-null.sh and the post's meta and terms,
	 * which the block editor saves after this hook, are in place.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post instanceof WP_Post ) {
			return;
		}

		if ( ! self::should_syndicate( $post ) ) {
			return;
		}

		wp_schedule_single_event( time(), self::CRON_HOOK, array( $post->ID, 1 ) );
	}

	/**
	 * Whether a post is one to send: published, public, of a chosen post
	 * type, and not sent before.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function should_syndicate( WP_Post $post ) {
		$should = 'publish' === $post->post_status
			&& '' === $post->post_password
			&& in_array( $post->post_type, Settings::post_types(), true )
			&& ! get_post_meta( $post->ID, self::META_COMMIT_ID, true )
			&& null !== Keypair::secret_key()
			&& Settings::account();

		/**
		 * Filters whether a post is syndicated to dev-null.sh.
		 *
		 * @param bool    $should Whether to syndicate the post.
		 * @param WP_Post $post   The post.
		 */
		return (bool) apply_filters( 'wp_dev_null_sh_should_syndicate', (bool) $should, $post );
	}

	/**
	 * Sends a post to dev-null.sh.
	 *
	 * @param int $post_id Post ID.
	 * @param int $attempt Which attempt this is, starting at 1.
	 */
	public static function syndicate( $post_id, $attempt = 1 ) {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || ! self::should_syndicate( $post ) ) {
			return;
		}

		// Only one request per post at a time, so two overlapping cron runs can't post it twice.
		if ( ! add_post_meta( $post->ID, self::META_LOCK, time(), true ) ) {
			if ( time() - (int) get_post_meta( $post->ID, self::META_LOCK, true ) < 5 * MINUTE_IN_SECONDS ) {
				return;
			}

			update_post_meta( $post->ID, self::META_LOCK, time() );
		}

		$text   = Composer::compose( $post );
		$images = Images::for_post( $post );
		$result = API::create_commit( $text, $images );

		// If dev-null.sh turns the images down, the text alone is better than nothing.
		if ( $images && is_wp_error( $result ) && 422 === self::error_status( $result ) ) {
			$result = API::create_commit( '' !== $text ? $text : (string) get_permalink( $post ) );
		}

		if ( ! is_wp_error( $result ) ) {
			$commit = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();

			update_post_meta( $post->ID, self::META_COMMIT_ID, isset( $commit['id'] ) ? (string) $commit['id'] : '1' );
			update_post_meta( $post->ID, self::META_URL, isset( $commit['html_url'] ) ? esc_url_raw( $commit['html_url'] ) : '' );
			delete_post_meta( $post->ID, self::META_ERROR );
			delete_post_meta( $post->ID, self::META_LOCK );

			return;
		}

		delete_post_meta( $post->ID, self::META_LOCK );
		update_post_meta( $post->ID, self::META_ERROR, $result->get_error_message() );
		self::record_error( $post->ID, $result->get_error_message() );

		if ( self::is_retryable( $result ) && isset( self::RETRY_DELAYS[ $attempt - 1 ] ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAYS[ $attempt - 1 ], self::CRON_HOOK, array( $post->ID, $attempt + 1 ) );
		}
	}

	/**
	 * Queues the deletion of a post's commit when the post is trashed, or
	 * deleted without going through the trash.
	 *
	 * The post forgets its commit here, so restoring it from the trash and
	 * publishing it again sends it as a new commit. The commit's ID travels
	 * with the scheduled event, as the post itself may be gone by then.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_remove( $post_id ) {
		$commit_id = (string) get_post_meta( $post_id, self::META_COMMIT_ID, true );

		if ( '' === $commit_id ) {
			return;
		}

		delete_post_meta( $post_id, self::META_COMMIT_ID );
		delete_post_meta( $post_id, self::META_URL );

		// A commit whose ID dev-null.sh didn't report can't be deleted.
		if ( ! wp_is_uuid( $commit_id ) ) {
			return;
		}

		wp_schedule_single_event( time(), self::DELETE_CRON_HOOK, array( $commit_id, (int) $post_id, 1 ) );
	}

	/**
	 * Deletes a commit from dev-null.sh.
	 *
	 * @param string $commit_id The commit's ID.
	 * @param int    $post_id   The post it was made from, for the error report.
	 * @param int    $attempt   Which attempt this is, starting at 1.
	 */
	public static function delete_commit( $commit_id, $post_id = 0, $attempt = 1 ) {
		$result = API::delete_commit( $commit_id );

		// A commit that is already gone is as good as deleted.
		if ( ! is_wp_error( $result ) || in_array( self::error_status( $result ), array( 404, 410 ), true ) ) {
			return;
		}

		self::record_error(
			$post_id,
			/* translators: %s: error message from dev-null.sh. */
			sprintf( __( 'Could not delete it from dev-null.sh: %s', 'wp-dev-null-sh' ), $result->get_error_message() )
		);

		if ( self::is_retryable( $result ) && isset( self::RETRY_DELAYS[ $attempt - 1 ] ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAYS[ $attempt - 1 ], self::DELETE_CRON_HOOK, array( $commit_id, (int) $post_id, $attempt + 1 ) );
		}
	}

	/**
	 * Remembers the latest failure, for the settings page.
	 *
	 * @param int    $post_id Post the failure was about.
	 * @param string $message What went wrong.
	 */
	private static function record_error( $post_id, $message ) {
		update_option(
			self::LAST_ERROR_OPTION,
			array(
				'post_id' => (int) $post_id,
				'message' => $message,
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * The HTTP status dev-null.sh answered with, or 0 when it never answered.
	 *
	 * @param \WP_Error $error Error from the API client.
	 * @return int
	 */
	private static function error_status( $error ) {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Whether a failed request is worth another try: dev-null.sh couldn't be
	 * reached, was rate limiting, or failed itself.
	 *
	 * @param \WP_Error $error Error from the API client.
	 * @return bool
	 */
	private static function is_retryable( $error ) {
		$status = self::error_status( $error );

		return 0 === $status || 429 === $status || $status >= 500;
	}
}
