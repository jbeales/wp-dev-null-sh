<?php
/**
 * Picks the images of a WordPress post to attach to its dev-null.sh commit.
 *
 * @package WP_Dev_Null_SH
 */

namespace WP_Dev_Null_SH;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Finds a post's images and the files to upload for them.
 *
 * The featured image comes first, then the images in the post's body in
 * the order they appear, up to the number dev-null.sh allows on a commit.
 */
class Images {

	/**
	 * The most images dev-null.sh allows on a commit.
	 */
	const MAX_IMAGES = 3;

	/**
	 * The image types dev-null.sh accepts.
	 */
	const MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * The widest or tallest image dev-null.sh accepts, in pixels.
	 */
	const MAX_DIMENSION = 6000;

	/**
	 * The largest file this plugin uploads, in bytes. dev-null.sh allows
	 * 10 MB, but the whole request is built in memory, so a larger original
	 * is swapped for one of the smaller sizes WordPress made of it.
	 */
	const MAX_BYTES = 5 * MB_IN_BYTES;

	/**
	 * The longest image description dev-null.sh accepts, in characters.
	 */
	const MAX_DESCRIPTION_LENGTH = 1000;

	/**
	 * Smaller sizes to fall back to, best first, when the original is too big.
	 */
	const FALLBACK_SIZES = array( '2048x2048', '1536x1536', 'large', 'medium_large' );

	/**
	 * The images to attach to a post's commit.
	 *
	 * @param WP_Post $post Post.
	 * @return array[] Each with the file's `path`, its `mime` type, a `name`
	 *                 for the upload, and its `description` (alt text, or null).
	 */
	public static function for_post( WP_Post $post ) {
		static $cache = array();

		$key = $post->ID . ':' . $post->post_modified_gmt;

		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		/**
		 * Filters the attachments considered for a post's commit, in order.
		 * Return an empty array to send the post without images.
		 *
		 * @param int[]   $attachment_ids Attachment IDs, featured image first.
		 * @param WP_Post $post           The post being syndicated.
		 */
		$attachment_ids = apply_filters( 'wp_dev_null_sh_image_ids', self::attachment_ids( $post ), $post );
		$images         = array();

		foreach ( array_unique( array_map( 'absint', (array) $attachment_ids ) ) as $attachment_id ) {
			if ( count( $images ) >= self::MAX_IMAGES ) {
				break;
			}

			$image = self::uploadable( $attachment_id );

			if ( null !== $image ) {
				$images[] = $image;
			}
		}

		$cache[ $key ] = $images;

		return $images;
	}

	/**
	 * The post's featured image, then the media library images in its
	 * rendered body, which WordPress marks with a "wp-image-<ID>" class.
	 *
	 * @param WP_Post $post Post.
	 * @return int[]
	 */
	private static function attachment_ids( WP_Post $post ) {
		$ids = array();

		if ( has_post_thumbnail( $post ) ) {
			$ids[] = (int) get_post_thumbnail_id( $post );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
		$html = apply_filters( 'the_content', $post->post_content );

		if ( preg_match_all( '/<img\b[^>]*\bclass=["\'][^"\']*\bwp-image-(\d+)\b/i', (string) $html, $matches ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $matches[1] ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * The file to upload for an attachment, or null when it has none
	 * dev-null.sh would accept: not an image of a type it takes, not stored
	 * on this server, or too big in every size.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|null
	 */
	private static function uploadable( $attachment_id ) {
		$mime = get_post_mime_type( $attachment_id );

		if ( ! in_array( $mime, self::MIME_TYPES, true ) ) {
			return null;
		}

		$candidates = array( get_attached_file( $attachment_id ) );
		$upload_dir = wp_get_upload_dir();

		foreach ( self::FALLBACK_SIZES as $size ) {
			$intermediate = image_get_intermediate_size( $attachment_id, $size );

			if ( is_array( $intermediate ) && ! empty( $intermediate['path'] ) ) {
				$candidates[] = trailingslashit( $upload_dir['basedir'] ) . $intermediate['path'];
			}
		}

		foreach ( array_unique( array_filter( $candidates ) ) as $path ) {
			if ( ! self::fits( $path ) ) {
				continue;
			}

			$alt = trim( wp_strip_all_tags( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) );

			return array(
				'path'        => $path,
				'mime'        => $mime,
				'name'        => wp_basename( $path ),
				'description' => '' === $alt ? null : mb_substr( $alt, 0, self::MAX_DESCRIPTION_LENGTH ),
			);
		}

		return null;
	}

	/**
	 * Whether a file exists and is within the size limits.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	private static function fits( $path ) {
		if ( ! is_readable( $path ) || filesize( $path ) > self::MAX_BYTES ) {
			return false;
		}

		$size = wp_getimagesize( $path );

		return is_array( $size ) && $size[0] > 0 && $size[1] > 0 && $size[0] <= self::MAX_DIMENSION && $size[1] <= self::MAX_DIMENSION;
	}
}
