<?php
/**
 * Templates a category gives to its own pages.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * A level between the content type and the single page: "the products
 * of this category get this title and this description". A category
 * that sets nothing follows its parent, and a page that has its own
 * title or description keeps it.
 *
 * The two templates are kept with the SEO values of the category itself
 * (Meta_Store, as extra values). A small list of the categories that
 * have one is loaded with the settings, so a site that uses none of
 * this pays nothing for it: no query, on any page.
 *
 * When a page is in several categories that each give a template, the
 * most precise one wins: the deepest in its tree. At the same depth,
 * a category of the type comes before its other trees (a brand), then
 * the oldest category.
 */
final class Item_Templates {

	const TITLE       = 'items_title';
	const DESCRIPTION = 'items_description';
	const INDEX       = 'seosonar_item_templates';

	/**
	 * What was found for a post, kept for the request.
	 *
	 * @var array<int,array>
	 */
	private static $found = array();

	/**
	 * The list of categories that have a template, kept for the request.
	 *
	 * @var array<string,int[]>|null
	 */
	private static $index = null;

	/**
	 * Registers the hooks.
	 */
	public static function hooks(): void {
		// After Meta_Store saved or removed the row of a term.
		add_action( 'seosonar_meta_changed', array( __CLASS__, 'on_change' ), 10, 2 );
	}

	/**
	 * Whether a taxonomy sorts pages into categories: public, with a
	 * tree, and attached to at least one type of page visitors can open.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public static function supports( string $taxonomy ): bool {
		return array() !== self::post_types( $taxonomy );
	}

	/**
	 * The types of page a taxonomy sorts.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string[] Post type names.
	 */
	public static function post_types( string $taxonomy ): array {
		$object = get_taxonomy( $taxonomy );
		if ( ! $object || empty( $object->public ) || empty( $object->hierarchical ) ) {
			return array();
		}
		$types = array();
		foreach ( isset( $object->object_type ) ? (array) $object->object_type : array() as $post_type ) {
			if ( is_string( $post_type ) && is_post_type_viewable( $post_type ) && in_array( $taxonomy, self::taxonomies( $post_type ), true ) ) {
				$types[] = $post_type;
			}
		}
		return $types;
	}

