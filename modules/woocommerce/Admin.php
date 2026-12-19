<?php
/**
 * WooCommerce screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * The module's own screen in the plugin menu. Saving goes through the core
 * form handler (capability and nonce checked there) and Setup::sanitize().
 */
final class Admin {

	const SLUG = 'seosonar-woocommerce';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_admin_pages', array( __CLASS__, 'pages' ) );
		add_filter( 'seosonar_dashboard_modules', array( __CLASS__, 'dashboard_module' ) );
	}

	/**
	 * Adds the screen to the menu.
	 *
	 * @param mixed $pages Screens.
	 * @return array
	 */
	public static function pages( $pages ) {
		if ( ! is_array( $pages ) ) {
			$pages = array();
		}
		$pages[ self::SLUG ] = array(
			'title'    => 'WooCommerce',
			'callback' => array( __CLASS__, 'page' ),
			'form'     => true,
			'order'    => 30,
			'group'    => 'shop',
		);
		return $pages;
	}

	/**
	 * Lists the module on the dashboard, right after the core engine.
	 *
	 * @param mixed $modules Modules.
	 * @return array
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$entry = array(
			'woocommerce' => array(
				'name'  => 'WooCommerce',
				'text'  => __( 'Product data, variations, breadcrumbs, product tokens, shop pages', 'seosonar' ),
				'state' => 'active',
			),
		);
		return array_slice( $modules, 0, 1, true ) + $entry + array_slice( $modules, 1, null, true );
	}

	/**
	 * Field name of a module setting.
	 *
	 * @param string $key Setting key.
	 */
	private static function name( string $key ): string {
		return 'seosonar[modules][' . Setup::ID . '][' . $key . ']';
	}

	/**
	 * Prints the screen.
	 */
	public static function page(): void {
		$settings = Setup::settings();

		Settings_Page::card_open( __( 'Product data', 'seosonar' ), __( 'The structured data search engines read to show price, stock and stars under your products.', 'seosonar' ), 'woocommerce-product-data' );
		Settings_Page::switch_row( self::name( 'schema_enabled' ), ! empty( $settings['schema_enabled'] ), __( 'Product Structured Data', 'seosonar' ), __( 'Adds it to product pages: name, images, SKU, GTIN, brand, category, price, stock and reviews.', 'seosonar' ) );
		Settings_Page::switch_row( self::name( 'replace_wc_schema' ), ! empty( $settings['replace_wc_schema'] ), __( 'Replace WooCommerce Structured Data', 'seosonar' ), __( 'Removes the structured data WooCommerce prints itself, so a page never carries two copies. Only applies while the tags are printed in the page head.', 'seosonar' ) );
		Settings_Page::switch_row( self::name( 'reviews_in_schema' ), ! empty( $settings['reviews_in_schema'] ), __( 'Ratings and Reviews', 'seosonar' ), __( 'Includes the average rating and the latest reviews.', 'seosonar' ) );
		Settings_Page::switch_row( self::name( 'breadcrumbs_schema' ), ! empty( $settings['breadcrumbs_schema'] ), __( 'Breadcrumb Structured Data', 'seosonar' ), __( 'On products and product listings: home, then the deepest category of the product, then the product.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Price', 'seosonar' ), '', 'woocommerce-price' );
		Settings_Page::switch_row( self::name( 'offers_in_schema' ), ! empty( $settings['offers_in_schema'] ), __( 'Price and Stock', 'seosonar' ), __( 'Includes price and stock in the product data. Switch off when your prices are hidden from visitors who are not logged in: structured data is public.', 'seosonar' ) );
		Settings_Page::field_open( __( 'Price Shown', 'seosonar' ), 'nx-wc-price-tax' );
		?>
		<select id="nx-wc-price-tax" name="<?php echo esc_attr( self::name( 'price_tax' ) ); ?>">
			<option value="shop" <?php selected( $settings['price_tax'], 'shop' ); ?>><?php esc_html_e( 'As displayed in the shop', 'seosonar' ); ?></option>
			<option value="incl" <?php selected( $settings['price_tax'], 'incl' ); ?>><?php esc_html_e( 'Always including tax', 'seosonar' ); ?></option>
			<option value="excl" <?php selected( $settings['price_tax'], 'excl' ); ?>><?php esc_html_e( 'Always excluding tax', 'seosonar' ); ?></option>
		</select>
		<p class="description">
			<?php
			printf(
				/* translators: %s: the price token. */
				esc_html__( 'Used by the Product data and by the %s token. Choose a fixed mode when visitors can switch the shop between prices with and without tax.', 'seosonar' ),
				'<code>%price%</code>'
			);
			?>
		</p>
		<?php
		Settings_Page::field_close();
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Product identity', 'seosonar' ), '', 'woocommerce-identity' );
		Settings_Page::field_open( __( 'Brand', 'seosonar' ), 'nx-wc-brand' );
		?>
		<select id="nx-wc-brand" name="<?php echo esc_attr( self::name( 'brand_source' ) ); ?>">
			<option value="" <?php selected( $settings['brand_source'], '' ); ?>><?php esc_html_e( 'Automatic', 'seosonar' ); ?></option>
			<?php foreach ( Product_Data::brand_sources() as $taxonomy => $label ) : ?>
				<option value="<?php echo esc_attr( $taxonomy ); ?>" <?php selected( $settings['brand_source'], $taxonomy ); ?>><?php echo esc_html( $label . ' (' . $taxonomy . ')' ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
		Settings_Page::field_close( __( 'Where the brand of a product is stored. Automatic looks for WooCommerce brands, then for an attribute named "brand" or "marque".', 'seosonar' ) );

		Settings_Page::switch_row( self::name( 'sku_as_mpn' ), ! empty( $settings['sku_as_mpn'] ), __( 'SKU as Manufacturer Part Number', 'seosonar' ), __( 'Switch on only when your SKUs are exactly the references printed by the manufacturer. The SKU is then also sent as "mpn".', 'seosonar' ) );

		Settings_Page::field_open( __( 'Condition', 'seosonar' ), 'nx-wc-condition' );
		?>
		<select id="nx-wc-condition" name="<?php echo esc_attr( self::name( 'item_condition' ) ); ?>">
			<option value="" <?php selected( $settings['item_condition'], '' ); ?>><?php esc_html_e( 'Not stated', 'seosonar' ); ?></option>
			<option value="new" <?php selected( $settings['item_condition'], 'new' ); ?>><?php esc_html_e( 'New', 'seosonar' ); ?></option>
			<option value="used" <?php selected( $settings['item_condition'], 'used' ); ?>><?php esc_html_e( 'Used', 'seosonar' ); ?></option>
			<option value="refurbished" <?php selected( $settings['item_condition'], 'refurbished' ); ?>><?php esc_html_e( 'Refurbished', 'seosonar' ); ?></option>
		</select>
		<?php
		Settings_Page::field_close( __( 'Applies to every product of the shop.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Listings', 'seosonar' ), '', 'woocommerce-listings' );
		Settings_Page::switch_row( self::name( 'noindex_filtered' ), ! empty( $settings['noindex_filtered'] ), __( 'Noindex Filtered Listings', 'seosonar' ), __( 'Product listings opened with a price, attribute, rating or sort parameter are kept out of search engines.', 'seosonar' ) );
		Settings_Page::card_close();

		Variants_Admin::card( $settings );
		Filter_Pages_Admin::card( $settings );
	}
}
