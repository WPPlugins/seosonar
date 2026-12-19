<?php
/**
 * The news sitemap: the articles of the last two days, for Google News.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google News reads a sitemap of its own, that lists only the articles
 * published in the last two days, with the name of the publication, its
 * language, the date and the title of each. Off by default: it is of use to
 * a site that publishes news, and to no other.
 *
 * While it is on, the articles it concerns are described to search engines
 * as news articles (NewsArticle) wherever their structured data is the
 * default Article of their content type; a schema chosen by hand for a page
 * is left as it is.
 */
final class News_Sitemap {

	/**
	 * How far back an article counts as news, and the most articles listed:
	 * both are the limits Google sets.
	 */
	const AGE  = 2 * DAY_IN_SECONDS;
	const MOST = 1000;

	/**
	 * Registers the hook that names the articles as news.
	 */
	public static function init(): void {
		add_filter( 'seosonar_schema_default_item', array( __CLASS__, 'schema' ), 10, 2 );
	}

	/**
	 * Whether the news sitemap is written.
	 */
	public static function on(): bool {
		return Sitemaps::active() && Sitemaps::special_on( Sitemaps::NEWS );
	}

	/**
	 * The content types of the news.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		$out = array();
		foreach ( (array) Settings::all()['sitemaps']['news_types'] as $type ) {
			if ( is_string( $type ) && isset( Sitemaps::types()[ 'post:' . $type ] ) ) {
				$out[] = $type;
			}
		}
		return $out;
	}

	/**
	 * The categories of the news. None means every article.
	 *
	 * @return int[]
	 */
	public static function terms(): array {
		return array_values( array_filter( array_map( 'absint', (array) Settings::all()['sitemaps']['news_terms'] ) ) );
	}

	/**
	 * Whether an item is one of the articles of the news, whatever its age.
	 *
	 * @param mixed $post Item.
	 */
	public static function concerns( $post ): bool {
		if ( ! $post instanceof \WP_Post || ! self::on() || ! in_array( $post->post_type, self::types(), true ) ) {
			return false;
		}
		$terms = self::terms();
		if ( empty( $terms ) || ! is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			return true;
		}
		return (bool) has_term( $terms, 'category', $post );
	}

	/**
	 * The name of the publication: the one typed, or the name of the site.
	 */
	public static function name(): string {
		$name = Settings::clean_text( (string) Settings::all()['sitemaps']['news_name'], 100 );
		return '' !== $name ? $name : Settings::clean_text( Tokens::plain( Settings::site_name() ), 100 );
	}

	/**
	 * The language of the publication as Google News names it: two or three
	 * letters, except Chinese, which says which of its two writings.
	 */
	public static function language(): string {
		$locale = strtolower( str_replace( '_', '-', (string) get_bloginfo( 'language' ) ) );
		if ( in_array( $locale, array( 'zh-cn', 'zh-tw' ), true ) ) {
			return $locale;
		}
		return 1 === preg_match( '/^([a-z]{2,3})(?:-|$)/', $locale, $m ) ? $m[1] : 'en';
	}

	/**
	 * Articles named by the file documents() last made.
	 *
	 * @var int[]
	 */
	private static $listed = array();

	/**
	 * The articles the file documents() last made names: kept beside the
	 * file, so that an article that stops being public is known to be in it (1.3.2).
	 *
	 * @return int[]
	 */
	public static function listed_ids(): array {
		return self::$listed;
	}

	/**
	 * The file of the news sitemap. None when no article is young enough.
	 *
	 * @return array<int,array{xml:string,lastmod:string,urls:int}>
	 */
	public static function documents(): array {
		global $wpdb;
		self::$listed = array();
		$name         = self::name();
		if ( '' === $name ) {
			return array();
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - self::AGE );
		$terms = self::terms();
		$rows  = array();

		foreach ( self::types() as $post_type ) {
			$listed = Sitemaps::listed( $post_type );
			if ( empty( $listed ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- three columns of one type, read during a background build.
			$found = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title, post_date_gmt, post_password FROM %i WHERE post_type = %s AND post_status = 'publish' AND LENGTH(post_password) = 0 AND post_date_gmt >= %s ORDER BY post_date_gmt DESC LIMIT %d",
					$wpdb->posts,
					$post_type,
					$since,
					self::MOST
				),
				ARRAY_A
			);
			$by_category = ! empty( $terms ) && is_object_in_taxonomy( $post_type, 'category' );
			foreach ( is_array( $found ) ? $found : array() as $row ) {
				$id = (int) $row['ID'];
				// The password is looked at exactly, here, before the title is written (1.3.3): never on the word of the query alone.
				if ( ! isset( $listed[ $id ] ) || '' !== (string) $row['post_password'] || ( $by_category && ! has_term( $terms, 'category', $id ) ) ) {
					continue;
				}
				$rows[] = $row;
			}
		}
		if ( empty( $rows ) ) {
			return array();
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return strcmp( (string) $b['post_date_gmt'], (string) $a['post_date_gmt'] );
			}
		);
		$rows = array_slice( $rows, 0, self::MOST );

		$language = self::language();
		$xml      = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml     .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";
		$count    = 0;
		$latest   = '';
		foreach ( $rows as $row ) {
			$loc   = get_permalink( (int) $row['ID'] );
			$title = Settings::clean_text( Tokens::plain( (string) $row['post_title'] ), 300 );
			$date  = Sitemaps::w3c( (string) $row['post_date_gmt'] );
			if ( ! is_string( $loc ) || '' === $loc || '' === $title || '' === $date ) {
				continue;
			}
			$xml .= "\t<url>\n\t\t<loc>" . Sitemaps::x( Resolver::public_url( $loc ) ) . "</loc>\n";
			$xml .= "\t\t<news:news>\n\t\t\t<news:publication>\n\t\t\t\t<news:name>" . Sitemaps::x( $name ) . "</news:name>\n\t\t\t\t<news:language>" . Sitemaps::x( $language ) . "</news:language>\n\t\t\t</news:publication>\n";
			$xml .= "\t\t\t<news:publication_date>" . Sitemaps::x( $date ) . "</news:publication_date>\n\t\t\t<news:title>" . Sitemaps::x( $title ) . "</news:title>\n\t\t</news:news>\n\t</url>\n";
			++$count;
			self::$listed[] = (int) $row['ID'];
			$latest         = $date > $latest ? $date : $latest;
		}
		if ( 0 === $count ) {
			self::$listed = array();
			return array();
		}
		return array(
			array(
				'xml'     => $xml . '</urlset>' . "\n",
				'lastmod' => $latest,
				'urls'    => $count,
			),
		);
	}

	/**
	 * Names the default Article of a news article as a news article.
	 *
	 * @param mixed $item Default schema of the page, or null.
	 * @param mixed $post Page.
	 * @return mixed
	 */
	public static function schema( $item, $post ) {
		if ( is_array( $item ) && isset( $item['type'] ) && 'Article' === $item['type'] && self::concerns( $post ) ) {
			$item['subtype'] = 'NewsArticle';
		}
		return $item;
	}
}
