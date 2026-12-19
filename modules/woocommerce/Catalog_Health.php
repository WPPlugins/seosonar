<?php
/**
 * Catalogue checks for the dashboard.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the published products that miss what search engines ask of a
 * product: an image, a price, a GTIN, a brand.
 */
final class Catalog_Health {

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_health_checks', array( __CLASS__, 'checks' ) );
	}

	/**
	 * Adds the product checks.
	 *
	 * @param mixed $checks Checks so far.
	 * @return array
	 */
	public static function checks( $checks ) {
		global $wpdb;

		if ( ! is_array( $checks ) ) {
			$checks = array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one count, remembered for a while by the caller.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = 'product' AND post_status = 'publish'", $wpdb->posts ) );
		if ( $total < 1 ) {
			return $checks;
		}

		$checks[] = array(
			'id'      => 'wc_image',
			'label'   => __( 'Products with an image', 'seosonar' ),
			'hint'    => __( 'Search engines only show rich product results for products that have an image.', 'seosonar' ),
			'total'   => $total,
			'missing' => self::without_meta( '_thumbnail_id', '0' ),
		);
		$checks[] = array(
			'id'      => 'wc_price',
			'label'   => __( 'Products with a price', 'seosonar' ),
			'hint'    => __( 'Without a price a product has no offer, so no price or stock in search results.', 'seosonar' ),
			'total'   => $total,
			'missing' => self::without_meta( '_price', '' ),
		);

		// The GTIN field exists since WooCommerce 9.2.
		if ( method_exists( '\WC_Product', 'get_global_unique_id' ) ) {
			$checks[] = array(
				'id'      => 'wc_gtin',
				'label'   => __( 'Products with a GTIN', 'seosonar' ),
				'hint'    => __( 'The EAN or UPC bar code lets search engines match your product with certainty. Filled in the Inventory tab of the product.', 'seosonar' ),
				'total'   => $total,
				'missing' => self::without_meta( '_global_unique_id', '' ),
			);
		}

		$taxonomies = self::brand_taxonomies();
		if ( ! empty( $taxonomies ) ) {
			$checks[] = array(
				'id'      => 'wc_brand',
				'label'   => __( 'Products with a brand', 'seosonar' ),
				'hint'    => __( 'The brand is part of what identifies a product for search engines.', 'seosonar' ),
				'total'   => $total,
				'missing' => self::without_terms( $taxonomies ),
			);
		}

		return $checks;
	}

	/**
	 * Taxonomies that hold the brand on this site.
	 *
	 * @return string[]
	 */
	private static function brand_taxonomies(): array {
		$source = (string) Setup::settings()['brand_source'];
		$names  = '' !== $source ? array( $source ) : Setup::BRAND_CANDIDATES;
		return array_values( array_filter( $names, 'taxonomy_exists' ) );
	}

	/**
	 * Published products with no usable value for a meta key.
	 *
	 * @param string $key   Meta key.
	 * @param string $empty A second value that counts as empty ("0" for an attachment ID).
	 */
	private static function without_meta( string $key, string $empty ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one count, remembered for a while by the caller.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i p WHERE p.post_type = 'product' AND p.post_status = 'publish' AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '' AND m.meta_value <> %s )",
				$wpdb->posts,
				$wpdb->postmeta,
				$key,
				$empty
			)
		);
	}

	/**
	 * Published products with no term in any of the given taxonomies.
	 *
	 * @param string[] $taxonomies Taxonomy names.
	 */
	private static function without_terms( array $taxonomies ): int {
		global $wpdb;

		$in = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a list of %s placeholders; one count, remembered for a while by the caller.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i p WHERE p.post_type = 'product' AND p.post_status = 'publish' AND NOT EXISTS ( SELECT 1 FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = p.ID AND tt.taxonomy IN ($in) )",
				array_merge( array( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy ), $taxonomies )
			)
		);
		// phpcs:enable
	}
}
