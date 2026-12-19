<?php
/**
 * Scores: where they are kept.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Scores;

use SEOsonar\Admin\Item_Panel;
use SEOsonar\Panel;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One row per page: its SEO and Readability state and the share of
 * checks passed, as its edit screen would show them. The checks
 * themselves are never copied here: there is one way to work out a
 * score, the one of the edit panel.
 */
final class Store {

	const DB_OPTION  = 'seosonar_scores_db';
	const DB_VERSION = 1;

	/**
	 * States as they are stored, the worst first so that sorting a
	 * list brings the pages that need work to the top. 0: not known.
	 */
	const STATES = array(
		'bad'  => 1,
		'warn' => 2,
		'good' => 3,
	);

	/**
	 * Statuses of the posts that get a score: all but the bin and the
	 * drafts WordPress makes on its own.
	 */
	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Name of the table.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_scores';
	}

	/**
	 * Whether the table exists. Read from an option loaded with every
	 * page: asking costs no query.
	 */
	public static function ready(): bool {
		return self::DB_VERSION === (int) \SEOsonar\Store::get( self::DB_OPTION, 0 );
	}

	/**
	 * Creates the table, once.
	 */
	public static function install(): void {
		if ( self::ready() ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			object_type varchar(8) NOT NULL DEFAULT 'post',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			seo tinyint(3) unsigned NOT NULL DEFAULT 0,
			seo_good smallint(5) unsigned NOT NULL DEFAULT 0,
			seo_total smallint(5) unsigned NOT NULL DEFAULT 0,
			readability tinyint(3) unsigned NOT NULL DEFAULT 0,
			read_good smallint(5) unsigned NOT NULL DEFAULT 0,
			read_total smallint(5) unsigned NOT NULL DEFAULT 0,
			scanned_at datetime NOT NULL,
			PRIMARY KEY  (object_type,object_id),
			KEY seo (object_type,seo),
			KEY readability (object_type,readability)
		) {$charset};";

		// A failed attempt is not repeated on every admin page.
		if ( false !== \SEOsonar\Store::get_temp( 'seosonar_scores_failed' ) ) {
			return;
		}
		dbDelta( $sql );

		// Only a table that is really there counts: some hosts do not let a plugin create one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a look at the schema, once.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $found === $table ) {
			\SEOsonar\Store::set( self::DB_OPTION, self::DB_VERSION, true );
		} else {
			\SEOsonar\Store::set_temp( 'seosonar_scores_failed', 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * The content that gets a score: the post types and taxonomies the
	 * edit panel is shown on.
	 *
	 * @return array{post:array<string,string>,term:array<string,string>} Name => label.
	 */
	public static function types(): array {
		$types = array(
			'post' => array(),
			'term' => array(),
		);
		foreach ( Settings::type_keys() as $key => $label ) {
			if ( ! is_string( $key ) || ! is_string( $label ) ) {
				continue;
			}
			if ( 0 === strpos( $key, 'post:' ) && 'post:attachment' !== $key ) {
				$types['post'][ substr( $key, 5 ) ] = $label;
			} elseif ( 0 === strpos( $key, 'tax:' ) ) {
				$types['term'][ substr( $key, 4 ) ] = $label;
			}
		}
		return $types;
	}

	/**
	 * Works out the score of an item, as its edit screen would.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @return array{seo:int,seo_good:int,seo_total:int,readability:int,read_good:int,read_total:int}|null Null when the item does not exist.
	 */
	public static function score( string $object_type, int $object_id ): ?array {
		$none = array(
			'seo'         => 0,
			'seo_good'    => 0,
			'seo_total'   => 0,
			'readability' => 0,
			'read_good'   => 0,
			'read_total'  => 0,
		);
		try {
			$snapshot = Panel::snapshot( $object_type, $object_id );
		} catch ( \Throwable $error ) {
			return $none; // One page that cannot be read never stops a scan.
		}
		if ( ! is_array( $snapshot ) ) {
			return null;
		}
		$read = static function ( $score ): array {
			$state = is_array( $score ) && isset( $score['state'] ) && is_string( $score['state'] ) && isset( self::STATES[ $score['state'] ] ) ? self::STATES[ $score['state'] ] : 0;
			$total = is_array( $score ) && isset( $score['total'] ) ? max( 0, min( 65535, (int) $score['total'] ) ) : 0;
			$good  = is_array( $score ) && isset( $score['good'] ) ? max( 0, min( $total, (int) $score['good'] ) ) : 0;
			return 0 === $total ? array( 0, 0, 0 ) : array( $state, $good, $total );
		};
		list( $seo, $seo_good, $seo_total ) = $read( isset( $snapshot['score'] ) ? $snapshot['score'] : null );
		list( $rd, $rd_good, $rd_total )    = $read( isset( $snapshot['readability']['score'] ) ? $snapshot['readability']['score'] : null );

		return array(
			'seo'         => $seo,
			'seo_good'    => $seo_good,
			'seo_total'   => $seo_total,
			'readability' => $rd,
			'read_good'   => $rd_good,
			'read_total'  => $rd_total,
		);
	}

	/**
	 * Works out and keeps the score of an item.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @return bool False when the item does not exist.
	 */
	public static function refresh( string $object_type, int $object_id ): bool {
		if ( ! self::ready() || ! in_array( $object_type, array( 'post', 'term' ), true ) || $object_id < 1 ) {
			return false;
		}
		$score = self::score( $object_type, $object_id );
		if ( null === $score ) {
			self::forget( $object_type, $object_id );
			return false;
		}
		global $wpdb;
		$score['object_type'] = $object_type;
		$score['object_id']   = $object_id;
		$score['scanned_at']  = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->replace( self::table(), $score, array( '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%d', '%s' ) );
		return true;
	}

	/**
	 * Forgets the score of an item: it is "not scored" again.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	public static function forget( string $object_type, int $object_id ): void {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete(
			self::table(),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Scores of several items, in one query.
	 *
	 * @param string $object_type post or term.
	 * @param int[]  $ids         Object IDs.
	 * @return array<int,array{seo:int,seo_good:int,seo_total:int,readability:int,read_good:int,read_total:int}>
	 */
	public static function many( string $object_type, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! self::ready() || empty( $ids ) ) {
			return array();
		}
		global $wpdb;
		$ids  = array_slice( $ids, 0, 1000 );
		$args = array_merge( array( self::table(), $object_type ), $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- own table; the list of %d is built from the number of IDs.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, seo, seo_good, seo_total, readability, read_good, read_total FROM %i WHERE object_type = %s AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $args ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['object_id'] ] = array(
				'seo'         => (int) $row['seo'],
				'seo_good'    => (int) $row['seo_good'],
				'seo_total'   => (int) $row['seo_total'],
				'readability' => (int) $row['readability'],
				'read_good'   => (int) $row['read_good'],
				'read_total'  => (int) $row['read_total'],
			);
		}
		return $out;
	}

	/**
	 * How the published content stands, by content type and by state.
	 *
	 * @return array<string,array{label:string,object:string,name:string,seo:int[],readability:int[],total:int}> Each list of counts: not scored, problem, to improve, good.
	 */
	public static function summary(): array {
		$types = self::types();
		$out   = array();
		foreach ( array( 'post', 'term' ) as $object ) {
			foreach ( $types[ $object ] as $name => $label ) {
				$out[ $object . ':' . $name ] = array(
					'label'       => $label,
					'object'      => $object,
					'name'        => $name,
					'seo'         => array( 0, 0, 0, 0 ),
					'readability' => array( 0, 0, 0, 0 ),
					'total'       => 0,
				);
			}
		}
		if ( ! self::ready() || empty( $out ) ) {
			return $out;
		}
		global $wpdb;
		$rows = array();
		if ( ! empty( $types['post'] ) ) {
			$names = array_keys( $types['post'] );
			$args  = array_merge( array( $wpdb->posts, self::table() ), $names );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- the list of %s is built from the number of post types.
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT p.post_type AS name, COALESCE(s.seo, 0) AS seo, COALESCE(s.readability, 0) AS readability, COUNT(*) AS items FROM %i p LEFT JOIN %i s ON s.object_type = 'post' AND s.object_id = p.ID WHERE p.post_status = 'publish' AND p.post_type IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ') GROUP BY p.post_type, COALESCE(s.seo, 0), COALESCE(s.readability, 0)', $args ), ARRAY_A );
			foreach ( is_array( $found ) ? $found : array() as $row ) {
				$row['object'] = 'post';
				$rows[]        = $row;
			}
		}
		if ( ! empty( $types['term'] ) ) {
			$names = array_keys( $types['term'] );
			$args  = array_merge( array( $wpdb->term_taxonomy, self::table() ), $names );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- the list of %s is built from the number of taxonomies.
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT tt.taxonomy AS name, COALESCE(s.seo, 0) AS seo, COALESCE(s.readability, 0) AS readability, COUNT(*) AS items FROM %i tt LEFT JOIN %i s ON s.object_type = 'term' AND s.object_id = tt.term_id WHERE tt.taxonomy IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ') GROUP BY tt.taxonomy, COALESCE(s.seo, 0), COALESCE(s.readability, 0)', $args ), ARRAY_A );
			foreach ( is_array( $found ) ? $found : array() as $row ) {
				$row['object'] = 'term';
				$rows[]        = $row;
			}
		}
		foreach ( $rows as $row ) {
			$key = $row['object'] . ':' . $row['name'];
			if ( ! isset( $out[ $key ] ) ) {
				continue;
			}
			$items = (int) $row['items'];
			$seo   = max( 0, min( 3, (int) $row['seo'] ) );
			$read  = max( 0, min( 3, (int) $row['readability'] ) );

			$out[ $key ]['seo'][ $seo ]          += $items;
			$out[ $key ]['readability'][ $read ] += $items;
			$out[ $key ]['total']                += $items;
		}
		return $out;
	}

	/*
	 * Keeping the scores true.
	 */

	/**
	 * Whether the request is a save by hand: from the edit screen of that
	 * item (the SEO panel was on the page and its nonce is good), or from
	 * "Quick Edit".
	 */
	private static function from_edit_screen(): bool {
		// "Quick Edit" in a list is a save by hand too; WordPress has checked its nonce and the right to edit before saving.
		if ( doing_action( 'wp_ajax_inline-save' ) || doing_action( 'wp_ajax_inline-save-tax' ) ) {
			return true;
		}
		$nonce = isset( $_POST[ Item_Panel::NONCE_NAME ] ) && is_string( $_POST[ Item_Panel::NONCE_NAME ] ) ? sanitize_key( wp_unslash( $_POST[ Item_Panel::NONCE_NAME ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, Item_Panel::NONCE_ACTION ) ) {
			return false;
		}
		return true;
	}

	/**
	 * A post was saved. From its edit screen, it is scored again at
	 * once. Any other way (import, bulk edit, another plugin), its old
	 * score is dropped, which costs one small query: the next scan
	 * scores it again.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function on_save_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! self::ready() || $post_id < 1 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! isset( self::types()['post'][ $post->post_type ] ) ) {
			return;
		}
		if ( in_array( $post->post_status, self::STATUSES, true ) && self::from_edit_screen() && current_user_can( 'edit_post', $post_id ) ) {
			self::refresh( 'post', $post_id );
		} else {
			self::forget( 'post', $post_id );
		}
	}

	/**
	 * A term was saved: same rule.
	 *
	 * @param mixed $term_id Term ID.
	 */
	public static function on_save_term( $term_id ): void {
		$term_id = (int) $term_id;
		if ( ! self::ready() || $term_id < 1 ) {
			return;
		}
		if ( self::from_edit_screen() && current_user_can( 'edit_term', $term_id ) ) {
			self::refresh( 'term', $term_id );
		} else {
			self::forget( 'term', $term_id );
		}
	}

	/**
	 * A post was deleted for good.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function on_delete_post( $post_id ): void {
		self::forget( 'post', (int) $post_id );
	}

	/**
	 * A term was deleted.
	 *
	 * @param mixed $term_id Term ID.
	 */
	public static function on_delete_term( $term_id ): void {
		self::forget( 'term', (int) $term_id );
	}
}
