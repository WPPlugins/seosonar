<?php
/**
 * Filter pages: a category with chosen filters, as a page for search engines.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Context;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Store;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * "Circuit breakers" filtered by the brand "Schneider" is a page people
 * search for, and a shop already has it: it is the category with a filter
 * chosen. WooCommerce gives it an address with parameters
 * (?filter_brand=…), the title of the category, and SEOsonar keeps it out
 * of search engines like every filtered listing.
 *
 * A rule of the owner names the combinations that deserve better: a
 * category (or every category) and one or two attributes or the brand,
 * each with one value or "every value". A combination that matches a rule
 * and holds enough products gets:
 *
 * 1. a clean address: /product-category/breakers/brand-schneider/
 * 2. its own title, heading and description, from templates
 * 3. the right to be indexed, with that clean address as canonical
 * 4. a line in the sitemap
 *
 * Everything else stays exactly as it was: a filtered listing no rule
 * names is still kept out, and an address is only ever recognised when
 * its values are real values of the shop, so the set of pages is bounded
 * whatever anyone types.
 */
final class Filter_Pages {

	const DEFAULT_TITLE       = '%filters% %category%';
	const DEFAULT_HEADING     = '%category% %filters%';
	const DEFAULT_DESCRIPTION = '%category% %filters%. %excerpt%';

	const MAX_RULES     = 100;
	const MAX_SITEMAP   = 5000;
	const MAX_PER_RULE  = 500;
	const COUNTS        = 'wcf_counts_';
	const COUNTS_LIFE   = 21600; // 6 hours.
	const BRAND         = 'product_brand';
	const CATEGORY      = 'product_cat';
	const VARIANT       = 'wcf:';

	/**
	 * Name of the row that keeps the rules, in the plugin's own storage.
	 */
	const RULES = 'seosonar_wcf_rules';

	/**
	 * What was found for a page during this request: variant@term => array( rule, chosen ).
	 *
	 * @var array<string,array>
	 */
	private static $found = array();

	/**
	 * The filters of the shop and the rules, read once per request.
	 *
	 * @var array|null
	 */
	private static $keys = null;

