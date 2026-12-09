<?php
/**
 * Client for the dev-null.sh v1 API.
 *
 * @package WP_Dev_Null_SH
 */

namespace WP_Dev_Null_SH;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Signs and sends requests to dev-null.sh.
 *
 * @see https://egpl.dev/dev-null-tui/openapi/#v1
 */
class API {

	const BASE_URL = 'https://dev-null.sh';

	const API_PATH = '/api/v1';

	/**
	 * The SSHSIG namespace API requests are signed under.
	 */
	const SSHSIG_SCOPE = 'devnull-api';

	/**
	 * The SSHSIG namespace requests that carry images are signed under.
	 */
	const SSHSIG_IMAGES_SCOPE = 'devnull-api-images';

	/**
	 * Where dev-null.sh sends the browser after the key is approved. It only
	 * allows its own app scheme or a loopback address, so nothing answers
	 * there: the site owner copies the address into the settings page.
	 */
	const REDIRECT_URI = 'http://127.0.0.1:47591/wp-dev-null-sh';

	/**
	 * The page on dev-null.sh where the account owner approves this site's key.
	 *
	 * @param string $secret         Secret key.
	 * @param string $code_challenge PKCE challenge.
	 * @param string $state          Opaque value echoed back in the redirect.
	 * @return string
	 */
	public static function authorize_url( $secret, $code_challenge, $state ) {
		$site_name   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$device_name = '' !== trim( $site_name ) ? $site_name : (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$query = array(
			'fingerprint'           => Keypair::fingerprint( $secret ),
			'device_name'           => mb_substr( $device_name, 0, 100 ),
			'app_name'              => 'WP dev-null.sh',
			'app_id'                => 'wordpress:wp-dev-null-sh',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'state'                 => $state,
			'redirect_uri'          => self::REDIRECT_URI,
		);

		return self::BASE_URL . '/mobile/authorize?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Redeems the code dev-null.sh handed out, which approves this site's key.
	 *
	 * @param string $code          One-time code from the redirect.
	 * @param string $code_verifier PKCE verifier the challenge was made from.
	 * @return array|WP_Error The account the key now signs in as.
	 */
	public static function create_device( $code, $code_verifier ) {
		return self::request(
			'POST',
			'/devices',
			array(
				'code'          => $code,
				'code_verifier' => $code_verifier,
			)
		);
	}

	/**
	 * The account this site's key signs in as.
	 *
	 * @return array|WP_Error
	 */
	public static function me() {
		return self::request( 'GET', '/me' );
	}

	/**
	 * Posts a commit (what dev-null.sh calls a post).
	 *
	 * @param string  $body   Text of the commit. May be empty when it has images.
	 * @param array[] $images Images to attach, as Images::for_post() returns them.
	 * @return array|WP_Error
	 */
	public static function create_commit( $body, $images = array() ) {
		if ( ! $images ) {
			return self::request( 'POST', '/commits', array( 'body' => $body ) );
		}

		return self::request(
			'POST',
			'/commits',
			array(
				'body'               => $body,
				'image_descriptions' => array_column( $images, 'description' ),
			),
			$images
		);
	}

	/**
	 * Deletes a commit this account made.
	 *
	 * @param string $commit_id The commit's ID.
	 * @return array|WP_Error
	 */
	public static function delete_commit( $commit_id ) {
		return self::request( 'DELETE', '/commits/' . rawurlencode( $commit_id ) );
	}

	/**
	 * A page of the account's notifications about replies, quotes and stars,
	 * newest first.
	 *
	 * @param string $cursor Cursor from the page before, or empty for the first.
	 * @return array|WP_Error
	 */
	public static function notifications( $cursor = '' ) {
		return self::request( 'GET', '/notifications?' . self::notifications_query( $cursor ) );
	}

	/**
	 * A page of the notifications that one notification stands for, when it
	 * reports several events at once, like a handful of stars.
	 *
	 * @param string $notification_id The notification's ID.
	 * @param string $cursor          Cursor from the page before, or empty for the first.
	 * @return array|WP_Error
	 */
	public static function notification_group( $notification_id, $cursor = '' ) {
		return self::request( 'GET', '/notifications/' . rawurlencode( $notification_id ) . '/group?' . self::notifications_query( $cursor ) );
	}

	/**
	 * Query string for the notification endpoints.
	 *
	 * @param string $cursor Cursor, or empty.
	 * @return string
	 */
	private static function notifications_query( $cursor ) {
		return ( '' !== $cursor ? 'cursor=' . rawurlencode( $cursor ) . '&' : '' ) . 'type=' . rawurlencode( 'replies,quotes,stars' );
	}

	/**
	 * Revokes this site's key on dev-null.sh, best effort.
	 */
	public static function revoke_device() {
		$secret = Keypair::secret_key();

		if ( null === $secret ) {
			return;
		}

		$devices = self::request( 'GET', '/me/devices' );

		if ( is_wp_error( $devices ) || ! isset( $devices['data'] ) || ! is_array( $devices['data'] ) ) {
			return;
		}

		$fingerprint = Keypair::fingerprint( $secret );

		foreach ( $devices['data'] as $device ) {
			if ( isset( $device['id'], $device['fingerprint'] ) && $device['fingerprint'] === $fingerprint ) {
				self::request( 'DELETE', '/me/devices/' . rawurlencode( $device['id'] ) );
				return;
			}
		}
	}

	/**
	 * Sends a signed request.
	 *
	 * The signed message is "<unix timestamp>\n<nonce>\n<METHOD>\n<path and query>\n<body>".
	 *
	 * A request with images is sent as multipart instead of JSON: the JSON
	 * body goes in a "payload" file part and the images in "images[]". Its
	 * signed message has one more line before the body, the comma-separated
	 * SHA-256 of each image in the order attached, and it is signed under
	 * its own namespace.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path below /api/v1, with any query string.
	 * @param array|null $data   JSON body, if any.
	 * @param array[]    $images Images to attach, each with `path`, `mime` and `name`.
	 * @return array|WP_Error Decoded response. On failure the error code is the
	 *                        API's own (like "device_not_approved") when it
	 *                        gave one, and the error data holds the HTTP status.
	 */
	public static function request( $method, $path, $data = null, $images = array() ) {
		$secret = Keypair::secret_key();

		if ( null === $secret ) {
			return new WP_Error( 'not_connected', __( 'This site is not connected to dev-null.sh.', 'wp-dev-null-sh' ) );
		}

		$uri       = self::API_PATH . $path;
		$body      = null === $data ? '' : wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$timestamp = (string) time();
		$nonce     = bin2hex( random_bytes( 16 ) );
		$signed    = array( $timestamp, $nonce, $method, $uri );
		$scope     = self::SSHSIG_SCOPE;

		$headers = array(
			'Accept'              => 'application/json',
			'X-Devnull-Timestamp' => $timestamp,
			'X-Devnull-Nonce'     => $nonce,
		);

		if ( $images ) {
			$boundary = 'wp-dev-null-sh-' . bin2hex( random_bytes( 16 ) );
			$hashes   = array();
			$parts    = self::multipart_part( $boundary, 'payload', 'payload.json', 'application/json', $body );

			foreach ( $images as $image ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
				$contents = file_get_contents( $image['path'] );

				if ( false === $contents ) {
					return new WP_Error( 'unreadable_image', __( 'An image could not be read from disk.', 'wp-dev-null-sh' ), array( 'status' => 422 ) );
				}

				$hashes[] = hash( 'sha256', $contents );
				$parts   .= self::multipart_part( $boundary, 'images[]', $image['name'], $image['mime'], $contents );
				unset( $contents );
			}

			$signed[] = implode( ',', $hashes );
			$signed[] = $body;
			$scope    = self::SSHSIG_IMAGES_SCOPE;
			$body     = $parts . '--' . $boundary . "--\r\n";

			$headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
		} else {
			$signed[] = $body;

			if ( null !== $data ) {
				$headers['Content-Type'] = 'application/json';
			}
		}

		$headers['X-SSH-Signature'] = Keypair::sign( implode( "\n", $signed ), $scope, $secret );

		$response = wp_remote_request(
			self::BASE_URL . $uri,
			array(
				'method'  => $method,
				'headers' => $headers,
				'body'    => '' === $body ? null : $body,
				'timeout' => $images ? 60 : 20,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status >= 200 && $status < 300 ) {
			return is_array( $decoded ) ? $decoded : array();
		}

		$code    = is_array( $decoded ) && ! empty( $decoded['code'] ) && is_string( $decoded['code'] ) ? $decoded['code'] : 'http_' . $status;
		$message = is_array( $decoded ) && ! empty( $decoded['message'] ) && is_string( $decoded['message'] )
			? $decoded['message']
			/* translators: %d: HTTP status code. */
			: sprintf( __( 'dev-null.sh answered with HTTP %d.', 'wp-dev-null-sh' ), $status );

		if ( is_array( $decoded ) && ! empty( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
			$first = reset( $decoded['errors'] );

			if ( is_array( $first ) && isset( $first[0] ) && is_string( $first[0] ) ) {
				$message = $first[0];
			}
		}

		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * One file part of a multipart/form-data body.
	 *
	 * @param string $boundary Boundary of the body.
	 * @param string $field    Field name.
	 * @param string $filename File name.
	 * @param string $mime     Content type.
	 * @param string $contents File contents.
	 * @return string
	 */
	private static function multipart_part( $boundary, $field, $filename, $mime, $contents ) {
		$filename = str_replace( array( '"', "\r", "\n", '\\' ), '_', $filename );

		return '--' . $boundary . "\r\n"
			. 'Content-Disposition: form-data; name="' . $field . '"; filename="' . $filename . '"' . "\r\n"
			. 'Content-Type: ' . $mime . "\r\n\r\n"
			. $contents . "\r\n";
	}
}
