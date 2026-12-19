<?php
/**
 * Scores: the columns of the lists of content.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Scores;

use SEOsonar\Admin\Item_Panel;

defined( 'ABSPATH' ) || exit;

/**
 * Two narrow columns, "SEO" and "Readability", in the lists of posts,
 * pages, products and categories. The lists of posts can be sorted by
 * them and narrowed to one SEO state.
 */
final class Lists {

	const SEO   = 'seosonar';
	const READ  = 'seosonar_read';
	const STATE = 'seosonar_state';

	/**
	 * Scores of the rows of the list being printed.
	 *
	 * @var array<string,array<int,array>>
	 */
	private static $loaded = array();

	/**
	 * Whether the hooks are registered.
	 *
	 * @var bool
	 */
	private static $started = false;

	/**
	 * Registers the hooks of the list screens.
	 */
	public static function init(): void {
		if ( self::$started || ! Store::ready() || ! \SEOsonar\Roles::box() ) {
			return;
		}
		self::$started = true;
		$types         = Store::types();

		foreach ( array_keys( $types['post'] ) as $post_type ) {
			add_filter( 'manage_' . $post_type . '_posts_columns', array( __CLASS__, 'columns' ), 20 );
			add_action( 'manage_' . $post_type . '_posts_custom_column', array( __CLASS__, 'post_cell' ), 10, 2 );
			add_filter( 'manage_edit-' . $post_type . '_sortable_columns', array( __CLASS__, 'sortable' ) );
		}
		foreach ( array_keys( $types['term'] ) as $taxonomy ) {
			add_filter( 'manage_edit-' . $taxonomy . '_columns', array( __CLASS__, 'columns' ), 20 );
			add_filter( 'manage_' . $taxonomy . '_custom_column', array( __CLASS__, 'term_cell' ), 10, 3 );
		}
		add_filter( 'posts_clauses', array( __CLASS__, 'clauses' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'filter' ), 20, 1 );
		add_action( 'admin_notices', array( __CLASS__, 'narrowed' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'style' ) );
	}

	/**
	 * The three states, in words.
	 *
	 * @return array<int,string> Stored value => label.
	 */
	public static function labels(): array {
		return array(
			1 => __( 'Problem', 'seosonar' ),
			2 => __( 'To improve', 'seosonar' ),
			3 => __( 'Good', 'seosonar' ),
		);
	}

	/**
	 * Adds the two columns.
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public static function columns( $columns ) {
		if ( is_array( $columns ) ) {
			$columns[ self::SEO ]  = __( 'SEO', 'seosonar' );
			$columns[ self::READ ] = __( 'Readability', 'seosonar' );
		}
		return $columns;
	}

	/**
	 * Makes the two columns sortable.
	 *
	 * @param mixed $columns Sortable columns.
	 * @return mixed
	 */
	public static function sortable( $columns ) {
		if ( is_array( $columns ) ) {
			$columns[ self::SEO ]  = self::SEO;
			$columns[ self::READ ] = self::READ;
		}
		return $columns;
	}

	/**
	 * One cell: the three bars of the state (one lit for a problem, two for
	 * "to improve", three for good) and the share of checks passed.
	 *
	 * @param array|null $row    Stored score, null when there is none.
	 * @param string     $column Column.
	 */
	public static function cell( ?array $row, string $column ): string {
		$read  = self::READ === $column;
		$state = null !== $row ? (int) $row[ $read ? 'readability' : 'seo' ] : 0;
		$total = null !== $row ? (int) $row[ $read ? 'read_total' : 'seo_total' ] : 0;
		$good  = null !== $row ? (int) $row[ $read ? 'read_good' : 'seo_good' ] : 0;
		$names = array(
			1 => 'bad',
			2 => 'warn',
			3 => 'good',
		);
		$words = self::labels();
		if ( ! isset( $names[ $state ] ) || $total < 1 ) {
			$text = null === $row ? __( 'Not scored yet', 'seosonar' ) : __( 'Nothing to check', 'seosonar' );
			return '<span class="nxs-score is-none" title="' . esc_attr( $text ) . '">' . Item_Panel::bars( 16 ) . '<span class="screen-reader-text">' . esc_html( $text ) . '</span></span>';
		}
		$percent = (int) round( 100 * $good / $total );
		/* translators: 1: state, such as "To improve", 2: number of checks passed, 3: number of checks. */
		$text = sprintf( __( '%1$s: %2$s of %3$s checks passed', 'seosonar' ), $words[ $state ], number_format_i18n( $good ), number_format_i18n( $total ) );
		return '<span class="nxs-score is-' . esc_attr( $names[ $state ] ) . '" title="' . esc_attr( $text ) . '">' . Item_Panel::bars( 16 ) . '<span class="nxs-share" aria-hidden="true">' . esc_html( (string) $percent ) . '&nbsp;%</span><span class="screen-reader-text">' . esc_html( $text ) . '</span></span>';
	}

