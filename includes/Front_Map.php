<?php
/**
 * Pages of a separate front, as another plugin declares them.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * A headless front often builds pages WordPress has no post for: a page
 * builder of its own, landing pages, guides. The plugin that makes them
 * hands their list to SEOsonar through the "seosonar_front_pages" filter;
 * llms.txt, the XML sitemap and instant indexing then use the addresses
 * visitors really see.
 *
 * Each item: path (or url) on the public address, title, and optionally
 * description, lang and modified. Anything else is ignored; an item that
 * is not an address of the public site is left out.
 */
final class Front_Map {

	const MAX = 10000;

	/**
	 * The list of this request.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_sitemap_extra_entries', array( __CLASS__, 'sitemap_entries' ) );
		add_action( 'seosonar_front_pages_changed', array( __CLASS__, 'changed' ), 5, 0 );
	}

	/**
	 * The pages of the front, checked. Empty on a site served by WordPress.
	 *
	 * @return array<int,array{url:string,title:string,description:string,lang:string,modified:string}>
	 */
	public static function pages(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$origin = Settings::public_origin();
		if ( '' === $origin ) {
			self::$cache = array();
			return self::$cache;
		}

		/**
		 * Filters the pages a separate front shows, so llms.txt, the
		 * sitemap and instant indexing list them.
		 *
		 * @param array $pages Items: path or url, title, description, lang, modified, noindex.
		 */
		$raw  = apply_filters( 'seosonar_front_pages', array() );
		$base = untrailingslashit( $origin );
		$host = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? array_slice( $raw, 0, self::MAX ) : array() as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['noindex'] ) ) {
				continue;
			}
			$url = self::address( $item['path'] ?? ( $item['url'] ?? '' ), $base, $host );
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$lang         = isset( $item['lang'] ) && is_string( $item['lang'] ) && 1 === preg_match( '/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?$/i', $item['lang'] ) ? strtolower( str_replace( '_', '-', $item['lang'] ) ) : '';
			$out[]        = array(
				'url'         => $url,
				'title'       => Settings::clean_text( $item['title'] ?? '', 200 ),
				'description' => Settings::clean_text( $item['description'] ?? '', 300 ),
				'lang'        => $lang,
				'modified'    => self::gmt( $item['modified'] ?? '' ),
			);
		}
		self::$cache = $out;
		return $out;
	}

	/**
	 * A path or an address as a whole address of the public site, or empty.
	 *
	 * @param mixed  $raw  Path or address.
	 * @param string $base Public address, without a trailing slash.
	 * @param string $host Its host.
	 */
	private static function address( $raw, string $base, string $host ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > 500 || 1 === preg_match( '/[\s<>"\'\\\\]/', $raw ) ) {
			return '';
		}
		if ( '/' === $raw[0] && ( ! isset( $raw[1] ) || '/' !== $raw[1] ) ) {
			$raw = $base . $raw;
		}
		$url = esc_url_raw( $raw, array( 'https', 'http' ) );
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || strtolower( (string) ( $parts['host'] ?? '' ) ) !== $host || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || (int) ( $parts['port'] ?? 0 ) !== (int) wp_parse_url( $base, PHP_URL_PORT ) ) {
			return '';
		}
		$path = (string) ( $parts['path'] ?? '/' );
		if ( false !== strpos( $path, '/../' ) || '/..' === substr( $path, -3 ) || false !== strpos( $path, '/./' ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * A date as GMT Y-m-d H:i:s, or empty.
	 *
	 * @param mixed $raw Unix time or a date the PHP parser reads.
	 */
	private static function gmt( $raw ): string {
		if ( is_int( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) ) ) {
			$time = (int) $raw;
		} elseif ( is_string( $raw ) && '' !== $raw && strlen( $raw ) <= 40 ) {
			$time = strtotime( $raw );
		} else {
			return '';
		}
		// A date before 2000 or more than a day ahead is a mistake, not a change.
		if ( false === $time || $time < 946684800 || $time > time() + DAY_IN_SECONDS ) {
			return '';
		}
		return gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * The pages of the front in the extra sitemap.
	 *
	 * @param mixed $entries Entries: loc, lastmod.
	 * @return mixed
	 */
	public static function sitemap_entries( $entries ) {
		if ( ! is_array( $entries ) ) {
			return $entries;
		}
		foreach ( self::pages() as $page ) {
			$entries[] = array(
				'loc'     => $page['url'],
				'lastmod' => '' !== $page['modified'] ? gmdate( 'Y-m-d\TH:i:s\+00:00', (int) strtotime( $page['modified'] . ' UTC' ) ) : '',
			);
		}
		return $entries;
	}

	/**
	 * The plugin that makes the pages says they changed: the sitemap is
	 * made again a few minutes later, once for all the changes of those
	 * minutes. Other modules (llms.txt) listen to the same action.
	 */
	public static function changed(): void {
		self::$cache = null;
		if ( Sitemaps::active() ) {
			Sitemaps::mark( array( Sitemaps::EXTRA ) );
		}
	}

	/**
	 * Forgets the list of this request (tests, a change within the request).
	 */
	public static function reset(): void {
		self::$cache = null;
	}
}