	/**
	 * The taxonomies whose categories may give templates to a type of
	 * page: its categories first, then its other trees.
	 *
	 * @param string $post_type Post type name.
	 * @return string[] Taxonomy names.
	 */
	public static function taxonomies( string $post_type ): array {
		$main  = array();
		$other = array();
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
			if ( empty( $taxonomy->public ) || empty( $taxonomy->hierarchical ) ) {
				continue;
			}
			// The categories of the type come before its other trees (brands, for one): WooCommerce
			// registers the brands of a product before its categories, so the order of registration
			// alone would let a brand speak before a category of the same depth.
			if ( 1 === preg_match( '/(^|_)(cat|cats|category|categories)$/', (string) $taxonomy->name ) ) {
				$main[] = (string) $taxonomy->name;
			} else {
				$other[] = (string) $taxonomy->name;
			}
		}
		$names = array_merge( $main, $other );
		/**
		 * Filters the taxonomies whose categories may give title and
		 * description templates to the pages of a type.
		 *
		 * @param string[] $names     Taxonomy names, the first one wins a tie.
		 * @param string   $post_type Post type name.
		 */
		$filtered = apply_filters( 'seosonar_item_template_taxonomies', $names, $post_type );
		return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : $names;
	}

	/**
	 * The two templates of one category, as stored. Empty strings when it has none.
	 *
	 * @param int $term_id Term ID.
	 * @return array{title:string,description:string}
	 */
	public static function of_term( int $term_id ): array {
		$extra = Meta_Store::get( 'term', $term_id )['extra'];
		return array(
			'title'       => isset( $extra[ self::TITLE ] ) && is_string( $extra[ self::TITLE ] ) ? $extra[ self::TITLE ] : '',
			'description' => isset( $extra[ self::DESCRIPTION ] ) && is_string( $extra[ self::DESCRIPTION ] ) ? $extra[ self::DESCRIPTION ] : '',
		);
	}

	/**
	 * The categories that have a template, by taxonomy.
	 *
	 * @return array<string,int[]>
	 */
	public static function index(): array {
		if ( null !== self::$index ) {
			return self::$index;
		}
		$stored = Store::get( self::INDEX, false );
		if ( ! is_array( $stored ) ) {
			// Never built on this site (or lost): read once from the SEO values, then kept.
			$stored = self::rebuild();
		}
		$index = array();
		foreach ( $stored as $taxonomy => $ids ) {
			if ( is_string( $taxonomy ) && is_array( $ids ) && ! empty( $ids ) ) {
				$index[ $taxonomy ] = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
			}
		}
		self::$index = $index;
		return $index;
	}

	/**
	 * Builds the list from the stored SEO values of the terms, and keeps it.
	 *
	 * @return array<string,int[]>
	 */
	public static function rebuild(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read once; the answer is kept.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT object_id FROM %i WHERE object_type = %s AND ( extra LIKE %s OR extra LIKE %s ) ORDER BY object_id ASC LIMIT 5000',
				Installer::table(),
				'term',
				'%' . $wpdb->esc_like( '"' . self::TITLE . '"' ) . '%',
				'%' . $wpdb->esc_like( '"' . self::DESCRIPTION . '"' ) . '%'
			)
		);

		$index = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$term = get_term( (int) $id );
			if ( $term instanceof \WP_Term ) {
				$index[ $term->taxonomy ][] = (int) $term->term_id;
			}
		}
		Store::set( self::INDEX, $index, true );
		self::$index = null;
		self::$found = array();
		return $index;
	}

	/**
	 * Keeps the list in step when the SEO values of a term change or go.
	 *
	 * @param mixed $object_type post, term or user.
	 * @param mixed $object_id   Object ID.
	 */
	public static function on_change( $object_type, $object_id ): void {
		self::$found = array();
		if ( 'term' !== $object_type ) {
			return;
		}
		$term_id = (int) $object_id;
		$index   = self::index();
		$before  = $index;

		// Out of every list first: a deleted term is no longer known by its taxonomy.
		foreach ( $index as $taxonomy => $ids ) {
			$index[ $taxonomy ] = array_values( array_diff( $ids, array( $term_id ) ) );
			if ( empty( $index[ $taxonomy ] ) ) {
				unset( $index[ $taxonomy ] );
			}
		}
		$templates = self::of_term( $term_id );
		$term      = '' !== $templates['title'] || '' !== $templates['description'] ? get_term( $term_id ) : null;
		if ( $term instanceof \WP_Term ) {
			$index[ $term->taxonomy ][] = $term_id;
			sort( $index[ $term->taxonomy ] );
		}
		if ( $index !== $before ) {
			Store::set( self::INDEX, $index, true );
			self::$index = null;
		}
	}

	/**
	 * The templates the categories of a post give it.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @return array{title:string,description:string,title_term:int,description_term:int}
	 */
	public static function for_post( int $post_id, string $post_type ): array {
		$none = array(
			'title'            => '',
			'description'      => '',
			'title_term'       => 0,
			'description_term' => 0,
		);
		if ( $post_id < 1 ) {
			return $none;
		}
		$index = self::index();
		if ( empty( $index ) ) {
			return $none;
		}
		if ( isset( self::$found[ $post_id ] ) ) {
			return self::$found[ $post_id ];
		}

		// For each field: template, term, depth of that term, rank of its taxonomy.
		$best = array(
			'title'       => null,
			'description' => null,
		);
		foreach ( self::taxonomies( $post_type ) as $rank => $taxonomy ) {
			if ( empty( $index[ $taxonomy ] ) ) {
				continue;
			}
			$terms = get_the_terms( $post_id, $taxonomy );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			$have = array_flip( $index[ $taxonomy ] );
			foreach ( array_slice( $terms, 0, 50 ) as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				// The category itself, then its parents, the nearest first.
				$chain  = array_merge( array( (int) $term->term_id ), array_map( 'intval', get_ancestors( (int) $term->term_id, $taxonomy, 'taxonomy' ) ) );
				$needed = array(
					'title'       => true,
					'description' => true,
				);
				foreach ( $chain as $step => $id ) {
					if ( empty( $needed ) ) {
						break;
					}
					if ( ! isset( $have[ $id ] ) ) {
						continue;
					}
					$templates = self::of_term( $id );
					$depth     = count( $chain ) - 1 - $step;
					foreach ( array_keys( $needed ) as $field ) {
						if ( '' === $templates[ $field ] ) {
							continue;
						}
						unset( $needed[ $field ] ); // The nearest one speaks for this branch.
						$candidate = array( $templates[ $field ], $id, $depth, (int) $rank );
						if ( null === $best[ $field ] || self::beats( $candidate, $best[ $field ] ) ) {
							$best[ $field ] = $candidate;
						}
					}
				}
			}
		}

		$out = $none;
		foreach ( $best as $field => $winner ) {
			if ( null !== $winner ) {
				$out[ $field ]           = (string) $winner[0];
				$out[ $field . '_term' ] = (int) $winner[1];
			}
		}
		self::$found[ $post_id ] = $out;
		return $out;
	}

	/**
	 * Whether a category's template comes before another's: the deeper
	 * one, then a category before another tree, then the oldest category.
	 *
	 * @param array $one   Template, term, depth, rank.
	 * @param array $other Template, term, depth, rank.
	 */
	private static function beats( array $one, array $other ): bool {
		if ( $one[2] !== $other[2] ) {
			return $one[2] > $other[2];
		}
		if ( $one[3] !== $other[3] ) {
			return $one[3] < $other[3];
		}
		return $one[1] < $other[1];
	}

	/**
	 * What a page of a category gets when the category itself sets
	 * nothing: the template of its nearest parent that has one, else the
	 * one of the content type, else the one of the site.
	 *
	 * @param \WP_Term $term      Category.
	 * @param string   $post_type Type of the pages.
	 * @return array{title:string,description:string}
	 */
	public static function inherited_by( \WP_Term $term, string $post_type ): array {
		$type   = Settings::type_config( 'post:' . $post_type );
		$global = Settings::all()['global'];
		$out    = array(
			'title'       => '' !== $type['title'] ? $type['title'] : (string) $global['title'],
			'description' => '' !== $type['description'] ? $type['description'] : (string) $global['description'],
		);
		$needed = array(
			'title'       => true,
			'description' => true,
		);
		foreach ( get_ancestors( (int) $term->term_id, $term->taxonomy, 'taxonomy' ) as $parent ) {
			$templates = self::of_term( (int) $parent );
			foreach ( array_keys( $needed ) as $field ) {
				if ( '' !== $templates[ $field ] ) {
					$out[ $field ] = $templates[ $field ];
					unset( $needed[ $field ] );
				}
			}
			if ( empty( $needed ) ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * One published page of a category, the most recent: the example the
	 * screens show a template on. Zero when the category has none.
	 *
	 * @param \WP_Term $term Category.
	 */
	public static function sample( \WP_Term $term ): int {
		$types = self::post_types( $term->taxonomy );
		if ( empty( $types ) ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude, WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one row, on an admin screen.
				'tax_query'              => array(
					array(
						'taxonomy' => $term->taxonomy,
						'field'    => 'term_id',
						'terms'    => array( (int) $term->term_id ),
					),
				),
			)
		);
		return is_array( $ids ) && ! empty( $ids ) ? (int) $ids[0] : 0;
	}

	/**
	 * Forgets what was worked out during this request (for tests, and
	 * after a change made outside Meta_Store).
	 */
	public static function reset(): void {
		self::$found = array();
		self::$index = null;
	}
}
