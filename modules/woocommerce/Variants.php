<?php
/**
 * Real Variation SEO: the variations of a product, for search engines.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Context;
use SEOsonar\Meta_Store;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Sitemaps;
use SEOsonar\Store;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * A variable product is one page with choices: a colour, a size. This
 * class teaches the rest of the plugin which choice an address asks for,
 * and what follows from it.
 *
 * Four things, from the safest to the boldest:
 *
 * 1. Every variation is described to search engines (ProductGroup data).
 * 2. The product page names its choices in its description.
 * 3. An address that carries a choice gets its own title and description,
 *    made from the title of the product and the chosen values.
 * 4. A variation that is really different (its own text, its own image)
 *    may have its own canonical address and its own line in the sitemap.
 *
 * Nothing is automatic: the owner switches the option on and names the
 * attributes that count. An address is only ever recognised when its
 * values are those of a real variation of the product; anything else is
 * the product page, exactly as before.
 */
final class Variants {

	/**
	 * A product with more variations than this is left as it was: one
	 * page, one price range.
	 */
	const MAX_VARIATIONS = 100;

	/**
	 * Most choices listed for one product.
	 */
	const MAX_GROUPS = 100;

	/**
	 * Most values of one attribute named in a description.
	 */
	const MAX_CHOICES = 8;

	/**
	 * Shortest text of its own a variation needs before it may have a page
	 * of its own, in characters.
	 */
	const MIN_DESCRIPTION = 50;

	/**
	 * Most variable products read when the sitemap is built.
	 */
	const MAX_SITEMAP_PRODUCTS = 2000;

	/**
	 * Name, in the plugin's own storage, of what was typed for the
	 * choices of one product: this prefix, then the ID of the product.
	 */
	const STORE_PREFIX = 'wcvar_';

	/**
	 * The kinds of variation search engines know by name, which are also
	 * the names of the properties that carry the value.
	 */
	const TYPES = array( 'color', 'size', 'material', 'pattern' );

	const DEFAULT_TITLE       = '%title% %variation%';
	const DEFAULT_DESCRIPTION = '%title% %variation%. %excerpt%';

	/**
	 * Products already read in this request, by ID. False: nothing to say.
	 *
	 * @var array<int,array|false>
	 */
	private static $models = array();

