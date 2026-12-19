<?php
/**
 * Import: turns the variables of another plugin into ours.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Text written for another plugin, made right for SEOsonar.
 */
final class Convert {

	/**
	 * Their variable => ours, by source. A variable that is not listed
	 * has no match here and is taken out of the text.
	 */
	const MAP = array(
		'yoast'    => array( 'title' => 'title', 'term_title' => 'title', 'sitename' => 'sitename', 'sitedesc' => 'tagline', 'sep' => 'sep', 'excerpt' => 'excerpt', 'excerpt_only' => 'excerpt', 'category_description' => 'excerpt', 'tag_description' => 'excerpt', 'term_description' => 'excerpt', 'category' => 'category', 'primary_category' => 'category', 'page' => 'page', 'pagenumber' => 'pagenumber', 'date' => 'date', 'currentyear' => 'year', 'name' => 'author', 'parent_title' => 'parent_title', 'searchphrase' => 'searchphrase' ),
		'rankmath' => array( 'title' => 'title', 'term' => 'title', 'seo_title' => 'title', 'sitename' => 'sitename', 'sitedesc' => 'tagline', 'sep' => 'sep', 'excerpt' => 'excerpt', 'excerpt_only' => 'excerpt', 'seo_description' => 'excerpt', 'term_description' => 'excerpt', 'category' => 'category', 'categories' => 'category', 'primary_category' => 'category', 'page' => 'page', 'pagenumber' => 'pagenumber', 'date' => 'date', 'currentyear' => 'year', 'name' => 'author', 'parent_title' => 'parent_title', 'search_query' => 'searchphrase' ),
		'seopress' => array( 'post_title' => 'title', 'title' => 'title', 'term_title' => 'title', '_category_title' => 'title', 'tag_title' => 'title', 'sitetitle' => 'sitename', 'sitename' => 'sitename', 'tagline' => 'tagline', 'sitedesc' => 'tagline', 'sep' => 'sep', 'post_excerpt' => 'excerpt', '_category_description' => 'excerpt', 'tag_description' => 'excerpt', 'term_description' => 'excerpt', 'post_category' => 'category', 'post_date' => 'date', 'currentyear' => 'year', 'post_author' => 'author', 'page' => 'page', 'search_keywords' => 'searchphrase' ),
		'aioseo'   => array( 'post_title' => 'title', 'taxonomy_title' => 'title', 'site_title' => 'sitename', 'tagline' => 'tagline', 'separator_sa' => 'sep', 'post_excerpt' => 'excerpt', 'post_excerpt_only' => 'excerpt', 'taxonomy_description' => 'excerpt', 'categories' => 'category', 'page_number' => 'pagenumber', 'current_year' => 'year', 'author_name' => 'author', 'parent_title' => 'parent_title', 'search_term' => 'searchphrase' ),
		// SmartCrawl writes its variables like Yoast; SiteSEO, which descends from SEOPress, like SEOPress.
		'smartcrawl' => array( 'title' => 'title', 'term_title' => 'title', 'sitename' => 'sitename', 'sitedesc' => 'tagline', 'sep' => 'sep', 'excerpt' => 'excerpt', 'excerpt_only' => 'excerpt', 'category_description' => 'excerpt', 'tag_description' => 'excerpt', 'term_description' => 'excerpt', 'category' => 'category', 'page' => 'page', 'pagenumber' => 'pagenumber', 'date' => 'date', 'currentyear' => 'year', 'name' => 'author', 'searchphrase' => 'searchphrase' ),
		'siteseo'    => array( 'post_title' => 'title', 'term_title' => 'title', '_category_title' => 'title', 'tag_title' => 'title', 'sitetitle' => 'sitename', 'tagline' => 'tagline', 'sep' => 'sep', 'post_excerpt' => 'excerpt', '_category_description' => 'excerpt', 'tag_description' => 'excerpt', 'term_description' => 'excerpt', 'post_category' => 'category', 'post_date' => 'date', 'currentyear' => 'year', 'post_author' => 'author', 'page' => 'page', 'search_keywords' => 'searchphrase' ),
		// SureRank writes its variables %like_this%, between single percent signs.
		'surerank' => array( 'title' => 'title', 'term_title' => 'title', 'archive_title' => 'title', 'site_name' => 'sitename', 'tagline' => 'tagline', 'separator' => 'sep', 'excerpt' => 'excerpt', 'content' => 'excerpt', 'term_description' => 'excerpt', 'page' => 'page', 'published' => 'date', 'currentyear' => 'year', 'author_name' => 'author', 'search_query' => 'searchphrase' ),
		// Slim SEO writes its variables {{ like.this }}.
		'slimseo'  => array( 'post.title' => 'title', 'term.name' => 'title', 'site.title' => 'sitename', 'site.description' => 'tagline', 'sep' => 'sep', 'page' => 'page', 'post.excerpt' => 'excerpt', 'post.auto_description' => 'excerpt', 'term.description' => 'excerpt', 'term.auto_description' => 'excerpt', 'author.display_name' => 'author', 'current.year' => 'year' ),
	);

