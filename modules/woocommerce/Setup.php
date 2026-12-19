<?php
/**
 * WooCommerce module: bootstrap and settings.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the module and owns its settings.
 */
final class Setup {

	const ID = 'woocommerce';

	/**
	 * Default settings.
	 */
	const DEFAULTS = array(
		'schema_enabled'     => true,
		'replace_wc_schema'  => true,
		'offers_in_schema'   => true,
		'price_tax'          => 'shop',
		'brand_source'       => '',
		'sku_as_mpn'         => false,
		'item_condition'     => '',
		'reviews_in_schema'  => true,
		'breadcrumbs_schema' => true,
		'noindex_filtered'   => true,
		// Real Variation SEO: off until the owner switches it on, and no
		// attribute counts until the owner names it.
		'variants_enabled'    => false,
		'variants_own_pages'  => false,
		'variants_choices'    => true,
		'variant_on'          => array(),
		'variant_named'       => array(),
		'variant_types'       => array(),
		'variant_title'       => Variants::DEFAULT_TITLE,
		'variant_description' => Variants::DEFAULT_DESCRIPTION,
		// Filter pages: off until the owner switches them on, and no
		// combination is a page until a rule names it. The rules have a
		// row of their own in the storage (Filter_Pages::RULES): the
		// settings only hold small trees of plain values.
		'filters_enabled'     => false,
		'filters_min'         => 2,
		'filters_title'       => Filter_Pages::DEFAULT_TITLE,
		'filters_description' => Filter_Pages::DEFAULT_DESCRIPTION,
	);

	/**
	 * Settings stored as booleans.
	 */
	const BOOLEANS = array( 'schema_enabled', 'replace_wc_schema', 'offers_in_schema', 'sku_as_mpn', 'reviews_in_schema', 'breadcrumbs_schema', 'noindex_filtered', 'variants_enabled', 'variants_own_pages', 'variants_choices', 'filters_enabled' );

	/**
	 * Price modes: as the shop displays them, always with tax, always without.
	 */
	const PRICE_MODES = array( 'shop', 'incl', 'excl' );

	/**
	 * Item conditions, setting value => schema.org term.
	 */
	const CONDITIONS = array(
		'new'         => 'NewCondition',
		'used'        => 'UsedCondition',
		'refurbished' => 'RefurbishedCondition',
	);

	/**
	 * Taxonomies tried, in order, when the brand source is left on automatic.
	 */
	const BRAND_CANDIDATES = array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'pa_brand', 'pa_marque' );

	/**
	 * Registers every hook of the module.
	 */
	public static function init(): void {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
		add_filter( 'seosonar_sanitize_modules', array( __CLASS__, 'sanitize' ), 10, 2 );

		Product_Data::init();
		Pages::init();
		Breadcrumbs::init();
		Edit_Panel::init();
		Product_Codes::init();
		Product_Schema::init();
		Variants::init();
		Variants_Admin::init();
		Filter_Pages::init();
		Catalog_Health::init();

		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * This plugin never touches orders, so it is safe with High-Performance
	 * Order Storage. Saying so keeps WooCommerce from listing it as unknown.
	 */
	public static function declare_compatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SEOSONAR_FILE, true );
		}
	}

	/**
	 * Current settings of the module.
	 */
	public static function settings(): array {
		return Settings::module( self::ID, self::DEFAULTS );
	}

	/**
	 * Sanitises the module's part of the settings form.
	 *
	 * @param mixed $modules Stored settings of every module.
	 * @param mixed $raw     Raw module settings from the request.
	 * @return array
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( ! is_array( $raw ) || ! isset( $raw[ self::ID ] ) || ! is_array( $raw[ self::ID ] ) ) {
			return $modules;
		}

		$input   = $raw[ self::ID ];
		$current = self::settings();

		foreach ( self::BOOLEANS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = wp_validate_boolean( $input[ $key ] );
			}
		}

		if ( isset( $input['price_tax'] ) && in_array( $input['price_tax'], self::PRICE_MODES, true ) ) {
			$current['price_tax'] = $input['price_tax'];
		}

		if ( array_key_exists( 'item_condition', $input ) ) {
			$condition                 = is_string( $input['item_condition'] ) ? $input['item_condition'] : '';
			$current['item_condition'] = isset( self::CONDITIONS[ $condition ] ) ? $condition : '';
		}

		if ( array_key_exists( 'brand_source', $input ) ) {
			$source                  = is_string( $input['brand_source'] ) ? $input['brand_source'] : '';
			$current['brand_source'] = isset( Product_Data::brand_sources()[ $source ] ) ? $source : '';
		}

		$before  = self::settings();
		$current = Variants_Admin::sanitize( $current, $input );
		$current = Filter_Pages_Admin::sanitize( $current, $input );

		$modules[ self::ID ] = $current;

		// The sitemap lists the variations that have their own page: a
		// change of these settings changes that list.
		Filter_Pages::reset();
		foreach ( array( 'variants_enabled', 'variants_own_pages', 'variant_on', 'filters_enabled', 'filters_min' ) as $key ) {
			if ( $before[ $key ] !== $current[ $key ] ) {
				\SEOsonar\Sitemaps::mark( array( \SEOsonar\Sitemaps::EXTRA ) );
				break;
			}
		}
		return $modules;
	}
}