	/**
	 * The score of one row. The first row asked for loads the scores
	 * of the whole page of the list, in one query.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	private static function row( string $object_type, int $object_id ): ?array {
		if ( ! isset( self::$loaded[ $object_type ] ) ) {
			$ids = array();
			if ( 'post' === $object_type && isset( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) && ! empty( $GLOBALS['wp_query']->posts ) && is_array( $GLOBALS['wp_query']->posts ) ) {
				foreach ( $GLOBALS['wp_query']->posts as $post ) {
					$ids[] = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : (int) $post;
				}
			}
			self::$loaded[ $object_type ] = Store::many( $object_type, $ids );
		}
		if ( ! array_key_exists( $object_id, self::$loaded[ $object_type ] ) ) {
			$one                                        = Store::many( $object_type, array( $object_id ) );
			self::$loaded[ $object_type ][ $object_id ] = isset( $one[ $object_id ] ) ? $one[ $object_id ] : null;
		}
		return self::$loaded[ $object_type ][ $object_id ];
	}

	/**
	 * Prints a cell of a list of posts.
	 *
	 * @param mixed $column  Column.
	 * @param mixed $post_id Post ID.
	 */
	public static function post_cell( $column, $post_id ): void {
		if ( self::SEO !== $column && self::READ !== $column ) {
			return;
		}
		echo wp_kses( self::cell( self::row( 'post', (int) $post_id ), (string) $column ), \SEOsonar\Kses::admin() );
	}

	/**
	 * Gives a cell of a list of terms.
	 *
	 * @param mixed $content Content so far.
	 * @param mixed $column  Column.
	 * @param mixed $term_id Term ID.
	 * @return mixed
	 */
	public static function term_cell( $content, $column = '', $term_id = 0 ) {
		if ( self::SEO !== $column && self::READ !== $column ) {
			return $content;
		}
		return self::cell( self::row( 'term', (int) $term_id ), (string) $column );
	}

	/**
	 * The SEO state the list is narrowed to: 0 to 3, or -1 for none.
	 */
	private static function wanted_state(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- narrows a list, changes nothing.
		$raw = isset( $_GET[ self::STATE ] ) ? sanitize_key( wp_unslash( $_GET[ self::STATE ] ) ) : '';
		$map = array(
			'none' => 0,
			'bad'  => 1,
			'warn' => 2,
			'good' => 3,
		);
		return isset( $map[ $raw ] ) ? $map[ $raw ] : -1;
	}

	/**
	 * Sorts and narrows the main list of an admin screen.
	 *
	 * @param mixed $clauses Parts of the query.
	 * @param mixed $query   The query.
	 * @return mixed
	 */
	public static function clauses( $clauses, $query = null ) {
		if ( ! is_array( $clauses ) || ! is_object( $query ) || ! is_admin() || ! method_exists( $query, 'is_main_query' ) || ! $query->is_main_query() ) {
			return $clauses;
		}
		$post_type = $query->get( 'post_type' );
		$post_type = is_string( $post_type ) && '' !== $post_type ? $post_type : 'post';
		if ( ! isset( Store::types()['post'][ $post_type ] ) ) {
			return $clauses;
		}
		$orderby = $query->get( 'orderby' );
		$sorted  = self::SEO === $orderby || self::READ === $orderby;
		$state   = self::wanted_state();
		if ( ! $sorted && $state < 0 ) {
			return $clauses;
		}

		global $wpdb;
		// The names of the two tables come from WordPress itself, never from the request.
		$table = '`' . str_replace( '`', '', Store::table() ) . '`';
		$posts = '`' . str_replace( '`', '', $wpdb->posts ) . '`';

		$clauses['join'] = ( isset( $clauses['join'] ) ? $clauses['join'] : '' ) . " LEFT JOIN {$table} AS nxs ON nxs.object_type = 'post' AND nxs.object_id = {$posts}.ID";

		if ( $state >= 0 ) {
			$clauses['where'] = ( isset( $clauses['where'] ) ? $clauses['where'] : '' ) . ( 0 === $state ? ' AND COALESCE(nxs.seo, 0) = 0' : ' AND nxs.seo = ' . (int) $state );
		}
		if ( $sorted ) {
			$order = 'DESC' === strtoupper( (string) $query->get( 'order' ) ) ? 'DESC' : 'ASC';
			$col   = self::READ === $orderby ? 'readability' : 'seo';
			$good  = self::READ === $orderby ? 'read_good' : 'seo_good';
			$total = self::READ === $orderby ? 'read_total' : 'seo_total';

			$clauses['orderby'] = "COALESCE(nxs.{$col}, 0) {$order}, CASE WHEN COALESCE(nxs.{$total}, 0) = 0 THEN 0 ELSE nxs.{$good} * 100 / nxs.{$total} END {$order}, {$posts}.ID {$order}";
		}
		return $clauses;
	}

