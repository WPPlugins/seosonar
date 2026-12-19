<?php
/**
 * Breadcrumb structured data for products and product listings.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Context;
use SEOsonar\Settings;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the trail Home > Category > Sub-category > Product.
 */
final class Breadcrumbs {

	/**
	 * Deepest category level followed, as a safety limit.
	 */
	const MAX_DEPTH = 10;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_containers', array( __CLASS__, 'containers' ), 11, 2 );
		add_filter( 'woocommerce_structured_data_breadcrumblist', array( __CLASS__, 'mute_woocommerce' ), 99 );
		// The visible breadcrumbs (Settings, Breadcrumbs) follow the same way on shop pages.
		add_filter( 'seosonar_breadcrumb_source', array( __CLASS__, 'source' ), 10, 2 );
	}

	/**
	 * Gives the trail of a shop page to the visible breadcrumbs.
	 *
	 * @param mixed $trail   Trail given so far, or null.
	 * @param mixed $context Page.
	 * @return mixed
	 */
	public static function source( $trail, $context ) {
		if ( null !== $trail || ! $context instanceof Context ) {
			return $trail;
		}
		$own = self::trail( $context );
		return empty( $own ) ? $trail : $own;
	}

	/**
	 * True when this module prints the breadcrumb data.
	 */
	private static function enabled(): bool {
		return ! empty( Setup::settings()['breadcrumbs_schema'] );
	}

	/**
	 * Silences WooCommerce's own breadcrumb data when ours is printed,
	 * so a page never carries two copies.
	 *
	 * @param mixed $markup WooCommerce markup.
	 * @return mixed
	 */
	public static function mute_woocommerce( $markup ) {
		$settings = Setup::settings();
		if ( Settings::get( 'render_enabled' ) && ! empty( $settings['replace_wc_schema'] ) && self::enabled() ) {
			return array();
		}
		return $markup;
	}

	/**
	 * The category path of a product, root first.
	 *
	 * A product can sit in several categories. The deepest one wins, as it
	 * describes the product best; on a tie, the oldest category.
	 *
	 * @param int $product_id Product ID.
	 * @return \WP_Term[]
	 */
	public static function category_chain( int $product_id ): array {
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return array();
		}

		// "Uncategorized" says nothing about a product.
		$default = (int) get_option( 'default_product_cat', 0 );

		$best           = null;
		$best_ancestors = array();
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term || (int) $term->term_id === $default ) {
				continue;
			}
			$ancestors = array_slice( array_map( 'intval', (array) get_ancestors( (int) $term->term_id, 'product_cat', 'taxonomy' ) ), 0, self::MAX_DEPTH );
			$deeper    = null === $best || count( $ancestors ) > count( $best_ancestors );
			$older     = null !== $best && count( $ancestors ) === count( $best_ancestors ) && (int) $term->term_id < (int) $best->term_id;
			if ( $deeper || $older ) {
				$best           = $term;
				$best_ancestors = $ancestors;
			}
		}
		if ( null === $best ) {
			return array();
		}

		$chain = array();
		foreach ( array_reverse( $best_ancestors ) as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, 'product_cat' );
			if ( $ancestor instanceof \WP_Term ) {
				$chain[] = $ancestor;
			}
		}
		$chain[] = $best;

		/**
		 * Filters the category path used for a product's breadcrumb,
		 * its %category% token and its structured data.
		 *
		 * @param \WP_Term[] $chain      Categories, root first.
		 * @param int        $product_id Product ID.
		 */
		$filtered = apply_filters( 'seosonar_wc_category_chain', $chain, $product_id );
		if ( ! is_array( $filtered ) ) {
			return $chain;
		}
		return array_values(
			array_filter(
				$filtered,
				static function ( $term ) {
					return $term instanceof \WP_Term;
				}
			)
		);
	}

	/**
	 * Trail of a page as a list of name and URL pairs.
	 *
	 * @param Context $context Page being rendered.
	 * @return array<int,array{name:string,url:string}>
	 */
	public static function trail( Context $context ): array {
		$object = $context->object;
		$trail  = array();

		if ( 'singular' === $context->kind && $object instanceof \WP_Post && 'product' === $object->post_type ) {
			if ( ! Product_Data::is_public( $object ) ) {
				return array();
			}
			foreach ( self::category_chain( (int) $object->ID ) as $term ) {
				$trail[] = self::term_item( $term );
			}
			$trail[] = array(
				'name' => Edit_Panel::crumb_name( 'post', (int) $object->ID, (string) $object->post_title ),
				'url'  => Product_Data::front_url( (string) get_permalink( $object ) ),
			);
		} elseif ( 'term' === $context->kind && $object instanceof \WP_Term && is_object_in_taxonomy( 'product', (string) $object->taxonomy ) ) {
			$ancestors = array_slice( array_map( 'intval', (array) get_ancestors( (int) $object->term_id, (string) $object->taxonomy, 'taxonomy' ) ), 0, self::MAX_DEPTH );
			foreach ( array_reverse( $ancestors ) as $ancestor_id ) {
				$ancestor = get_term( $ancestor_id, (string) $object->taxonomy );
				if ( $ancestor instanceof \WP_Term ) {
					$trail[] = self::term_item( $ancestor );
				}
			}
			$trail[] = self::term_item( $object );
		} elseif ( Pages::TYPE_SHOP === $context->type_key && 'archive' === $context->kind ) {
			$trail[] = array(
				'name' => Tokens::value( 'title', $context ),
				'url'  => Product_Data::front_url( (string) get_post_type_archive_link( 'product' ) ),
			);
		} else {
			return array();
		}

		array_unshift(
			$trail,
			array(
				'name' => __( 'Home', 'seosonar' ),
				'url'  => Product_Data::front_url( home_url( '/' ) ),
			)
		);

		/**
		 * Filters the breadcrumb trail of a shop page.
		 *
		 * @param array   $trail   List of [ name, url ].
		 * @param Context $context Page being rendered.
		 */
		$filtered = apply_filters( 'seosonar_wc_breadcrumb_trail', $trail, $context );
		return is_array( $filtered ) ? $filtered : $trail;
	}

	/**
	 * One term as a trail item.
	 *
	 * @param \WP_Term $term Term.
	 * @return array{name:string,url:string}
	 */
	private static function term_item( \WP_Term $term ): array {
		$link = get_term_link( $term );
		return array(
			'name' => Edit_Panel::crumb_name( 'term', (int) $term->term_id, (string) $term->name ),
			'url'  => is_wp_error( $link ) ? '' : Product_Data::front_url( (string) $link ),
		);
	}

	/**
	 * Adds the BreadcrumbList node.
	 *
	 * @param mixed $containers Containers.
	 * @param mixed $context    Page being rendered.
	 * @return mixed
	 */
	public static function containers( $containers, $context ) {
		if ( ! is_array( $containers ) || ! $context instanceof Context || ! self::enabled() ) {
			return $containers;
		}

		$items    = array();
		$position = 0;
		foreach ( self::trail( $context ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['name'] ) || empty( $item['url'] ) || ! is_string( $item['name'] ) || ! is_string( $item['url'] ) ) {
				continue;
			}
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => ++$position,
				'name'     => $item['name'],
				'item'     => $item['url'],
			);
		}

		// A trail of one item says nothing.
		if ( count( $items ) < 2 ) {
			return $containers;
		}

		if ( ! isset( $containers['jsonld'] ) || ! is_array( $containers['jsonld'] ) ) {
			$containers['jsonld'] = array();
		}
		$containers['jsonld'][] = array(
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $items,
		);
		return $containers;
	}
}
