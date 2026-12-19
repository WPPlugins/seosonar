<?php
/**
 * Related pages and Sub-pages: the lists, the shortcodes and the blocks.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Related;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Each list is built from published pages, and kept small.
 */
final class Related {

	const STYLE = 'seosonar-related';

	const RELATED_BLOCK     = 'seosonar/related';
	const SUBPAGES_BLOCK    = 'seosonar/subpages';
	const RELATED_SHORT     = 'seosonar_related';
	const SUBPAGES_SHORT    = 'seosonar_subpages';

	const DEFAULT_NUMBER = 5;
	const MAX_NUMBER     = 20;

	const CSS = '.seosonar-related{margin:1.5em 0}.seosonar-related__title{margin:0 0 .4em;font-size:1.1em}.seosonar-related__list{list-style:disc;margin:0;padding-left:1.4em;display:flex;flex-direction:column;gap:.25em}.seosonar-related__item{margin:0}';

	/**
	 * Registers the style, the two shortcodes and the two blocks.
	 */
	public static function register(): void {
		wp_register_style( self::STYLE, false, array(), SEOSONAR_VERSION );
		wp_add_inline_style( self::STYLE, self::CSS );
		add_shortcode( self::RELATED_SHORT, array( __CLASS__, 'related_shortcode' ) );
		add_shortcode( self::SUBPAGES_SHORT, array( __CLASS__, 'subpages_shortcode' ) );

		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script( 'seosonar-related-block', SEOSONAR_URL . 'modules/related/block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ), SEOSONAR_VERSION, true );
		wp_add_inline_script(
			'seosonar-related-block',
			'window.seosonarRelated = ' . wp_json_encode(
				array(
					'relatedTitle'  => __( 'Related pages', 'seosonar' ),
					'subpagesTitle' => __( 'In this section', 'seosonar' ),
					'sample'        => array( __( 'A related page', 'seosonar' ), __( 'Another page', 'seosonar' ), __( 'A third page', 'seosonar' ) ),
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			),
			'before'
		);

		$common = array(
			'api_version'           => 3,
			'category'              => 'theme',
			'icon'                  => 'admin-links',
			'supports'              => array(
				'html'       => false,
				'align'      => array( 'wide' ),
				'color'      => array( 'text' => true, 'background' => true, 'link' => true ),
				'typography' => array( 'fontSize' => true, 'lineHeight' => true ),
				'spacing'    => array( 'margin' => true, 'padding' => true ),
			),
			'attributes'            => array(
				'title'  => array( 'type' => 'string', 'default' => '' ),
				'number' => array( 'type' => 'number', 'default' => self::DEFAULT_NUMBER ),
			),
			'editor_script_handles' => array( 'seosonar-related-block' ),
			'style_handles'         => array( self::STYLE ),
		);
		register_block_type(
			self::RELATED_BLOCK,
			array_merge(
				$common,
				array(
					'title'           => __( 'SEOsonar Related Pages', 'seosonar' ),
					'description'     => __( 'Links to other pages that share the most categories and tags with this one.', 'seosonar' ),
					'keywords'        => array( 'related', 'links', 'seo' ),
					'render_callback' => array( __CLASS__, 'related_block' ),
				)
			)
		);
		register_block_type(
			self::SUBPAGES_BLOCK,
			array_merge(
				$common,
				array(
					'title'           => __( 'SEOsonar Sub-pages', 'seosonar' ),
					'description'     => __( 'Links to the child pages of this page.', 'seosonar' ),
					'keywords'        => array( 'children', 'sub-pages', 'links', 'seo' ),
					'render_callback' => array( __CLASS__, 'subpages_block' ),
				)
			)
		);
	}

	/**
	 * The post the current page is about, or null when the page is not a
	 * single post or page.
	 */
	private static function current_post(): ?\WP_Post {
		if ( ! is_singular() ) {
			return null;
		}
		$post = get_queried_object();
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * The published posts that share the most categories and tags with a
	 * post, the most shared first. The post itself is never in the list.
	 *
	 * @param \WP_Post $post   The post.
	 * @param int      $number How many at most.
	 * @return \WP_Post[]
	 */
	public static function related_posts( \WP_Post $post, int $number ): array {
		global $wpdb;
		$number = max( 1, min( self::MAX_NUMBER, $number ) );

		// Public taxonomies that group content: categories, tags, and the like.
		$taxonomies = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! empty( $taxonomy->public ) && ! empty( $taxonomy->show_ui ) ) {
				$taxonomies[] = $taxonomy->name;
			}
		}
		if ( empty( $taxonomies ) ) {
			return array();
		}
		// The join below is on term_taxonomy_id, so those are the IDs to match.
		$term_ids = wp_get_object_terms( $post->ID, $taxonomies, array( 'fields' => 'tt_ids' ) );
		if ( is_wp_error( $term_ids ) || empty( $term_ids ) ) {
			return array();
		}
		$term_ids = array_map( 'intval', $term_ids );
		$marks    = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$values   = array_merge( $term_ids, array( $post->post_type, $post->ID, $number ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- shared-term count, read only; $marks is a list of %d placeholders, one per term, and every value goes through them.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID WHERE tr.term_taxonomy_id IN ( $marks ) AND p.post_type = %s AND p.post_status = 'publish' AND LENGTH(p.post_password) = 0 AND p.ID <> %d GROUP BY p.ID ORDER BY COUNT( tr.term_taxonomy_id ) DESC, p.post_date DESC LIMIT %d",
				$values
			)
		);
		// phpcs:enable
		return self::posts_in_order( array_map( 'intval', (array) $ids ) );
	}

	/**
	 * The published child pages of a page, in the order a menu would show
	 * them.
	 *
	 * @param \WP_Post $post   The page.
	 * @param int      $number How many at most.
	 * @return \WP_Post[]
	 */
	public static function child_pages( \WP_Post $post, int $number ): array {
		if ( ! is_post_type_hierarchical( $post->post_type ) ) {
			return array();
		}
		$children = get_posts(
			array(
				'post_type'        => $post->post_type,
				'post_parent'      => $post->ID,
				'post_status'      => 'publish',
				'has_password'     => false,
				'numberposts'      => max( 1, min( self::MAX_NUMBER, $number ) ),
				'orderby'          => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
				'suppress_filters' => false,
			)
		);
		return self::open( is_array( $children ) ? $children : array() );
	}

	/**
	 * Of a list of posts, those with no password at all (1.3.6): looked at
	 * exactly, since MySQL takes a password made of spaces for none.
	 *
	 * @param array $posts Posts.
	 * @return \WP_Post[]
	 */
	private static function open( array $posts ): array {
		return array_values(
			array_filter(
				$posts,
				static function ( $post ) {
					if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
						return false;
					}
					return ! ( '' !== (string) $post->post_password );
				}
			)
		);
	}

