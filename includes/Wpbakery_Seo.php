<?php
/**
 * WPBakery Page Builder's own SEO panel, beside SEOsonar.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Since its version 7.7, WPBakery Page Builder has an "SEO" button of its
 * own. What is typed there is printed in the head of the page: a meta
 * description, and the tags social networks read. With SEOsonar writing
 * the tags of the same page, a visitor's browser received both (measured
 * on 18/11/2026 with WPBakery 8.0: two meta descriptions, every social tag
 * twice, with different texts).
 *
 * On a site where SEOsonar writes the tags, there is one voice per page:
 * WPBakery finds nothing to print. What was typed in its panel is not
 * touched: it stays stored, and the Import screen copies it into
 * SEOsonar ("WPBakery SEO").
 *
 * Since 0.75.0 its "SEO" button is not offered in its two editors on such
 * a site: what would be typed there is shown nowhere. One SEO button is
 * left, the one whose texts reach the page. Its panel stays in the page
 * of the editor, closed, so that a save by WPBakery sends what it holds
 * exactly as before and its stored row is never emptied.
 */
final class Wpbakery_Seo {

	/** Where WPBakery keeps what its panel holds for a page. */
	const META = '_wpb_post_custom_seo_settings';

	/** How many pages hold a text in that panel that SEOsonar does not have: counted once, kept an hour at most. */
	const TEMP = 'seosonar_wpbakery_waiting';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		// WPBakery looks at what its panel holds on "wp", at 10: this comes first.
		add_action( 'wp', array( __CLASS__, 'silence' ), 0 );
		if ( is_admin() ) {
			// WPBakery adds its button to the bars of its two editors at 11: this comes after.
			add_filter( 'vc_nav_controls', array( __CLASS__, 'one_button' ), 12 );
			add_filter( 'vc_nav_front_controls', array( __CLASS__, 'one_button' ), 12 );
			// Its panel was saved or emptied: what waits there is counted again.
			foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
				add_action( $hook, array( __CLASS__, 'changed' ), 10, 3 );
			}
		}
	}

	/**
	 * Forgets the kept count when the row of WPBakery's panel changes.
	 *
	 * @param mixed $meta_id   Row ID, or IDs.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Name of the row.
	 */
	public static function changed( $meta_id, $object_id, $meta_key ): void {
		if ( self::META === $meta_key ) {
			Store::delete_temp( self::TEMP );
		}
	}

	/**
	 * Whether this site is one where WPBakery's own tags are held back:
	 * WPBakery is active and SEOsonar writes the tags.
	 */
	public static function on(): bool {
		if ( ! defined( 'WPB_VC_VERSION' ) || ! Settings::get( 'render_enabled' ) ) {
			return false;
		}
		/**
		 * Filters whether the tags of WPBakery's own SEO panel are held
		 * back where SEOsonar writes the tags of the page. Return false to
		 * let both print theirs.
		 *
		 * @param bool $silence Whether to hold them back.
		 */
		return (bool) apply_filters( 'seosonar_silence_wpbakery_seo', true );
	}

	/**
	 * Whether WPBakery's own tags are held back on this request: a page
	 * shown to a visitor, on such a site.
	 */
	public static function speaks_alone(): bool {
		if ( is_admin() ) {
			return false;
		}
		// WPBakery prints its tags on a plain view of a page only, not inside its own editor: nothing is changed there.
		if ( function_exists( 'vc_mode' ) && 'page' !== vc_mode() ) {
			return false;
		}
		return self::on();
	}

	/**
	 * Takes WPBakery's own "SEO" button out of the bar of its editors,
	 * where its texts are held back. Every other control is left as it
	 * is, in its order.
	 *
	 * @param mixed $controls Controls of the bar: a list of ( name, HTML ).
	 * @return mixed
	 */
	public static function one_button( $controls ) {
		if ( ! is_array( $controls ) || ! self::on() ) {
			return $controls;
		}
		$kept = array();
		foreach ( $controls as $control ) {
			if ( is_array( $control ) && isset( $control[0] ) && 'seo' === $control[0] ) {
				continue;
			}
			$kept[] = $control;
		}
		return $kept;
	}

	/**
	 * From here to the end of the page, WPBakery reads an empty panel.
	 */
	public static function silence(): void {
		if ( self::speaks_alone() ) {
			add_filter( 'get_post_metadata', array( __CLASS__, 'nothing' ), 10, 4 );
		}
	}

	/**
	 * Answers "nothing" for the row of WPBakery's panel, and leaves every
	 * other value alone.
	 *
	 * @param mixed  $value     Null, or what another filter answered.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Name asked for.
	 * @param bool   $single    Whether one value is asked for.
	 * @return mixed
	 */
	public static function nothing( $value, $object_id, $meta_key, $single ) {
		if ( self::META !== $meta_key ) {
			return $value;
		}
		return $single ? '' : array();
	}
}
