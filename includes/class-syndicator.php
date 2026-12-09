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
 * Queues a post when it is first published and sends it in the background.
 *
 * There is no endpoint on dev-null.sh to edit a commit, so a post is sent once:
 * later edits to it in WordPress are not sent again.
 */
class Syndicator {

	const CRON_HOOK = 'wp_dev_null_sh_syndicate';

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

		$result = API::create_commit( Composer::compose( $post ) );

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
		update_option(
			self::LAST_ERROR_OPTION,
			array(
				'post_id' => $post->ID,
				'message' => $result->get_error_message(),
				'time'    => time(),
			),
			false
		);

		$data   = $result->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		// Worth another try when dev-null.sh couldn't be reached, was rate limiting, or failed itself.
		$retryable = 0 === $status || 429 === $status || $status >= 500;

		if ( $retryable && isset( self::RETRY_DELAYS[ $attempt - 1 ] ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAYS[ $attempt - 1 ], self::CRON_HOOK, array( $post->ID, $attempt + 1 ) );
		}
	}
}