	/**
	 * A title typed whole, with the name of the site at one end ("Our
	 * cables | My Shop"): the name and the sign that parts it from the
	 * rest are taken off, since SEOsonar adds the name of the site itself.
	 * A title that is the name of the site alone is kept.
	 *
	 * @param string $title Title as it was typed.
	 */
	public static function without_site_name( string $title ): string {
		$title = trim( wp_strip_all_tags( $title ) );
		$name  = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		if ( '' === $title || '' === $name || strlen( $title ) > 4000 ) {
			return $title;
		}
		// One space between words: the two patterns below then read the title in one pass.
		$flat = preg_replace( '/\s+/u', ' ', $title );
		if ( ! is_string( $flat ) ) {
			return $title;
		}
		$sign = '[|\\-\x{2013}\x{2014}\x{00B7}\x{2022}\x{00BB}:~\/]+';
		$bare = preg_replace( '/ ' . $sign . ' ' . preg_quote( $name, '/' ) . '$/iu', '', $flat );
		if ( $bare === $flat ) {
			$bare = preg_replace( '/^' . preg_quote( $name, '/' ) . ' ' . $sign . ' /iu', '', $flat );
		}
		return is_string( $bare ) && '' !== trim( $bare ) ? trim( $bare ) : $title;
	}

	/**
	 * Converts one text.
	 *
	 * @param string $text     Text of the other plugin.
	 * @param string $source   Source.
	 * @param bool   $is_title True for a title: SEOsonar adds the name of the site itself, so it is taken off the end or the start.
	 */
	public static function text( string $text, string $source, bool $is_title ): string {
		$text = trim( wp_strip_all_tags( $text ) );
		if ( '' === $text || ! isset( self::MAP[ $source ] ) || strlen( $text ) > 4000 ) {
			return isset( self::MAP[ $source ] ) ? '' : $text;
		}
		$map  = self::MAP[ $source ];
		$swap = static function ( array $m ) use ( $map ) {
			$name = strtolower( $m[1] );
			return isset( $map[ $name ] ) ? "\x01" . $map[ $name ] . "\x01" : '';
		};
		if ( 'aioseo' === $source ) {
			// Their variables are written #like_this; a plain "#1" in a sentence is left alone.
			$text = (string) preg_replace_callback( '/#([a-z]+(?:_[a-z]+)+|tagline)\b/i', $swap, $text );
		} elseif ( 'slimseo' === $source ) {
			// {{ name }} or {{ name.part }}, with or without the spaces.
			$text = (string) preg_replace_callback( '/\{\{\s*([a-z_]+(?:\.[a-z_]+)*)\s*\}\}/i', $swap, $text );
		} elseif ( 'surerank' === $source ) {
			// %name%: letters and underscores between two percent signs. "100% sure, 50% off" has a space in between and is left alone.
			$text = (string) preg_replace_callback( '/%([a-z_]+)%/i', $swap, $text );
		} elseif ( 'rankmath' === $source ) {
			// %name% or %name(arguments)%.
			$text = (string) preg_replace_callback( '/%([a-z_]+)(?:\([^)%]*\))?%/i', $swap, $text );
		} else {
			$text = (string) preg_replace_callback( '/%%([a-z_]+)%%/i', $swap, $text );
		}
		// A percent sign of the writer is kept as it is; only our own marks become variables.
		$text = str_replace( '%', '%%', $text );
		$text = (string) preg_replace( '/\x01([a-z_]+)\x01/', '%$1%', $text );
		$text = str_replace( '%%', '%', $text );

		if ( $is_title ) {
			$text = (string) preg_replace( '/\s*%sep%\s*%sitename%\s*$/', '', $text );
			$text = (string) preg_replace( '/^\s*%sitename%\s*%sep%\s*/', '', $text );
			if ( '%sitename%' === trim( $text ) ) {
				$text = '';
			}
		}
		// What a removed variable leaves behind: doubled or dangling separators, doubled spaces.
		$text = (string) preg_replace( '/(\s*%sep%\s*){2,}/', ' %sep% ', $text );
		$text = (string) preg_replace( '/^\s*%sep%\s*|\s*%sep%\s*$/', '', $text );
		return trim( (string) preg_replace( '/\s{2,}/', ' ', $text ) );
	}
}
