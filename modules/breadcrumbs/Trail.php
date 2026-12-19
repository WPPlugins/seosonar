<?php
/**
 * Breadcrumbs: the trail of a page, from the home page down to it.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Breadcrumbs;

use SEOsonar\Context;
use SEOsonar\Meta_Store;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Works out the trail, once, for everything that shows it: the visible
 * breadcrumbs, their data for search engines, the answer given to a
 * separate front.
 */
final class Trail {

	const ID = 'breadcrumbs';

	/**
	 * Deepest level followed, in categories and in parent pages, as a safety limit.
	 */
	const MAX_DEPTH = 10;

	/**
	 * Longest name of the home page the owner may type.
	 */
	const MAX_HOME = 60;

	/**
	 * The signs offered between two items.
	 */
	const SEPARATORS = array(
		'chevron' => '›',
		'raquo'   => '»',
		'slash'   => '/',
		'gt'      => '>',
		'dash'    => '–',
		'pipe'    => '|',
		'arrow'   => '→',
	);

	/**
	 * The owner's choices.
	 *
	 * @return array{schema:bool,home:string,separator:string,current:bool,blog:bool,archive:bool,woocommerce:bool}
	 */
	public static function settings(): array {
		$stored = Settings::module(
			self::ID,
			array(
				'schema'      => true,
				'home'        => '',
				'separator'   => 'chevron',
				'current'     => true,
				'blog'        => true,
				'archive'     => true,
				'woocommerce' => false,
			)
		);
		return array(
			'schema'      => ! empty( $stored['schema'] ),
			'home'        => is_string( $stored['home'] ) ? self::clean_home( $stored['home'] ) : '',
			'separator'   => is_string( $stored['separator'] ) && isset( self::SEPARATORS[ $stored['separator'] ] ) ? $stored['separator'] : 'chevron',
			'current'     => ! empty( $stored['current'] ),
			'blog'        => ! empty( $stored['blog'] ),
			'archive'     => ! empty( $stored['archive'] ),
			'woocommerce' => ! empty( $stored['woocommerce'] ),
		);
	}

