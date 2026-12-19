<?php
/**
 * Headless module: public addresses.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

use SEOsonar\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Writes this site's addresses as the front shows them: on the front's
 * host, and with or without the trailing slash the front answers on.
 * One place serves canonical URLs, structured data and sitemaps.
 */
final class Urls {

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_public_url', array( __CLASS__, 'public_url' ), 10, 2 );
		add_filter( 'seosonar_sitemap_base_url', array( __CLASS__, 'sitemap_base' ), 10, 2 );
	}

	/**
	 * Moves one of this site's URLs onto the front's address.
	 *
	 * @param array  $parts  The URL, parsed.
	 * @param string $origin Front address, scheme://host[:port].
	 */
	private static function on_front( array $parts, string $origin ): string {
		$out = $origin . ( isset( $parts['path'] ) ? $parts['path'] : '/' );
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$out .= '?' . $parts['query'];
		}
		return $out;
	}

	/**
	 * One of this site's addresses as visitors and search engines see it.
	 * Addresses of other sites are left alone.
	 *
	 * @param mixed $url   URL built by WordPress.
	 * @param mixed $typed True when the owner typed it by hand: it moves to
	 *                     the front's host, and is otherwise kept as typed.
	 * @return mixed
	 */
	public static function public_url( $url, $typed = false ) {
		if ( ! is_string( $url ) || '' === $url || ! Setup::enabled() ) {
			return $url;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['host'] ), Resolver::own_hosts(), true ) ) {
			return $url;
		}

		$settings = Setup::settings();
		$origin   = (string) $settings['front_url'];
		if ( '' !== $origin ) {
			$url = self::on_front( $parts, $origin );
		}
		if ( $typed || 'remove' !== $settings['trailing_slash'] ) {
			return $url;
		}

		$split = explode( '?', $url, 2 );
		$path  = (string) wp_parse_url( $split[0], PHP_URL_PATH );
		$trim  = strtolower( trim( $path, '/' ) );
		// The home page keeps its slash; so do the paths the owner listed.
		if ( '' === $trim || '/' !== substr( $path, -1 ) ) {
			return $url;
		}
		foreach ( $settings['slash_exceptions'] as $exception ) {
			$exception = strtolower( trim( (string) $exception, '/' ) );
			if ( '' !== $exception && ( $trim === $exception || 0 === strpos( $trim . '/', $exception . '/' ) ) ) {
				return $url;
			}
		}
		$split[0] = rtrim( $split[0], '/' );
		return implode( '?', $split );
	}

	/**
	 * A sitemap must be reachable on the host of the pages it lists. The
	 * front does not run WordPress, so /sitemap.xml cannot be answered
	 * there: the files' own address is announced instead, on the front's
	 * host, where its web server hands them out directly. Built from the
	 * path alone, so it never depends on which host asked.
	 *
	 * @param mixed $base  Address the core would use.
	 * @param mixed $files Address of the files themselves.
	 * @return mixed
	 */
	public static function sitemap_base( $base, $files = '' ) {
		if ( ! Setup::enabled() || ! is_string( $files ) || '' === $files ) {
			return $base;
		}
		$origin = (string) Setup::settings()['front_url'];
		$path   = wp_parse_url( $files, PHP_URL_PATH );
		if ( '' === $origin || ! is_string( $path ) || '' === $path ) {
			return $base;
		}
		return $origin . $path;
	}
}
