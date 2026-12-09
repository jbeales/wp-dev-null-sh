<?php
/**
 * Brings replies, quotes and stars from dev-null.sh back as comments.
 *
 * @package WP_Dev_Null_SH
 */

namespace WP_Dev_Null_SH;

use WP_Comment;
use WP_Comment_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the account's dev-null.sh notifications every hour and stores each
 * reply, quote and star on a syndicated post as a WordPress comment.
 *
 * Replies and quotes are ordinary comments. Stars are comments of the type
 * "like", which are kept out of the comment list and shown as a row of
 * avatars under the post instead.
 *
 * dev-null.sh has no webhooks, so this polls. Nothing is read from a post's
 * own thread: a reply is only found through its notification.
 */
class Reactions {

	const CRON_HOOK = 'wp_dev_null_sh_sync_reactions';

	const ENABLED_OPTION = 'wp_dev_null_sh_reactions';

	/**
	 * Unix time of the newest notification handled so far.
	 */
	const SEEN_OPTION = 'wp_dev_null_sh_reactions_seen';

	/**
	 * When the last sync ran and how it went, for the settings page.
	 */
	const STATUS_OPTION = 'wp_dev_null_sh_reactions_status';

	const LOCK_TRANSIENT = 'wp_dev_null_sh_reactions_lock';

	/**
	 * Comment meta: where the comment came from, its ID there (which is what
	 * stops it being imported twice) and its address there. The keys are the
	 * ones the ActivityPub and ATmosphere plugins use.
	 */
	const META_PROTOCOL = 'protocol';

	const META_SOURCE_ID = 'source_id';

	const META_SOURCE_URL = 'source_url';

	const META_AVATAR = '_wp_dev_null_sh_avatar';

	/**
	 * Value of the protocol meta. Plugins that share the key clean it with
	 * sanitize_key(), which would drop the dot from "dev-null.sh".
	 */
	const PROTOCOL = 'dev-null-sh';

	/**
	 * Comment type of a star: the one other plugins use for likes.
	 */
	const STAR_TYPE = 'like';

	/**
	 * Most pages of notifications, or of one group of stars, read per run.
	 */
	const MAX_PAGES = 5;

