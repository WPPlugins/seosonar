<?php
/**
 * The four kinds of typed values that must reach the code exactly as they were typed (1.11.8): a secret
 * (a password, a recovery answer), a piece of code (a regular expression), the keywords people type in
 * Google, and the text of a file served as plain text (robots.txt, ads.txt, humans.txt, security.txt),
 * where "<" and ">" are characters like the others.
 *
 * Every other value of a request is cleaned where it is read, with the WordPress function of its type
 * (sanitize_key(), absint(), wp_strip_all_tags(), wp_kses_post(), esc_url_raw()…). These four cannot be:
 * a cleaning function would change them, and a changed password no longer opens anything, a changed
 * pattern no longer matches what its writer meant, a changed keyword is no longer the search Google
 * reports, a changed file no longer says what its owner wrote. They are validated instead, and they are read in this one file so that every place that reads
 * a value without cleaning it can be seen at a glance.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the values of a request that are validated, not cleaned.
 */
final class Input {

	/** Longest secret taken, in bytes: the limit WordPress itself puts on a password. */
	const MAX_SECRET = 4096;

	/**
	 * A secret typed in a form, exactly as it was typed, or '' when the request carries none that is valid.
	 *
	 * Deliberately NOT passed through sanitize_text_field() or any other cleaning function: those remove
	 * "<…>", "%41", leading and doubled spaces, so a password that holds any of them would be hashed or compared
	 * as another password than the one its owner typed. What is done instead, here:
	 *  - the nonce of the form that carries the secret is verified (whatever the caller already did);
	 *  - the value must be a string, of at most MAX_SECRET bytes, with no NUL byte.
	 * The callers only hash it (wp_hash_password()) or compare it with a hash (wp_check_password()) or with a
	 * known value (hash_equals()). It is never stored as typed, printed, logged, or put in a query.
	 *
	 * @param string $field        Name of the form field.
	 * @param string $nonce_action Nonce action of the form.
	 * @param string $nonce_field  Name of the field that holds the nonce.
	 * @return string
	 */
	public static function secret( string $field, string $nonce_action, string $nonce_field = '_wpnonce' ): string {
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) {
			return '';
		}
		if ( ! isset( $_POST[ $field ] ) || ! is_string( $_POST[ $field ] ) ) {
			return '';
		}
		$secret = wp_unslash( $_POST[ $field ] );
		return strlen( $secret ) <= self::MAX_SECRET && false === strpos( $secret, "\0" ) ? $secret : '';
	}

	/**
	 * A regular expression typed in a form, or '' when the request carries none that is valid.
	 *
	 * Deliberately NOT passed through a cleaning function: wp_strip_all_tags() and sanitize_text_field() read
	 * "(?<name>…)" and "(?<=…)" as HTML tags and remove them, and the second also removes "%20". What is done
	 * instead, here:
	 *  - the nonce of the form is verified (whatever the caller already did);
	 *  - the value must be a string of valid UTF-8, of at most $max bytes;
	 *  - control characters are removed, as they have no place in a pattern typed in one line.
	 * The caller then checks that the pattern compiles before it is kept; it only ever runs in preg_match()
	 * against the address of a request, and it is escaped wherever it is shown.
	 *
	 * @param string $field        Name of the form field.
	 * @param int    $max          Longest pattern taken, in bytes.
	 * @param string $nonce_action Nonce action of the form.
	 * @param string $nonce_field  Name of the field that holds the nonce.
	 * @return string
	 */
	public static function pattern( string $field, int $max, string $nonce_action, string $nonce_field = '_wpnonce' ): string {
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) {
			return '';
		}
		if ( ! isset( $_POST[ $field ] ) || ! is_string( $_POST[ $field ] ) ) {
			return '';
		}
		$pattern = wp_unslash( $_POST[ $field ] );
		if ( strlen( $pattern ) > $max ) {
			return '';
		}
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $pattern ) ) );
	}

	/**
	 * Keywords typed in a box, one per line, as people type them in Google, or '' when the request carries none
	 * that is valid.
	 *
	 * Deliberately NOT passed through wp_strip_all_tags() or sanitize_textarea_field(): a search such as
	 * "<b>bold</b> text" or "a <b" is a keyword like any other, Google reports it with its signs, and a
	 * tag-stripping function would cut it ("text", "a"), so it would no longer be the search it names. What is
	 * done instead, here:
	 *  - the nonce of the form is verified (whatever the caller already did);
	 *  - the value must be a string of valid UTF-8, of at most $max bytes;
	 *  - control characters other than tabs and line breaks become a space, as the cleaner of a keyword makes them.
	 * The caller then cleans each line (one line, small letters, a set length). A keyword is only ever stored
	 * as text through a placeholder, compared with the searches Google reports, and escaped wherever it is shown.
	 *
	 * @param string $field        Name of the form field.
	 * @param int    $max          Longest text taken, in bytes.
	 * @param string $nonce_action Nonce action of the form.
	 * @param string $nonce_field  Name of the field that holds the nonce.
	 * @return string|null Null when the text is longer than $max: refused whole, never cut.
	 */
	public static function keywords( string $field, int $max, string $nonce_action, string $nonce_field = '_wpnonce' ): ?string {
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) {
			return '';
		}
		if ( ! isset( $_POST[ $field ] ) || ! is_string( $_POST[ $field ] ) ) {
			return '';
		}
		$keywords = wp_unslash( $_POST[ $field ] );
		if ( strlen( $keywords ) > $max ) {
			return null;
		}
		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', wp_check_invalid_utf8( $keywords ) );
	}

	/**
	 * The text of a file served as plain text, typed in a box of a settings form, or null when the request
	 * carries none that is valid at that place.
	 *
	 * Deliberately NOT passed through wp_strip_all_tags() or sanitize_textarea_field(): in a text file "<" and ">"
	 * are characters like the others ("Contact: <mailto:me@example.org>" in security.txt, "Dev: Ann <ann@example.org>"
	 * in humans.txt), and a tag-stripping function would delete them with what follows, and take the spaces at the
	 * start of the lines. What is done instead, here:
	 *  - the nonce of the form is verified (whatever the caller already did);
	 *  - the value is taken at one named place of the form ($path), and must be a string of valid UTF-8, of at
	 *    most $max bytes.
	 * The caller then passes it to the cleaner of the file (no control character, plain line ends, a set length).
	 * Such a text is only ever served with "Content-Type: text/plain" and "X-Content-Type-Options: nosniff", and
	 * escaped wherever it is shown on a screen.
	 *
	 * @param string   $root         Name of the form field that holds the settings.
	 * @param string[] $path         Keys from that field down to the text.
	 * @param int      $max          Longest text taken, in bytes.
	 * @param string   $nonce_action Nonce action of the form.
	 * @param string   $nonce_field  Name of the field that holds the nonce.
	 * @return string|null
	 */
	public static function file_text( string $root, array $path, int $max, string $nonce_action, string $nonce_field = '_wpnonce' ): ?string {
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) {
			return null;
		}
		if ( ! isset( $_POST[ $root ] ) || ! is_array( $_POST[ $root ] ) ) {
			return null;
		}
		$text = wp_unslash( $_POST[ $root ] );
		foreach ( $path as $key ) {
			if ( ! is_array( $text ) || ! is_string( $key ) || ! array_key_exists( $key, $text ) ) {
				return null;
			}
			$text = $text[ $key ];
		}
		if ( ! is_string( $text ) || strlen( $text ) > $max ) {
			return null;
		}
		return (string) wp_check_invalid_utf8( $text );
	}
}
