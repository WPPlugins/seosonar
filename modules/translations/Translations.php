<?php
/**
 * Translation support: hreflang alternate links for a page that Polylang or
 * WPML has translated, so search engines pair the languages together.
 *
 * The SEO title and description of each translation already come from that
 * translation's own row (each is its own post or term). This module adds the
 * links that tie them together; the per-language text needs nothing.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Translations;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. The translations are read from the plugin that holds them, on
 * the front; nothing is stored, and nothing runs without such a plugin.
 */
final class Translations {

	/**
	 * Adds the hreflang alternates to the head tags.
	 */
	public static function register(): void {
		add_filter( 'seosonar_containers', array( __CLASS__, 'add_alternates' ), 20, 1 );
	}

	/**
	 * Which translation plugin is in charge, if any.
	 */
	public static function active(): string {
		if ( function_exists( 'pll_the_languages' ) ) {
			return 'polylang';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) || has_filter( 'wpml_active_languages' ) ) {
			return 'wpml';
		}
		return '';
	}

	/**
	 * Adds one <link rel="alternate" hreflang> per language of the current
	 * page, and an x-default on the default language.
	 *
	 * @param mixed $containers The meta, links and JSON-LD being built.
	 * @return mixed
	 */
	public static function add_alternates( $containers ) {
		if ( ! is_array( $containers ) || is_admin() ) {
			return $containers;
		}
		$tool = self::active();
		if ( '' === $tool ) {
			return $containers;
		}
		$alternates = 'polylang' === $tool ? self::polylang() : self::wpml();

		/**
		 * Filters the hreflang alternates of the current page.
		 *
		 * @param array  $alternates List of array{hreflang:string,url:string,default:bool}.
		 * @param string $tool       The translation plugin: polylang or wpml.
		 */
		$alternates = apply_filters( 'seosonar_hreflang_alternates', $alternates, $tool );
		if ( ! is_array( $alternates ) || count( $alternates ) < 2 ) {
			return $containers; // One language alone needs no alternates.
		}
		if ( ! isset( $containers['links'] ) || ! is_array( $containers['links'] ) ) {
			$containers['links'] = array();
		}

		$default = '';
		$seen    = array();
		foreach ( $alternates as $alternate ) {
			if ( ! is_array( $alternate ) || empty( $alternate['hreflang'] ) || empty( $alternate['url'] ) || ! is_string( $alternate['hreflang'] ) || ! is_string( $alternate['url'] ) ) {
				continue;
			}
			$code = self::code( $alternate['hreflang'] );
			if ( '' === $code || isset( $seen[ $code ] ) ) {
				continue;
			}
			$seen[ $code ]         = true;
			$containers['links'][] = array(
				'rel'      => 'alternate',
				'hreflang' => $code,
				'href'     => $alternate['url'],
			);
			if ( ! empty( $alternate['default'] ) && '' === $default ) {
				$default = $alternate['url'];
			}
		}
		if ( '' !== $default ) {
			$containers['links'][] = array(
				'rel'      => 'alternate',
				'hreflang' => 'x-default',
				'href'     => $default,
			);
		}
		return $containers;
	}

	/**
	 * A clean hreflang code: a language, maybe a region (fr, fr-FR).
	 *
	 * @param string $raw As the plugin gives it (fr_FR or fr-FR).
	 */
	private static function code( string $raw ): string {
		$raw = str_replace( '_', '-', trim( $raw ) );
		return 1 === preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $raw ) ? $raw : '';
	}

	/**
	 * The languages of the current page, read from Polylang.
	 *
	 * @return array<int,array{hreflang:string,url:string,default:bool}>
	 */
	private static function polylang(): array {
		$list = pll_the_languages(
			array(
				'raw'                   => 1,
				'hide_if_no_translation' => 1,
			)
		);
		if ( ! is_array( $list ) ) {
			return array();
		}
		$default = function_exists( 'pll_default_language' ) ? (string) pll_default_language( 'slug' ) : '';
		$out     = array();
		foreach ( $list as $language ) {
			if ( ! is_array( $language ) || empty( $language['url'] ) || ! empty( $language['no_translation'] ) ) {
				continue;
			}
			$code = '';
			foreach ( array( 'w3c', 'locale', 'slug' ) as $key ) {
				if ( ! empty( $language[ $key ] ) && is_string( $language[ $key ] ) ) {
					$code = $language[ $key ];
					break;
				}
			}
			$out[] = array(
				'hreflang' => $code,
				'url'      => (string) $language['url'],
				'default'  => ! empty( $language['slug'] ) && $language['slug'] === $default,
			);
		}
		return $out;
	}

	/**
	 * The languages of the current page, read from WPML.
	 *
	 * @return array<int,array{hreflang:string,url:string,default:bool}>
	 */
	private static function wpml(): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the filter WPML documents for other plugins to read its languages.
		$list = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 1 ) );
		if ( ! is_array( $list ) ) {
			return array();
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the filter WPML documents for other plugins to read its default language.
		$default = (string) apply_filters( 'wpml_default_language', null );
		$out     = array();
		foreach ( $list as $key => $language ) {
			if ( ! is_array( $language ) || empty( $language['url'] ) || ! empty( $language['missing'] ) ) {
				continue;
			}
			$code = '';
			foreach ( array( 'default_locale', 'language_code' ) as $field ) {
				if ( ! empty( $language[ $field ] ) && is_string( $language[ $field ] ) ) {
					$code = $language[ $field ];
					break;
				}
			}
			$slug  = ! empty( $language['language_code'] ) ? (string) $language['language_code'] : (string) $key;
			$out[] = array(
				'hreflang' => $code,
				'url'      => (string) $language['url'],
				'default'  => '' !== $default && $slug === $default,
			);
		}
		return $out;
	}
}
