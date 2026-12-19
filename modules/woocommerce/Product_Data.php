<?php
/**
 * Product facts shared by tokens and structured data.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Context;
use SEOsonar\Meta_Store;
use SEOsonar\Resolver;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads product data once, the same way for every consumer, so a title
 * token and the structured data can never disagree on a price or a brand.
 */
final class Product_Data {

	/**
	 * Most children read for a grouped product.
	 */
	const MAX_CHILDREN = 100;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_token', array( __CLASS__, 'token' ), 10, 3 );
		add_filter( 'seosonar_tokens_list', array( __CLASS__, 'tokens_list' ) );

		// Prices, stock and ratings feed the cached REST answers: drop the
		// cache whenever one of them changes.
		$hooks = array(
			'woocommerce_new_product',
			'woocommerce_update_product',
			'woocommerce_update_product_variation',
			'woocommerce_product_set_stock',
			'woocommerce_variation_set_stock',
			'woocommerce_product_set_stock_status',
			'woocommerce_variation_set_stock_status',
		);
		foreach ( $hooks as $hook ) {
			add_action( $hook, array( __CLASS__, 'touch' ), 10, 0 );
		}
		add_action( 'wp_update_comment_count', array( __CLASS__, 'touch_for_post' ), 10, 1 );
	}

	/**
	 * Invalidates cached answers.
	 */
	public static function touch(): void {
		Meta_Store::touch();
	}

	/**
	 * Invalidates cached answers when a product gains or loses a review.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function touch_for_post( $post_id ): void {
		if ( 'product' === get_post_type( (int) $post_id ) ) {
			Meta_Store::touch();
		}
	}

	/**
	 * The product a context is about, or null.
	 *
	 * @param Context $context Page being rendered.
	 */
	public static function from_context( Context $context ): ?\WC_Product {
		$post = $context->object;
		if ( 'singular' !== $context->kind || ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return null;
		}
		$product = wc_get_product( (int) $post->ID );
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * True when anyone may see the product: published, no password.
	 *
	 * @param \WP_Post $post Product post.
	 */
	public static function is_public( \WP_Post $post ): bool {
		return 'publish' === $post->post_status && '' === (string) $post->post_password;
	}

	/**
	 * A URL of this site as visitors see it (front origin applied).
	 *
	 * @param string $url URL built by WordPress.
	 */
	public static function front_url( string $url ): string {
		return Resolver::public_url( $url );
	}

	/**
	 * Turns a stored price into the price the structured data shows,
	 * with or without tax according to the module setting.
	 *
	 * @param \WC_Product $product Product, for its tax class.
	 * @param mixed       $raw     Stored price.
	 * @return string Decimal string such as "12.50", or empty.
	 */
	public static function shown_price( \WC_Product $product, $raw ): string {
		if ( ! is_numeric( $raw ) ) {
			return '';
		}
		$args = array(
			'price' => (float) $raw,
			'qty'   => 1,
		);
		$mode = Setup::settings()['price_tax'];

		if ( 'incl' === $mode ) {
			$value = wc_get_price_including_tax( $product, $args );
		} elseif ( 'excl' === $mode ) {
			$value = wc_get_price_excluding_tax( $product, $args );
		} else {
			$value = wc_get_price_to_display( $product, $args );
		}
		return is_numeric( $value ) ? (string) wc_format_decimal( $value, wc_get_price_decimals() ) : '';
	}

	/**
	 * Whether shown prices include tax. Null when the shop charges no tax.
	 */
	public static function tax_included(): ?bool {
		if ( ! wc_tax_enabled() ) {
			return null;
		}
		$mode = Setup::settings()['price_tax'];
		if ( 'incl' === $mode ) {
			return true;
		}
		if ( 'excl' === $mode ) {
			return false;
		}
		return 'incl' === get_option( 'woocommerce_tax_display_shop' );
	}

	/**
	 * Prices of a product, ready for display.
	 *
	 * @param \WC_Product $product Product.
	 * @return array {
	 *     @type string $low     Lowest price, empty when the product has none.
	 *     @type string $high    Highest price (same as low for one price).
	 *     @type int    $count   Number of priced offers behind the range.
	 *     @type string $regular Price before the sale, empty when not on sale.
	 * }
	 */
	public static function prices( \WC_Product $product ): array {
		$out = array(
			'low'     => '',
			'high'    => '',
			'count'   => 0,
			'regular' => '',
		);

		if ( $product->is_type( 'variable' ) ) {
			$all    = (array) $product->get_variation_prices( false );
			$active = isset( $all['price'] ) && is_array( $all['price'] ) ? array_filter( $all['price'], 'is_numeric' ) : array();
			if ( empty( $active ) ) {
				return $out;
			}
			$out['low']   = self::shown_price( $product, min( $active ) );
			$out['high']  = self::shown_price( $product, max( $active ) );
			$out['count'] = count( $active );

			// A sale shows as such only when every variation shares one price.
			$regular = isset( $all['regular_price'] ) && is_array( $all['regular_price'] ) ? array_filter( $all['regular_price'], 'is_numeric' ) : array();
			if ( $out['low'] === $out['high'] && ! empty( $regular ) && (float) min( $regular ) === (float) max( $regular ) && (float) max( $regular ) > (float) max( $active ) ) {
				$out['regular'] = self::shown_price( $product, max( $regular ) );
			}
			return $out;
		}

		if ( $product->is_type( 'grouped' ) ) {
			$shown = array();
			foreach ( array_slice( (array) $product->get_children(), 0, self::MAX_CHILDREN ) as $child_id ) {
				$child = wc_get_product( (int) $child_id );
				if ( ! $child instanceof \WC_Product || ! $child->is_purchasable() ) {
					continue;
				}
				$price = self::shown_price( $child, $child->get_price() );
				if ( '' !== $price ) {
					$shown[] = $price;
				}
			}
			if ( ! empty( $shown ) ) {
				$floats       = array_map( 'floatval', $shown );
				$out['low']   = $shown[ (int) array_search( min( $floats ), $floats, true ) ];
				$out['high']  = $shown[ (int) array_search( max( $floats ), $floats, true ) ];
				$out['count'] = count( $shown );
			}
			return $out;
		}

		$raw = $product->get_price();
		if ( ! is_numeric( $raw ) ) {
			return $out;
		}
		$out['low']   = self::shown_price( $product, $raw );
		$out['high']  = $out['low'];
		$out['count'] = 1;

		if ( $product->is_on_sale() ) {
			$regular = $product->get_regular_price();
			if ( is_numeric( $regular ) && (float) $regular > (float) $raw ) {
				$out['regular'] = self::shown_price( $product, $regular );
			}
		}
		return $out;
	}

	/**
	 * Taxonomies that can hold a brand, for the settings screen.
	 *
	 * @return array<string,string> Taxonomy name => label.
	 */
	public static function brand_sources(): array {
		$skip = array( 'product_type', 'product_visibility', 'product_shipping_class', 'product_cat', 'product_tag' );
		$out  = array();

		foreach ( get_object_taxonomies( 'product', 'objects' ) as $name => $taxonomy ) {
			if ( ! is_string( $name ) || in_array( $name, $skip, true ) || ! is_object( $taxonomy ) ) {
				continue;
			}
			$label = isset( $taxonomy->labels->singular_name ) && '' !== (string) $taxonomy->labels->singular_name ? (string) $taxonomy->labels->singular_name : (string) $taxonomy->labels->name;
			if ( Pages::is_attribute_taxonomy( $name ) && function_exists( 'wc_attribute_label' ) ) {
				$label = (string) wc_attribute_label( $name );
			}
			$out[ $name ] = '' !== $label ? $label : $name;
		}
		return $out;
	}

	/**
	 * Brand name of a product.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function brand( \WC_Product $product ): string {
		$source     = (string) Setup::settings()['brand_source'];
		$taxonomies = '' !== $source ? array( $source ) : Setup::BRAND_CANDIDATES;
		$name       = '';

		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$terms = get_the_terms( $product->get_id(), $taxonomy );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				$first = reset( $terms );
				$name  = (string) $first->name;
				break;
			}
		}

		/**
		 * Filters the brand name of a product.
		 *
		 * @param string      $name    Brand name, empty when unknown.
		 * @param \WC_Product $product Product.
		 */
		$name = apply_filters( 'seosonar_wc_brand', $name, $product );
		return is_scalar( $name ) ? Settings::clean_text( $name, 150 ) : '';
	}

	/**
	 * GTIN of a product (EAN, UPC), digits only, or empty when the stored
	 * value is not a valid GTIN. An invalid code is worse than none: search
	 * engines flag it as an error.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function gtin( \WC_Product $product ): string {
		// The field exists since WooCommerce 9.2.
		if ( ! is_callable( array( $product, 'get_global_unique_id' ) ) ) {
			return '';
		}
		$gtin = (string) preg_replace( '/[\s\-]+/', '', (string) $product->get_global_unique_id() );
		return self::is_valid_gtin( $gtin ) ? $gtin : '';
	}

	/**
	 * Checks length and the GS1 check digit of a GTIN-8, 12, 13 or 14.
	 *
	 * @param string $gtin Digits.
	 */
	public static function is_valid_gtin( string $gtin ): bool {
		if ( 1 !== preg_match( '/^(\d{8}|\d{12,14})$/', $gtin ) ) {
			return false;
		}
		$digits = str_split( strrev( $gtin ) );
		$sum    = 0;
		$length = count( $digits );
		for ( $i = 1; $i < $length; $i++ ) {
			$sum += (int) $digits[ $i ] * ( 1 === $i % 2 ? 3 : 1 );
		}
		return ( 10 - $sum % 10 ) % 10 === (int) $digits[0];
	}

	/**
	 * Value of a product attribute, by slug.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $slug    Attribute slug as written in a token (underscores).
	 */
	public static function attribute( \WC_Product $product, string $slug ): string {
		if ( '' === $slug ) {
			return '';
		}
		// Tokens only allow underscores; attribute slugs often use hyphens.
		foreach ( array_unique( array( $slug, str_replace( '_', '-', $slug ) ) ) as $candidate ) {
			$value = $product->get_attribute( $candidate );
			if ( is_string( $value ) && '' !== $value ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Tokens added to the list shown in the settings.
	 *
	 * @param mixed $tokens Token => description.
	 * @return array
	 */
	public static function tokens_list( $tokens ) {
		if ( ! is_array( $tokens ) ) {
			$tokens = array();
		}
		$tokens['sku']       = __( 'Product SKU', 'seosonar' );
		$tokens['brand']     = __( 'Product brand', 'seosonar' );
		$tokens['price']     = __( 'Product price with its currency (lowest price for a range)', 'seosonar' );
		$tokens['gtin']      = __( 'Product GTIN (EAN, UPC)', 'seosonar' );
		$tokens['mpn']       = __( 'Product MPN (manufacturer part number)', 'seosonar' );
		$tokens['attr_slug'] = __( 'Value of a product attribute: replace "slug" with the attribute slug, hyphens written as underscores', 'seosonar' );
		return $tokens;
	}

	/**
	 * Values of the product tokens.
	 *
	 * @param mixed  $value   Value so far.
	 * @param mixed  $key     Token name.
	 * @param mixed  $context Page being rendered.
	 * @return mixed
	 */
	public static function token( $value, $key, $context ) {
		if ( ! $context instanceof Context || ! is_string( $key ) ) {
			return $value;
		}

		// The shop page lends its title and its text to the product archive.
		if ( Pages::TYPE_SHOP === $context->type_key ) {
			if ( 'title' !== $key && 'excerpt' !== $key ) {
				return $value;
			}
			$page = 'post' === $context->object_type && $context->object_id > 0 ? get_post( $context->object_id ) : null;
			if ( $page instanceof \WP_Post && ( 'publish' !== $page->post_status || '' !== (string) $page->post_password ) ) {
				$page = null; // Not public: it lends nothing (1.3.6).
			}

			if ( 'title' === $key ) {
				return $page instanceof \WP_Post && '' !== (string) $page->post_title ? (string) $page->post_title : $value;
			}

			// Never the description WooCommerce registers for its product type:
			// it is one stock sentence, the same on every shop. No description
			// is better than that one.
			if ( ! $page instanceof \WP_Post || '' !== (string) $page->post_password ) {
				return '';
			}
			$text = (string) $page->post_excerpt;
			if ( '' === trim( $text ) ) {
				$text = strip_shortcodes( mb_substr( \SEOsonar\Content::html( $page ), 0, 6000 ) );
			}
			return mb_substr( \SEOsonar\Tokens::plain( $text ), 0, 600 );
		}

		$is_attribute = 0 === strpos( $key, 'attr_' );
		if ( ! $is_attribute && ! in_array( $key, array( 'sku', 'brand', 'price', 'gtin', 'mpn', 'category' ), true ) ) {
			return $value;
		}
		$product = self::from_context( $context );
		// A product behind a password gives none of its fields to a public tag (1.3.6), as its excerpt already did not.
		$behind = null !== $product ? get_post( (int) $product->get_id() ) : null;
		if ( null === $product || ( $behind instanceof \WP_Post && '' !== (string) $behind->post_password ) ) {
			return $value;
		}

		if ( $is_attribute ) {
			return self::attribute( $product, substr( $key, 5 ) );
		}

		switch ( $key ) {
			case 'sku':
				return (string) $product->get_sku();
			case 'brand':
				return self::brand( $product );
			case 'gtin':
				return self::gtin( $product );
			case 'mpn':
				return Product_Codes::mpn( $product );
			case 'price':
				$prices = self::prices( $product );
				return '' === $prices['low'] ? '' : (string) wc_price( (float) $prices['low'] );
			case 'category':
				// Same category as the breadcrumb, so both always agree.
				// A product filed only under the default category has none.
				$chain = Breadcrumbs::category_chain( $product->get_id() );
				if ( empty( $chain ) ) {
					return '';
				}
				$leaf = end( $chain );
				return (string) $leaf->name;
		}
		return $value;
	}
}
