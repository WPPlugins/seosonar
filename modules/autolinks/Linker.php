<?php
/**
 * Auto links: puts the links in a text, when it is shown.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Autolinks;

use SEOsonar\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * The text is read piece by piece, tags apart from words, so that a link
 * is only ever put around words a visitor reads. The rules that keep it
 * safe:
 *
 * - a rule gives one link per text, on the first place its words stand;
 * - a text gets a few links at most (the owner's number);
 * - never inside a title, a link, a button, a form field, code, a script
 *   or a caption;
 * - never a link from a page to itself, and never a second link to a
 *   page the text already links to;
 * - whole words only, upper or lower case alike; the words are shown as
 *   the author wrote them;
 * - the longest words first: "cable 3G2.5" before "cable".
 */
final class Linker {

	/**
	 * Elements whose text is left as it is.
	 */
	const SKIP = array( 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'button', 'script', 'style', 'code', 'pre', 'textarea', 'select', 'option', 'label', 'svg', 'figcaption', 'iframe', 'noscript', 'summary', 'title' );

	/**
	 * The path and query of an address, without its host, its case or its
	 * last slash: two addresses of one page compare as equal.
	 *
	 * @param string $url Address.
	 */
	public static function key( string $url ): string {
		$parts = wp_parse_url( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? rtrim( strtolower( rawurldecode( (string) $parts['path'] ) ), '/' ) : '';
		return $path . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * Whether this request is one whose texts get links: a page shown to
	 * a visitor, or read by a front over REST. Never the admin, a feed,
	 * or a text being cut into an excerpt.
	 */
	private static function wanted(): bool {
		return ! is_admin() && ! is_feed() && ! doing_filter( 'get_the_excerpt' ) && ! wp_doing_cron();
	}

	/**
	 * The text of a post or of a product.
	 *
	 * @param mixed $html Text, as HTML.
	 * @return mixed
	 */
	public static function content( $html ) {
		if ( ! is_string( $html ) || '' === $html || ! self::wanted() || ! Rules::active() ) {
			return $html;
		}
		$id   = (int) get_the_ID();
		$self = $id > 0 ? (string) get_permalink( $id ) : '';
		$set  = Rules::settings();
		return self::apply( $html, $set['rules'], $self, $set['max'] );
	}

	/**
	 * The description of a category.
	 *
	 * @param mixed $html Description, as HTML.
	 * @param mixed $term Term ID.
	 * @return mixed
	 */
	public static function term( $html, $term = 0 ) {
		if ( ! is_string( $html ) || '' === $html || ! self::wanted() || ! Rules::active() ) {
			return $html;
		}
		$link = is_numeric( $term ) && (int) $term > 0 ? get_term_link( (int) $term ) : '';
		$set  = Rules::settings();
		return self::apply( $html, $set['rules'], is_string( $link ) ? $link : '', $set['max'] );
	}

	/**
	 * Puts the links in a text.
	 *
	 * @param string $html  Text, as HTML.
	 * @param array  $rules Rules: phrase, url.
	 * @param string $self  Address of the page the text belongs to, or empty.
	 * @param int    $max   Most links added.
	 * @return string
	 */
	public static function apply( string $html, array $rules, string $self = '', int $max = 3 ): string {
		$max = max( 1, min( Rules::MAX_LINKS, $max ) );
		if ( '' === $html || empty( $rules ) || strlen( $html ) > 2000000 ) {
			return $html;
		}
		$lower = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
		$plain = $lower( $html );

		// The pages this text already links to, and the page it belongs to.
		$taken = array();
		if ( '' !== $self ) {
			$taken[ self::key( $self ) ] = true;
		}
		if ( preg_match_all( '/<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1/is', $html, $found ) ) {
			foreach ( $found[2] as $href ) {
				$taken[ self::key( (string) $href ) ] = true;
			}
		}

		// The rules whose words stand in the text at all, the longest words first.
		$todo = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['phrase'] ) || empty( $rule['url'] ) || ! is_string( $rule['phrase'] ) || ! is_string( $rule['url'] ) ) {
				continue;
			}
			$words = esc_html( $rule['phrase'] );
			if ( false === strpos( $plain, $lower( $words ) ) || isset( $taken[ self::key( $rule['url'] ) ] ) ) {
				continue;
			}
			$todo[] = array(
				'find' => '/(?<![\p{L}\p{N}_&#])' . preg_quote( $words, '/' ) . '(?![\p{L}\p{N}_])/iu',
				'url'  => $rule['url'],
				'size' => strlen( $words ),
			);
		}
		if ( empty( $todo ) ) {
			return $html;
		}
		usort(
			$todo,
			static function ( $a, $b ) {
				return $b['size'] <=> $a['size'];
			}
		);

		$parts = wp_html_split( $html );
		$depth = 0;
		$added = 0;
		foreach ( $parts as $index => $part ) {
			if ( '' === $part ) {
				continue;
			}
			if ( '<' === $part[0] ) {
				// A tag: only counted, to know whether the words that follow may be linked.
				if ( 1 === preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*?(\/?)>$/s', $part, $tag ) && in_array( strtolower( $tag[2] ), self::SKIP, true ) && '/' !== $tag[3] ) {
					$depth = '/' === $tag[1] ? max( 0, $depth - 1 ) : $depth + 1;
				}
				continue;
			}
			if ( $depth > 0 || '' === trim( $part ) ) {
				continue;
			}

			// Words a visitor reads. Pieces already turned into a link are set apart, so that no link lands in a link.
			$pieces = array( array( $part, true ) );
			foreach ( $todo as $at => $rule ) {
				if ( $added >= $max ) {
					break;
				}
				$key = self::key( $rule['url'] );
				if ( isset( $taken[ $key ] ) ) {
					unset( $todo[ $at ] );
					continue;
				}
				foreach ( $pieces as $place => $piece ) {
					if ( ! $piece[1] || 1 !== preg_match( $rule['find'], $piece[0], $match, PREG_OFFSET_CAPTURE ) ) {
						continue;
					}
					$start  = (int) $match[0][1];
					$words  = (string) $match[0][0];
					$link   = '<a href="' . esc_url( Rules::shown( $rule['url'] ) ) . '">' . $words . '</a>';
					$before = substr( $piece[0], 0, $start );
					$after  = substr( $piece[0], $start + strlen( $words ) );
					array_splice( $pieces, $place, 1, array( array( $before, true ), array( $link, false ), array( $after, true ) ) );
					$taken[ $key ] = true;
					++$added;
					unset( $todo[ $at ] );
					break;
				}
			}
			if ( count( $pieces ) > 1 ) {
				$parts[ $index ] = implode( '', array_column( $pieces, 0 ) );
			}
			if ( $added >= $max || empty( $todo ) ) {
				break;
			}
		}
		return $added > 0 ? implode( '', $parts ) : $html;
	}
}
