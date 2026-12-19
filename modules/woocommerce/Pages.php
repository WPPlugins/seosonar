<?php
/**
 * WooCommerce pages: shop, cart, checkout, account, attribute archives
 * and filtered listings.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Context;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Teaches the engine which page is which in a shop.
 */
final class Pages {

	const TYPE_UTILITY   = 'wc:utility';
	const TYPE_ATTRIBUTE = 'tax:wc_attribute';
	const TYPE_SHOP      = 'archive:product';

	/**
	 * Query parameters that filter or sort a product listing.
	 */
	const FILTER_PARAMS = array( 'orderby', 'min_price', 'max_price', 'rating_filter' );

	/**
	 * Prefixes of the attribute filter parameters (filter_color, query_type_color).
	 */
	const FILTER_PREFIXES = array( 'filter_', 'query_type_' );

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_context', array( __CLASS__, 'context' ), 10, 2 );
		add_filter( 'seosonar_type_keys', array( __CLASS__, 'type_keys' ) );
		add_filter( 'seosonar_type_defaults', array( __CLASS__, 'type_defaults' ), 10, 2 );
		add_filter( 'seosonar_resolved', array( __CLASS__, 'resolved' ), 10, 2 );
		add_filter( 'seosonar_cache_salt', array( __CLASS__, 'cache_salt' ), 10, 2 );