	/**
	 * Names of attribute values already looked up, "taxonomy:slug" => name.
	 *
	 * @var array<string,string>
	 */
	private static $names = array();

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'seosonar_context_request', array( __CLASS__, 'recognise' ), 10, 2 );
		add_filter( 'seosonar_cache_part', array( __CLASS__, 'cache_part' ), 10, 2 );
		add_filter( 'seosonar_tokens_list', array( __CLASS__, 'tokens_list' ), 20 );
		add_filter( 'seosonar_token', array( __CLASS__, 'token' ), 20, 3 );
		add_filter( 'seosonar_resolved', array( __CLASS__, 'resolved' ), 10, 2 );
		add_filter( 'seosonar_wc_product_schema', array( __CLASS__, 'schema' ), 5, 3 );
		add_filter( 'seosonar_social_image_id', array( __CLASS__, 'social_image_id' ), 20, 2 );
		add_filter( 'seosonar_sitemap_extra_entries', array( __CLASS__, 'sitemap_entries' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );

		// The sitemap lists the variations that have their own page: it is
		// rebuilt when a product or one of its variations changes.
		foreach ( array( 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation', 'woocommerce_delete_product_variation', 'woocommerce_trash_product_variation' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'changed' ), 10, 0 );
		}
		add_action( 'delete_post', array( __CLASS__, 'forget' ), 10, 1 );
	}

	/*
	 * Settings.
	 */

	/**
	 * Whether the owner switched the option on.
	 */
	public static function enabled(): bool {
		return ! empty( Setup::settings()['variants_enabled'] );
	}

	/**
	 * Whether a variation may have a page of its own: the owner asked for
	 * it, and this edition allows it.
	 */
	public static function own_pages(): bool {
		return self::enabled() && ! empty( Setup::settings()['variants_own_pages'] );
	}

	/**
	 * The attributes of the shop (Products → Attributes), taxonomy => label.
	 *
	 * @return array<string,string>
	 */
	public static function attributes(): array {
		$out = array();
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) || ! function_exists( 'wc_attribute_taxonomy_name' ) ) {
			return $out;
		}
		foreach ( (array) wc_get_attribute_taxonomies() as $row ) {
			if ( ! is_object( $row ) || ! isset( $row->attribute_name ) || '' === (string) $row->attribute_name ) {
				continue;
			}
			$taxonomy = (string) wc_attribute_taxonomy_name( (string) $row->attribute_name );
			$label    = isset( $row->attribute_label ) && '' !== trim( (string) $row->attribute_label ) ? (string) $row->attribute_label : (string) $row->attribute_name;
			if ( '' !== $taxonomy ) {
				$out[ $taxonomy ] = Tokens::plain( $label );
			}
		}
		return $out;
	}

	/**
	 * The attributes the owner chose, taxonomy => whether its name is
	 * written before the value ("Size 46"). Attributes that no longer
	 * exist are left out.
	 *
	 * @return array<string,bool>
	 */
	public static function opted(): array {
		$settings = Setup::settings();
		$known    = self::attributes();
		$named    = array_flip( array_filter( (array) $settings['variant_named'], 'is_string' ) );
		$out      = array();
		foreach ( (array) $settings['variant_on'] as $taxonomy ) {
			if ( is_string( $taxonomy ) && isset( $known[ $taxonomy ] ) ) {
				$out[ $taxonomy ] = isset( $named[ $taxonomy ] );
			}
		}
		return $out;
	}

	/**
	 * What kind of variation each attribute is, taxonomy => one of TYPES.
	 *
	 * @return array<string,string>
	 */
	public static function types(): array {
		$known = self::attributes();
		$out   = array();
		foreach ( (array) Setup::settings()['variant_types'] as $pair ) {
			if ( ! is_string( $pair ) ) {
				continue;
			}
			$cut = strrpos( $pair, ':' );
			if ( false === $cut ) {
				continue;
			}
			$taxonomy = substr( $pair, 0, $cut );
			$type     = substr( $pair, $cut + 1 );
			if ( isset( $known[ $taxonomy ] ) && in_array( $type, self::TYPES, true ) ) {
				$out[ $taxonomy ] = $type;
			}
		}
		return $out;
	}

	/**
	 * Most variations a product may have for this option to describe it.
	 */
	public static function max_variations(): int {
		/**
		 * Filters how many variations a product may have before it is left
		 * as one page with a price range.
		 *
		 * @param int $max Number of variations.
		 */
		$max = (int) apply_filters( 'seosonar_wc_max_variations', self::MAX_VARIATIONS );
		return max( 1, min( 500, $max ) );
	}

	/*
	 * The variations of one product.
	 */

	/**
	 * Reads a variable product once: its variations, and the choices the
	 * owner's attributes make of them.
	 *
	 * @param \WC_Product $product Product.
	 * @return array|null {
	 *     @type array $attributes Every attribute that makes variations, key =>
	 *                             taxonomy (empty for a custom one), label.
	 *     @type array $axes       The ones the owner chose, key => taxonomy,
	 *                             label, named.
	 *     @type array $variations Published variations, ID => key => value.
	 *     @type array $groups     Choices, key => key, values, ids.
	 *     @type bool  $truncated  True when more choices exist than are kept.
	 * }
	 */
	public static function model( \WC_Product $product ): ?array {
		$id = (int) $product->get_id();
		if ( isset( self::$models[ $id ] ) ) {
			return is_array( self::$models[ $id ] ) ? self::$models[ $id ] : null;
		}
		self::$models[ $id ] = false;

		if ( $id < 1 || ! $product->is_type( 'variable' ) || ! is_callable( array( $product, 'get_children' ) ) ) {
			return null;
		}
		$children = array_values( array_unique( array_filter( array_map( 'absint', (array) $product->get_children() ) ) ) );
		if ( empty( $children ) || count( $children ) > self::max_variations() ) {
			return null;
		}
		// One query for the variations and their fields, not one per variation.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $children, false, true );
		}

		$opted      = self::opted();
		$attributes = array();
		$axes       = array();
		$options    = array();
		foreach ( (array) $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			$name     = (string) $attribute->get_name();
			$key      = sanitize_title( $name );
			$taxonomy = $attribute->is_taxonomy() ? $name : '';
			$label    = Tokens::plain( (string) wc_attribute_label( $name, $product ) );
			if ( '' === $key ) {
				continue;
			}
			$attributes[ $key ] = array(
				'taxonomy' => $taxonomy,
				'label'    => $label,
			);
			if ( '' !== $taxonomy && isset( $opted[ $taxonomy ] ) ) {
				$axes[ $key ]    = array(
					'taxonomy' => $taxonomy,
					'label'    => $label,
					'named'    => $opted[ $taxonomy ],
				);
				$options[ $key ] = array_values( array_filter( array_map( 'strval', (array) $attribute->get_slugs() ), 'strlen' ) );
			}
		}
		if ( empty( $attributes ) ) {
			return null;
		}

		$variations = array();
		foreach ( $children as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation instanceof \WC_Product_Variation || 'publish' !== $variation->get_status() ) {
				continue;
			}
			$values = array();
			foreach ( (array) $variation->get_attributes() as $key => $value ) {
				if ( is_string( $key ) && isset( $attributes[ $key ] ) && is_scalar( $value ) ) {
					$values[ $key ] = (string) $value;
				}
			}
			$variations[ $child_id ] = $values;
		}
		if ( empty( $variations ) ) {
			return null;
		}

		$groups    = array();
		$truncated = false;
		if ( ! empty( $axes ) ) {
			foreach ( $variations as $child_id => $values ) {
				// A variation left on "any" stands for every value of that attribute.
				$combos = array( array() );
				foreach ( $axes as $key => $axis ) {
					$value  = isset( $values[ $key ] ) ? $values[ $key ] : '';
					$wanted = '' !== $value ? array( $value ) : $options[ $key ];
					$next   = array();
					foreach ( $combos as $combo ) {
						foreach ( $wanted as $slug ) {
							$next[] = $combo + array( $key => $slug );
							if ( count( $next ) > self::MAX_GROUPS ) {
								break 2;
							}
						}
					}
					$combos = $next;
				}
				foreach ( $combos as $combo ) {
					if ( count( $combo ) !== count( $axes ) ) {
						continue;
					}
					$group_key = self::key( $combo );
					if ( ! isset( $groups[ $group_key ] ) ) {
						if ( count( $groups ) >= self::MAX_GROUPS ) {
							$truncated = true;
							continue;
						}
						$groups[ $group_key ] = array(
							'key'    => $group_key,
							'values' => $combo,
							'ids'    => array(),
						);
					}
					$groups[ $group_key ]['ids'][] = (int) $child_id;
				}
			}
		}

		self::$models[ $id ] = array(
			'attributes' => $attributes,
			'axes'       => $axes,
			'variations' => $variations,
			'groups'     => $groups,
			'truncated'  => $truncated,
		);
		return self::$models[ $id ];
	}

	/**
	 * Forgets what was read in this request. Used after a save, and by tests.
	 */
	public static function reset(): void {
		self::$models = array();
		self::$names  = array();
	}

	/**
	 * The name of a choice: its attributes and their values, in order.
	 *
	 * @param array<string,string> $values Attribute key => value slug.
	 */
	private static function key( array $values ): string {
		$parts = array();
		foreach ( $values as $key => $slug ) {
			$parts[] = $key . ':' . $slug;
		}
		return implode( '|', $parts );
	}

	/**
	 * The attribute values an address carries, attribute key => value,
	 * written the way WooCommerce stores them.
	 *
	 * @param array $args Cleaned query parameters.
	 * @return array<string,string>
	 */
	private static function given( array $args ): array {
		$out = array();
		foreach ( $args as $name => $value ) {
			if ( ! is_string( $name ) || ! is_scalar( $value ) || 0 !== stripos( $name, 'attribute_' ) ) {
				continue;
			}
			$key  = sanitize_title( substr( $name, 10 ) );
			$slug = sanitize_title( (string) $value );
			if ( '' !== $key && '' !== $slug ) {
				$out[ $key ] = $slug;
			}
		}
		return $out;
	}

	/**
	 * Which choice of a product some query parameters point at. Only a
	 * complete set of values that a real variation carries is a choice;
	 * anything else is none, and the page stays the product page.
	 *
	 * @param array $model From model().
	 * @param array $args  Cleaned query parameters.
	 * @return string Key of the choice, or empty.
	 */
	public static function match( array $model, array $args ): string {
		if ( empty( $model['axes'] ) || empty( $model['groups'] ) ) {
			return '';
		}
		$given  = self::given( $args );
		$values = array();
		foreach ( $model['axes'] as $key => $axis ) {
			if ( ! isset( $given[ $key ] ) ) {
				return '';
			}
			$values[ $key ] = $given[ $key ];
		}
		$found = self::key( $values );
		return isset( $model['groups'][ $found ] ) ? $found : '';
	}

	/**
	 * Tells a page which choice its address asks for.
	 *
	 * @param mixed $context Page being rendered.
	 * @param mixed $args    Cleaned query parameters.
	 */
	public static function recognise( $context, $args ): void {
		if ( ! $context instanceof Context || ! is_array( $args ) || empty( $args ) || ! self::enabled() ) {
			return;
		}
		$product = Product_Data::from_context( $context );
		// Drafts, private and password-protected products stay private.
		if ( null === $product || ! $context->object instanceof \WP_Post || ! Product_Data::is_public( $context->object ) ) {
			return;
		}
		$model = self::model( $product );
		if ( null !== $model ) {
			$context->variant = self::match( $model, $args );
		}
	}

	/**
	 * For the cache of the answers given to a separate front: the part of
	 * a page an address may ask for. Only values that exist in the shop
	 * count, so the answer is one of a bounded set whatever is sent.
	 *
	 * @param mixed $part Part named so far.
	 * @param mixed $args Cleaned query parameters.
	 * @return mixed
	 */
	public static function cache_part( $part, $args ) {
		if ( ! is_array( $args ) || empty( $args ) || ! self::enabled() ) {
			return $part;
		}
		$opted = self::opted();
		$found = array();
		foreach ( self::given( $args ) as $key => $slug ) {
			foreach ( array_keys( $opted ) as $taxonomy ) {
				if ( sanitize_title( $taxonomy ) === $key && '' !== self::term_name( $taxonomy, $slug ) ) {
					$found[] = $key . ':' . $slug;
				}
			}
		}
		if ( empty( $found ) ) {
			return $part;
		}
		sort( $found );
		return ( is_string( $part ) ? $part : '' ) . 'wcvar=' . implode( '|', $found );
	}

	/**
	 * Name of an attribute value, empty when the shop has no such value.
	 *
	 * @param string $taxonomy Attribute taxonomy.
	 * @param string $slug     Value slug.
	 */
	private static function term_name( string $taxonomy, string $slug ): string {
		$cache_key = $taxonomy . ':' . $slug;
		if ( ! isset( self::$names[ $cache_key ] ) ) {
			$term                      = '' !== $slug && taxonomy_exists( $taxonomy ) ? get_term_by( 'slug', $slug, $taxonomy ) : null;
			self::$names[ $cache_key ] = $term instanceof \WP_Term ? Tokens::plain( (string) $term->name ) : '';
		}
		return self::$names[ $cache_key ];
	}

	/**
	 * The chosen values of a choice, in words: attribute key => value name.
	 *
	 * @param array $model From model().
	 * @param array $group One choice.
	 * @return array<string,string>
	 */
	public static function names( array $model, array $group ): array {
		$out = array();
		foreach ( (array) $group['values'] as $key => $slug ) {
			if ( ! isset( $model['axes'][ $key ] ) ) {
				continue;
			}
			$name = self::term_name( (string) $model['axes'][ $key ]['taxonomy'], (string) $slug );
			if ( '' !== $name ) {
				$out[ $key ] = $name;
			}
		}
		return $out;
	}

	/**
	 * A choice as it is written in a title: "Red Size 46".
	 *
	 * @param array $model From model().
	 * @param array $group One choice.
	 */
	public static function label( array $model, array $group ): string {
		$parts = array();
		foreach ( self::names( $model, $group ) as $key => $name ) {
			$axis    = $model['axes'][ $key ];
			$parts[] = ! empty( $axis['named'] ) && '' !== $axis['label'] ? $axis['label'] . ' ' . $name : $name;
		}
		return implode( ' ', $parts );
	}

	/**
	 * The one variation behind a choice, or null when it covers several.
	 *
	 * @param array $group One choice.
	 */
	public static function single( array $group ): ?\WC_Product_Variation {
		if ( 1 !== count( (array) $group['ids'] ) ) {
			return null;
		}
		$variation = wc_get_product( (int) $group['ids'][0] );
		return $variation instanceof \WC_Product_Variation ? $variation : null;
	}

	/**
	 * Address of a choice, as visitors see it. A choice that is one
	 * variation has the address WooCommerce gives that variation, where
	 * the page opens with it selected.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $group   One choice.
	 */
	public static function url( \WC_Product $product, array $group ): string {
		$variation = self::single( $group );
		if ( null !== $variation && ! in_array( '', array_map( 'strval', (array) $variation->get_attributes() ), true ) ) {
			return Product_Data::front_url( (string) $variation->get_permalink() );
		}
		$base = (string) get_permalink( (int) $product->get_id() );
		if ( '' === $base ) {
			return '';
		}
		$args = array();
		// Names and values are encoded as WooCommerce encodes them in the
		// address of a variation, so a name in another alphabet survives.
		foreach ( (array) $group['values'] as $key => $slug ) {
			$args[ rawurlencode( 'attribute_' . $key ) ] = rawurlencode( (string) $slug );
		}
		return Product_Data::front_url( (string) add_query_arg( $args, $base ) );
	}

	/**
	 * The text of its own a variation carries, as plain text.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 */
	private static function own_text( \WC_Product_Variation $variation ): string {
		return Tokens::plain( strip_shortcodes( mb_substr( (string) $variation->get_description(), 0, 6000 ) ) );
	}

	/**
	 * What a choice lacks before it can be a page of its own. Empty: it
	 * is ready. The rule behind every line: a page of its own must show
	 * something the product page does not, or it is a copy.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $group   One choice.
	 * @return string[] Any of: several, any, text, image, buy.
	 */
	public static function missing( \WC_Product $product, array $group ): array {
		$variation = self::single( $group );
		if ( null === $variation ) {
			// A page can open on one variation, with its image and its price.
			// A choice that covers several has nothing of its own to show.
			return array( 'several' );
		}

		$missing = array();
		if ( in_array( '', array_map( 'strval', (array) $variation->get_attributes() ), true ) ) {
			$missing[] = 'any';
		}

		$text   = self::own_text( $variation );
		$parent = array(
			Tokens::plain( strip_shortcodes( mb_substr( (string) $product->get_short_description(), 0, 6000 ) ) ),
			Tokens::plain( strip_shortcodes( mb_substr( (string) $product->get_description(), 0, 6000 ) ) ),
		);
		$lower  = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
		if ( mb_strlen( $text ) < self::MIN_DESCRIPTION || in_array( $lower( $text ), array_map( $lower, $parent ), true ) ) {
			$missing[] = 'text';
		}

		$image = (int) $variation->get_image_id( 'edit' );
		if ( $image < 1 || (int) $product->get_image_id() === $image ) {
			$missing[] = 'image';
		}

		if ( ! $variation->is_purchasable() ) {
			$missing[] = 'buy';
		}
		return $missing;
	}

	/**
	 * Whether a choice has its own page: the owner allows such pages and
	 * the choice lacks nothing.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $group   One choice.
	 */
	public static function own_page( \WC_Product $product, array $group ): bool {
		return self::own_pages() && empty( self::missing( $product, $group ) );
	}

	/**
	 * The product, its variations and the choice a page is about, or null
	 * when the page is the product itself.
	 *
	 * @param Context $context Page being rendered.
	 * @return array{0:\WC_Product,1:array,2:array}|null
	 */
	private static function of_context( Context $context ): ?array {
		if ( '' === $context->variant || ! self::enabled() ) {
			return null;
		}
		$product = Product_Data::from_context( $context );
		$model   = null === $product ? null : self::model( $product );
		if ( null === $model || ! isset( $model['groups'][ $context->variant ] ) ) {
			return null;
		}
		return array( $product, $model, $model['groups'][ $context->variant ] );
	}

	/*
	 * What was typed for the choices of a product.
	 */

	/**
	 * Title and description typed for the choices of a product.
	 *
	 * @param int $product_id Product ID.
	 * @return array<string,array{title:string,description:string}> By choice key.
	 */
	public static function overrides( int $product_id ): array {
		$stored = $product_id > 0 ? Store::get( self::STORE_PREFIX . $product_id, array() ) : array();
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $key => $row ) {
			if ( ! is_string( $key ) || ! is_array( $row ) ) {
				continue;
			}
			$title       = isset( $row['title'] ) && is_string( $row['title'] ) ? $row['title'] : '';
			$description = isset( $row['description'] ) && is_string( $row['description'] ) ? $row['description'] : '';
			if ( '' !== $title || '' !== $description ) {
				$out[ $key ] = array(
					'title'       => $title,
					'description' => $description,
				);
			}
		}
		return $out;
	}

	/**
	 * Saves what was typed for the choices of a product. Only choices the
	 * product really has are kept; a product with nothing typed keeps no row.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $rows    Unslashed input: a list of key, title, description.
	 */
	public static function save_overrides( \WC_Product $product, array $rows ): void {
		$id = (int) $product->get_id();
		if ( $id < 1 ) {
			return;
		}
		self::reset();
		$model = self::model( $product );
		$keep  = array();
		foreach ( array_slice( $rows, 0, self::MAX_GROUPS ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['key'] ) || ! is_string( $row['key'] ) ) {
				continue;
			}
			$key = $row['key'];
			if ( null === $model || ! isset( $model['groups'][ $key ] ) ) {
				continue;
			}
			$title       = Settings::clean_text( isset( $row['title'] ) ? $row['title'] : '', 300 );
			$description = Settings::clean_text( isset( $row['description'] ) ? $row['description'] : '', 1000 );
			if ( '' !== $title || '' !== $description ) {
				$keep[ $key ] = array(
					'title'       => $title,
					'description' => $description,
				);
			}
		}

		if ( empty( $keep ) ) {
			Store::delete( self::STORE_PREFIX . $id );
		} else {
			Store::set( self::STORE_PREFIX . $id, $keep, false );
		}
		Meta_Store::touch();
		self::changed();
	}

	/**
	 * A product was deleted: what was typed for its choices goes with it.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function forget( $post_id ): void {
		$post_id = absint( $post_id );
		if ( $post_id > 0 && 'product' === get_post_type( $post_id ) ) {
			Store::delete( self::STORE_PREFIX . $post_id );
		}
	}

	/**
	 * Something the sitemap lists may have changed.
	 */
	public static function changed(): void {
		self::reset();
		if ( self::own_pages() ) {
			Sitemaps::mark( array( Sitemaps::EXTRA ) );
		}
	}

	/*
	 * Title, description, canonical.
	 */

	/**
	 * The templates of a choice: what was typed for it, or the ones of
	 * the settings.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $key        Choice key.
	 * @return array{title:string,description:string,typed_title:bool,typed_description:bool}
	 */
	public static function templates( int $product_id, string $key ): array {
		$settings  = Setup::settings();
		$overrides = self::overrides( $product_id );
		$typed     = isset( $overrides[ $key ] ) ? $overrides[ $key ] : array(
			'title'       => '',
			'description' => '',
		);
		$title       = '' !== trim( (string) $settings['variant_title'] ) ? (string) $settings['variant_title'] : self::DEFAULT_TITLE;
		$description = '' !== trim( (string) $settings['variant_description'] ) ? (string) $settings['variant_description'] : self::DEFAULT_DESCRIPTION;

		return array(
			'title'             => '' !== $typed['title'] ? $typed['title'] : $title,
			'description'       => '' !== $typed['description'] ? $typed['description'] : $description,
			'typed_title'       => '' !== $typed['title'],
			'typed_description' => '' !== $typed['description'],
		);
	}

	/**
	 * Gives a choice its own title and description, and its own canonical
	 * address when it has a page of its own. On the product page itself,
	 * names the choices at the end of the description.
	 *
	 * @param mixed $resolved Resolved values.
	 * @param mixed $context  Page being rendered.
	 * @return mixed
	 */
	public static function resolved( $resolved, $context ) {
		if ( ! is_array( $resolved ) || ! $context instanceof Context || ! self::enabled() ) {
			return $resolved;
		}
		if ( ! isset( $resolved['title'], $resolved['description'], $resolved['canonical'] ) || ! is_array( $resolved['title'] ) || ! is_array( $resolved['description'] ) || ! is_array( $resolved['canonical'] ) ) {
			return $resolved;
		}

		if ( '' === $context->variant ) {
			return self::with_choices( $resolved, $context );
		}

		$found = self::of_context( $context );
		if ( null === $found ) {
			return $resolved;
		}
		list( $product, , $group ) = $found;
		$templates                 = self::templates( (int) $product->get_id(), (string) $group['key'] );

		$resolved['title'] = array(
			'value'    => Resolver::title_for( $context, $templates['title'] ),
			'source'   => $templates['typed_title'] ? 'variant' : 'variant_template',
			'template' => $templates['title'],
		);
		$resolved['description'] = array(
			'value'    => Resolver::description_for( $context, $templates['description'] ),
			'source'   => $templates['typed_description'] ? 'variant' : 'variant_template',
			'template' => $templates['description'],
		);

		// The canonical stays the product's unless this choice earned a page
		// of its own. Never when the page is kept out of search engines (no
		// canonical at all), and never over an address typed by hand.
		$canonical = (string) ( isset( $resolved['canonical']['value'] ) ? $resolved['canonical']['value'] : '' );
		$source    = (string) ( isset( $resolved['canonical']['source'] ) ? $resolved['canonical']['source'] : '' );
		if ( '' !== $canonical && 'item' !== $source && self::own_page( $product, $group ) ) {
			$url = self::url( $product, $group );
			if ( '' !== $url ) {
				$resolved['canonical'] = array(
					'value'  => $url,
					'source' => 'variant',
				);
			}
		}
		return $resolved;
	}

	/**
	 * Names the choices of a variable product at the end of its
	 * description, unless the owner wrote that description by hand or
	 * already placed the choices in it.
	 *
	 * @param array   $resolved Resolved values.
	 * @param Context $context  Page being rendered.
	 */
	private static function with_choices( array $resolved, Context $context ): array {
		if ( empty( Setup::settings()['variants_choices'] ) ) {
			return $resolved;
		}
		$source   = isset( $resolved['description']['source'] ) ? (string) $resolved['description']['source'] : '';
		$template = isset( $resolved['description']['template'] ) ? (string) $resolved['description']['template'] : '';
		if ( 'item' === $source || false !== strpos( $template, '%choices%' ) ) {
			return $resolved;
		}
		$product = Product_Data::from_context( $context );
		$choices = null === $product ? '' : self::choices( $product );
		if ( '' === $choices ) {
			return $resolved;
		}

		$value = isset( $resolved['description']['value'] ) ? (string) $resolved['description']['value'] : '';
		if ( Settings::get( 'truncate_description' ) ) {
			$room = (int) Settings::get( 'max_description_length', 160 ) - mb_strlen( $choices ) - 1;
			// No room for both: the description the owner set comes first.
			if ( $room < 40 ) {
				return $resolved;
			}
			$value = Resolver::truncate( $value, $room );
		}
		$resolved['description']['value'] = trim( $value . ' ' . $choices );
		return $resolved;
	}

	/**
	 * The choices of a product in one line: "Color: Red, Blue. Size: 46, 48."
	 * Only the attributes the owner chose, only values a published
	 * variation carries.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function choices( \WC_Product $product ): string {
		if ( ! self::enabled() ) {
			return '';
		}
		$model = self::model( $product );
		if ( null === $model || empty( $model['axes'] ) || empty( $model['groups'] ) ) {
			return '';
		}
		$parts = array();
		foreach ( $model['axes'] as $key => $axis ) {
			$names = array();
			foreach ( $model['groups'] as $group ) {
				$slug = isset( $group['values'][ $key ] ) ? (string) $group['values'][ $key ] : '';
				$name = self::term_name( (string) $axis['taxonomy'], $slug );
				if ( '' !== $name ) {
					$names[ $slug ] = $name;
				}
			}
			if ( empty( $names ) || '' === $axis['label'] ) {
				continue;
			}
			$more    = count( $names ) > self::MAX_CHOICES;
			$parts[] = $axis['label'] . ': ' . implode( ', ', array_slice( array_values( $names ), 0, self::MAX_CHOICES ) ) . ( $more ? ', …' : '' );
		}
		return empty( $parts ) ? '' : implode( '. ', $parts ) . '.';
	}

	/*
	 * Tokens.
	 */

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
		$tokens['variation'] = __( 'Chosen values of a variation, such as "Red 46" (empty on the product page itself)', 'seosonar' );
		$tokens['choices']   = __( 'Choices of a variable product, such as "Color: Red, Blue." (empty on a variation)', 'seosonar' );
		return $tokens;
	}

	/**
	 * Values of the tokens on a choice: its own values where it has some,
	 * the product's otherwise.
	 *
	 * @param mixed $value   Value so far.
	 * @param mixed $key     Token name.
	 * @param mixed $context Page being rendered.
	 * @return mixed
	 */
	public static function token( $value, $key, $context ) {
		if ( ! $context instanceof Context || ! is_string( $key ) ) {
			return $value;
		}
		if ( 'choices' === $key ) {
			$product = '' === $context->variant ? Product_Data::from_context( $context ) : null;
			return null === $product ? '' : self::choices( $product );
		}
		if ( '' === $context->variant ) {
			return 'variation' === $key ? '' : $value;
		}

		$found = self::of_context( $context );
		if ( null === $found ) {
			return 'variation' === $key ? '' : $value;
		}
		list( , $model, $group ) = $found;

		if ( 'variation' === $key ) {
			return self::label( $model, $group );
		}

		// An attribute the choice sets answers with the chosen value alone.
		if ( 0 === strpos( $key, 'attr_' ) ) {
			$slug  = substr( $key, 5 );
			$names = self::names( $model, $group );
			foreach ( array_unique( array( $slug, str_replace( '_', '-', $slug ) ) ) as $candidate ) {
				foreach ( array( $candidate, 'pa_' . $candidate ) as $axis ) {
					if ( isset( $names[ $axis ] ) ) {
						return $names[ $axis ];
					}
				}
			}
			return $value;
		}

		if ( 'price' === $key ) {
			$lowest = null;
			foreach ( (array) $group['ids'] as $id ) {
				$variation = wc_get_product( (int) $id );
				$low       = $variation instanceof \WC_Product ? Product_Data::prices( $variation )['low'] : '';
				if ( '' !== $low && ( null === $lowest || (float) $low < $lowest ) ) {
					$lowest = (float) $low;
				}
			}
			return null === $lowest ? $value : (string) wc_price( $lowest );
		}

		$variation = self::single( $group );
		if ( null === $variation ) {
			return $value;
		}
		switch ( $key ) {
			case 'excerpt':
				$text = self::own_text( $variation );
				return '' !== $text ? mb_substr( $text, 0, 600 ) : $value;
			case 'sku':
				$sku = (string) $variation->get_sku( 'edit' );
				return '' !== $sku ? $sku : $value;
			case 'gtin':
				$gtin = Product_Data::gtin( $variation );
				return '' !== $gtin ? $gtin : $value;
		}
		return $value;
	}

	/*
	 * Structured data.
	 */

	/**
	 * Describes a variable product as a group of variants, each with its
	 * own price, stock, codes, image and address, instead of one product
	 * with a price range.
	 *
	 * @param mixed $node    Product node.
	 * @param mixed $product Product.
	 * @param mixed $context Page being rendered.
	 * @return mixed
	 */
	public static function schema( $node, $product, $context ) {
		if ( ! is_array( $node ) || empty( $node ) || ! $product instanceof \WC_Product || ! self::enabled() ) {
			return $node;
		}
		$model = self::model( $product );
		if ( null === $model ) {
			return $node;
		}

		$settings = Setup::settings();
		$types    = self::types();
		$first    = 0;
		if ( $context instanceof Context && '' !== $context->variant && isset( $model['groups'][ $context->variant ] ) ) {
			$first = (int) $model['groups'][ $context->variant ]['ids'][0];
		}

		$variants = array();
		$varies   = array();
		foreach ( $model['variations'] as $id => $values ) {
			$variation = wc_get_product( (int) $id );
			if ( ! $variation instanceof \WC_Product_Variation ) {
				continue;
			}
			$url     = Product_Data::front_url( (string) $variation->get_permalink() );
			$variant = array(
				'@type' => 'Product',
				'@id'   => $url . '#variation-' . (int) $id,
				'url'   => $url,
			);

			$words = array();
			foreach ( $values as $key => $slug ) {
				if ( '' === $slug || ! isset( $model['attributes'][ $key ] ) ) {
					continue;
				}
				$taxonomy = (string) $model['attributes'][ $key ]['taxonomy'];
				$name     = '' !== $taxonomy ? self::term_name( $taxonomy, $slug ) : Tokens::plain( $slug );
				if ( '' === $name ) {
					continue;
				}
				$words[] = $name;
				if ( '' !== $taxonomy && isset( $types[ $taxonomy ] ) ) {
					$variant[ $types[ $taxonomy ] ]    = mb_substr( $name, 0, 150 );
					$varies[ $types[ $taxonomy ] ] = true;
				}
			}
			$base            = isset( $node['name'] ) ? (string) $node['name'] : '';
			$variant['name'] = mb_substr( empty( $words ) ? $base : $base . ' - ' . implode( ', ', $words ), 0, 300 );

			// Its own description when it has one. Otherwise the product's: Google
			// recommends a description on each variant, and its test reports one as
			// missing even when the group has its own (seen on 16/11/2026).
			$text = self::own_text( $variation );
			if ( '' === $text && isset( $node['description'] ) && is_string( $node['description'] ) ) {
				$text = $node['description'];
			}
			if ( '' !== $text ) {
				$variant['description'] = mb_substr( $text, 0, Product_Schema::MAX_DESCRIPTION );
			}

			$image = wp_get_attachment_image_url( (int) $variation->get_image_id(), 'full' );
			if ( is_string( $image ) && '' !== $image ) {
				$variant['image'] = $image;
			}

			// Its own SKU only: WooCommerce lends the product's to a variation
			// that has none, and two variants must never share a code.
			$sku = Settings::clean_text( $variation->get_sku( 'edit' ), 100 );
			if ( '' !== $sku ) {
				$variant['sku'] = $sku;
				if ( ! empty( $settings['sku_as_mpn'] ) ) {
					$variant['mpn'] = $sku;
				}
			}
			$gtin = Product_Data::gtin( $variation );
			if ( '' !== $gtin ) {
				$variant[ 'gtin' . strlen( $gtin ) ] = $gtin;
			}

			if ( ! empty( $settings['offers_in_schema'] ) ) {
				$offers = Product_Schema::offers( $variation, $url, $settings );
				if ( ! empty( $offers ) ) {
					$variant['offers'] = $offers;
				}
			}

			if ( (int) $id === $first ) {
				array_unshift( $variants, $variant );
			} else {
				$variants[] = $variant;
			}
		}
		if ( empty( $variants ) ) {
			return $node;
		}

		$group          = $node;
		$group['@type'] = 'ProductGroup';
		$sku            = isset( $node['sku'] ) && is_string( $node['sku'] ) ? $node['sku'] : '';
		// What ties the variants together: the SKU of the product, or its ID.
		$group['productGroupID'] = '' !== $sku ? $sku : (string) (int) $product->get_id();

		// Codes and a price belong to one variant, never to the group.
		foreach ( array( 'offers', 'sku', 'mpn', 'gtin8', 'gtin12', 'gtin13', 'gtin14' ) as $key ) {
			unset( $group[ $key ] );
		}
		if ( ! empty( $varies ) ) {
			$group['variesBy'] = array();
			foreach ( array_keys( $varies ) as $type ) {
				$group['variesBy'][] = 'https://schema.org/' . $type;
			}
		}
		$group['hasVariant'] = $variants;
		return $group;
	}

	/**
	 * A choice that is one variation is shared with that variation's image.
	 *
	 * @param mixed $image_id Attachment ID so far.
	 * @param mixed $context  The page.
	 * @return mixed
	 */
	public static function social_image_id( $image_id, $context ) {
		if ( ! $context instanceof Context || '' === $context->variant ) {
			return $image_id;
		}
		$found = self::of_context( $context );
		if ( null === $found ) {
			return $image_id;
		}
		$variation = self::single( $found[2] );
		$own       = null === $variation ? 0 : (int) $variation->get_image_id( 'edit' );
		return $own > 0 ? $own : $image_id;
	}

	/*
	 * Sitemap.
	 */

	/**
	 * Adds the variations that have a page of their own to the sitemap.
	 * A page whose canonical is the product's is never listed.
	 *
	 * @param mixed $entries Entries so far.
	 * @return mixed
	 */
	public static function sitemap_entries( $entries ) {
		if ( ! is_array( $entries ) || ! self::own_pages() || empty( self::opted() ) || ! Sitemaps::type_indexable( 'post:product' ) ) {
			return $entries;
		}

		$ids = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'has_password'     => false,
				'fields'           => 'ids',
				'posts_per_page'   => self::MAX_SITEMAP_PRODUCTS,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one indexed term, read during a background build.
				'tax_query'        => array(
					array(
						'taxonomy' => 'product_type',
						'field'    => 'slug',
						'terms'    => array( 'variable' ),
					),
				),
			)
		);

		// A large catalogue is read once and let go: nothing of it is kept
		// in memory for the rest of the build.
		$suspended = wp_suspend_cache_addition();
		wp_suspend_cache_addition( true );
		try {
			foreach ( (array) $ids as $id ) {
				$id   = (int) $id;
				$post = get_post( $id );
				if ( ! $post instanceof \WP_Post || ! Product_Data::is_public( $post ) ) {
					continue;
				}
				// A product kept out of search engines keeps its variations out too.
				$robots = Meta_Store::get( 'post', $id )['robots'];
				if ( isset( $robots['index'] ) && ! $robots['index'] ) {
					continue;
				}
				// An address typed by hand for the product is its only address.
				if ( '' !== Meta_Store::get( 'post', $id )['canonical'] ) {
					continue;
				}
				$product = wc_get_product( $id );
				$model   = $product instanceof \WC_Product ? self::model( $product ) : null;
				if ( null === $model ) {
					continue;
				}
				$modified = (string) get_post_modified_time( 'Y-m-d\TH:i:s+00:00', true, $post );
				foreach ( $model['groups'] as $group ) {
					if ( ! self::own_page( $product, $group ) ) {
						continue;
					}
					$url = self::url( $product, $group );
					if ( '' !== $url ) {
						$entries[] = array(
							'loc'     => $url,
							'lastmod' => $modified,
						);
					}
				}
				unset( self::$models[ $id ] );
			}
		} finally {
			wp_suspend_cache_addition( $suspended );
		}
		return $entries;
	}

	/*
	 * The shop page.
	 */

	/**
	 * On a variable product page, loads the small script that keeps the
	 * address and the title of the page in step with the choice made.
	 * Opened directly, that address gets the same title from the server.
	 */
	public static function enqueue(): void {
		if ( ! self::enabled() || ! Settings::get( 'render_enabled' ) || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$post    = get_queried_object();
		$product = $post instanceof \WP_Post ? wc_get_product( (int) $post->ID ) : null;
		if ( ! $product instanceof \WC_Product || ! Product_Data::is_public( $post ) ) {
			return;
		}
		$model = self::model( $product );
		$base  = Context::for_object( 'post', (int) $post->ID );
		if ( null === $model || empty( $model['axes'] ) || empty( $model['groups'] ) || null === $base ) {
			return;
		}

		$titles = array();
		foreach ( $model['groups'] as $key => $group ) {
			$page          = clone $base;
			$page->memo    = array();
			$page->variant = (string) $key;
			$titles[ $key ] = (string) Resolver::resolve( $page )['title']['value'];
		}
		$data = array(
			'title'  => (string) Resolver::resolve( $base )['title']['value'],
			'axes'   => array_keys( $model['axes'] ),
			'titles' => $titles,
		);

		wp_enqueue_script( 'seosonar-variants', SEOSONAR_URL . 'modules/woocommerce/variants.js', array( 'jquery' ), SEOSONAR_VERSION, true );
		wp_add_inline_script( 'seosonar-variants', 'window.seosonarVariants = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}
}