	/**
	 * @var array|null
	 */
	private static $rules = null;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'request', array( __CLASS__, 'request' ), 5 );
		add_action( 'seosonar_context_request', array( __CLASS__, 'recognise' ), 20, 2 );
		add_filter( 'seosonar_cache_part', array( __CLASS__, 'cache_part' ), 20, 2 );
		add_filter( 'seosonar_resolved', array( __CLASS__, 'resolved' ), 30, 2 );
		add_filter( 'seosonar_resolve_uri', array( __CLASS__, 'translate' ) );
		add_filter( 'seosonar_meta_context', array( __CLASS__, 'meta_context' ), 10, 2 );
		add_filter( 'seosonar_sitemap_extra_entries', array( __CLASS__, 'sitemap_entries' ) );
		add_filter( 'seosonar_tokens_list', array( __CLASS__, 'tokens_list' ), 30 );
		add_filter( 'seosonar_token', array( __CLASS__, 'token' ), 30, 3 );
		add_filter( 'woocommerce_page_title', array( __CLASS__, 'heading' ), 20 );
		// Block themes print the title of an archive through WordPress itself.
		add_filter( 'get_the_archive_title', array( __CLASS__, 'heading' ), 20 );
	}

	/**
	 * Whether the owner switched the option on.
	 */
	public static function enabled(): bool {
		return ! empty( Setup::settings()['filters_enabled'] );
	}

	/*
	 * What can be filtered on.
	 */

	/**
	 * The filters of the shop: the word an address uses => the taxonomy.
	 * An attribute "Color" (pa_color) is "color", as in WooCommerce's own
	 * ?filter_color=…; the brand is "brand".
	 *
	 * @return array<string,string>
	 */
	public static function keys(): array {
		if ( null !== self::$keys ) {
			return self::$keys;
		}
		$keys = array();
		if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
			foreach ( (array) wc_get_attribute_taxonomies() as $attribute ) {
				$name = isset( $attribute->attribute_name ) ? sanitize_title( (string) $attribute->attribute_name ) : '';
				if ( '' !== $name && taxonomy_exists( 'pa_' . $name ) ) {
					$keys[ $name ] = 'pa_' . $name;
				}
			}
		}
		if ( taxonomy_exists( self::BRAND ) ) {
			$keys[ isset( $keys['brand'] ) ? 'product-brand' : 'brand' ] = self::BRAND;
		}
		self::$keys = $keys;
		return $keys;
	}

	/**
	 * The word of a taxonomy, empty when it is not a filter of the shop.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public static function key_of( string $taxonomy ): string {
		$key = array_search( $taxonomy, self::keys(), true );
		return is_string( $key ) ? $key : '';
	}

	/**
	 * The rules of the owner that can work: switched on, with filters
	 * that still exist in the shop.
	 *
	 * @return array<int,array{cat:int,filters:array<string,string>,title:string,heading:string,description:string}>
	 */
	public static function rules(): array {
		if ( null !== self::$rules ) {
			return self::$rules;
		}
		$rules = array();
		foreach ( self::stored_rules() as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['on'] ) || empty( $rule['filters'] ) || ! is_array( $rule['filters'] ) ) {
				continue;
			}
			$filters = array();
			foreach ( $rule['filters'] as $taxonomy => $slug ) {
				if ( is_string( $taxonomy ) && '' !== self::key_of( $taxonomy ) && is_string( $slug ) ) {
					$filters[ $taxonomy ] = $slug;
				}
			}
			if ( count( $filters ) !== count( $rule['filters'] ) ) {
				continue;
			}
			ksort( $filters );
			$rules[] = array(
				'cat'         => isset( $rule['cat'] ) ? absint( $rule['cat'] ) : 0,
				'filters'     => $filters,
				'title'       => isset( $rule['title'] ) && is_string( $rule['title'] ) ? $rule['title'] : '',
				'heading'     => isset( $rule['heading'] ) && is_string( $rule['heading'] ) ? $rule['heading'] : '',
				'description' => isset( $rule['description'] ) && is_string( $rule['description'] ) ? $rule['description'] : '',
			);
		}
		self::$rules = $rules;
		return $rules;
	}

	/**
	 * The rules as the owner saved them, switched on or not.
	 *
	 * @return array<int,array>
	 */
	public static function stored_rules(): array {
		$stored = Store::get( self::RULES, array() );
		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
	}

	/**
	 * Forgets what this request worked out, after the settings changed.
	 */
	public static function reset(): void {
		self::$found = array();
		self::$keys  = null;
		self::$rules = null;
	}

	/*
	 * Reading an address.
	 */

	/**
	 * The filters chosen by the parameters of an address, each with one
	 * real value of the shop.
	 *
	 * @param array $args Cleaned query parameters.
	 * @return array<string,string>|null Taxonomy => value slug, in the order of
	 *                                   the taxonomies. Null when the address
	 *                                   filters on anything a rule cannot name.
	 */
	public static function chosen( array $args ): ?array {
		$chosen = array();
		$keys   = self::keys();
		foreach ( $args as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( in_array( $name, array( 'min_price', 'max_price', 'rating_filter', 's' ), true ) ) {
				return null;
			}
			if ( 0 !== strpos( $name, 'filter_' ) ) {
				continue;
			}
			$value = (string) $value;
			if ( 'filter_' . self::BRAND === $name ) {
				// WooCommerce filters brands by their number.
				$term = ctype_digit( $value ) ? get_term( (int) $value, self::BRAND ) : null;
				if ( ! $term instanceof \WP_Term || '' === self::key_of( self::BRAND ) ) {
					return null;
				}
				$chosen[ self::BRAND ] = (string) $term->slug;
				continue;
			}
			$key = substr( $name, 7 );
			if ( ! isset( $keys[ $key ] ) || self::BRAND === $keys[ $key ] ) {
				return null;
			}
			$term = '' !== $value && false === strpos( $value, ',' ) ? get_term_by( 'slug', $value, $keys[ $key ] ) : null;
			if ( ! $term instanceof \WP_Term ) {
				return null;
			}
			$chosen[ $keys[ $key ] ] = (string) $term->slug;
		}
		if ( empty( $chosen ) || count( $chosen ) > 2 ) {
			return null;
		}
		ksort( $chosen );
		return $chosen;
	}

	/**
	 * The parameters WooCommerce expects for a set of chosen filters.
	 *
	 * @param array<string,string> $chosen Taxonomy => value slug.
	 * @return array<string,string>
	 */
	public static function params( array $chosen ): array {
		$out = array();
		foreach ( $chosen as $taxonomy => $slug ) {
			if ( self::BRAND === $taxonomy ) {
				$term = get_term_by( 'slug', $slug, self::BRAND );
				if ( $term instanceof \WP_Term ) {
					$out[ 'filter_' . self::BRAND ] = (string) $term->term_id;
				}
			} elseif ( 0 === strpos( $taxonomy, 'pa_' ) ) {
				$out[ 'filter_' . substr( $taxonomy, 3 ) ] = $slug;
			}
		}
		return $out;
	}

	/**
	 * The parts of a clean address that name filters: "brand-schneider",
	 * "color-red", in one fixed order so a combination has one address.
	 *
	 * @param array<string,string> $chosen Taxonomy => value slug.
	 * @return string[]
	 */
	public static function segments( array $chosen ): array {
		$out = array();
		foreach ( $chosen as $taxonomy => $slug ) {
			$key = self::key_of( $taxonomy );
			if ( '' !== $key ) {
				$out[ $key ] = $key . '-' . $slug;
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Reads the end of a path: the parts that name a filter of the shop
	 * with one of its real values are taken off, from the last one back.
	 *
	 * @param string $path Path without slashes at the ends.
	 * @return array{path:string,chosen:array<string,string>}|null Null when the path ends with no such part.
	 */
	public static function split( string $path ): ?array {
		$parts  = explode( '/', $path );
		$chosen = array();
		$keys   = self::keys();
		// The longest words first: "product-brand-x" is not the filter "product" with the value "brand-x".
		uksort(
			$keys,
			static function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);

		while ( count( $parts ) > 1 && count( $chosen ) < 2 ) {
			$last  = (string) end( $parts );
			$match = null;
			foreach ( $keys as $key => $taxonomy ) {
				$key = (string) $key;
				if ( 0 !== strpos( $last, $key . '-' ) || isset( $chosen[ $taxonomy ] ) ) {
					continue;
				}
				$term = get_term_by( 'slug', substr( $last, strlen( $key ) + 1 ), $taxonomy );
				if ( $term instanceof \WP_Term ) {
					$match = array( $taxonomy, (string) $term->slug );
					break;
				}
			}
			if ( null === $match ) {
				break;
			}
			$chosen[ $match[0] ] = $match[1];
			array_pop( $parts );
		}
		if ( empty( $chosen ) ) {
			return null;
		}
		ksort( $chosen );
		return array(
			'path'   => implode( '/', $parts ),
			'chosen' => $chosen,
		);
	}

	/**
	 * Whether a path ends with the slug of a real category. A sub-category
	 * named like a filter ("brand-acme") stays what it is: a real page of
	 * the shop always comes before a filter page.
	 *
	 * @param string $path Path without slashes at the ends.
	 */
	public static function is_category_path( string $path ): bool {
		$parts = explode( '/', $path );
		return get_term_by( 'slug', (string) end( $parts ), self::CATEGORY ) instanceof \WP_Term;
	}

	/*
	 * Rules and counts.
	 */

	/**
	 * How many published products of a category carry each value of a
	 * taxonomy, the products of its sub-categories included. Counted once,
	 * then remembered for a few hours.
	 *
	 * @param int                  $cat      Category.
	 * @param string               $taxonomy Taxonomy whose values are counted.
	 * @param array<string,string> $fixed    Other filters every counted product must carry.
	 * @return array<string,int> Value slug => products.
	 */
	public static function counts( int $cat, string $taxonomy, array $fixed = array() ): array {
		global $wpdb;

		ksort( $fixed );
		$name   = self::COUNTS . md5( $cat . '|' . $taxonomy . '|' . wp_json_encode( $fixed ) );
		$cached = Store::get_temp( $name );
		if ( is_array( $cached ) ) {
			return array_map( 'intval', $cached );
		}

		$cats   = array_merge( array( $cat ), array_map( 'intval', (array) get_term_children( $cat, self::CATEGORY ) ) );
		$tt_ids = get_terms(
			array(
				'taxonomy'   => self::CATEGORY,
				'include'    => $cats,
				'hide_empty' => false,
				'fields'     => 'tt_ids',
			)
		);
		$tt_ids = is_array( $tt_ids ) ? array_values( array_filter( array_map( 'intval', $tt_ids ) ) ) : array();
		$out    = array();

		if ( ! empty( $tt_ids ) ) {
			$joins = '';
			$args  = array( $taxonomy );
			$n     = 0;
			foreach ( $fixed as $other => $slug ) {
				$term = get_term_by( 'slug', $slug, $other );
				if ( ! $term instanceof \WP_Term ) {
					$tt_ids = array();
					break;
				}
				++$n;
				$joins .= " INNER JOIN {$wpdb->term_relationships} f{$n} ON f{$n}.object_id = tr.object_id AND f{$n}.term_taxonomy_id = %d";
				$args[] = (int) $term->term_taxonomy_id;
			}
			if ( ! empty( $tt_ids ) ) {
				$in = implode( ',', $tt_ids ); // Whole numbers, read from the database just above.
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the joins are written above with placeholders, the list holds whole numbers only; remembered below.
				$sql  = "SELECT t.slug AS slug, COUNT( DISTINCT tr.object_id ) AS products FROM {$wpdb->term_relationships} tr"
					. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s"
					. " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
					. " INNER JOIN {$wpdb->term_relationships} c ON c.object_id = tr.object_id AND c.term_taxonomy_id IN ( {$in} )"
					. " INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status = 'publish'"
					. $joins
					. ' GROUP BY t.slug ORDER BY products DESC, t.slug ASC LIMIT 2000';
				$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
				// phpcs:enable
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$out[ (string) $row['slug'] ] = (int) $row['products'];
				}
			}
		}

		Store::set_temp( $name, $out, self::COUNTS_LIFE );
		return $out;
	}

	/**
	 * How many products a combination holds in a category.
	 *
	 * @param int                  $cat    Category.
	 * @param array<string,string> $chosen Taxonomy => value slug.
	 */
	public static function products( int $cat, array $chosen ): int {
		if ( empty( $chosen ) ) {
			return 0;
		}
		ksort( $chosen );
		$taxonomy = (string) array_key_first( $chosen );
		$slug     = $chosen[ $taxonomy ];
		unset( $chosen[ $taxonomy ] );
		$counts = self::counts( $cat, $taxonomy, $chosen );
		return isset( $counts[ $slug ] ) ? (int) $counts[ $slug ] : 0;
	}

	/**
	 * The fewest products a combination must hold to be a page.
	 */
	public static function minimum(): int {
		return max( 1, min( 1000, (int) Setup::settings()['filters_min'] ) );
	}

	/**
	 * The rule a combination follows in a category.
	 *
	 * @param int                  $cat    Category.
	 * @param array<string,string> $chosen Taxonomy => value slug.
	 * @return array|null Null when no rule names it, or when it holds too few products.
	 */
	public static function rule_for( int $cat, array $chosen ): ?array {
		if ( $cat < 1 || empty( $chosen ) || ! self::enabled() ) {
			return null;
		}
		ksort( $chosen );
		foreach ( self::rules() as $rule ) {
			if ( ( 0 !== $rule['cat'] && $rule['cat'] !== $cat ) || array_keys( $rule['filters'] ) !== array_keys( $chosen ) ) {
				continue;
			}
			foreach ( $rule['filters'] as $taxonomy => $slug ) {
				if ( '' !== $slug && $slug !== $chosen[ $taxonomy ] ) {
					continue 2;
				}
			}
			return self::products( $cat, $chosen ) >= self::minimum() ? $rule : null;
		}
		return null;
	}

	/**
	 * The clean address of a combination, on the public site.
	 *
	 * @param \WP_Term             $cat    Category.
	 * @param array<string,string> $chosen Taxonomy => value slug.
	 */
	public static function url( \WP_Term $cat, array $chosen ): string {
		$link = get_term_link( $cat );
		if ( ! is_string( $link ) || '' === $link ) {
			return '';
		}
		// Plain permalinks have no path to add to: the address keeps its parameters.
		if ( false !== strpos( $link, '?' ) || ! get_option( 'permalink_structure' ) ) {
			return Resolver::public_url( add_query_arg( self::params( $chosen ), $link ) );
		}
		return Resolver::public_url( user_trailingslashit( trailingslashit( $link ) . implode( '/', self::segments( $chosen ) ) ) );
	}

	/**
	 * The word that names a combination on a page.
	 *
	 * @param array<string,string> $chosen Taxonomy => value slug.
	 */
	public static function variant( array $chosen ): string {
		$parts = array();
		foreach ( $chosen as $taxonomy => $slug ) {
			$parts[] = self::key_of( $taxonomy ) . '=' . $slug;
		}
		sort( $parts );
		return self::VARIANT . implode( '|', $parts );
	}

	/**
	 * What was found for a page: its rule and its chosen filters.
	 *
	 * @param Context $context Page.
	 * @return array{0:array,1:array<string,string>}|null
	 */
	public static function of_context( Context $context ): ?array {
		if ( 0 !== strpos( (string) $context->variant, self::VARIANT ) || ! $context->object instanceof \WP_Term ) {
			return null;
		}
		$name = $context->variant . '@' . (int) $context->object->term_id;
		return isset( self::$found[ $name ] ) ? self::$found[ $name ] : null;
	}

	/*
	 * Hooks.
	 */

	/**
	 * On a WordPress front: a clean address is the category, with its
	 * filters given to WooCommerce as if they had been parameters.
	 * Only for a combination a rule names: any other path is left alone.
	 *
	 * @param mixed $vars Query variables of the request.
	 * @return mixed
	 */
	public static function request( $vars ) {
		if ( ! is_array( $vars ) || empty( $vars[ self::CATEGORY ] ) || ! is_string( $vars[ self::CATEGORY ] ) || false === strpos( $vars[ self::CATEGORY ], '/' ) || ! self::enabled() || is_admin() ) {
			return $vars;
		}
		$asked = trim( $vars[ self::CATEGORY ], '/' );
		$split = self::is_category_path( $asked ) ? null : self::split( $asked );
		if ( null === $split || '' === $split['path'] ) {
			return $vars;
		}
		$slugs = explode( '/', $split['path'] );
		$term  = get_term_by( 'slug', (string) end( $slugs ), self::CATEGORY );
		if ( ! $term instanceof \WP_Term || null === self::rule_for( (int) $term->term_id, $split['chosen'] ) ) {
			return $vars;
		}

		$vars[ self::CATEGORY ] = $split['path'];
		// WooCommerce reads its filters from the parameters of the request. These values were just checked against the shop.
		foreach ( self::params( $split['chosen'] ) as $name => $value ) {
			$_GET[ $name ]     = $value;
			$_REQUEST[ $name ] = $value;
		}
		return $vars;
	}

	/**
	 * Tells a category page which combination its address asks for.
	 *
	 * @param mixed $context Page being rendered.
	 * @param mixed $args    Cleaned query parameters.
	 */
	public static function recognise( $context, $args ): void {
		if ( ! $context instanceof Context || ! is_array( $args ) || empty( $args ) || ! self::enabled() ) {
			return;
		}
		$term = $context->object;
		if ( ! $term instanceof \WP_Term || self::CATEGORY !== $term->taxonomy ) {
			return;
		}
		$chosen = self::chosen( $args );
		$rule   = null === $chosen ? null : self::rule_for( (int) $term->term_id, $chosen );
		if ( null === $rule ) {
			return;
		}
		$context->variant = self::variant( $chosen );
		self::$found[ $context->variant . '@' . (int) $term->term_id ] = array( $rule, $chosen );
	}

	/**
	 * For the cache of the answers given to a separate front: the
	 * combination an address asks for. Only real values count, so the
	 * word is one of a bounded set whatever is sent.
	 *
	 * @param mixed $part Part named so far.
	 * @param mixed $args Cleaned query parameters.
	 * @return mixed
	 */
	public static function cache_part( $part, $args ) {
		if ( ! is_array( $args ) || empty( $args ) || ! self::enabled() ) {
			return $part;
		}
		$chosen = self::chosen( $args );
		return null === $chosen ? $part : ( is_string( $part ) ? $part : '' ) . self::variant( $chosen );
	}

	/**
	 * A clean address asked of the headless route is read as the category
	 * with its parameters, like the same address on a WordPress front.
	 *
	 * @param mixed $uri URI starting with a slash.
	 * @return mixed
	 */
	public static function translate( $uri ) {
		if ( ! is_string( $uri ) || ! self::enabled() ) {
			return $uri;
		}
		$parts = wp_parse_url( $uri );
		$path  = is_array( $parts ) && isset( $parts['path'] ) ? trim( (string) $parts['path'], '/' ) : '';
		if ( '' === $path || false === strpos( $path, '/' ) ) {
			return $uri;
		}
		$split = self::is_category_path( $path ) ? null : self::split( $path );
		if ( null === $split || '' === $split['path'] ) {
			return $uri;
		}
		$slugs = explode( '/', $split['path'] );
		$term  = get_term_by( 'slug', (string) end( $slugs ), self::CATEGORY );
		if ( ! $term instanceof \WP_Term || null === self::rule_for( (int) $term->term_id, $split['chosen'] ) ) {
			return $uri;
		}
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( (string) $parts['query'], $query );
		}
		$query = array_merge( is_array( $query ) ? $query : array(), self::params( $split['chosen'] ) );
		return '/' . $split['path'] . '/?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The title, description, canonical and indexing of a combination.
	 * Runs after the rule that keeps filtered listings out: a combination
	 * the owner named is let back in.
	 *
	 * @param mixed $resolved Resolved values.
	 * @param mixed $context  Page being rendered.
	 * @return mixed
	 */
	public static function resolved( $resolved, $context ) {
		if ( ! is_array( $resolved ) || ! $context instanceof Context ) {
			return $resolved;
		}
		$found = self::of_context( $context );
		if ( null === $found || ! isset( $resolved['title'], $resolved['description'], $resolved['canonical'], $resolved['robots']['value'] ) || ! is_array( $resolved['robots']['value'] ) ) {
			return $resolved;
		}
		list( $rule, $chosen ) = $found;
		$settings              = Setup::settings();

		$title       = '' !== $rule['title'] ? $rule['title'] : (string) $settings['filters_title'];
		$description = '' !== $rule['description'] ? $rule['description'] : (string) $settings['filters_description'];

		$resolved['title']       = array(
			'value'    => Resolver::title_for( $context, $title ),
			'source'   => 'filter_page',
			'template' => $title,
		);
		$resolved['description'] = array(
			'value'    => Resolver::description_for( $context, $description ),
			'source'   => 'filter_page',
			'template' => $description,
		);

		// A category the owner set to noindex in its own SEO box keeps its pages out, filtered or not.
		$source = isset( $resolved['robots']['source'] ) ? (string) $resolved['robots']['source'] : '';
		if ( 'filtered' === $source || ! empty( $resolved['robots']['value']['index'] ) ) {
			$resolved['robots']['value']['index'] = true;
			$resolved['robots']['source']         = 'filter_page';
			$url                                  = self::url( $context->object, $chosen );
			// The second screen of a page has its own address, like the second screen of every listing.
			if ( '' !== $url && (int) $context->paged > 1 && false === strpos( $url, '?' ) ) {
				$url = Resolver::paged_url( $url, (int) $context->paged, false );
			}
			if ( '' !== $url ) {
				$resolved['canonical'] = array(
					'value'  => $url,
					'source' => 'filter_page',
				);
			}
		}
		return $resolved;
	}

	/**
	 * What a separate front needs to draw the page: the category, the
	 * chosen filters, the heading and the clean address.
	 *
	 * @param mixed $data    Context part of the answer.
	 * @param mixed $context Page.
	 * @return mixed
	 */
	public static function meta_context( $data, $context ) {
		if ( ! is_array( $data ) || ! $context instanceof Context ) {
			return $data;
		}
		$found = self::of_context( $context );
		if ( null === $found ) {
			return $data;
		}
		list( $rule, $chosen ) = $found;
		$filters               = array();
		foreach ( $chosen as $taxonomy => $slug ) {
			$term = get_term_by( 'slug', $slug, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				$filters[] = array(
					'key'      => self::key_of( $taxonomy ),
					'taxonomy' => $taxonomy,
					'id'       => (int) $term->term_id,
					'slug'     => (string) $term->slug,
					'name'     => Tokens::plain( (string) $term->name ),
				);
			}
		}
		$data['filter_page'] = array(
			'category' => (int) $context->object->term_id,
			'filters'  => $filters,
			'heading'  => self::heading_of( $context, $rule ),
			'url'      => self::url( $context->object, $chosen ),
			'products' => self::products( (int) $context->object->term_id, $chosen ),
		);
		return $data;
	}

	/**
	 * The heading of a combination.
	 *
	 * @param Context $context Page.
	 * @param array   $rule    Its rule.
	 */
	public static function heading_of( Context $context, array $rule ): string {
		$template = '' !== $rule['heading'] ? $rule['heading'] : self::DEFAULT_HEADING;
		return Resolver::tidy( Tokens::render( $template, $context ), (string) Settings::get( 'separator', '|' ) );
	}

	/**
	 * On a WordPress front: the heading WooCommerce prints above the products.
	 *
	 * @param mixed $title Title so far.
	 * @return mixed
	 */
	public static function heading( $title ) {
		if ( ! self::enabled() || ! function_exists( 'is_product_category' ) || ! is_product_category() ) {
			return $title;
		}
		$term = get_queried_object();
		if ( ! $term instanceof \WP_Term ) {
			return $title;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public page read by everyone; each value is compared with the values of the shop.
		$chosen = self::chosen( Context::clean_query_args( (array) wp_unslash( $_GET ) ) );
		$rule   = null === $chosen ? null : self::rule_for( (int) $term->term_id, $chosen );
		if ( null === $rule ) {
			return $title;
		}
		$context = Context::for_object( 'term', (int) $term->term_id );
		if ( null === $context ) {
			return $title;
		}
		$context->variant = self::variant( $chosen );
		self::$found[ $context->variant . '@' . (int) $term->term_id ] = array( $rule, $chosen );
		$heading = self::heading_of( $context, $rule );
		// WooCommerce prints this title as it is.
		return '' !== $heading ? esc_html( $heading ) : $title;
	}

	/**
	 * Adds the variables of a combination to the list shown to the owner.
	 *
	 * @param mixed $tokens Variables so far.
	 * @return mixed
	 */
	public static function tokens_list( $tokens ) {
		if ( ! is_array( $tokens ) ) {
			$tokens = array();
		}
		$tokens['filters'] = __( 'Chosen filters of a filter page, such as "Schneider 16 A" (empty anywhere else)', 'seosonar' );
		return $tokens;
	}

	/**
	 * The value of %filters%: the names of the chosen values.
	 *
	 * @param mixed $value   Value so far.
	 * @param mixed $key     Variable.
	 * @param mixed $context Page.
	 * @return mixed
	 */
	public static function token( $value, $key, $context ) {
		if ( 'filters' !== $key || ! $context instanceof Context ) {
			return $value;
		}
		$found = self::of_context( $context );
		if ( null === $found ) {
			return '';
		}
		$names = array();
		foreach ( $found[1] as $taxonomy => $slug ) {
			$term = get_term_by( 'slug', $slug, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				$names[] = Tokens::plain( (string) $term->name );
			}
		}
		return implode( ' ', $names );
	}

	/**
	 * Every combination that is a page now: for the sitemap, and for the
	 * count shown to the owner.
	 *
	 * @param int $limit Most pages returned.
	 * @return array<int,array{cat:int,chosen:array<string,string>}>
	 */
	public static function pages( int $limit = self::MAX_SITEMAP ): array {
		if ( ! self::enabled() ) {
			return array();
		}
		$out  = array();
		$seen = array();
		$min  = self::minimum();

		foreach ( self::rules() as $rule ) {
			if ( 0 !== $rule['cat'] ) {
				$cats = array( $rule['cat'] );
			} else {
				$cats = get_terms(
					array(
						'taxonomy'   => self::CATEGORY,
						'hide_empty' => true,
						'fields'     => 'ids',
						'number'     => 300,
					)
				);
				$cats = is_array( $cats ) ? array_map( 'intval', $cats ) : array();
			}

			$any   = array_keys( $rule['filters'], '', true );
			$fixed = array_filter( $rule['filters'], 'strlen' );
			// One "every value" at most is listed: two would multiply without end.
			if ( count( $any ) > 1 ) {
				continue;
			}
			$from_rule = 0;
			foreach ( $cats as $cat ) {
				$combos = array();
				if ( empty( $any ) ) {
					if ( self::products( $cat, $fixed ) >= $min ) {
						$combos[] = $fixed;
					}
				} else {
					foreach ( self::counts( $cat, $any[0], $fixed ) as $slug => $products ) {
						if ( $products >= $min ) {
							$combos[] = array_merge( $fixed, array( $any[0] => (string) $slug ) );
						}
					}
				}
				foreach ( $combos as $chosen ) {
					ksort( $chosen );
					$name = $cat . '|' . self::variant( $chosen );
					if ( isset( $seen[ $name ] ) ) {
						continue;
					}
					$seen[ $name ] = true;
					$out[]         = array(
						'cat'    => $cat,
						'chosen' => $chosen,
					);
					if ( ++$from_rule >= self::MAX_PER_RULE || count( $out ) >= $limit ) {
						break 2;
					}
				}
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * The lines of the sitemap: one per combination that is a page.
	 *
	 * @param mixed $entries Entries so far.
	 * @return mixed
	 */
	public static function sitemap_entries( $entries ) {
		if ( ! is_array( $entries ) ) {
			$entries = array();
		}
		foreach ( self::pages() as $page ) {
			$term = get_term( $page['cat'], self::CATEGORY );
			$url  = $term instanceof \WP_Term ? self::url( $term, $page['chosen'] ) : '';
			if ( '' !== $url ) {
				$entries[] = array(
					'loc'     => $url,
					'lastmod' => '',
				);
			}
		}
		return $entries;
	}
}
