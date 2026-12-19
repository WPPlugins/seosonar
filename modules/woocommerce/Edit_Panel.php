<?php
/**
 * WooCommerce: what the SEO panel shows for shop content.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Context;
use SEOsonar\Meta_Store;
use SEOsonar\Panel;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Adds price and stock to the search preview of a product, lets products
 * and shop categories carry a breadcrumb title, and tells the text check
 * that a product is short by nature.
 */
final class Edit_Panel {

	/**
	 * Below this many words a short description is called brief.
	 */
	const SHORT_DESCRIPTION_WORDS = 20;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_panel_snapshot', array( __CLASS__, 'snapshot' ), 10, 2 );
		add_filter( 'seosonar_panel_min_words', array( __CLASS__, 'min_words' ), 10, 2 );
		add_filter( 'seosonar_panel_min_images', array( __CLASS__, 'min_images' ), 10, 2 );
		add_filter( 'seosonar_panel_images', array( __CLASS__, 'images' ), 10, 2 );
		add_filter( 'seosonar_panel_checks', array( __CLASS__, 'checks' ), 10, 2 );
		add_filter( 'seosonar_readability_limits', array( __CLASS__, 'readability_limits' ), 10, 2 );
		add_filter( 'seosonar_social_type', array( __CLASS__, 'social_type' ), 10, 2 );
		add_filter( 'seosonar_social_image_id', array( __CLASS__, 'social_image_id' ), 10, 2 );
		add_filter( 'seosonar_social_tags', array( __CLASS__, 'social_tags' ), 10, 2 );
		add_filter( 'seosonar_social_labels', array( __CLASS__, 'social_labels' ), 10, 2 );
		add_filter( 'seosonar_breadcrumb_title_supported', array( __CLASS__, 'breadcrumb_title_supported' ), 10, 2 );
	}

	/**
	 * Price and stock under the description, as search engines show them
	 * when the product data carries an offer.
	 *
	 * @param mixed $snapshot Preview data.
	 * @param mixed $context  The item.
	 * @return mixed
	 */
	public static function snapshot( $snapshot, $context ) {
		if ( ! is_array( $snapshot ) || ! $context instanceof Context ) {
			return $snapshot;
		}
		$settings = Setup::settings();
		if ( empty( $settings['schema_enabled'] ) || empty( $settings['offers_in_schema'] ) ) {
			return $snapshot;
		}
		$product = Product_Data::from_context( $context );
		if ( null === $product ) {
			return $snapshot;
		}

		$details = isset( $snapshot['details'] ) && is_array( $snapshot['details'] ) ? $snapshot['details'] : array();
		$price   = Tokens::plain( Tokens::value( 'price', $context ) );
		if ( '' !== $price ) {
			$details[] = array(
				'label' => __( 'Price', 'seosonar' ),
				'value' => $price,
			);
		}

		if ( ! $product->is_in_stock() ) {
			$stock = __( 'Out of stock', 'seosonar' );
		} elseif ( 'onbackorder' === $product->get_stock_status() ) {
			$stock = __( 'On backorder', 'seosonar' );
		} else {
			$stock = __( 'In stock', 'seosonar' );
		}
		$details[] = array(
			'label' => __( 'Availability', 'seosonar' ),
			'value' => $stock,
		);

		$snapshot['details'] = $details;
		return $snapshot;
	}

	/**
	 * A product page says what it has to say in fewer words than an article.
	 *
	 * @param mixed $minimum Words wanted.
	 * @param mixed $context The item.
	 * @return mixed
	 */
	public static function min_words( $minimum, $context ) {
		if ( $context instanceof Context && $context->object instanceof \WP_Post && 'product' === $context->object->post_type ) {
			return 100;
		}
		return $minimum;
	}

	/**
	 * A product is shared as a product.
	 *
	 * @param mixed $type    Open Graph type.
	 * @param mixed $context The page.
	 * @return mixed
	 */
	public static function social_type( $type, $context ) {
		return $context instanceof Context && null !== Product_Data::from_context( $context ) ? 'product' : $type;
	}

	/**
	 * A shop category is shared with its own image.
	 *
	 * @param mixed $image_id Attachment ID so far.
	 * @param mixed $context  The page.
	 * @return mixed
	 */
	public static function social_image_id( $image_id, $context ) {
		if ( absint( $image_id ) > 0 || ! $context instanceof Context || ! $context->object instanceof \WP_Term ) {
			return $image_id;
		}
		if ( 'product_cat' !== (string) $context->object->taxonomy ) {
			return $image_id;
		}
		return absint( get_term_meta( (int) $context->object->term_id, 'thumbnail_id', true ) );
	}

	/**
	 * The price of a product, for the networks that show it.
	 *
	 * @param mixed $tags    Social tags.
	 * @param mixed $context The page.
	 * @return mixed
	 */
	public static function social_tags( $tags, $context ) {
		if ( ! is_array( $tags ) || ! $context instanceof Context ) {
			return $tags;
		}
		$product  = Product_Data::from_context( $context );
		$settings = Setup::settings();
		// These two belong to the Open Graph tags: not printed when those are off (1.0.14).
		if ( null === $product || empty( $settings['offers_in_schema'] ) || empty( \SEOsonar\Social::settings()['og'] ) ) {
			return $tags;
		}
		$prices = Product_Data::prices( $product );
		if ( '' !== (string) $prices['low'] && function_exists( 'get_woocommerce_currency' ) ) {
			$tags[] = array( 'property', 'product:price:amount', (string) $prices['low'] );
			$tags[] = array( 'property', 'product:price:currency', (string) get_woocommerce_currency() );
		}
		return $tags;
	}

	/**
	 * The two lines shown under a shared link of a product: its price and
	 * whether it is in stock (1.0.14). The price only where the shop lets
	 * search engines see it, and as the shop shows it (with or without tax).
	 *
	 * @param mixed $lines   Lines so far.
	 * @param mixed $context The page.
	 * @return mixed
	 */
	public static function social_labels( $lines, $context ) {
		if ( ! is_array( $lines ) || ! $context instanceof Context ) {
			return $lines;
		}
		$product = Product_Data::from_context( $context );
		if ( null === $product ) {
			return $lines;
		}
		$lines    = array();
		$settings = Setup::settings();
		$prices   = Product_Data::prices( $product );
		if ( ! empty( $settings['offers_in_schema'] ) && '' !== (string) $prices['low'] && function_exists( 'wc_price' ) ) {
			$price = trim( html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $prices['low'] ) ), ENT_QUOTES, 'UTF-8' ) );
			if ( (string) $prices['low'] !== (string) $prices['high'] ) {
				/* translators: %s: the lowest price of a product, with its currency. */
				$price = sprintf( __( 'From %s', 'seosonar' ), $price );
			}
			$lines[] = array( __( 'Price', 'seosonar' ), $price );
		}
		// Same rule as the structured data: a product on backorder can still be bought.
		if ( ! $product->is_in_stock() ) {
			$stock = __( 'Out of stock', 'seosonar' );
		} elseif ( 'onbackorder' === $product->get_stock_status() ) {
			$stock = __( 'On backorder', 'seosonar' );
		} else {
			$stock = __( 'In stock', 'seosonar' );
		}
		$lines[] = array( __( 'Availability', 'seosonar' ), $stock );
		return $lines;
	}

	/**
	 * A product page is scanned more than read: shorter paragraphs, and
	 * its features as a list.
	 *
	 * @param mixed $limits  Limits of the readability checks.
	 * @param mixed $context The item.
	 * @return mixed
	 */
	public static function readability_limits( $limits, $context ) {
		if ( is_array( $limits ) && $context instanceof Context && null !== Product_Data::from_context( $context ) ) {
			$limits['paragraph'] = 70;
			$limits['list']      = true;
		}
		return $limits;
	}

	/**
	 * Shoppers want more than one view of a product.
	 *
	 * @param mixed $minimum Images wanted.
	 * @param mixed $context The item.
	 * @return mixed
	 */
	public static function min_images( $minimum, $context ) {
		if ( $context instanceof Context && null !== Product_Data::from_context( $context ) ) {
			return max( 2, (int) $minimum );
		}
		return $minimum;
	}

	/**
	 * Adds the gallery of a product to the images of its page.
	 *
	 * @param mixed $alts    One alternative text per image.
	 * @param mixed $context The item.
	 * @return mixed
	 */
	public static function images( $alts, $context ) {
		if ( ! is_array( $alts ) || ! $context instanceof Context ) {
			return $alts;
		}
		$product = Product_Data::from_context( $context );
		if ( null === $product || ! is_callable( array( $product, 'get_gallery_image_ids' ) ) ) {
			return $alts;
		}
		// On the edit screen, the main image and the gallery are those the screen holds, saved or not.
		$main    = null !== $context->unsaved( 'featured_image' ) ? $context->main_image_id() : (int) $product->get_image_id();
		$gallery = is_array( $context->unsaved( 'gallery' ) ) ? $context->unsaved( 'gallery' ) : (array) $product->get_gallery_image_ids();
		foreach ( array_slice( array_unique( array_map( 'absint', $gallery ) ), 0, 50 ) as $image_id ) {
			if ( $image_id > 0 && $image_id !== $main ) {
				$alts[] = (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true );
			}
		}
		return $alts;
	}

	/**
	 * What a product page needs beyond its text: a SKU, an identifier
	 * search engines recognise, and a short description.
	 *
	 * @param mixed $checks  Checks so far.
	 * @param mixed $context The item.
	 * @return mixed
	 */
	public static function checks( $checks, $context ) {
		if ( ! is_array( $checks ) || ! $context instanceof Context ) {
			return $checks;
		}
		$product = Product_Data::from_context( $context );
		if ( null === $product ) {
			return $checks;
		}

		$words = Panel::words( (string) $context->object->post_excerpt );
		if ( 0 === $words ) {
			$state = 'warn';
			$text  = __( 'The product has no short description.', 'seosonar' );
		} elseif ( $words < self::SHORT_DESCRIPTION_WORDS ) {
			$state = 'warn';
			/* translators: %s: number of words. */
			$text = sprintf( _n( 'The short description is brief (%s word): say what the product is and what it is for.', 'The short description is brief (%s words): say what the product is and what it is for.', $words, 'seosonar' ), number_format_i18n( $words ) );
		} else {
			$state = 'good';
			$text  = __( 'The short description has a good length.', 'seosonar' );
		}
		$checks[] = array(
			'id'    => 'short_description',
			'state' => $state,
			'text'  => $text,
		);

		// The codes: those the edit screen holds when it sent them, the saved ones otherwise.
		$sku      = '' !== trim( null !== $context->unsaved( 'sku' ) ? (string) $context->unsaved( 'sku' ) : (string) $product->get_sku() );
		$checks[] = array(
			'id'    => 'product_sku',
			'state' => $sku ? 'good' : 'warn',
			'text'  => $sku
				? __( 'The product has a SKU.', 'seosonar' )
				: __( 'The product has no SKU.', 'seosonar' ),
		);

		$typed = is_callable( array( $product, 'get_global_unique_id' ) ) ? trim( (string) $product->get_global_unique_id() ) : '';
		$own   = null;
		if ( null !== $context->unsaved( 'gtin' ) && is_callable( array( $product, 'get_global_unique_id' ) ) ) {
			$typed = trim( (string) $context->unsaved( 'gtin' ) );
			$own   = Product_Data::is_valid_gtin( (string) preg_replace( '/[\s\-]+/', '', $typed ) );
		}
		$mpn = null !== $context->unsaved( 'mpn' ) ? Product_Codes::clean( $context->unsaved( 'mpn' ) ) : Product_Codes::mpn( $product );
		if ( self::has_identifier( $product, $own ) ) {
			$state = 'good';
			$text  = __( 'The product has an identifier (GTIN).', 'seosonar' );
		} elseif ( '' !== $typed ) {
			// Typed, but refused: the product data leaves a wrong code out.
			$state = 'warn';
			$text  = __( 'The GTIN of the product is not valid (wrong length or check digit): it is left out of the product data.', 'seosonar' );
		} elseif ( '' !== $mpn ) {
			$state = 'good';
			$text  = __( 'The product has no GTIN, but it has a manufacturer part number (MPN).', 'seosonar' );
		} else {
			$state = 'warn';
			$text  = __( 'The product has no identifier (GTIN, EAN, UPC): search engines use it to recognize the product.', 'seosonar' );
		}
		$checks[] = array(
			'id'    => 'product_identifier',
			'state' => $state,
			'text'  => $text,
		);

		return $checks;
	}

	/**
	 * Does the product, or one of its variations, carry a GTIN?
	 *
	 * @param \WC_Product $product Product.
	 * @param bool|null   $own     Whether the code the edit screen holds for the
	 *                             product itself is a valid GTIN; null to read the saved one.
	 */
	private static function has_identifier( \WC_Product $product, ?bool $own = null ): bool {
		if ( null === $own ? '' !== Product_Data::gtin( $product ) : $own ) {
			return true;
		}
		if ( ! is_callable( array( $product, 'get_children' ) ) || ! $product->is_type( 'variable' ) ) {
			return false;
		}
		foreach ( array_slice( (array) $product->get_children(), 0, 30 ) as $child_id ) {
			$child = wc_get_product( (int) $child_id );
			if ( $child instanceof \WC_Product && '' !== Product_Data::gtin( $child ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Products and the terms products are filed under appear in the
	 * breadcrumbs this module writes.
	 *
	 * @param mixed $supported Answer so far.
	 * @param mixed $context   The item.
	 * @return mixed
	 */
	public static function breadcrumb_title_supported( $supported, $context ) {
		if ( ! $context instanceof Context || empty( Setup::settings()['breadcrumbs_schema'] ) ) {
			return $supported;
		}
		$object = $context->object;
		if ( $object instanceof \WP_Post && 'product' === $object->post_type ) {
			return true;
		}
		if ( $object instanceof \WP_Term && is_object_in_taxonomy( 'product', (string) $object->taxonomy ) ) {
			return true;
		}
		return $supported;
	}

	/**
	 * Name of an item in a breadcrumb trail: its breadcrumb title when the
	 * owner gave one, else the name passed.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @param string $name        Usual name.
	 */
	public static function crumb_name( string $object_type, int $object_id, string $name ): string {
		$extra = Meta_Store::get( $object_type, $object_id )['extra'];
		$title = isset( $extra['breadcrumb_title'] ) && is_string( $extra['breadcrumb_title'] ) ? Tokens::plain( $extra['breadcrumb_title'] ) : '';
		return '' !== $title ? $title : Tokens::plain( $name );
	}
}
