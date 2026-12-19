<?php
/**
 * Related keyphrase ideas from Google's public autocomplete.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Asks Google's autocomplete for the searches people actually type around a
 * keyphrase, so the writer can pick a few as related keyphrases. No API key,
 * no account: the same endpoint the search box uses. It runs only when the
 * writer clicks, and nothing about the page or its visitors is sent — just the
 * words of the keyphrase and the language of the site.
 */
final class Keyphrase_Suggest {

	/** The public autocomplete endpoint; client=firefox returns clean JSON. */
	const ENDPOINT = 'https://suggestqueries.google.com/complete/search';

	/** Seconds to wait for the answer. */
	const TIMEOUT = 8;

	/** At most this many ideas are handed back. */
	const LIMIT = 10;

	/**
	 * The suggestions for a keyphrase, already cleaned and without the
	 * keyphrase itself.
	 *
	 * @param string $keyphrase The focus keyphrase.
	 * @param string $language  Two-letter language, e.g. "fr". Empty for none.
	 * @return array<int,string> The ideas, possibly empty.
	 */
	public static function fetch( string $keyphrase, string $language = '' ): array {
		$keyphrase = trim( $keyphrase );
		if ( '' === $keyphrase || mb_strlen( $keyphrase ) > 120 ) {
			return array();
		}

		$args = array( 'client' => 'firefox', 'q' => $keyphrase );
		$language = strtolower( preg_replace( '/[^a-z]/i', '', $language ) );
		if ( '' !== $language ) {
			$args['hl'] = substr( $language, 0, 2 );
		}

		$answer = wp_remote_get(
			add_query_arg( rawurlencode_deep( $args ), self::ENDPOINT ),
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => 512 * KB_IN_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $answer ) || 200 !== (int) wp_remote_retrieve_response_code( $answer ) ) {
			return array();
		}

		return self::parse( (string) wp_remote_retrieve_body( $answer ), $keyphrase );
	}

	/**
	 * Pulls the list of ideas out of the body Google answers with.
	 *
	 * The body is a JSON array whose second item is the list of suggestions:
	 * ["the query", ["idea one", "idea two", ...], ...].
	 *
	 * @param string $body      The response body.
	 * @param string $keyphrase The keyphrase, dropped from the ideas.
	 * @return array<int,string>
	 */
	public static function parse( string $body, string $keyphrase ): array {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data[1] ) || ! is_array( $data[1] ) ) {
			return array();
		}

		$seen = array( self::key( $keyphrase ) => true );
		$out  = array();
		foreach ( $data[1] as $idea ) {
			if ( ! is_string( $idea ) ) {
				continue;
			}
			$idea = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $idea ) ) );
			$key  = self::key( $idea );
			if ( '' === $idea || mb_strlen( $idea ) > 120 || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $idea;
			if ( count( $out ) >= self::LIMIT ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * A folded form of a phrase, to spot duplicates and the keyphrase itself.
	 *
	 * @param string $value Phrase.
	 * @return string
	 */
	private static function key( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $value ) ) : strtolower( trim( $value ) );
	}
}