	/**
	 * Post IDs already looked up in this run, keyed by commit ID.
	 *
	 * @var int[]
	 */
	private static $posts = array();

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'sync' ) );

		add_filter( 'get_avatar_comment_types', array( __CLASS__, 'avatar_comment_types' ) );
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'avatar_data' ), 10, 2 );
		add_action( 'pre_get_comments', array( __CLASS__, 'exclude_stars_from_comments' ), 20 );
		add_filter( 'pre_wp_update_comment_count_now', array( __CLASS__, 'exclude_stars_from_count' ), 10, 3 );
		add_filter( 'the_content', array( __CLASS__, 'append_stars' ) );
	}

	/**
	 * Whether replies and stars are imported.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) get_option( self::ENABLED_OPTION, 1 );
	}

	/**
	 * Keeps the hourly event scheduled while the site is connected and the
	 * setting is on, and unscheduled otherwise.
	 */
	public static function schedule() {
		$wanted    = self::enabled() && Settings::account() && null !== Keypair::secret_key();
		$scheduled = (bool) wp_next_scheduled( self::CRON_HOOK );

		if ( $wanted && ! $scheduled ) {
			wp_schedule_event( time(), 'hourly', self::CRON_HOOK );
		} elseif ( ! $wanted && $scheduled ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Forgets how far the sync got, for when the account is disconnected.
	 */
	public static function reset() {
		delete_option( self::SEEN_OPTION );
		delete_option( self::STATUS_OPTION );
		delete_transient( self::LOCK_TRANSIENT );
	}

	/**
	 * Runs the sync. Called by WP-Cron.
	 */
	public static function sync() {
		if ( ! self::enabled() || ! Settings::account() || null === Keypair::secret_key() ) {
			return;
		}

		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			return;
		}

		set_transient( self::LOCK_TRANSIENT, 1, 10 * MINUTE_IN_SECONDS );

		$error = self::read_notifications();

		delete_transient( self::LOCK_TRANSIENT );
		update_option(
			self::STATUS_OPTION,
			array(
				'time'  => time(),
				'error' => $error,
			),
			false
		);
	}

	/**
	 * Walks the notifications, newest first, until a page holds nothing
	 * newer than the last run saw.
	 *
	 * The first page is always handled in full, whatever its age, so a reply
	 * that was still held for review on dev-null.sh last time is picked up
	 * once it is approved. Comments already imported are skipped.
	 *
	 * @return string What went wrong, or an empty string.
	 */
	private static function read_notifications() {
		$seen   = (int) get_option( self::SEEN_OPTION, 0 );
		$newest = $seen;
		$cursor = '';

		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$response = API::notifications( $cursor );

			if ( is_wp_error( $response ) ) {
				return $response->get_error_message();
			}

			$fresh = false;

			foreach ( self::items( $response ) as $notification ) {
				$time = self::time( $notification );

				if ( $time > $seen ) {
					$fresh  = true;
					$newest = max( $newest, $time );
				}

				self::handle( $notification );
			}

			$cursor = self::next_cursor( $response );

			if ( ! $fresh || '' === $cursor ) {
				break;
			}
		}

		update_option( self::SEEN_OPTION, $newest, false );

		return '';
	}

	/**
	 * Imports what one notification is about.
	 *
	 * @param array $notification Notification from dev-null.sh.
	 */
	private static function handle( $notification ) {
		$type   = isset( $notification['type'] ) ? $notification['type'] : '';
		$commit = isset( $notification['commit'] ) && is_array( $notification['commit'] ) ? $notification['commit'] : array();

		if ( 'replied' === $type ) {
			self::import_commit( $commit, 'parent_id' );
		} elseif ( 'quoted' === $type ) {
			self::import_commit( $commit, 'quoted_commit_id' );
		} elseif ( 'starred' === $type ) {
			self::import_stars( $notification, $commit );
		}
	}

	/**
	 * Imports a reply or a quote as a comment.
	 *
	 * A reply to a syndicated post becomes a comment on it, and a reply to an
	 * imported comment is threaded under that comment. Anything else, such as
	 * a reply to a commit that didn't come from this site, is left alone.
	 *
	 * @param array  $commit     The reply or quote.
	 * @param string $target_key The field naming the commit it answers.
	 */
	private static function import_commit( $commit, $target_key ) {
		$id = self::text( $commit, 'id' );

		if ( '' === $id ) {
			return;
		}

		$existing = self::find_comment( $id );

		// Deleted on dev-null.sh since it was imported.
		if ( ! empty( $commit['deleted_at'] ) ) {
			if ( $existing ) {
				wp_delete_comment( $existing );
			}

			return;
		}

		// Held for review or turned down by dev-null.sh's own moderators.
		if ( $existing || in_array( self::text( $commit, 'status' ), array( 'pending', 'rejected' ), true ) ) {
			return;
		}

		$target = self::text( $commit, $target_key );
		$author = isset( $commit['author'] ) && is_array( $commit['author'] ) ? $commit['author'] : array();

		if ( '' === $target || ! $author ) {
			return;
		}

		$post_id = self::find_post( $target );
		$parent  = 0;

		if ( ! $post_id && 'parent_id' === $target_key ) {
			$parent         = self::find_comment( $target );
			$parent_comment = $parent ? get_comment( $parent ) : null;
			$post_id        = $parent_comment ? (int) $parent_comment->comment_post_ID : 0;
		}

		if ( ! $post_id ) {
			return;
		}

		$body = self::text( $commit, 'body' );

		self::insert(
			array(
				'post_id' => $post_id,
				'parent'  => $parent,
				'type'    => 'comment',
				'id'      => $id,
				'url'     => self::text( $commit, 'html_url' ),
				'time'    => self::time( $commit ),
				// The body is plain text, so code in it must show as typed.
				'content' => '' !== trim( $body ) ? esc_html( $body ) : __( 'Replied with an image on dev-null.sh.', 'wp-dev-null-sh' ),
			),
			$author
		);
	}

	/**
	 * Imports the stars a notification reports.
	 *
	 * Several stars on one commit arrive as a single notification that names
	 * only the latest few people. When one of those is new and there are
	 * more behind them, the rest of the group is read too.
	 *
	 * @param array $notification Notification from dev-null.sh.
	 * @param array $commit       The commit that was starred.
	 */
	private static function import_stars( $notification, $commit ) {
		$commit_id = self::text( $commit, 'id' );
		$post_id   = '' !== $commit_id ? self::find_post( $commit_id ) : 0;

		if ( ! $post_id ) {
			return;
		}

		$actors = isset( $notification['actors'] ) && is_array( $notification['actors'] ) ? $notification['actors'] : array();

		if ( isset( $notification['actor'] ) ) {
			$actors[] = $notification['actor'];
		}

		$time = self::time( $notification );
		$new  = false;

		foreach ( $actors as $actor ) {
			if ( self::import_star( $post_id, $commit_id, $actor, $time ) ) {
				$new = true;
			}
		}

		$count = max(
			isset( $notification['event_count'] ) ? (int) $notification['event_count'] : 0,
			isset( $notification['actors_count'] ) ? (int) $notification['actors_count'] : 0
		);
		$id    = self::text( $notification, 'id' );

		if ( ! $new || $count < 2 || '' === $id ) {
			return;
		}

		$cursor = '';

		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$response = API::notification_group( $id, $cursor );

			if ( is_wp_error( $response ) ) {
				return;
			}

			foreach ( self::items( $response ) as $member ) {
				if ( isset( $member['type'], $member['actor'] ) && 'starred' === $member['type'] ) {
					self::import_star( $post_id, $commit_id, $member['actor'], self::time( $member ) );
				}
			}

			$cursor = self::next_cursor( $response );

			if ( '' === $cursor ) {
				return;
			}
		}
	}

	/**
	 * Imports one person's star, unless it is already here.
	 *
	 * @param int    $post_id   Post that was starred.
	 * @param string $commit_id Its commit on dev-null.sh.
	 * @param mixed  $actor     Who starred it.
	 * @param int    $time      When, as Unix time.
	 * @return bool Whether a comment was added.
	 */
	private static function import_star( $post_id, $commit_id, $actor, $time ) {
		if ( ! is_array( $actor ) ) {
			return false;
		}

		$who = '' !== self::text( $actor, 'id' ) ? self::text( $actor, 'id' ) : self::text( $actor, 'handle' );

		if ( '' === $who ) {
			return false;
		}

		// A star has no ID of its own: one person can star a commit once.
		$id = 'star:' . $commit_id . ':' . $who;

		if ( self::find_comment( $id ) ) {
			return false;
		}

		return (bool) self::insert(
			array(
				'post_id' => $post_id,
				'parent'  => 0,
				'type'    => self::STAR_TYPE,
				'id'      => $id,
				'url'     => '',
				'time'    => $time,
				'content' => __( 'Starred this post on dev-null.sh.', 'wp-dev-null-sh' ),
			),
			$actor
		);
	}

	/**
	 * Stores a comment.
	 *
	 * Replies and quotes go through the same moderation as a comment left on
	 * the site: the Discussion settings, the disallowed words and whatever
	 * spam plugin is listening. Stars carry no text of their own, so they
	 * are approved as they come.
	 *
	 * @param array $reaction `post_id`, `parent`, `type`, `id`, `url`, `time` and `content`.
	 * @param array $author   The dev-null.sh account it came from.
	 * @return int The comment's ID, or 0 when it wasn't stored.
	 */
	private static function insert( $reaction, $author ) {
		$handle = sanitize_text_field( self::text( $author, 'handle' ) );
		$name   = sanitize_text_field( self::text( $author, 'name' ) );

		if ( '' === $handle ) {
			return 0;
		}

		$profile = self::text( $author, 'html_url' );

		if ( '' === $profile ) {
			$profile = API::BASE_URL . ( 'organization' === self::text( $author, 'type' ) ? '/organizations/' : '/@' ) . rawurlencode( $handle );
		}

		$gmt = gmdate( 'Y-m-d H:i:s', $reaction['time'] ? $reaction['time'] : time() );

		// Stored HTML-encoded, as WordPress stores every comment author.
		$name    = esc_html( '' !== $name ? $name : '@' . $handle );
		$content = $reaction['content'];

		// A comments table older than utf8mb4 can't hold emoji, and would store "?" in their place.
		if ( 'utf8mb4' !== $GLOBALS['wpdb']->get_col_charset( $GLOBALS['wpdb']->comments, 'comment_content' ) ) {
			$name    = wp_encode_emoji( $name );
			$content = wp_encode_emoji( $content );
		}

		$data = wp_slash(
			array(
				'comment_post_ID'      => $reaction['post_id'],
				'comment_parent'       => $reaction['parent'],
				'comment_author'       => $name,
				'comment_author_email' => '',
				'comment_author_url'   => esc_url_raw( $profile ),
				'comment_author_IP'    => '',
				'comment_content'      => $content,
				'comment_date'         => get_date_from_gmt( $gmt ),
				'comment_date_gmt'     => $gmt,
				'comment_type'         => $reaction['type'],
				'comment_agent'        => 'WP dev-null.sh/' . WP_DEV_NULL_SH_VERSION,
				'user_id'              => 0,
				'comment_meta'         => array(
					self::META_PROTOCOL   => self::PROTOCOL,
					self::META_SOURCE_ID  => $reaction['id'],
					self::META_SOURCE_URL => esc_url_raw( $reaction['url'] ),
					self::META_AVATAR     => esc_url_raw( self::text( $author, 'avatar_url' ) ),
				),
			)
		);

		$approved = 1;

		if ( self::STAR_TYPE !== $reaction['type'] ) {
			// The flood check is about one visitor posting too fast, which a batch of imports isn't.
			add_filter( 'wp_is_comment_flood', '__return_false', 99 );
			$approved = wp_allow_comment( $data, true );
			remove_filter( 'wp_is_comment_flood', '__return_false', 99 );

			if ( is_wp_error( $approved ) ) {
				return 0;
			}
		}

		$data['comment_approved'] = $approved;

		return (int) wp_insert_comment( $data );
	}

	/**
	 * The published post a commit was made from.
	 *
	 * @param string $commit_id Commit ID.
	 * @return int Post ID, or 0.
	 */
	private static function find_post( $commit_id ) {
		if ( ! isset( self::$posts[ $commit_id ] ) ) {
			$found = get_posts(
				array(
					'post_type'        => 'any',
					'post_status'      => 'publish',
					'meta_key'         => Syndicator::META_COMMIT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'       => $commit_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'fields'           => 'ids',
					'numberposts'      => 1,
					'suppress_filters' => true,
				)
			);

			self::$posts[ $commit_id ] = $found ? (int) $found[0] : 0;
		}

		return self::$posts[ $commit_id ];
	}

	/**
	 * The comment imported for a reply, quote or star, whatever became of it:
	 * one that was marked as spam or trashed is not imported again.
	 *
	 * @param string $source_id The commit's ID, or a star's key.
	 * @return int Comment ID, or 0.
	 */
	private static function find_comment( $source_id ) {
		$found = get_comments(
			array(
				'status'     => array( 'hold', 'approve', 'spam', 'trash' ),
				'fields'     => 'ids',
				'number'     => 1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query' => array(
					array(
						'key'   => self::META_SOURCE_ID,
						'value' => $source_id,
					),
					array(
						'key'   => self::META_PROTOCOL,
						'value' => self::PROTOCOL,
					),
				),
			)
		);

		return $found ? (int) $found[0] : 0;
	}

	/**
	 * The entries of a page of results.
	 *
	 * @param array $response Decoded response.
	 * @return array[]
	 */
	private static function items( $response ) {
		$items = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();

		return array_filter( $items, 'is_array' );
	}

	/**
	 * The cursor for the page after this one, or an empty string.
	 *
	 * @param array $response Decoded response.
	 * @return string
	 */
	private static function next_cursor( $response ) {
		return isset( $response['meta']['next_cursor'] ) && is_string( $response['meta']['next_cursor'] ) ? $response['meta']['next_cursor'] : '';
	}

	/**
	 * A string field of a decoded object, or an empty string.
	 *
	 * @param array  $data Decoded object.
	 * @param string $key  Field name.
	 * @return string
	 */
	private static function text( $data, $key ) {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

	/**
	 * When a notification or commit was created, as Unix time, or 0.
	 *
	 * @param array $data Decoded object.
	 * @return int
	 */
	private static function time( $data ) {
		return (int) strtotime( self::text( $data, 'created_at' ) );
	}

	/**
	 * Lets stars have avatars, which WordPress only gives to plain comments.
	 *
	 * @param string[] $types Comment types.
	 * @return string[]
	 */
	public static function avatar_comment_types( $types ) {
		$types[] = self::STAR_TYPE;

		return array_values( array_unique( $types ) );
	}

	/**
	 * Shows an imported comment's dev-null.sh avatar instead of a Gravatar.
	 *
	 * @param array $args        Avatar arguments.
	 * @param mixed $id_or_email What the avatar is for.
	 * @return array
	 */
	public static function avatar_data( $args, $id_or_email ) {
		if ( ! $id_or_email instanceof WP_Comment ) {
			return $args;
		}

		$url = get_comment_meta( (int) $id_or_email->comment_ID, self::META_AVATAR, true );

		if ( $url ) {
			$args['url']          = $url;
			$args['found_avatar'] = true;
		}

		return $args;
	}

	/**
	 * Keeps stars out of the comment list under a post.
	 *
	 * @param WP_Comment_Query $query Comment query.
	 */
	public static function exclude_stars_from_comments( $query ) {
		if ( ! $query instanceof WP_Comment_Query || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! is_singular() ) {
			return;
		}

		if ( ! empty( $query->query_vars['type'] ) || ! empty( $query->query_vars['type__in'] ) ) {
			return;
		}

		$query->query_vars['type__not_in'] = array_unique( array_merge( array_filter( (array) $query->query_vars['type__not_in'] ), array( self::STAR_TYPE ) ) );
	}

	/**
	 * Keeps stars out of a post's comment count.
	 *
	 * @param int|null $new_count Count another plugin worked out, or null.
	 * @param int      $old_count Previous count.
	 * @param int      $post_id   Post ID.
	 * @return int
	 */
	public static function exclude_stars_from_count( $new_count, $old_count, $post_id ) {
		if ( null !== $new_count ) {
			return $new_count;
		}

		return (int) get_comments(
			array(
				'post_id'      => $post_id,
				'status'       => 'approve',
				'type__not_in' => array( self::STAR_TYPE ),
				'count'        => true,
			)
		);
	}

	/**
	 * Adds the post's stars under its content: how many, and who.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function append_stars( $content ) {
		$post = get_post();

		if ( ! $post || ! is_singular() || ! in_the_loop() || ! is_main_query() || ! get_post_meta( $post->ID, Syndicator::META_COMMIT_ID, true ) ) {
			return $content;
		}

		/**
		 * Filters whether a post's dev-null.sh stars are shown under it.
		 *
		 * @param bool     $show Whether to show them.
		 * @param \WP_Post $post The post.
		 */
		if ( ! apply_filters( 'wp_dev_null_sh_show_stars', true, $post ) ) {
			return $content;
		}

		$stars = get_comments(
			array(
				'post_id'    => $post->ID,
				'type'       => self::STAR_TYPE,
				'status'     => 'approve',
				'meta_key'   => self::META_PROTOCOL, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => self::PROTOCOL, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'    => 'comment_date_gmt',
				'order'      => 'ASC',
			)
		);

		if ( ! $stars ) {
			return $content;
		}

		$count = count( $stars );
		/* translators: %s: number of stars. */
		$label = sprintf( _n( '%s star on dev-null.sh', '%s stars on dev-null.sh', $count, 'wp-dev-null-sh' ), number_format_i18n( $count ) );
		$url   = (string) get_post_meta( $post->ID, Syndicator::META_URL, true );
		$faces = '';

		foreach ( $stars as $star ) {
			$faces .= '<a href="' . esc_url( $star->comment_author_url ) . '" title="' . esc_attr( $star->comment_author ) . '" rel="nofollow ugc">'
				. get_avatar( $star, 32, '', $star->comment_author )
				. '</a> ';
		}

		return $content
			. '<div class="wp-dev-null-sh-stars"><p>'
			. ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) )
			. '</p><p>' . trim( $faces ) . '</p></div>';
	}
}