	/**
	 * The "All SEO scores" menu above a list of posts.
	 *
	 * @param mixed $post_type Post type of the list.
	 */
	public static function filter( $post_type ): void {
		if ( ! is_string( $post_type ) || ! isset( Store::types()['post'][ $post_type ] ) ) {
			return;
		}
		$now     = self::wanted_state();
		$words   = self::labels();
		$options = array(
			'bad'  => array( 1, $words[1] ),
			'warn' => array( 2, $words[2] ),
			'good' => array( 3, $words[3] ),
			'none' => array( 0, __( 'Not scored yet', 'seosonar' ) ),
		);
		echo '<label class="screen-reader-text" for="nxs-filter">' . esc_html__( 'Filter by SEO score', 'seosonar' ) . '</label><select name="' . esc_attr( self::STATE ) . '" id="nxs-filter"><option value="">' . esc_html__( 'All SEO scores', 'seosonar' ) . '</option>';
		foreach ( $options as $value => $option ) {
			/* translators: %s: state, such as "To improve". */
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $now, $option[0], false ) . '>' . esc_html( sprintf( __( 'SEO: %s', 'seosonar' ), $option[1] ) ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Says, above a list narrowed to one SEO score, that it is narrowed,
	 * how many items it holds, and gives the way back to the whole list.
	 * Without it the list looks like the usual one.
	 */
	public static function narrowed(): void {
		$state  = self::wanted_state();
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $state < 0 || ! is_object( $screen ) || ! isset( $screen->base, $screen->post_type ) || 'edit' !== $screen->base || ! isset( Store::types()['post'][ (string) $screen->post_type ] ) ) {
			return;
		}
		global $wp_query;
		$found = is_object( $wp_query ) && isset( $wp_query->found_posts ) ? max( 0, (int) $wp_query->found_posts ) : 0;
		$words = self::labels();
		$word  = isset( $words[ $state ] ) ? $words[ $state ] : __( 'Not scored yet', 'seosonar' );

		if ( $found > 0 ) {
			/* translators: 1: number of items, 2: state of the score, such as "Problem". */
			$text = sprintf( _n( 'This list only shows the %1$s item whose SEO score is "%2$s".', 'This list only shows the %1$s items whose SEO score is "%2$s".', $found, 'seosonar' ), number_format_i18n( $found ), $word );
		} else {
			/* translators: %s: state of the score, such as "Problem". */
			$text = sprintf( __( 'This list is narrowed to the SEO score "%s", and nothing has it.', 'seosonar' ), $word );
		}
		$all = remove_query_arg( array( self::STATE, 'paged' ) );
		echo '<div class="notice notice-info nxs-narrowed"><p><strong>SEOsonar</strong> — ' . esc_html( $text ) . ' <a href="' . esc_url( $all ) . '">' . esc_html__( 'Show the whole list', 'seosonar' ) . '</a></p></div>';
	}

	/**
	 * A few lines of style for the two columns. The stylesheet of the
	 * plugin is not loaded on the lists for so little.
	 */
	public static function style(): void {
		// Added to the stylesheet of the lists of WordPress since 1.4.1 (the tag was written here, in the code).
		wp_add_inline_style( 'list-tables', wp_strip_all_tags( '.column-seosonar{width:5.5em}.column-seosonar_read{width:7em}.nxs-score{display:inline-flex;align-items:center;gap:6px;white-space:nowrap}.nxs-share{color:#646970;font-size:12px}' . Item_Panel::BARS_CSS ) );
	}
}