	/**
	 * The name of the home page, as typed: plain text, one line, cut.
	 *
	 * @param mixed $value What was typed.
	 */
	public static function clean_home( $value ): string {
		$text = is_scalar( $value ) ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $value ) ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_HOME ) : substr( $text, 0, self::MAX_HOME );
	}

	/**
	 * Cleans what the settings screen posts.
	 *
	 * @param mixed $modules Module settings, cleaned so far.
	 * @param mixed $raw     What was posted.
	 * @return mixed
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( ! is_array( $raw ) || ! isset( $raw[ self::ID ] ) || ! is_array( $raw[ self::ID ] ) ) {
			return $modules;
		}
		$input   = $raw[ self::ID ];
		$current = self::settings();
		foreach ( array( 'schema', 'current', 'blog', 'archive', 'woocommerce' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				$current[ $flag ] = (bool) wp_validate_boolean( $input[ $flag ] );
			}
		}
		if ( array_key_exists( 'home', $input ) ) {
			$current['home'] = self::clean_home( $input['home'] );
		}
		if ( isset( $input['separator'] ) && is_string( $input['separator'] ) && isset( self::SEPARATORS[ $input['separator'] ] ) ) {
			$current['separator'] = $input['separator'];
		}
		$modules[ self::ID ] = $current;
		return $modules;
	}

	/**
	 * The sign between two items.
	 */
	public static function separator(): string {
		return self::SEPARATORS[ self::settings()['separator'] ];
	}

	/**
	 * The name of the home page in the trail.
	 */
	public static function home_name(): string {
		$typed = self::settings()['home'];
		return '' !== $typed ? $typed : __( 'Home', 'seosonar' );
	}

	/**
	 * Name of an item: its breadcrumb title when the owner gave one, else
	 * its usual name.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @param string $name        Usual name.
	 */
	public static function name( string $object_type, int $object_id, string $name ): string {
		$extra = Meta_Store::get( $object_type, $object_id )['extra'];
		$title = isset( $extra['breadcrumb_title'] ) && is_string( $extra['breadcrumb_title'] ) ? Tokens::plain( $extra['breadcrumb_title'] ) : '';
		return '' !== $title ? $title : Tokens::plain( $name );
	}

	/**
	 * One item.
	 *
	 * @param string $name Name.
	 * @param mixed  $url  Address as WordPress gives it, or nothing.
	 * @return array{name:string,url:string}
	 */
	private static function item( string $name, $url ): array {
		return array(
			'name' => $name,
			'url'  => is_string( $url ) && '' !== $url ? Resolver::public_url( $url ) : '',
		);
	}

	/**
	 * One term as an item.
	 *
	 * @param \WP_Term $term Term.
	 * @return array{name:string,url:string}
	 */
	private static function term_item( \WP_Term $term ): array {
		$link = get_term_link( $term );
		return self::item( self::name( 'term', (int) $term->term_id, (string) $term->name ), is_wp_error( $link ) ? '' : (string) $link );
	}

	/**
	 * A term and the terms above it, the highest first.
	 *
	 * @param \WP_Term $term Term.
	 * @return \WP_Term[]
	 */
	private static function with_ancestors( \WP_Term $term ): array {
		$chain = array();
		$above = array_slice( array_map( 'intval', (array) get_ancestors( (int) $term->term_id, (string) $term->taxonomy, 'taxonomy' ) ), 0, self::MAX_DEPTH );
		foreach ( array_reverse( $above ) as $id ) {
			$parent = get_term( $id, (string) $term->taxonomy );
			if ( $parent instanceof \WP_Term ) {
				$chain[] = $parent;
			}
		}
		$chain[] = $term;
		return $chain;
	}

	/**
	 * The taxonomy that files the items of a post type in the trail:
	 * categories for posts, else the first public taxonomy with levels.
	 *
	 * @param string $post_type Post type.
	 */
	public static function taxonomy_for( string $post_type ): string {
		$found = '';
		if ( 'post' === $post_type ) {
			$found = 'category';
		} else {
			foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
				if ( ! empty( $taxonomy->hierarchical ) && ! empty( $taxonomy->public ) && is_taxonomy_viewable( $taxonomy ) ) {
					$found = (string) $taxonomy->name;
					break;
				}
			}
		}

		/**
		 * Filters the taxonomy whose terms stand in the trail of the
		 * items of a post type. An empty answer leaves terms out.
		 *
		 * @param string $taxonomy  Taxonomy name, or empty.
		 * @param string $post_type Post type.
		 */
		$filtered = apply_filters( 'seosonar_breadcrumb_taxonomy', $found, $post_type );
		return is_string( $filtered ) && ( '' === $filtered || taxonomy_exists( $filtered ) ) ? $filtered : $found;
	}

	/**
	 * The path of terms a post is filed under, the highest first.
	 *
	 * A post can be in several categories. The deepest one wins, as it
	 * says the most about the post; on a tie, the oldest. The category
	 * WordPress gives by default ("Uncategorized") says nothing.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return \WP_Term[]
	 */
	public static function term_chain( int $post_id, string $taxonomy ): array {
		$terms = '' !== $taxonomy ? get_the_terms( $post_id, $taxonomy ) : false;
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return array();
		}
		$default = (int) get_option( 'category' === $taxonomy ? 'default_category' : 'default_term_' . $taxonomy, 0 );

		$best  = null;
		$depth = -1;
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term || (int) $term->term_id === $default ) {
				continue;
			}
			$levels = count( (array) get_ancestors( (int) $term->term_id, $taxonomy, 'taxonomy' ) );
			if ( null === $best || $levels > $depth || ( $levels === $depth && (int) $term->term_id < (int) $best->term_id ) ) {
				$best  = $term;
				$depth = $levels;
			}
		}
		$chain = null === $best ? array() : self::with_ancestors( $best );

		/**
		 * Filters the path of terms shown in the trail of a post.
		 *
		 * @param \WP_Term[] $chain    Terms, the highest first.
		 * @param int        $post_id  Post ID.
		 * @param string     $taxonomy Taxonomy.
		 */
		$filtered = apply_filters( 'seosonar_breadcrumb_terms', $chain, $post_id, $taxonomy );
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
	 * The page that lists the posts, when the site has one apart from
	 * its home page.
	 */
	private static function posts_page(): ?\WP_Post {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return null;
		}
		$page = get_post( (int) get_option( 'page_for_posts' ) );
		return $page instanceof \WP_Post && 'publish' === $page->post_status && '' === (string) $page->post_password ? $page : null;
	}

	/**
	 * The items between the home page and a post.
	 *
	 * @param \WP_Post $post     Post.
	 * @param array    $settings The owner's choices.
	 * @return array<int,array{name:string,url:string}>
	 */
	private static function above_post( \WP_Post $post, array $settings ): array {
		$trail = array();
		$type  = get_post_type_object( $post->post_type );

		if ( 'post' === $post->post_type ) {
			$blog = $settings['blog'] ? self::posts_page() : null;
			if ( null !== $blog ) {
				$trail[] = self::item( self::name( 'post', (int) $blog->ID, (string) $blog->post_title ), (string) get_permalink( $blog ) );
			}
		} elseif ( $settings['archive'] && $type && ! empty( $type->has_archive ) ) {
			$link = get_post_type_archive_link( $post->post_type );
			if ( is_string( $link ) && '' !== $link ) {
				$trail[] = self::item( Tokens::plain( (string) $type->labels->name ), $link );
			}
		}

		foreach ( self::term_chain( (int) $post->ID, self::taxonomy_for( $post->post_type ) ) as $term ) {
			$trail[] = self::term_item( $term );
		}

		if ( is_post_type_hierarchical( $post->post_type ) ) {
			$above = array_slice( array_map( 'intval', (array) get_post_ancestors( $post ) ), 0, self::MAX_DEPTH );
			foreach ( array_reverse( $above ) as $id ) {
				$parent = get_post( $id );
				// A parent a visitor cannot open is not a step of the way.
				if ( $parent instanceof \WP_Post && 'publish' === $parent->post_status && '' === (string) $parent->post_password ) {
					$trail[] = self::item( self::name( 'post', (int) $parent->ID, (string) $parent->post_title ), (string) get_permalink( $parent ) );
				}
			}
		}
		return $trail;
	}

	/**
	 * The trail of a page: the home page first, the page itself last.
	 * Empty for the home page, which has no way to show.
	 *
	 * @param Context $context Page.
	 * @return array<int,array{name:string,url:string}>
	 */
	public static function build( Context $context ): array {
		$settings = self::settings();
		$object   = $context->object;
		$home     = self::item( self::home_name(), home_url( '/' ) );

		/**
		 * Filters where the trail of a page comes from. A module that
		 * knows a kind of page better (WooCommerce: the category path of
		 * a product) gives the whole trail here, the home page first.
		 *
		 * @param array|null $trail   Null: SEOsonar works the trail out.
		 * @param Context    $context Page.
		 */
		$given = apply_filters( 'seosonar_breadcrumb_source', null, $context );
		if ( is_array( $given ) && ! empty( $given ) ) {
			$trail = self::clean( $given );
			// The home page keeps the name chosen on the Breadcrumbs screen.
			if ( isset( $trail[0] ) && untrailingslashit( $trail[0]['url'] ) === untrailingslashit( $home['url'] ) ) {
				$trail[0]['name'] = $home['name'];
			}
		} else {
			$trail = array();
			switch ( $context->kind ) {
				case 'singular':
					if ( $object instanceof \WP_Post ) {
						$trail   = self::above_post( $object, $settings );
						$trail[] = self::item( self::name( 'post', (int) $object->ID, (string) $object->post_title ), (string) get_permalink( $object ) );
					}
					break;
				case 'posts_page':
					if ( $object instanceof \WP_Post ) {
						$trail[] = self::item( self::name( 'post', (int) $object->ID, (string) $object->post_title ), (string) get_permalink( $object ) );
					}
					break;
				case 'term':
					if ( $object instanceof \WP_Term ) {
						foreach ( self::with_ancestors( $object ) as $term ) {
							$trail[] = self::term_item( $term );
						}
					}
					break;
				case 'archive':
					if ( $object instanceof \WP_Post_Type ) {
						$trail[] = self::item( Tokens::plain( (string) $object->labels->name ), get_post_type_archive_link( $object->name ) );
					}
					break;
				case 'author':
					if ( $object instanceof \WP_User ) {
						$trail[] = self::item( Tokens::plain( (string) $object->display_name ), get_author_posts_url( (int) $object->ID ) );
					}
					break;
				case 'date':
					$trail = self::dates( $context );
					break;
				case 'search':
					/* translators: %s: the words a visitor searched for. */
					$trail[] = self::item( sprintf( __( 'Search results for "%s"', 'seosonar' ), Tokens::plain( (string) $context->search ) ), '' );
					break;
				case '404':
					$trail[] = self::item( __( 'Page not found', 'seosonar' ), '' );
					break;
			}
			if ( ! empty( $trail ) ) {
				array_unshift( $trail, $home );
			}
		}

		/**
		 * Filters the trail of a page.
		 *
		 * @param array   $trail   List of [ name, url ], the home page first.
		 * @param Context $context Page.
		 */
		$filtered = apply_filters( 'seosonar_breadcrumb_trail', $trail, $context );
		return self::clean( is_array( $filtered ) ? $filtered : $trail );
	}

	/**
	 * The year, the month and the day of a date archive.
	 *
	 * @param Context $context Page.
	 * @return array<int,array{name:string,url:string}>
	 */
	private static function dates( Context $context ): array {
		global $wp_locale;
		$date  = is_array( $context->date ) ? $context->date : array();
		$year  = isset( $date['year'] ) ? (int) $date['year'] : 0;
		$month = isset( $date['month'] ) ? (int) $date['month'] : 0;
		$day   = isset( $date['day'] ) ? (int) $date['day'] : 0;
		$trail = array();
		if ( $year < 1 ) {
			return $trail;
		}
		$trail[] = self::item( (string) $year, get_year_link( $year ) );
		if ( $month >= 1 && $month <= 12 ) {
			$trail[] = self::item( $wp_locale instanceof \WP_Locale ? (string) $wp_locale->get_month( $month ) : (string) $month, get_month_link( $year, $month ) );
			if ( $day >= 1 && $day <= 31 ) {
				$trail[] = self::item( (string) $day, get_day_link( $year, $month, $day ) );
			}
		}
		return $trail;
	}

	/**
	 * Keeps what is an item: a name, and an address or none. Whatever
	 * a filter hands back, what is shown is a plain name and a clean URL.
	 *
	 * @param array $trail Items.
	 * @return array<int,array{name:string,url:string}>
	 */
	public static function clean( array $trail ): array {
		$out = array();
		foreach ( array_slice( $trail, 0, 3 * self::MAX_DEPTH ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['name'] ) || ! is_string( $item['name'] ) ) {
				continue;
			}
			$name = Tokens::plain( $item['name'] );
			if ( '' === $name ) {
				continue;
			}
			$url   = isset( $item['url'] ) && is_string( $item['url'] ) ? esc_url_raw( $item['url'], array( 'http', 'https' ) ) : '';
			$out[] = array(
				'name' => $name,
				'url'  => $url,
			);
		}
		return $out;
	}

	/**
	 * Whether the trail of this page is worked out here, and not handed
	 * over by a module that also writes its data for search engines.
	 *
	 * @param Context $context Page.
	 */
	public static function own( Context $context ): bool {
		$given = apply_filters( 'seosonar_breadcrumb_source', null, $context );
		return ! is_array( $given ) || empty( $given );
	}
}
