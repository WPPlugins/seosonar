<?php
/**
 * A confirmation step before a destructive action runs. When the password lock
 * is on, the person re-enters the lock password; when it is off, they type a
 * fixed word. Either way the proof is checked on the server, in the handler,
 * never only in the browser.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The guard for destructive actions. A caller renders field() in its form and
 * runs the action only when passed() is true, after its own nonce check.
 */
final class Guard {

	/** The word to type for each action when there is no lock. */
	const WORDS = array(
		'import_replace' => 'REPLACE',
		'bulk_noindex'   => 'NOINDEX',
	);

	/**
	 * Whether the password lock is set up and on (asked of the lock module).
	 *
	 * @return bool
	 */
	public static function lock_on(): bool {
		return (bool) apply_filters( 'seosonar_lock_active', false );
	}

	/**
	 * The word to type for an action when there is no lock.
	 *
	 * @param string $action Action key.
	 * @return string
	 */
	public static function word( string $action ): string {
		return isset( self::WORDS[ $action ] ) ? self::WORDS[ $action ] : 'CONFIRM';
	}

	/**
	 * Whether the posted proof clears the guard for this action.
	 *
	 * The proof is read here, so the nonce of the form that carries it is verified here too (1.11.8),
	 * whatever the caller already did: no proof is read from a request this function did not check itself.
	 *
	 * @param string $action       Action key.
	 * @param string $nonce_action Nonce action of the form or request that carries the proof.
	 * @param string $nonce_field  Name of the field that holds that nonce.
	 * @return bool
	 */
	public static function passed( string $action, string $nonce_action, string $nonce_field = '_wpnonce' ): bool {
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) {
			return false;
		}
		if ( self::lock_on() ) {
			// A password is validated, not cleaned: see Input::secret(). It is only compared with a hash.
			$pass = \SEOsonar\Input::secret( 'seosonar_confirm_pass', $nonce_action, $nonce_field );
			return '' !== $pass && (bool) apply_filters( 'seosonar_lock_password_ok', false, $pass );
		}
		$typed = isset( $_POST['seosonar_confirm_word'] ) && is_string( $_POST['seosonar_confirm_word'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['seosonar_confirm_word'] ) ) ) ) : '';
		return '' !== $typed && hash_equals( self::word( $action ), $typed );
	}

	/**
	 * Whether the request carries a proof at all, right or wrong: only whether one was sent is looked at.
	 *
	 * @param string $nonce_action Nonce action of the form or request.
	 * @param string $nonce_field  Name of the field that holds that nonce.
	 * @return bool
	 */
	public static function tried( string $nonce_action, string $nonce_field = '_wpnonce' ): bool {
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) {
			return false;
		}
		return ! empty( $_POST['seosonar_confirm_word'] ) || ! empty( $_POST['seosonar_confirm_pass'] );
	}

	/**
	 * Prints the confirmation input for a form.
	 *
	 * @param string $action Action key.
	 */
	public static function field( string $action ): void {
		if ( self::lock_on() ) {
			echo '<span class="nx-confirm"><label>' . esc_html__( 'Enter your SEOsonar password to confirm', 'seosonar' ) . ' <input type="password" name="seosonar_confirm_pass" autocomplete="off" /></label></span>';
			return;
		}
		echo '<span class="nx-confirm"><label>' . esc_html(
			sprintf(
				/* translators: %s: a word to type, such as REPLACE. */
				__( 'Type %s to confirm', 'seosonar' ),
				self::word( $action )
			)
		) . ' <input type="text" name="seosonar_confirm_word" autocomplete="off" /></label></span>';
	}
}
