<?php
/**
 * Turns a WordPress post into the text of a dev-null.sh commit.
 *
 * @package WP_Dev_Null_SH
 */

namespace WP_Dev_Null_SH;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Composes commit text the way the ATmosphere plugin composes Bluesky posts,
 * against dev-null.sh's limits instead of Bluesky's:
 *
 * - A short-form post (no title, a post type without titles, or a post
 *   format such as aside or status) whose whole body fits is sent as it is.
 *   One that doesn't fit is still sent as its body, truncated, when it has
 *   images to show beside it.
 * - Everything else is sent as title + excerpt + permalink, with the title
 *   and excerpt truncated at a word boundary if the three don't fit.
 */
class Composer {

	/**
	 * The longest body dev-null.sh accepts, in characters.
	 *
	 * The API schema allows 40,000 raw characters, but the server then
	 * rejects any body that counts more than 4,000 (Commit::MAX_BODY_LENGTH),
	 * with each link counted as at most LINK_LENGTH characters.
	 */
	const MAX_LENGTH = 4000;

	/**
	 * The most a link counts towards the limit, however long it is.
	 */
	const LINK_LENGTH = 23;

	/**
	 * Words of the body used as the excerpt when the post has none.
	 */
	const EXCERPT_WORDS = 30;

	/**
	 * The text to post for a WordPress post.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function compose( WP_Post $post ) {
		$text = self::is_short_form( $post )
			? self::truncate( self::plain_content( $post ), self::MAX_LENGTH )
			: self::long_form_text( $post );

		// A commit needs text unless it has images, which can stand alone.
		if ( '' === $text && ! Images::for_post( $post ) ) {
			$text = (string) get_permalink( $post );
		}

		/**
		 * Filters the text sent to dev-null.sh for a post.
		 *
		 * @param string  $text Text of the commit.
		 * @param WP_Post $post The post being syndicated.
		 */
		return (string) apply_filters( 'wp_dev_null_sh_commit_text', $text, $post );
	}

	/**
	 * Whether the post is sent as its own body, without title or permalink.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function is_short_form( WP_Post $post ) {
		$titled = post_type_supports( $post->post_type, 'title' ) && '' !== trim( $post->post_title ) && ! get_post_format( $post );

		// As in ATmosphere, an untitled post too long to fit is sent as title + excerpt + permalink instead,
		// unless it has images, which are kept with its own (truncated) text.
		$short = ! $titled && ( mb_strlen( self::plain_content( $post ) ) <= self::MAX_LENGTH || Images::for_post( $post ) );

		/**
		 * Filters whether a post is sent as its own body (short-form) rather
		 * than as title + excerpt + permalink.
		 *
		 * @param bool    $short Whether the post is short-form.
		 * @param WP_Post $post  The post being syndicated.
		 */
		return (bool) apply_filters( 'wp_dev_null_sh_is_short_form', $short, $post );
	}

	/**
	 * Title + excerpt + permalink, within the limit.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function long_form_text( WP_Post $post ) {
		$title     = self::plain_text( get_the_title( $post ) );
		$excerpt   = self::excerpt( $post );
		$permalink = (string) get_permalink( $post );

		$prose = implode( "\n\n", array_filter( array( $title, $excerpt ), 'strlen' ) );

		if ( '' === $prose ) {
			return $permalink;
		}

		// The permalink, as dev-null.sh counts it, plus the blank line before it.
		$reserved  = min( mb_strlen( $permalink ), self::LINK_LENGTH ) + 2;
		$available = self::MAX_LENGTH - $reserved;

		if ( mb_strlen( $prose ) <= $available ) {
			return $prose . "\n\n" . $permalink;
		}

		return self::truncate( $prose, $available ) . "\n\n" . $permalink;
	}

	/**
	 * The post's own excerpt, or the first words of its body.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function excerpt( WP_Post $post ) {
		if ( '' !== trim( $post->post_excerpt ) ) {
			return self::plain_text( $post->post_excerpt );
		}

		return wp_trim_words( self::plain_content( $post ), self::EXCERPT_WORDS, '...' );
	}

	/**
	 * The post's rendered body as plain text, paragraphs kept apart.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function plain_content( WP_Post $post ) {
		static $cache = array();

		$key = $post->ID . ':' . $post->post_modified_gmt;

		if ( ! isset( $cache[ $key ] ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
			$cache[ $key ] = self::plain_text( apply_filters( 'the_content', $post->post_content ) );
		}

		return $cache[ $key ];
	}

	/**
	 * Strips HTML down to text: block elements and line breaks become line
	 * breaks, entities become characters, and runs of whitespace collapse.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function plain_text( $html ) {
		$text = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $html );
		$text = preg_replace( '#<br\s*/?>#i', "\n", $text );
		$text = preg_replace( '#</(p|div|h[1-6]|li|blockquote|pre|figure|figcaption|tr|ul|ol|table)>#i', "\n\n", $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = preg_replace( '/[^\S\n]+/u', ' ', $text );
		$text = preg_replace( '/ ?\n ?/', "\n", $text );
		$text = preg_replace( '/\n{3,}/', "\n\n", $text );

		return trim( (string) $text );
	}

	/**
	 * Cuts text to a number of characters, ending it with a marker when it
	 * was cut. The cut falls back to the last space when that space is in
	 * the final fifth of the allowance, so a word is rarely split and a long
	 * unbroken string doesn't lose most of the text.
	 *
	 * @param string $text   Text.
	 * @param int    $limit  Most characters to return, marker included.
	 * @param string $marker Appended when the text was cut.
	 * @return string
	 */
	public static function truncate( $text, $limit, $marker = '...' ) {
		if ( $limit <= 0 ) {
			return '';
		}

		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}

		if ( $limit <= mb_strlen( $marker ) ) {
			return mb_substr( $text, 0, $limit );
		}

		$cut        = mb_substr( $text, 0, $limit - mb_strlen( $marker ) );
		$last_space = max( (int) mb_strrpos( $cut, ' ' ), (int) mb_strrpos( $cut, "\n" ) );

		if ( $last_space > $limit * 0.8 ) {
			$cut = mb_substr( $cut, 0, $last_space );
		}

		return rtrim( $cut ) . $marker;
	}
}
