<?php
/**
 * The codes of a product, gathered in one tab of its edit screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Meta_Store;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds two tabs to the data of a product, each with the icon and the name
 * of SEOsonar at its head.
 *
 * "Product codes": the SKU, the GTIN with its kind and whether it is valid,
 * the brand, and a field for the MPN. The SKU and the GTIN stay where
 * WooCommerce keeps them (Inventory): the tab shows them, it does not store
 * a second copy that could disagree. The MPN is the one code WooCommerce has
 * no field for; it is kept with the SEO values of the product, in the
 * plugin's own table.
 *
 * "Variation SEO", for a variable product: an empty frame that the module of
 * the variations fills with the list of its choices.
 */
final class Product_Codes {

	const KEY    = 'mpn';
	const FIELD  = 'seosonar_mpn';
	const NONCE  = 'seosonar_codes_nonce';
	const ACTION = 'seosonar_product_codes';
	const TAB    = 'seosonar_product_data';

	/**
	 * The second tab, for the variations of a variable product (0.49.0).
	 */
	const TAB_VARIATIONS = 'seosonar_variation_data';

	/**
	 * Longest MPN kept, in characters.
	 */
	const MAX_MPN = 70;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'tab' ), 80 );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ), 10, 1 );
	}

	/**
	 * Manufacturer part number of a product, empty when none was given.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function mpn( \WC_Product $product ): string {
		$extra = Meta_Store::get( 'post', (int) $product->get_id() )['extra'];
		return isset( $extra[ self::KEY ] ) && is_scalar( $extra[ self::KEY ] ) ? self::clean( (string) $extra[ self::KEY ] ) : '';
	}

	/**
	 * An MPN as it is kept: one line of plain text.
	 *
	 * @param mixed $raw Value typed.
	 */
	public static function clean( $raw ): string {
		return Settings::clean_text( $raw, self::MAX_MPN );
	}

	/**
	 * Which kind of GTIN a valid code is.
	 *
	 * @param string $gtin Digits of a valid GTIN.
	 */
	public static function kind( string $gtin ): string {
		switch ( strlen( $gtin ) ) {
			case 8:
				return 'GTIN-8 (EAN-8)';
			case 12:
				return 'GTIN-12 (UPC)';
			case 13:
				return in_array( substr( $gtin, 0, 3 ), array( '978', '979' ), true ) ? 'GTIN-13 (ISBN)' : 'GTIN-13 (EAN)';
			case 14:
				return 'GTIN-14 (ITF-14)';
		}
		return '';
	}

	/**
	 * Adds the tab.
	 *
	 * @param mixed $tabs Tabs of the product data box.
	 * @return mixed
	 */
	public static function tab( $tabs ) {
		if ( ! is_array( $tabs ) ) {
			return $tabs;
		}
		// Two tabs, each named after what it holds (0.49.0): the codes of
		// the product, and the list of its variations for search engines.
		$tabs['seosonar'] = array(
			'label'    => __( 'Product codes', 'seosonar' ),
			'target'   => self::TAB,
			'class'    => array(),
			'priority' => 80,
		);
		$tabs['seosonar_variations'] = array(
			'label'    => __( 'Variation SEO', 'seosonar' ),
			'target'   => self::TAB_VARIATIONS,
			// WooCommerce shows it for a variable product only.
			'class'    => array( 'show_if_variable' ),
			'priority' => 81,
		);
		return $tabs;
	}

	/**
	 * The head of a tab: the icon and the name of SEOsonar, then what the
	 * tab holds. The icon is a CSS background drawn in the code.
	 *
	 * @param string $title What the tab holds.
	 */
	private static function head( string $title ): void {
		echo '<div class="nxp-tab-head"><span class="nxp-tab-brand"><span class="nxp-tab-seo">SEO</span>sonar</span><span class="nxp-tab-title">' . esc_html( $title ) . '</span></div>';
	}

	/**
	 * Prints the two tabs.
	 */
	public static function panel(): void {
		global $post, $product_object;

		$product = $product_object instanceof \WC_Product ? $product_object : null;
		if ( null === $product && $post instanceof \WP_Post ) {
			$found   = wc_get_product( (int) $post->ID );
			$product = $found instanceof \WC_Product ? $found : null;
		}
		if ( null === $product ) {
			return;
		}

		$sku   = trim( (string) $product->get_sku() );
		$typed = is_callable( array( $product, 'get_global_unique_id' ) ) ? trim( (string) $product->get_global_unique_id() ) : '';
		$gtin  = Product_Data::gtin( $product );
		$brand = Product_Data::brand( $product );
		$none  = __( 'Not set', 'seosonar' );

		echo '<div id="' . esc_attr( self::TAB ) . '" class="panel woocommerce_options_panel hidden">';
		self::head( __( 'Product codes', 'seosonar' ) );
		echo '<div class="options_group nxp-codes">';
		wp_nonce_field( self::ACTION, self::NONCE, false );

		echo '<p class="nxp-codes-intro">' . esc_html__( 'The codes search engines use to recognize this product. They go into its product data.', 'seosonar' ) . '</p>';
		echo '<div class="nxp-code-list">';

		self::row(
			__( 'SKU', 'seosonar' ),
			'' !== $sku ? $sku : $none,
			'' !== $sku ? 'good' : 'warn',
			__( 'Typed in the Inventory tab.', 'seosonar' )
		);

		if ( '' !== $gtin ) {
			$state = 'good';
			$shown = $gtin;
			/* translators: %s: kind of code, GTIN-13 (EAN) for example. */
			$note = sprintf( __( 'Valid %s. Typed in the Inventory tab.', 'seosonar' ), self::kind( $gtin ) );
		} elseif ( '' !== $typed ) {
			$state = 'bad';
			$shown = $typed;
			$note  = __( 'Not a valid GTIN (wrong length or check digit): it is left out of the product data. Correct it in the Inventory tab.', 'seosonar' );
		} else {
			$state = 'warn';
			$shown = $none;
			$note  = __( 'Typed in the Inventory tab. One field takes every kind: EAN, UPC, GTIN-14, ISBN.', 'seosonar' );
		}
		self::row( __( 'GTIN (EAN, UPC)', 'seosonar' ), $shown, $state, $note );

		$variations = self::variations( $product );
		if ( null !== $variations ) {
			self::row(
				__( 'Variations', 'seosonar' ),
				/* translators: 1: number of variations with a GTIN, 2: number of variations. */
				sprintf( __( '%1$s of %2$s with a GTIN', 'seosonar' ), number_format_i18n( $variations[0] ), number_format_i18n( $variations[1] ) ),
				$variations[0] >= $variations[1] ? 'good' : 'warn',
				__( 'Each variation has its own GTIN field.', 'seosonar' )
			);
		}

		self::row(
			__( 'Brand', 'seosonar' ),
			'' !== $brand ? $brand : $none,
			'' !== $brand ? 'good' : 'warn',
			__( 'Taken from the brand of the product.', 'seosonar' )
		);

		// The one code typed here: a line like the others, with a field in place of the value.
		printf(
			'<div class="nxp-code-row nxp-code-row-field"><div class="nxp-code-what"><label class="nxp-code-name" for="nxp-field-mpn">%1$s</label><span class="nxp-code-note">%5$s</span></div><input type="text" id="nxp-field-mpn" name="%2$s" value="%3$s" maxlength="%4$d" autocomplete="off" /></div>',
			esc_html__( 'MPN', 'seosonar' ),
			esc_attr( self::FIELD ),
			esc_attr( self::mpn( $product ) ),
			(int) self::MAX_MPN,
			esc_html__( 'Manufacturer part number: the reference the maker gives the product. Leave empty when there is none.', 'seosonar' )
		);

		echo '</div></div>';

		/**
		 * Fires inside the "Product codes" tab of a product, after its codes.
		 * What is printed here is saved with the product, under the nonce
		 * of the tab.
		 *
		 * @param \WC_Product $product Product being edited.
		 */
		do_action( 'seosonar_wc_product_tab', $product );

		echo '</div>';

		// The second tab. It is part of the same form as the first: what is
		// typed in it is saved with the product, under the same nonce.
		echo '<div id="' . esc_attr( self::TAB_VARIATIONS ) . '" class="panel woocommerce_options_panel hidden">';
		self::head( __( 'Variation SEO', 'seosonar' ) );

		/**
		 * Fires inside the "Variation SEO" tab of a product.
		 *
		 * @param \WC_Product $product Product being edited.
		 */
		do_action( 'seosonar_wc_variation_tab', $product );

		echo '</div>';
	}

	/**
	 * One line of the tab: the name of a code with, under it, where it comes
	 * from, and its value in a badge whose colour says its state: green when
	 * it is there, grey when it is not set, red when it is wrong.
	 *
	 * @param string $label Name of the code.
	 * @param string $value Its value.
	 * @param string $state good, warn or bad.
	 * @param string $note  Where it comes from.
	 */
	private static function row( string $label, string $value, string $state, string $note ): void {
		printf(
			'<div class="nxp-code-row"><div class="nxp-code-what"><span class="nxp-code-name">%1$s</span><span class="nxp-code-note">%4$s</span></div><span class="nxp-code is-%2$s">%3$s</span></div>',
			esc_html( $label ),
			esc_attr( in_array( $state, array( 'good', 'warn', 'bad' ), true ) ? $state : 'warn' ),
			esc_html( $value ),
			esc_html( $note )
		);
	}

	/**
	 * How many variations of a variable product carry a valid GTIN.
	 *
	 * @param \WC_Product $product Product.
	 * @return int[]|null With a GTIN, in all; null for a product without variations.
	 */
	private static function variations( \WC_Product $product ): ?array {
		if ( ! is_callable( array( $product, 'get_children' ) ) || ! $product->is_type( 'variable' ) ) {
			return null;
		}
		$children = array_slice( array_map( 'absint', (array) $product->get_children() ), 0, 100 );
		if ( empty( $children ) ) {
			return null;
		}
		$with = 0;
		foreach ( $children as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child instanceof \WC_Product && '' !== Product_Data::gtin( $child ) ) {
				++$with;
			}
		}
		return array( $with, count( $children ) );
	}

	/**
	 * Saves the MPN with the product. WooCommerce calls this while it
	 * saves the product itself, after its own checks; the tab's own nonce
	 * and the right to edit the product are checked again here.
	 *
	 * @param mixed $product Product being saved.
	 */
	public static function save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', (int) $product->get_id() ) || ! \SEOsonar\Roles::box() || ! isset( $_POST[ self::FIELD ] ) || ! is_scalar( $_POST[ self::FIELD ] ) ) {
			return;
		}

		$mpn = self::clean( wp_strip_all_tags( wp_unslash( $_POST[ self::FIELD ] ) ) );
		// Kept with the SEO values of the product, in the plugin's own table:
		// nothing is written among the product's own fields.
		$id    = (int) $product->get_id();
		$extra = Meta_Store::get( 'post', $id )['extra'];
		if ( '' === $mpn ) {
			unset( $extra[ self::KEY ] );
		} else {
			$extra[ self::KEY ] = $mpn;
		}
		Meta_Store::save( 'post', $id, array( 'extra' => $extra ) );
	}
}
