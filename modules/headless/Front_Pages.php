<?php
/**
 * Headless module: pages that only exist on the front.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

use SEOsonar\Context;
use SEOsonar\Resolver;
use SEOsonar\Sitemaps;

defined( 'ABSPATH' ) || exit;

/**
 * A front often has pages WordPress knows nothing about: a cart, an
 * account area. The owner lists their addresses; they then get an answer
 * of their own instead of whatever WordPress finds under that name.
 */
final class Front_Pages {

	const TYPE = 'special:front';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_resolve_path', array( __CLASS__, 'resolve' ), 10, 2 );
		add_filter( 'seosonar_type_keys', array( __CLASS__, 'type_keys' ) );
		add_filter( 'seosonar_type_defaults', array( __CLASS__, 'type_defaults' ), 10, 2 );
		add_filter( 'seosonar_sitemap_extra_urls', array( __CLASS__, 'sitemap_urls' ) );
		add_filter( 'seosonar_media_pages', array( __CLASS__, 'media_pages' ) );
		add_filter( 'seosonar_front_pages', array( __CLASS__, 'declared' ), 1000 );
	}

	/**
	 * The listed addresses, or none while the module is off.
	 *
	 * @return string[]
	 */
	private static function paths(): array {
		return Setup::enabled() ? array_values( array_filter( Setup::settings()['front_paths'], 'is_string' ) ) : array();
	}

	/**
	 * Answers for a listed address.
	 *
	 * @param mixed $context Answer of an earlier filter, or null.
	 * @param mixed $request Path without slashes at the ends.
	 * @return mixed
	 */
	public static function resolve( $context, $request = '' ) {
		if ( $context instanceof Context || ! is_string( $request ) ) {
			return $context;
		}
		$request = strtolower( trim( $request, '/' ) );
		if ( '' === $request ) {
			return $context;
		}
		foreach ( self::paths() as $path ) {
			if ( strtolower( $path ) === $request ) {
				return Context::for_front_path( $path );
			}
		}
		return $context;
	}

	/**
	 * Adds the "Front-only pages" row to Content SEO once an address is
	 * listed, before the author, date and search rows.
	 *
	 * @param mixed $keys Type key => label.
	 * @return mixed
	 */
	public static function type_keys( $keys ) {
		if ( ! is_array( $keys ) || isset( $keys[ self::TYPE ] ) || empty( self::paths() ) ) {
			return $keys;
		}
		$row      = array( self::TYPE => __( 'Front-only pages', 'seosonar' ) );
		$position = array_search( 'special:author', array_keys( $keys ), true );
		if ( false === $position ) {
			return $keys + $row;
		}
		return array_slice( $keys, 0, $position, true ) + $row + array_slice( $keys, $position, null, true );
	}

	/**
	 * A cart or an account area is no search result: noindex unless the
	 * owner decides otherwise.
	 *
	 * @param mixed $defaults Built-in defaults of the type.
	 * @param mixed $type_key Type key.
	 * @return mixed
	 */
	public static function type_defaults( $defaults, $type_key = '' ) {
		if ( self::TYPE !== $type_key ) {
			return $defaults;
		}
		return array(
			'robots' => array( 'index' => false ),
		);
	}

	/**
	 * Lists the addresses in the sitemap when the owner made them indexable.
	 *
	 * @param mixed $locs Absolute URLs.
	 * @return mixed
	 */
	public static function sitemap_urls( $locs ) {
		if ( ! is_array( $locs ) || empty( self::paths() ) || ! Sitemaps::type_indexable( self::TYPE ) ) {
			return $locs;
		}
		foreach ( self::paths() as $path ) {
			$locs[] = Resolver::public_url( user_trailingslashit( home_url( '/' . $path ), 'page' ) );
		}
		return $locs;
	}

	/**
	 * A page another plugin declares for the front, whose address the
	 * owner listed here as front-only (a cart, an account area), follows
	 * the owner: left out while "Front-only pages" are noindex.
	 *
	 * @param mixed $pages Declared pages.
	 * @return mixed
	 */
	public static function declared( $pages ) {
		if ( ! is_array( $pages ) || empty( self::paths() ) || Sitemaps::type_indexable( self::TYPE ) ) {
			return $pages;
		}
		$hidden = array_flip( array_map( 'strtolower', self::paths() ) );
		return array_values(
			array_filter(
				$pages,
				static function ( $page ) use ( $hidden ) {
					if ( ! is_array( $page ) ) {
						return false;
					}
					$raw  = $page['path'] ?? ( $page['url'] ?? '' );
					$path = is_string( $raw ) ? (string) wp_parse_url( $raw, PHP_URL_PATH ) : '';
					return ! isset( $hidden[ strtolower( trim( $path, '/' ) ) ] );
				}
			)
		);
	}

	/**
	 * On a headless site the front decides whether media files have a page,
	 * whatever WordPress is set to.
	 *
	 * @param mixed $shown What WordPress itself is set to.
	 * @return mixed
	 */
	public static function media_pages( $shown ) {
		return Setup::enabled() ? ! empty( Setup::settings()['media_pages'] ) : $shown;
	}
}