	/**
	 * Loads posts by ID and keeps the order of the IDs.
	 *
	 * @param int[] $ids IDs.
	 * @return \WP_Post[]
	 */
	private static function posts_in_order( array $ids ): array {
		if ( empty( $ids ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post__in'            => $ids,
				'post_type'           => 'any',
				'post_status'         => 'publish',
				'numberposts'         => count( $ids ),
				'orderby'             => 'post__in',
				'ignore_sticky_posts' => true,
				'suppress_filters'    => false,
			)
		);
		return self::open( is_array( $posts ) ? $posts : array() );
	}

	/**
	 * The list as HTML: a navigation landmark with a heading and a list
	 * of links. Nothing when the list is empty.
	 *
	 * @param \WP_Post[] $posts The pages to link to.
	 * @param string     $title The heading.
	 * @param string     $attrs Attributes of the wrapper, already escaped.
	 * @return string
	 */
	public static function html( array $posts, string $title, string $attrs = '' ): string {
		if ( empty( $posts ) ) {
			return '';
		}
		$items = '';
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$link = get_permalink( $post );
			$name = get_the_title( $post );
			$name = '' !== trim( $name ) ? $name : __( '(no title)', 'seosonar' );
			if ( ! is_string( $link ) || '' === $link ) {
				continue;
			}
			$items .= '<li class="seosonar-related__item"><a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a></li>';
		}
		if ( '' === $items ) {
			return '';
		}
		if ( '' === $attrs ) {
			$attrs = 'class="seosonar-related"';
		}
		$heading = '' !== trim( $title ) ? '<p class="seosonar-related__title">' . esc_html( $title ) . '</p>' : '';
		return '<nav ' . $attrs . '>' . $heading . '<ul class="seosonar-related__list">' . $items . '</ul></nav>';
	}

	/**
	 * Reads the "number" attribute of a block or shortcode.
	 *
	 * @param mixed $raw Value.
	 */
	private static function number( $raw ): int {
		$number = is_scalar( $raw ) ? (int) $raw : self::DEFAULT_NUMBER;
		return max( 1, min( self::MAX_NUMBER, $number ) );
	}

	/**
	 * Reads the "title" attribute, cleaned.
	 *
	 * @param mixed  $raw      Value.
	 * @param string $fallback Default heading.
	 */
	private static function title( $raw, string $fallback ): string {
		$title = is_scalar( $raw ) ? \SEOsonar\Settings::clean_text( (string) $raw, 120 ) : '';
		return '' !== $title ? $title : $fallback;
	}

	/**
	 * The "Related pages" block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function related_block( $attributes ): string {
		$post = self::current_post();
		if ( null === $post ) {
			return '';
		}
		$attributes = is_array( $attributes ) ? $attributes : array();
		$posts      = self::related_posts( $post, self::number( $attributes['number'] ?? self::DEFAULT_NUMBER ) );
		$wrapper    = function_exists( 'get_block_wrapper_attributes' ) ? get_block_wrapper_attributes( array( 'class' => 'seosonar-related' ) ) : 'class="seosonar-related"';
		return self::html( $posts, self::title( $attributes['title'] ?? '', __( 'Related pages', 'seosonar' ) ), $wrapper );
	}

	/**
	 * The "Sub-pages" block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function subpages_block( $attributes ): string {
		$post = self::current_post();
		if ( null === $post ) {
			return '';
		}
		$attributes = is_array( $attributes ) ? $attributes : array();
		$posts      = self::child_pages( $post, self::number( $attributes['number'] ?? self::DEFAULT_NUMBER ) );
		$wrapper    = function_exists( 'get_block_wrapper_attributes' ) ? get_block_wrapper_attributes( array( 'class' => 'seosonar-related' ) ) : 'class="seosonar-related"';
		return self::html( $posts, self::title( $attributes['title'] ?? '', __( 'In this section', 'seosonar' ) ), $wrapper );
	}

	/**
	 * The "Related pages" shortcode.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string
	 */
	public static function related_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'number' => self::DEFAULT_NUMBER, 'title' => '' ), is_array( $atts ) ? $atts : array(), self::RELATED_SHORT );
		wp_enqueue_style( self::STYLE );
		$post = self::current_post();
		if ( null === $post ) {
			return '';
		}
		return self::html( self::related_posts( $post, self::number( $atts['number'] ) ), self::title( $atts['title'], __( 'Related pages', 'seosonar' ) ) );
	}

	/**
	 * The "Sub-pages" shortcode.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string
	 */
	public static function subpages_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'number' => self::DEFAULT_NUMBER, 'title' => '' ), is_array( $atts ) ? $atts : array(), self::SUBPAGES_SHORT );
		wp_enqueue_style( self::STYLE );
		$post = self::current_post();
		if ( null === $post ) {
			return '';
		}
		return self::html( self::child_pages( $post, self::number( $atts['number'] ) ), self::title( $atts['title'], __( 'In this section', 'seosonar' ) ) );
	}
}
