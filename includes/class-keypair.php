<?php
/**
 * The Ed25519 SSH key this site signs dev-null.sh API requests with.
 *
 * @package WP_Dev_Null_SH
 */

namespace WP_Dev_Null_SH;

defined( 'ABSPATH' ) || exit;

/**
 * Generates, stores and signs with the site's SSH key.
 *
 * There are no API tokens on dev-null.sh: each request carries an SSHSIG signature
 * (the format `ssh-keygen -Y sign` produces) made with a key the account
 * owner approved as a device.
 *
 * @see https://github.com/openssh/openssh-portable/blob/master/PROTOCOL.sshsig
 */
class Keypair {

	const OPTION = 'wp_dev_null_sh_keypair';

	const KEY_TYPE = 'ssh-ed25519';

	/**
	 * The secret key, or null when there is none or it can't be decrypted
	 * (for example after the site's salts were changed).
	 *
	 * @return string|null 64 raw bytes.
	 */
	public static function secret_key() {
		$stored = get_option( self::OPTION );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary key material.
		$raw = base64_decode( $stored, true );

		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$secret = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::storage_key() );

		if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			return null;
		}

		return $secret;
	}

	/**
	 * The secret key, generating and storing a new one when there is none.
	 *
	 * @return string 64 raw bytes.
	 */
	public static function ensure() {
		$secret = self::secret_key();

		if ( null !== $secret ) {
			return $secret;
		}

		$secret = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary key material.
		$stored = base64_encode( $nonce . sodium_crypto_secretbox( $secret, $nonce, self::storage_key() ) );

		delete_option( self::OPTION );
		add_option( self::OPTION, $stored, '', false );

		return $secret;
	}

	/**
	 * Forgets the key.
	 */
	public static function delete() {
		delete_option( self::OPTION );
	}

	/**
	 * The key's fingerprint as OpenSSH prints it: "SHA256:<base64>".
	 *
	 * @param string $secret Secret key.
	 * @return string
	 */
	public static function fingerprint( $secret ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Fingerprint format.
		return 'SHA256:' . rtrim( base64_encode( hash( 'sha256', self::public_blob( $secret ), true ) ), '=' );
	}

	/**
	 * Signs a message, returning the SSHSIG as base64 on a single line.
	 *
	 * @param string $message      The message to sign.
	 * @param string $sshsig_scope The SSHSIG namespace the signature is for.
	 * @param string $secret       Secret key.
	 * @return string
	 */
	public static function sign( $message, $sshsig_scope, $secret ) {
		$hash_algorithm = 'sha512';

		$signed_data = 'SSHSIG'
			. self::ssh_string( $sshsig_scope )
			. self::ssh_string( '' )
			. self::ssh_string( $hash_algorithm )
			. self::ssh_string( hash( $hash_algorithm, $message, true ) );

		$signature = self::ssh_string( self::KEY_TYPE )
			. self::ssh_string( sodium_crypto_sign_detached( $signed_data, $secret ) );

		$blob = 'SSHSIG'
			. pack( 'N', 1 )
			. self::ssh_string( self::public_blob( $secret ) )
			. self::ssh_string( $sshsig_scope )
			. self::ssh_string( '' )
			. self::ssh_string( $hash_algorithm )
			. self::ssh_string( $signature );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Signature format.
		return base64_encode( $blob );
	}

	/**
	 * The public key in SSH wire format.
	 *
	 * @param string $secret Secret key.
	 * @return string
	 */
	public static function public_blob( $secret ) {
		return self::ssh_string( self::KEY_TYPE )
			. self::ssh_string( sodium_crypto_sign_publickey_from_secretkey( $secret ) );
	}

	/**
	 * A length-prefixed string, as the SSH wire format encodes them.
	 *
	 * @param string $value Bytes.
	 * @return string
	 */
	private static function ssh_string( $value ) {
		return pack( 'N', strlen( $value ) ) . $value;
	}

	/**
	 * The key the secret key is encrypted with in the database, derived from
	 * the site's salts so a database dump alone doesn't hold a usable key.
	 *
	 * @return string
	 */
	private static function storage_key() {
		return sodium_crypto_generichash( 'wp-dev-null-sh' . wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
