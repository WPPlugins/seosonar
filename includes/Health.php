<?php
/**
 * Content health: checks counted on the site's real content.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Counts what the dashboard shows. Every number comes from a query on the
 * site's own tables; nothing is estimated. Results are kept for a few
 * minutes so the dashboard stays fast on large catalogues.
 */
final class Health {

	// The name changed with 0.68.0, where a line got its weight: a report kept by an older version is counted again at once.
	const TRANSIENT = 'seosonar_health_v2';
	const LIFETIME  = 900;

	/**
	 * The report shown on the dashboard.
	 *
	 * @param bool $fresh Recount now instead of reading the kept report.
	 * @return array {
	 *     @type int|null $score     Average pass rate of the checks, null when nothing to check.
	 *     @type array    $checks    List of [ id, label, hint, total, missing, weight ].
	 *     @type array    $coverage  List of [ type, label, total, titles, descriptions ].
	 *     @type int      $generated Unix time of the count.
	 * }
	 */
	public static function report( bool $fresh = false ): array {
		$report = $fresh ? false : \SEOsonar\Store::get_temp( self::TRANSIENT );
		if ( is_array( $report ) && isset( $report['checks'], $report['coverage'], $report['generated'] ) ) {
			return $report;
		}

		$checks = self::clean_checks( self::core_checks() );

		/**
		 * Filters the health checks. Modules add theirs here.
		 * Each check: id, label, hint, total (items looked at), missing (items failing),
		 * and weight (optional, 1 to 5; 1 when left out): how many times the line
		 * counts in the score, and how long its part of the circle is.
		 *
		 * @param array $checks Checks.
		 */
		$checks = self::clean_checks( apply_filters( 'seosonar_health_checks', $checks ) );

		$report = array(
			'score'     => self::score( $checks ),
			'checks'    => $checks,
			'coverage'  => self::coverage(),
			'generated' => time(),
		);
		\SEOsonar\Store::set_temp( self::TRANSIENT, $report, self::LIFETIME );
		return $report;
	}

	/**
	 * Forgets the kept report.
	 */
	public static function flush(): void {
		\SEOsonar\Store::delete_temp( self::TRANSIENT );
		// The box on the home screen of the admin shows the same score: it is counted again with it.
		\SEOsonar\Store::delete_temp( Admin\Home_Box::TEMP );
		\SEOsonar\Store::delete_temp( Wpbakery_Seo::TEMP );
	}

	/**
	 * Post types the engine writes tags for, media aside.
	 *
	 * @return string[]
	 */
	public static function content_types(): array {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( 'attachment' !== $post_type->name && is_post_type_viewable( $post_type ) ) {
				$types[] = (string) $post_type->name;
			}
		}
		return $types;
	}

	/**
	 * Average pass rate, 0 to 100. A line counts as many times as its
	 * weight says: the line of the content counts double (0.68.0).
	 *
	 * @param array $checks Clean checks.
	 */
	public static function score( array $checks ): ?int {
		$passing = 0.0;
		$weights = 0;
		foreach ( $checks as $check ) {
			if ( $check['total'] > 0 ) {
				$weight   = self::weight( $check );
				$passing += $weight * ( $check['total'] - $check['missing'] ) / $check['total'];
				$weights += $weight;
			}
		}
		return 0 === $weights ? null : (int) round( 100 * $passing / $weights );
	}

	/**
	 * How many times a line counts: a whole number from 1 to 5, 1 when
	 * nothing is said. The score and the circle both read it here.
	 *
	 * @param mixed $check A check, or a part of the circle.
	 */
	public static function weight( $check ): int {
		return is_array( $check ) && isset( $check['weight'] ) && is_numeric( $check['weight'] ) ? max( 1, min( 5, (int) $check['weight'] ) ) : 1;
	}

	/**
	 * Keeps well-formed checks only, with sane numbers.
	 *
	 * @param mixed $checks Raw checks.
	 */
	private static function clean_checks( $checks ): array {
		$out = array();
		if ( ! is_array( $checks ) ) {
			return $out;
		}
		foreach ( array_slice( $checks, 0, 30 ) as $check ) {
			if ( ! is_array( $check ) || empty( $check['id'] ) || empty( $check['label'] ) || ! is_scalar( $check['id'] ) || ! is_scalar( $check['label'] ) ) {
				continue;
			}
			$total   = isset( $check['total'] ) ? max( 0, (int) $check['total'] ) : 0;
			$missing = isset( $check['missing'] ) ? max( 0, (int) $check['missing'] ) : 0;
			$out[]   = array(
				'id'      => sanitize_key( (string) $check['id'] ),
				'label'   => Settings::clean_text( $check['label'], 120 ),
				'hint'    => isset( $check['hint'] ) ? Settings::clean_text( $check['hint'], 240 ) : '',
				'total'   => $total,
				'missing' => min( $missing, $total ),
				'weight'  => self::weight( $check ),
			);
		}
		return $out;
	}

	/**
	 * Checks every site has.
	 */
	private static function core_checks(): array {
		global $wpdb;

		$types = self::content_types();
		if ( empty( $types ) ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- $in is a list of %s placeholders; counts kept in a transient.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, SUM( CASE WHEN TRIM(post_excerpt) = '' AND TRIM(post_content) = '' THEN 1 ELSE 0 END ) AS missing FROM %i WHERE post_status = 'publish' AND post_type IN ($in)",
				array_merge( array( $wpdb->posts ), $types )
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			array(
				'id'      => 'no_text',
				'label'   => __( 'Content with text to describe it', 'seosonar' ),
				'hint'    => __( 'With no excerpt and no content, a page has no description to show in search results.', 'seosonar' ),
				'total'   => is_array( $row ) ? (int) $row['total'] : 0,
				'missing' => is_array( $row ) ? (int) $row['missing'] : 0,
				// The one line every site has, and the one a search result is made of: it counts double.
				'weight'  => 2,
			),
		);
	}

	/**
	 * Per content type: published items, and how many carry a title or a
	 * description written by hand in the SEO panel.
	 */
	private static function coverage(): array {
		global $wpdb;

		$types = self::content_types();
		if ( empty( $types ) ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a list of %s placeholders; counts kept in a transient.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_type AS type, COUNT(*) AS total, SUM( CASE WHEN m.title IS NOT NULL AND m.title <> '' THEN 1 ELSE 0 END ) AS titles, SUM( CASE WHEN m.description IS NOT NULL AND m.description <> '' THEN 1 ELSE 0 END ) AS descriptions FROM %i p LEFT JOIN %i m ON m.object_type = 'post' AND m.object_id = p.ID WHERE p.post_status = 'publish' AND p.post_type IN ($in) GROUP BY p.post_type",
				array_merge( array( $wpdb->posts, Installer::table() ), $types )
			),
			ARRAY_A
		);
		// phpcs:enable

		$found = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) && isset( $row['type'] ) ) {
				$found[ (string) $row['type'] ] = $row;
			}
		}

		$out = array();
		foreach ( $types as $type ) {
			$object = get_post_type_object( $type );
			$row    = isset( $found[ $type ] ) ? $found[ $type ] : array();
			$total  = isset( $row['total'] ) ? (int) $row['total'] : 0;
			$out[]  = array(
				'type'         => $type,
				'label'        => $object ? (string) $object->labels->name : $type,
				'total'        => $total,
				'titles'       => min( $total, isset( $row['titles'] ) ? (int) $row['titles'] : 0 ),
				'descriptions' => min( $total, isset( $row['descriptions'] ) ? (int) $row['descriptions'] : 0 ),
			);
		}
		return $out;
	}
}
