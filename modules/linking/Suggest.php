<?php
/**
 * Internal links: the pages of the site worth linking to from a page.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Linking;

use SEOsonar\Installer;
use SEOsonar\Meta_Store;
use SEOsonar\Panel;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Finds, from the keyphrases of a page (or its title when it has none),
 * the other pages, products and categories of the site that speak of the
 * same thing, best first. Says which ones the text already links to, how
 * many links the text holds, and how many pages link to this one.
 *
 * Only titles and keyphrases are searched, with a few short queries: the
 * box asks for it when it opens and when the keyphrases change.
 */
final class Suggest {

	const LIMIT      = 8;
	const MAX_WORDS  = 12;
	const CANDIDATES = 200;
	const MIN_SCORE  = 6;

	/**
	 * Words that say nothing on their own, in English and French.
	 */
	const STOP = array( 'the', 'and', 'for', 'with', 'from', 'your', 'our', 'you', 'are', 'how', 'what', 'who', 'les', 'des', 'une', 'pour', 'avec', 'dans', 'sur', 'par', 'est', 'aux', 'du', 'de', 'la', 'le', 'et', 'en', 'un', 'au', 'ou', 'que', 'qui', 'plus', 'pas', 'son', 'ses', 'vos', 'nos' );

	/**
	 * The words worth looking for in a list of phrases.
	 *
	 * @param string[] $phrases Phrases.
	 * @return string[]
	 */
	public static function words( array $phrases ): array {
		$out = array();
		foreach ( $phrases as $phrase ) {
			foreach ( explode( ' ', trim( Panel::normalize( $phrase ) ) ) as $word ) {
				if ( mb_strlen( $word ) >= 3 && ! in_array( $word, self::STOP, true ) && ! in_array( $word, $out, true ) ) {
					$out[] = $word;
				}
			}
		}
		return array_slice( $out, 0, self::MAX_WORDS );
	}

	/**
	 * Whether a phrase is in a text with its words in their plural or a
	 * close form: "switch" in "Switches", "circuit breaker" in "Circuit
	 * breakers".
	 *
	 * @param string $phrase     Phrase.
	 * @param string $normalized Text, already through Panel::normalize().
	 */
	private static function loose( string $phrase, string $normalized ): bool {
		$parts = array();
		foreach ( explode( ' ', trim( Panel::normalize( $phrase ) ) ) as $word ) {
			if ( '' === $word ) {
				continue;
			}
			$parts[] = preg_quote( $word, '/' ) . ( mb_strlen( $word ) >= 4 ? '\p{L}{0,3}' : '' );
		}
		return ! empty( $parts ) && 1 === preg_match( '/ ' . implode( ' ', $parts ) . ' /u', $normalized );
	}

