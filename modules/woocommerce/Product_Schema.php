<?php
/**
 * Product structured data.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Context;
use SEOsonar\Settings;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the schema.org Product node of a product page: the data search
 * engines read to show price, stock and stars in their results.
 */
final class Product_Schema {

	const MAX_IMAGES      = 8;
	const MAX_REVIEWS     = 5;
	const MAX_DESCRIPTION = 5000;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_containers', array( __CLASS__, 'containers' ), 10, 2 );
		add_filter( 'woocommerce_structured_data_product', array( __CLASS__, 'mute_woocommerce' ), 99 );
		add_filter( 'woocommerce_structured_data_review', array( __CLASS__, 'mute_woocommerce' ), 99 );
		add_filter( 'woocommerce_structured_data_website', array( __CLASS__, 'mute_website' ), 99 );
	}

	/**
	 * Silences WooCommerce's own Product data when ours is printed, so a
	 * page never carries two copies. WooCommerce ignores empty markup.
	 *
	 * @param mixed $markup WooCommerce markup.
	 * @return mixed
	 */
	public static function mute_woocommerce( $markup ) {
		$settings = Setup::settings();
		if ( Settings::get( 'render_enabled' ) && ! empty( $settings['schema_enabled'] ) && ! empty( $settings['replace_wc_schema'] ) ) {
			return array();
		}
		return $markup;
	}

	/**
	 * Silences the WebSite data WooCommerce writes on the shop page when
	 * the site identity writes its own on the home page: a shop whose
	 * home is the shop page would carry two, with two names.
	 *
	 * @param mixed $markup WooCommerce markup.
	 * @return mixed
	 */
	public static function mute_website( $markup ) {
		if ( Settings::get( 'render_enabled' ) && ! empty( \SEOsonar\Identity::settings()['enabled'] ) ) {
			return array();
		}
		return $markup;
	}

	/**
	 * Adds the Product node to the page.
	 *
	 * @param mixed $containers Containers.
	 * @param mixed $context    Page being rendered.
	 * @return mixed
	 */
	public static function containers( $containers, $context ) {
		if ( ! is_array( $containers ) || ! $context instanceof Context ) {
			return $containers;
		}
		$settings = Setup::settings();
		if ( empty( $settings['schema_enabled'] ) ) {
			return $containers;
		}

		$product = Product_Data::from_context( $context );
		// Drafts, private and password-protected products stay private.
		if ( null === $product || ! $context->object instanceof \WP_Post || ! Product_Data::is_public( $context->object ) ) {
			return $containers;
		}

		$node = self::node( $product, $context->object, $settings );

		/**
		 * Filters the Product structured data of a product page.
		 * Return an empty array to print none.
		 *
		 * @param array       $node    schema.org Product node.
		 * @param \WC_Product $product Product.
		 * @param Context     $context Page being rendered.
		 */
		$node = apply_filters( 'seosonar_wc_product_schema', $node, $product, $context );

		if ( is_array( $node ) && ! empty( $node ) ) {
			if ( ! isset( $containers['jsonld'] ) || ! is_array( $containers['jsonld'] ) ) {
				$containers['jsonld'] = array();
			}
			$containers['jsonld'][] = $node;
		}
		return $containers;
	}

	/**
	 * The Product node.
	 *
	 * @param \WC_Product $product  Product.
	 * @param \WP_Post    $post     Its post.
	 * @param array       $settings Module settings.
	 */
	public static function node( \WC_Product $product, \WP_Post $post, array $settings ): array {
		$url  = Product_Data::front_url( (string) get_permalink( $post ) );
		$node = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Product',
			'@id'      => $url . '#product',
			'name'     => Tokens::plain( (string) $product->get_name() ),
			'url'      => $url,
		);

		$description = (string) $product->get_short_description();
		if ( '' === trim( wp_strip_all_tags( $description ) ) ) {
			$description = (string) $product->get_description();
		}
		$description = Tokens::plain( strip_shortcodes( mb_substr( $description, 0, self::MAX_DESCRIPTION * 3 ) ) );
		if ( '' !== $description ) {
			$node['description'] = mb_substr( $description, 0, self::MAX_DESCRIPTION );
		}

		$images = self::images( $product );
		if ( ! empty( $images ) ) {
			$node['image'] = $images;
		}

		$sku = Settings::clean_text( $product->get_sku(), 100 );
		if ( '' !== $sku ) {
			$node['sku'] = $sku;
			if ( ! empty( $settings['sku_as_mpn'] ) ) {
				$node['mpn'] = $sku;
			}
		}
		// A part number typed for this product wins over the SKU.
		$mpn = Product_Codes::mpn( $product );
		if ( '' !== $mpn ) {
			$node['mpn'] = $mpn;
		}

		// The most specific property: gtin8, gtin12, gtin13 or gtin14.
		$gtin = Product_Data::gtin( $product );
		if ( '' !== $gtin ) {
			$node[ 'gtin' . strlen( $gtin ) ] = $gtin;
		}

		$brand = Product_Data::brand( $product );
		if ( '' !== $brand ) {
			$node['brand'] = array(
				'@type' => 'Brand',
				'name'  => $brand,
			);
		}

		$names = array();
		foreach ( Breadcrumbs::category_chain( (int) $post->ID ) as $term ) {
			$names[] = Tokens::plain( (string) $term->name );
		}
		$names = array_filter( $names, 'strlen' );
		if ( ! empty( $names ) ) {
			$node['category'] = mb_substr( implode( ' > ', $names ), 0, 750 );
		}

		if ( ! empty( $settings['offers_in_schema'] ) ) {
			$offers = self::offers( $product, $url, $settings );
			if ( ! empty( $offers ) ) {
				$node['offers'] = $offers;
			}
		}

		if ( ! empty( $settings['reviews_in_schema'] ) ) {
			$node = array_merge( $node, self::reviews( $product ) );
		}

		return $node;
	}

	/**
	 * Main image first, then the gallery.
	 *
	 * @param \WC_Product $product Product.
	 * @return string[]
	 */
	private static function images( \WC_Product $product ): array {
		$ids = array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', (array) $product->get_gallery_image_ids() ) );
		$ids = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::MAX_IMAGES );

		$urls = array();
		foreach ( $ids as $id ) {
			$url = wp_get_attachment_image_url( $id, 'full' );
			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * The offer: price, currency, stock.
	 *
	 * One price gives an Offer. A price range (variations, grouped
	 * products) gives an AggregateOffer. Also asked for one variation of
	 * a product, which is one price at its own address.
	 *
	 * @param \WC_Product $product  Product.
	 * @param string      $url      Product URL.
	 * @param array       $settings Module settings.
	 */
	public static function offers( \WC_Product $product, string $url, array $settings ): array {
		// A product nobody can buy carries no offer. External products are
		// bought elsewhere and still have a price to show.
		if ( ! $product->is_type( 'external' ) && ! $product->is_purchasable() ) {
			return array();
		}

		$prices = Product_Data::prices( $product );
		if ( '' === $prices['low'] ) {
			return array();
		}

		$currency = (string) get_woocommerce_currency();

		// Same rule as WooCommerce itself: a product on backorder is still "in stock".
		if ( ! $product->is_in_stock() ) {
			$availability = 'OutOfStock';
		} elseif ( 'onbackorder' === $product->get_stock_status() ) {
			$availability = 'BackOrder';
		} else {
			$availability = 'InStock';
		}
		$availability = 'https://schema.org/' . $availability;

		if ( $prices['low'] !== $prices['high'] ) {
			return array(
				'@type'         => 'AggregateOffer',
				'url'           => $url,
				'priceCurrency' => $currency,
				'lowPrice'      => $prices['low'],
				'highPrice'     => $prices['high'],
				'offerCount'    => max( 1, (int) $prices['count'] ),
				'availability'  => $availability,
			);
		}

		$offer = array(
			'@type'         => 'Offer',
			'url'           => $url,
			'priceCurrency' => $currency,
			'price'         => $prices['low'],
			'availability'  => $availability,
		);

		$condition = (string) $settings['item_condition'];
		if ( isset( Setup::CONDITIONS[ $condition ] ) ) {
			$offer['itemCondition'] = 'https://schema.org/' . Setup::CONDITIONS[ $condition ];
		}

		$tax_included = Product_Data::tax_included();
		$on_sale      = '' !== $prices['regular'];

		if ( $on_sale ) {
			// The price above is the sale price; this one is the crossed-out price.
			$specification = array(
				'@type'         => 'UnitPriceSpecification',
				'priceType'     => 'https://schema.org/StrikethroughPrice',
				'price'         => $prices['regular'],
				'priceCurrency' => $currency,
			);
			if ( null !== $tax_included ) {
				$specification['valueAddedTaxIncluded'] = $tax_included;
			}
			$offer['priceSpecification'] = $specification;

			$from = self::iso_date( $product->get_date_on_sale_from() );
			$to   = self::iso_date( $product->get_date_on_sale_to() );
			if ( '' !== $from && '' !== $to ) {
				$offer['validFrom'] = $from;
			}
			if ( '' !== $to ) {
				$offer['priceValidUntil'] = $to;
			}
		} elseif ( null !== $tax_included ) {
			$offer['priceSpecification'] = array(
				'@type'                 => 'UnitPriceSpecification',
				'price'                 => $prices['low'],
				'priceCurrency'         => $currency,
				'valueAddedTaxIncluded' => $tax_included,
			);
		}

		return $offer;
	}

	/**
	 * A WooCommerce date as ISO 8601 with its time zone, or empty.
	 *
	 * @param mixed $date WC_DateTime or null.
	 */
	private static function iso_date( $date ): string {
		if ( ! $date instanceof \DateTimeInterface ) {
			return '';
		}
		return (string) $date->format( 'c' );
	}

	/**
	 * Rating summary and the latest reviews.
	 *
	 * @param \WC_Product $product Product.
	 * @return array Keys aggregateRating and review, or empty.
	 */
	private static function reviews( \WC_Product $product ): array {
		$ratings = (int) $product->get_rating_count();
		$average = (float) $product->get_average_rating();
		if ( ! wc_review_ratings_enabled() || $ratings < 1 || $average <= 0 ) {
			return array();
		}

		$count = (int) $product->get_review_count();
		$out   = array(
			'aggregateRating' => array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (string) wc_format_decimal( min( 5, $average ), 2 ),
				'bestRating'  => '5',
				'worstRating' => '1',
				'reviewCount' => $count > 0 ? $count : $ratings,
			),
		);

		$comments = get_comments(
			array(
				'number'      => self::MAX_REVIEWS,
				'post_id'     => $product->get_id(),
				'status'      => 'approve',
				'post_status' => 'publish',
				'post_type'   => 'product',
				'parent'      => 0,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- five rows of one product, same query WooCommerce runs.
				'meta_query'  => array(
					array(
						'key'     => 'rating',
						'type'    => 'NUMERIC',
						'compare' => '>',
						'value'   => 0,
					),
				),
			)
		);

		$reviews = array();
		foreach ( (array) $comments as $comment ) {
			if ( ! is_object( $comment ) || empty( $comment->comment_ID ) ) {
				continue;
			}
			$rating = (int) get_comment_meta( (int) $comment->comment_ID, 'rating', true );
			$author = Settings::clean_text( isset( $comment->comment_author ) ? $comment->comment_author : '', 100 );
			if ( $rating < 1 || '' === $author ) {
				continue;
			}
			$review = array(
				'@type'         => 'Review',
				'reviewRating'  => array(
					'@type'       => 'Rating',
					'ratingValue' => (string) min( 5, $rating ),
					'bestRating'  => '5',
					'worstRating' => '1',
				),
				'author'        => array(
					'@type' => 'Person',
					'name'  => $author,
				),
				'datePublished' => (string) get_comment_date( 'c', $comment ),
			);
			$body = Tokens::plain( mb_substr( isset( $comment->comment_content ) ? (string) $comment->comment_content : '', 0, 6000 ) );
			if ( '' !== $body ) {
				$review['reviewBody'] = mb_substr( $body, 0, 2000 );
			}
			$reviews[] = $review;
		}
		if ( ! empty( $reviews ) ) {
			$out['review'] = $reviews;
		}
		return $out;
	}
}