		add_filter( 'seosonar_sitemap_excluded_posts', array( __CLASS__, 'sitemap_excluded_posts' ), 10, 2 );
		add_filter( 'seosonar_sitemap_taxonomies', array( __CLASS__, 'sitemap_taxonomies' ), 10, 2 );
		add_filter( 'seosonar_sitemap_term_type_key', array( __CLASS__, 'sitemap_term_type_key' ), 10, 2 );
		add_filter( 'seosonar_sitemap_extra_urls', array( __CLASS__, 'sitemap_extra_urls' ) );
	}

	/**
	 * Cart, checkout and account never go in a sitemap; neither do the
	 * products the owner hid from both the shop and the search.
	 *
	 * @param mixed $ids       Post IDs left out so far.
	 * @param mixed $post_type Post type being built.
	 * @return array
	 */
	public static function sitemap_excluded_posts( $ids, $post_type = '' ) {
		global $wpdb;

		$ids = is_array( $ids ) ? $ids : array();
		if ( 'page' === $post_type ) {
			return array_merge( $ids, self::utility_page_ids() );
		}
		if ( 'product' !== $post_type ) {
			return $ids;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one query during a background build.
		$hidden = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tr.object_id FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i t ON t.term_id = tt.term_id WHERE tt.taxonomy = 'product_visibility' AND t.slug IN ('exclude-from-catalog','exclude-from-search') GROUP BY tr.object_id HAVING COUNT(DISTINCT t.slug) = 2",
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms
			)
		);
		return array_merge( $ids, array_map( 'intval', (array) $hidden ) );
	}

	/**
	 * Every attribute archive is listed under the one "Product attributes" type.
	 *
	 * @param mixed $taxonomies Taxonomy names.
	 * @param mixed $type_key   Type key.
	 * @return array
	 */
	public static function sitemap_taxonomies( $taxonomies, $type_key = '' ) {
		$taxonomies = is_array( $taxonomies ) ? $taxonomies : array();
		if ( self::TYPE_ATTRIBUTE !== $type_key ) {
			return $taxonomies;
		}
		$found = array();
		foreach ( get_object_taxonomies( 'product' ) as $taxonomy ) {
			if ( is_string( $taxonomy ) && self::is_attribute_taxonomy( $taxonomy ) && is_taxonomy_viewable( $taxonomy ) ) {
				$found[] = $taxonomy;
			}
		}
		return $found;
	}

	/**
	 * A change in any attribute refreshes the shared attribute sitemap.
	 *
	 * @param mixed $type_key Type key.
	 * @param mixed $taxonomy Taxonomy name.
	 * @return mixed
	 */
	public static function sitemap_term_type_key( $type_key, $taxonomy = '' ) {
		return is_string( $taxonomy ) && self::is_attribute_taxonomy( $taxonomy ) ? self::TYPE_ATTRIBUTE : $type_key;
	}

	/**
	 * The shop is already listed as its page: not a second time as an archive.
	 *
	 * @param mixed $locs Extra addresses.
	 * @return mixed
	 */
	public static function sitemap_extra_urls( $locs ) {
		if ( is_array( $locs ) && self::page_id( 'shop' ) > 0 ) {
			unset( $locs['archive:product'] );
		}
		return $locs;
	}

	/**
	 * ID of a WooCommerce page, 0 when not set.
	 *
	 * @param string $page shop, cart, checkout or myaccount.
	 */
	public static function page_id( string $page ): int {
		$id = (int) wc_get_page_id( $page );
		return $id > 0 ? $id : 0;
	}

	/**
	 * Pages that only make sense to their visitor: never worth indexing.
	 *
	 * @return int[]
	 */
	public static function utility_page_ids(): array {
		$ids = array_filter( array( self::page_id( 'cart' ), self::page_id( 'checkout' ), self::page_id( 'myaccount' ) ) );

		/**
		 * Filters the IDs of the pages treated as cart, checkout or account.
		 *
		 * @param int[] $ids Page IDs.
		 */
		$ids = apply_filters( 'seosonar_wc_utility_pages', array_values( $ids ) );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * True for a product attribute taxonomy (pa_*).
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public static function is_attribute_taxonomy( string $taxonomy ): bool {
		return 0 === strpos( $taxonomy, 'pa_' ) && is_object_in_taxonomy( 'product', $taxonomy );
	}

	/**
	 * Maps WooCommerce pages to their own types.
	 *
	 * @param mixed $context Context.
	 * @param mixed $query   Query, or null.
	 * @return mixed
	 */
	public static function context( $context, $query = null ) {
		if ( ! $context instanceof Context ) {
			return $context;
		}
		$object = $context->object;

		if ( 'singular' === $context->kind && $object instanceof \WP_Post && 'page' === $object->post_type ) {
			$id = (int) $object->ID;

			if ( in_array( $id, self::utility_page_ids(), true ) ) {
				$context->type_key = self::TYPE_UTILITY;
				return $context;
			}

			// The shop page is the product archive. Its own SEO fields stay
			// the item level; its templates come from the archive type.
			if ( $id === self::page_id( 'shop' ) ) {
				$type = get_post_type_object( 'product' );
				if ( $type && ! empty( $type->has_archive ) ) {
					$context->kind     = 'archive';
					$context->type_key = self::TYPE_SHOP;
					$context->object   = $type;
				}
			}
			return $context;
		}

		if ( 'archive' === $context->kind && self::TYPE_SHOP === $context->type_key && 0 === (int) $context->object_id ) {
			$shop = self::page_id( 'shop' );
			$page = $shop > 0 ? get_post( $shop ) : null;
			// The shop page lends its fields to the list of products only while it is public itself (1.3.6).
			if ( $page instanceof \WP_Post && 'publish' === $page->post_status && '' === (string) $page->post_password ) {
				$context->object_type = 'post';
				$context->object_id   = $shop;
			}
			return $context;
		}

		// Every attribute archive shares one set of templates.
		if ( 'term' === $context->kind && $object instanceof \WP_Term && self::is_attribute_taxonomy( (string) $object->taxonomy ) ) {
			$context->type_key = self::TYPE_ATTRIBUTE;
		}
		return $context;
	}

	/**
	 * One row for all attribute archives instead of one per attribute,
	 * and a row for the utility pages.
	 *
	 * @param mixed $keys Type key => label.
	 * @return array
	 */
	public static function type_keys( $keys ) {
		if ( ! is_array( $keys ) ) {
			$keys = array();
		}
		$out   = array();
		$added = false;

		foreach ( $keys as $key => $label ) {
			if ( is_string( $key ) && 0 === strpos( $key, 'tax:' ) && self::is_attribute_taxonomy( substr( $key, 4 ) ) ) {
				if ( ! $added ) {
					$out[ self::TYPE_ATTRIBUTE ] = __( 'Product attributes', 'seosonar' );
					$added                       = true;
				}
				continue;
			}
			$out[ $key ] = $label;
		}

		$out[ self::TYPE_UTILITY ] = __( 'Cart, checkout and account', 'seosonar' );
		return $out;
	}

	/**
	 * Built-in defaults of the module's types.
	 *
	 * @param mixed $defaults Defaults.
	 * @param mixed $type_key Type key.
	 * @return array
	 */
	public static function type_defaults( $defaults, $type_key ) {
		if ( ! is_array( $defaults ) ) {
			$defaults = array();
		}
		if ( self::TYPE_UTILITY === $type_key ) {
			$defaults['robots'] = array( 'index' => false );
		}
		return $defaults;
	}

	/**
	 * True when the context is a list of products.
	 *
	 * @param Context $context Page being rendered.
	 */
	public static function is_product_listing( Context $context ): bool {
		if ( self::TYPE_SHOP === $context->type_key ) {
			return true;
		}
		return 'term' === $context->kind && $context->object instanceof \WP_Term && is_object_in_taxonomy( 'product', (string) $context->object->taxonomy );
	}

	/**
	 * True when one of the parameter names filters or sorts a listing.
	 *
	 * @param mixed $keys Query parameter names.
	 */
	public static function has_filter_params( $keys ): bool {
		if ( ! is_array( $keys ) || empty( $keys ) ) {
			return false;
		}

		/**
		 * Filters the exact parameter names that mark a filtered listing.
		 * Add the names your own front uses.
		 *
		 * @param string[] $params Parameter names, lower case.
		 */
		$exact = (array) apply_filters( 'seosonar_wc_filter_params', self::FILTER_PARAMS );

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$key = strtolower( $key );
			if ( in_array( $key, $exact, true ) ) {
				return true;
			}
			foreach ( self::FILTER_PREFIXES as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) && strlen( $key ) > strlen( $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Filtered and sorted listings are endless variants of one page:
	 * keep them out of the index, without a canonical that would
	 * contradict the noindex.
	 *
	 * @param mixed $resolved Resolved values.
	 * @param mixed $context  Page being rendered.
	 * @return mixed
	 */
	public static function resolved( $resolved, $context ) {
		if ( ! is_array( $resolved ) || ! $context instanceof Context || ! isset( $resolved['robots']['value'], $resolved['canonical'] ) ) {
			return $resolved;
		}
		if ( empty( Setup::settings()['noindex_filtered'] ) || ! self::is_product_listing( $context ) || ! self::has_filter_params( $context->query_keys ) ) {
			return $resolved;
		}

		if ( ! empty( $resolved['robots']['value']['index'] ) ) {
			$resolved['robots']['value']['index'] = false;
			$resolved['robots']['source']         = 'filtered';
		}
		if ( ! Settings::get( 'always_include_canonical' ) ) {
			$resolved['canonical']['value'] = '';
		}
		return $resolved;
	}

	/**
	 * A filtered listing must not share the cached answer of the plain one.
	 *
	 * @param mixed $salt Cache salt so far.
	 * @param mixed $keys Names of every query parameter.
	 * @return string
	 */
	public static function cache_salt( $salt, $keys = array() ) {
		$salt = is_string( $salt ) ? $salt : '';
		if ( ! empty( Setup::settings()['noindex_filtered'] ) && self::has_filter_params( $keys ) ) {
			$salt = ltrim( $salt . ',wcfiltered', ',' );
		}
		return $salt;
	}
}