	/**
	 * The path of an address, to compare two addresses of the site.
	 *
	 * @param string $url Address.
	 */
	private static function path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '/' . trim( rawurldecode( $path ), '/' );
		return strtolower( $path );
	}

	/**
	 * The links of a text: those to this site (as paths) and how many lead elsewhere.
	 *
	 * @param string $content Text, with its markup.
	 * @return array{paths:string[],internal:int,external:int}
	 */
	public static function links( string $content ): array {
		$out = array(
			'paths'    => array(),
			'internal' => 0,
			'external' => 0,
		);
		if ( '' === $content || false === stripos( $content, '<a' ) ) {
			return $out;
		}
		$own = Resolver::own_hosts();
		if ( '' !== Settings::public_origin() ) {
			$own[] = strtolower( (string) wp_parse_url( Settings::public_origin(), PHP_URL_HOST ) );
		}
		if ( ! preg_match_all( '#<a\b[^<>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', substr( $content, 0, 400000 ), $found, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( array_slice( $found, 0, 500 ) as $match ) {
			$url = html_entity_decode( '' !== $match[1] ? $match[1] : ( $match[2] ?? '' ), ENT_QUOTES, 'UTF-8' );
			$url = trim( $url );
			if ( '' === $url || '#' === $url[0] || 1 === preg_match( '#^(mailto|tel|javascript|data):#i', $url ) ) {
				continue;
			}
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( null === $host || false === $host || in_array( strtolower( (string) $host ), $own, true ) ) {
				++$out['internal'];
				$out['paths'][] = self::path( $url );
			} else {
				++$out['external'];
			}
		}
		$out['paths'] = array_values( array_unique( $out['paths'] ) );
		return $out;
	}

	/**
	 * How many pages link to this one, from the last scan of the links.
	 * Null when no scan has run yet.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	public static function incoming( string $object_type, int $object_id ): ?int {
		global $wpdb;
		if ( ! class_exists( '\SEOsonar\Modules\Links\Store' ) || ! \SEOsonar\Modules\Links\Store::ready() || 0 === \SEOsonar\Modules\Links\Scanner::state()['finished_at'] ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, one count for the box.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ( SELECT DISTINCT source_type, source_id FROM %i WHERE target_type = %s AND target_id = %d AND kind = %d AND scope = %d AND NOT ( source_type = %s AND source_id = %d ) ) AS sources',
				\SEOsonar\Modules\Links\Store::table(),
				$object_type,
				$object_id,
				\SEOsonar\Modules\Links\Store::LINK,
				\SEOsonar\Modules\Links\Store::INTERNAL,
				$object_type,
				$object_id
			)
		);
	}

	/**
	 * The content types and taxonomies whose pages may be suggested.
	 *
	 * @return array{0:string[],1:string[]}
	 */
	private static function kinds(): array {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $object ) {
			if ( 'attachment' !== $object->name && is_post_type_viewable( $object ) ) {
				$types[] = $object->name;
			}
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $object ) {
			if ( 'post_format' !== $object->name && is_taxonomy_viewable( $object ) ) {
				$taxonomies[] = $object->name;
			}
		}
		return array( $types, $taxonomies );
	}

	/**
	 * The suggestions for a page.
	 *
	 * @param string   $object_type post or term.
	 * @param int      $object_id   Object ID.
	 * @param string[] $phrases     Its keyphrases, the focus one first.
	 * @param string   $title       Its title, used when it has no keyphrase.
	 * @param string   $content     Its text, to know what it already links to.
	 * @return array{phrases:string[],suggestions:array,links:array,incoming:?int}
	 */
	public static function find( string $object_type, int $object_id, array $phrases, string $title, string $content ): array {
		global $wpdb;
		$phrases = array_values( array_unique( array_filter( array_map( static function ( $phrase ) {
			return Settings::clean_text( (string) $phrase, 120 );
		}, $phrases ), 'strlen' ) ) );
		$from_title = empty( $phrases );
		if ( $from_title && '' !== trim( $title ) ) {
			$phrases = array( Settings::clean_text( $title, 200 ) );
		}
		$links = self::links( $content );
		$out   = array(
			'phrases'     => $phrases,
			'from_title'  => $from_title,
			'suggestions' => array(),
			'links'       => array(
				'internal' => $links['internal'],
				'external' => $links['external'],
			),
			'incoming'    => $object_id > 0 ? self::incoming( $object_type, $object_id ) : null,
		);
		$words = self::words( $phrases );
		if ( empty( $words ) ) {
			return $out;
		}
		list( $types, $taxonomies ) = self::kinds();
		$likes = array();
		foreach ( $words as $word ) {
			$likes[] = '%' . $wpdb->esc_like( $word ) . '%';
		}

		$candidates = array();
		// Pages and products whose title holds one of the words.
		if ( ! empty( $types ) ) {
			$where = implode( ' OR ', array_fill( 0, count( $likes ), 'post_title LIKE %s' ) );
			$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built just above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type FROM {$wpdb->posts} WHERE post_status = 'publish' AND LENGTH(post_password) = 0 AND post_type IN ({$in}) AND ( {$where} ) LIMIT %d", array_merge( $types, $likes, array( self::CANDIDATES ) ) ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$candidates[ 'post:' . $row['ID'] ] = array(
					'type'  => 'post',
					'id'    => (int) $row['ID'],
					'title' => Tokens::plain( (string) $row['post_title'] ),
					'kind'  => (string) $row['post_type'],
				);
			}
		}
		// Categories and other groups whose name holds one of the words, and that hold something.
		if ( ! empty( $taxonomies ) ) {
			$where = implode( ' OR ', array_fill( 0, count( $likes ), 't.name LIKE %s' ) );
			$in    = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built just above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id, t.name, tt.taxonomy FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.count > 0 AND tt.taxonomy IN ({$in}) AND ( {$where} ) LIMIT %d", array_merge( $taxonomies, $likes, array( self::CANDIDATES ) ) ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$candidates[ 'term:' . $row['term_id'] ] = array(
					'type'  => 'term',
					'id'    => (int) $row['term_id'],
					'title' => Tokens::plain( (string) $row['name'] ),
					'kind'  => (string) $row['taxonomy'],
				);
			}
		}
		// Pages whose own keyphrase holds one of the words, whatever their title.
		$some  = array_slice( $likes, 0, 4 );
		$where = implode( ' OR ', array_fill( 0, count( $some ), 'extra LIKE %s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table; placeholders built just above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_type, object_id, extra FROM %i WHERE ( {$where} ) LIMIT %d", array_merge( array( Installer::table() ), $some, array( self::CANDIDATES ) ) ), ARRAY_A );
		$theirs = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$extra = json_decode( (string) $row['extra'], true );
			if ( ! is_array( $extra ) ) {
				continue;
			}
			$list = array();
			foreach ( array_merge( array( 'keyphrase' ), Meta_Store::related_keys() ) as $key ) {
				if ( isset( $extra[ $key ] ) && is_string( $extra[ $key ] ) && '' !== $extra[ $key ] ) {
					$list[] = $extra[ $key ];
				}
			}
			if ( ! empty( $list ) ) {
				$theirs[ $row['object_type'] . ':' . (int) $row['object_id'] ] = $list;
			}
		}
		foreach ( array_keys( $theirs ) as $key ) {
			if ( isset( $candidates[ $key ] ) ) {
				continue;
			}
			list( $type, $id ) = explode( ':', $key );
			$id = (int) $id;
			if ( 'post' === $type ) {
				$post = get_post( $id );
				if ( $post instanceof \WP_Post && 'publish' === $post->post_status && '' === (string) $post->post_password && in_array( $post->post_type, $types, true ) ) {
					$candidates[ $key ] = array(
						'type'  => 'post',
						'id'    => $id,
						'title' => Tokens::plain( (string) $post->post_title ),
						'kind'  => (string) $post->post_type,
					);
				}
			} else {
				$term = get_term( $id );
				if ( $term instanceof \WP_Term && in_array( $term->taxonomy, $taxonomies, true ) && $term->count > 0 ) {
					$candidates[ $key ] = array(
						'type'  => 'term',
						'id'    => $id,
						'title' => Tokens::plain( (string) $term->name ),
						'kind'  => (string) $term->taxonomy,
					);
				}
			}
		}
		unset( $candidates[ $object_type . ':' . $object_id ] );

		/**
		 * Filters the IDs of the posts that are key pages of the site: one
		 * that fits a text is suggested before the others.
		 *
		 * @param int[] $ids Post IDs.
		 */
		$key_pages = apply_filters( 'seosonar_linking_key_pages', array() );
		$key_pages = is_array( $key_pages ) ? array_map( 'intval', $key_pages ) : array();

		// Each one scored: the whole phrase in its title counts most, then the same keyphrase, then shared words.
		$scored = array();
		foreach ( $candidates as $key => $candidate ) {
			$score = 0;
			$why   = '';
			$name  = Panel::normalize( $candidate['title'] );
			foreach ( $phrases as $index => $phrase ) {
				if ( 'phrase' === Panel::find( $phrase, $candidate['title'] ) || self::loose( $phrase, $name ) ) {
					$score += 0 === $index ? 14 : 10;
					/* translators: %s: a keyphrase. */
					$why = '' === $why ? sprintf( __( 'Its title holds “%s”', 'seosonar' ), $phrase ) : $why;
				}
			}
			$shared = 0;
			foreach ( $words as $word ) {
				// A word of four letters or more also matches its plural and the like: "breaker", "breakers".
				if ( false !== strpos( $name, ' ' . $word . ' ' ) || ( mb_strlen( $word ) >= 4 && 1 === preg_match( '/ ' . preg_quote( $word, '/' ) . '\p{L}{1,3} /u', $name ) ) ) {
					++$shared;
				}
			}
			$score += 3 * $shared;
			foreach ( $theirs[ $key ] ?? array() as $own ) {
				foreach ( $phrases as $phrase ) {
					if ( Panel::normalize( $own ) === Panel::normalize( $phrase ) ) {
						$score += 8;
						/* translators: %s: a keyphrase. */
						$why = '' === $why ? sprintf( __( 'Its keyphrase is “%s” too', 'seosonar' ), $own ) : $why;
					} elseif ( 'none' !== Panel::find( $phrase, $own ) ) {
						$score += 3;
						/* translators: %s: a keyphrase. */
						$why = '' === $why ? sprintf( __( 'Its keyphrase: “%s”', 'seosonar' ), $own ) : $why;
					}
				}
			}
			if ( 'term' === $candidate['type'] ) {
				$score += 2; // A category gathers what a reader may want next.
			}
			if ( $score < self::MIN_SCORE ) {
				continue;
			}
			// A key page of the site that fits comes before the others that fit as well.
			$key_page = 'post' === $candidate['type'] && in_array( (int) $candidate['id'], $key_pages, true );
			if ( $key_page ) {
				$score += 5;
			}
			if ( '' === $why ) {
				/* translators: %s: number of words. */
				$why = sprintf( _n( 'Its title shares %s word', 'Its title shares %s words', $shared, 'seosonar' ), number_format_i18n( $shared ) );
			}
			$candidate['score'] = $score;
			$candidate['why']   = $key_page ? __( 'Key page of the site', 'seosonar' ) . ' · ' . $why : $why;
			$scored[]           = $candidate;
		}
		usort(
			$scored,
			static function ( $a, $b ) {
				return array( $b['score'], mb_strlen( $a['title'] ) ) <=> array( $a['score'], mb_strlen( $b['title'] ) );
			}
		);

		foreach ( array_slice( $scored, 0, self::LIMIT ) as $candidate ) {
			$url = 'term' === $candidate['type'] ? get_term_link( $candidate['id'] ) : get_permalink( $candidate['id'] );
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}
			$public = (string) Resolver::public_url( $url );
			$label  = '';
			if ( 'term' === $candidate['type'] ) {
				$tax   = get_taxonomy( $candidate['kind'] );
				$label = $tax ? (string) $tax->labels->singular_name : '';
			} else {
				$object = get_post_type_object( $candidate['kind'] );
				$label  = $object ? (string) $object->labels->singular_name : '';
			}
			$out['suggestions'][] = array(
				'type'   => $candidate['type'],
				'id'     => $candidate['id'],
				'title'  => $candidate['title'],
				'url'    => $public,
				'path'   => (string) wp_parse_url( $public, PHP_URL_PATH ),
				'label'  => $label,
				'why'    => $candidate['why'],
				'linked' => in_array( self::path( $url ), $links['paths'], true ) || in_array( self::path( $public ), $links['paths'], true ),
			);
		}
		return $out;
	}
}
