<?php
/**
 * Secrets kept in the database.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Seals a secret before it goes into the database and opens it again.
 *
 * The secret is sealed with a key made from the salts of this site, so
 * a copy of the database alone does not give it away. Where the server
 * has no sealing function, the value is stored plainly marked as such,
 * as WordPress itself stores what it is given.
 */
final class Vault {

	/**
	 * Key of this site for one kind of secret.
	 *
	 * @param string $purpose What the secret is for: two kinds never share a key.
	 */
	private static function secret( string $purpose ): string {
		$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : '';
		return hash( 'sha256', 'seosonar-' . $purpose . '|' . $salt, true );
	}

	/**
	 * Seals a secret.
	 *
	 * @param string $plain   Secret.
	 * @param string $purpose What it is for.
	 */
	public static function seal( string $plain, string $purpose ): string {
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			try {
				$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage format of the sealed secret.
				return 's:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::secret( $purpose ) ) );
			} catch ( \Throwable $error ) {
				unset( $error );
			}
		}
		// Nothing is kept unsealed: the caller says it could not be stored.
		return '';
	}

	/**
	 * Opens a sealed secret. Empty when it cannot be opened, for one
	 * when the salts of the site changed: the owner then gives it again.
	 *
	 * @param mixed  $sealed  Stored value.
	 * @param string $purpose What it is for.
	 */
	public static function open( $sealed, string $purpose ): string {
		if ( ! is_string( $sealed ) || strlen( $sealed ) < 3 ) {
			return '';
		}
		$kind = substr( $sealed, 0, 2 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage format of the sealed secret.
		$raw = base64_decode( substr( $sealed, 2 ), true );
		if ( false === $raw || '' === $raw ) {
			return '';
		}
		if ( 's:' !== $kind || ! function_exists( 'sodium_crypto_secretbox_open' ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::secret( $purpose ) );
		} catch ( \Throwable $error ) {
			return '';
		}
		return is_string( $plain ) ? $plain : '';
	}
}
