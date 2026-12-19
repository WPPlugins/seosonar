<?php
/**
 * llms.txt read at its public address, as an assistant would read it.
 *
 * SEOsonar hands the file out itself, when the address is asked for: it
 * writes no file outside its own storage.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Llms;

use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The check of the public address.
 */
final class Files {

	const CHECK   = 'seosonar_llms_check';

	/**
	 * Reads llms.txt at its public address, as an assistant would.
	 *
	 * @return array{ok:bool,at:int,note:string,kind:string,charset:bool} kind: ok, foreign (another text), locked
	 *         (401), refused (403), missing (404), other, error. charset: false when the file holds accents
	 *         and the server does not announce UTF-8.
	 */
	public static function check(): array {
		// The safe request, and no redirection followed (1.3.6): the file is checked where it is announced, and an
		// answer that sends elsewhere is not gone after.
		$answer = wp_safe_remote_get(
			Build::url( 'llms.txt' ),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'SEOsonar/' . SEOSONAR_VERSION . '; ' . home_url( '/' ),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		$first   = strtok( (string) Store::get( Build::TEXT, '' ), "\n" );
		$kind    = 'error';
		$charset = true;
		if ( is_wp_error( $answer ) ) {
			$ok   = false;
			$note = sprintf(
				/* translators: %s: error message. */
				__( 'The file could not be read: %s', 'seosonar' ),
				$answer->get_error_message()
			);
		} else {
			$code = (int) wp_remote_retrieve_response_code( $answer );
			$body = (string) wp_remote_retrieve_body( $answer );
			$ok   = 200 === $code && false !== $first && 0 === strpos( ltrim( $body, "\xEF\xBB\xBF" ), (string) $first );
			if ( $ok ) {
				$kind = 'ok';
				$note = __( 'llms.txt is online and shows the list made by SEOsonar.', 'seosonar' );
				// How the server announces the file (1.4.0). A server that hands out the file itself often says
				// "text/plain" and nothing of the letters used: some browsers and tools then read accents and
				// signs such as the euro wrongly, though the file is right.
				$type    = wp_remote_retrieve_header( $answer, 'content-type' );
				$type    = is_array( $type ) ? (string) end( $type ) : (string) $type;
				$charset = 1 !== preg_match( '/[\x80-\xFF]/', $body ) || false !== stripos( $type, 'utf-8' );
			} elseif ( 200 === $code ) {
				$kind = 'foreign';
				$note = __( 'The address answers, but with another text: another file or plugin is served there.', 'seosonar' );
			} elseif ( 401 === $code ) {
				// Said in full since 1.4.0: "the code 401" told neither the cause nor what to do.
				$kind = 'locked';
				$note = __( 'Your server asks for a password before it gives this address (code 401). That protection is set on the hosting, not by SEOsonar. While it is there, assistants cannot read llms.txt. Nothing to do on a test site; on a public site, remove the protection with your host.', 'seosonar' );
			} elseif ( 403 === $code ) {
				$kind = 'refused';
				$note = __( 'Your server refuses to give this address (code 403): a rule of the hosting, or of a security tool, blocks it. While it does, assistants cannot read llms.txt. Ask your host to let this address be read by everyone.', 'seosonar' );
			} else {
				$kind = 404 === $code ? 'missing' : 'other';
				$note = sprintf(
					/* translators: %s: an HTTP status code, such as 404. */
					__( 'The address answers with the code %s instead of the list.', 'seosonar' ),
					number_format_i18n( $code )
				);
			}
		}
		$state = array(
			'ok'      => $ok,
			'at'      => time(),
			'note'    => Settings::clean_text( $note, 400 ),
			'kind'    => $kind,
			'charset' => $charset,
		);
		Store::set( self::CHECK, $state, false );
		return $state;
	}

	/**
	 * The last check, if any.
	 *
	 * @return array{ok:bool,at:int,note:string,kind:string,charset:bool}|null
	 */
	public static function last_check(): ?array {
		$state = Store::get( self::CHECK, null );
		if ( ! is_array( $state ) || ! isset( $state['ok'], $state['at'] ) ) {
			return null;
		}
		return array(
			'ok'      => (bool) $state['ok'],
			'at'      => (int) $state['at'],
			'note'    => isset( $state['note'] ) && is_string( $state['note'] ) ? $state['note'] : '',
			// A check kept by a version before 1.4.0 has no kind: it is shown as before.
			'kind'    => isset( $state['kind'] ) && is_string( $state['kind'] ) ? $state['kind'] : ( ! empty( $state['ok'] ) ? 'ok' : 'other' ),
			'charset' => ! isset( $state['charset'] ) || ! empty( $state['charset'] ),
		);
	}
}
