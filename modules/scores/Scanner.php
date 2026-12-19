<?php
/**
 * Scores: the scan.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Scores;

defined( 'ABSPATH' ) || exit;

/**
 * Scores every page, a few at a time. The screen calls one short step
 * after the other and moves its progress bar, so a large catalogue never
 * has to fit in a single request. A scan that is interrupted is simply
 * taken up again: pages already scored keep their score.
 */
final class Scanner {

	const ACTION = 'seosonar_scan';
	const STATE  = 'seosonar_scan';

	/**
	 * Most pages scored in one step, and the longest a step works, in seconds.
	 */
	const BATCH  = 40;
	const BUDGET = 2.0;

	/**
	 * Where the scan stands.
	 *
	 * @return array{mode:string,phase:string,last_id:int,done:int,total:int,started_at:int,finished_at:int}
	 */
	public static function state(): array {
		$stored = \SEOsonar\Store::get( self::STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'mode'        => isset( $stored['mode'] ) && 'all' === $stored['mode'] ? 'all' : 'missing',
			'phase'       => isset( $stored['phase'] ) && in_array( $stored['phase'], array( 'post', 'term', 'done' ), true ) ? $stored['phase'] : 'done',
			'last_id'     => isset( $stored['last_id'] ) ? max( 0, (int) $stored['last_id'] ) : 0,
			'done'        => isset( $stored['done'] ) ? max( 0, (int) $stored['done'] ) : 0,
			'total'       => isset( $stored['total'] ) ? max( 0, (int) $stored['total'] ) : 0,
			'started_at'  => isset( $stored['started_at'] ) ? (int) $stored['started_at'] : 0,
			'finished_at' => isset( $stored['finished_at'] ) ? (int) $stored['finished_at'] : 0,
		);
	}

	/**
	 * Keeps where the scan stands.
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ): void {
		if ( false === \SEOsonar\Store::get( self::STATE, false ) ) {
			\SEOsonar\Store::add( self::STATE, $state, '', false );
		} else {
			\SEOsonar\Store::set( self::STATE, $state, false );
		}
	}

	/**
	 * The part of a query that names the content of one phase.
	 *
	 * @param string $phase post or term.
	 * @param bool   $all   Every page, or only those without a score.
	 * @return array{0:string,1:array,2:string}|null SQL after FROM, its values and the ID column; null when there is no such content.
	 */
	private static function source( string $phase, bool $all ): ?array {
		global $wpdb;
		$types = Store::types();
		$names = array_keys( $types[ $phase ] );
		if ( empty( $names ) ) {
			return null;
		}
		$list = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		if ( 'post' === $phase ) {
			$sql  = "%i i WHERE i.post_type IN ({$list}) AND i.post_status IN (" . implode( ',', array_fill( 0, count( Store::STATUSES ), '%s' ) ) . ')';
			$args = array_merge( array( $wpdb->posts ), $names, Store::STATUSES );
			$id   = 'i.ID';
		} else {
			$sql  = "%i i WHERE i.taxonomy IN ({$list})";
			$args = array_merge( array( $wpdb->term_taxonomy ), $names );
			$id   = 'i.term_id';
		}
		if ( ! $all ) {
			$sql   .= " AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.object_type = %s AND s.object_id = {$id} )";
			$args[] = Store::table();
			$args[] = $phase;
		}
		return array( $sql, $args, $id );
	}

	/**
	 * How many pages a scan has to score.
	 *
	 * @param bool $all Every page, or only those without a score.
	 */
	public static function count( bool $all ): int {
		global $wpdb;
		$total = 0;
		if ( ! Store::ready() ) {
			return 0;
		}
		foreach ( array( 'post', 'term' ) as $phase ) {
			$source = self::source( $phase, $all );
			if ( null === $source ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- built above from fixed text and placeholders only.
			$total += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $source[0], $source[1] ) );
		}
		return $total;
	}

	/**
	 * Starts a scan.
	 *
	 * @param string $mode all: every page again; missing: the pages without a score.
	 */
	public static function start( string $mode ): array {
		if ( ! Store::ready() ) {
			return self::state();
		}
		$mode  = 'all' === $mode ? 'all' : 'missing';
		$state = array(
			'mode'        => $mode,
			'phase'       => 'post',
			'last_id'     => 0,
			'done'        => 0,
			'total'       => self::count( 'all' === $mode ),
			'started_at'  => time(),
			'finished_at' => 0,
		);
		self::save( $state );
		return $state;
	}

	/**
	 * Scores the next pages.
	 *
	 * @return array State after the step.
	 */
	public static function step(): array {
		global $wpdb;
		$state = self::state();
		if ( 'done' === $state['phase'] || ! Store::ready() ) {
			return $state;
		}
		$began = microtime( true );
		$left  = self::BATCH;

		while ( $left > 0 && 'done' !== $state['phase'] && microtime( true ) - $began < self::BUDGET ) {
			$source = self::source( $state['phase'], 'all' === $state['mode'] );
			$ids    = array();
			if ( null !== $source ) {
				$args = array_merge( $source[1], array( $state['last_id'], $left ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- built in source() from fixed text and placeholders only.
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$source[2]} FROM {$source[0]} AND {$source[2]} > %d ORDER BY {$source[2]} ASC LIMIT %d", $args ) );
				$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
			}
			if ( empty( $ids ) ) {
				// This kind of content is finished: on to the next.
				$state['phase']   = 'post' === $state['phase'] ? 'term' : 'done';
				$state['last_id'] = 0;
				continue;
			}
			foreach ( $ids as $id ) {
				Store::refresh( $state['phase'], $id );
				$state['last_id'] = $id;
				++$state['done'];
				--$left;
				if ( microtime( true ) - $began >= self::BUDGET ) {
					break;
				}
			}
		}

		if ( 'done' === $state['phase'] ) {
			$state['finished_at'] = time();
			$state['total']       = max( $state['total'], $state['done'] );
		}
		// Pages added while the scan runs: the bar never goes past its end.
		$state['total'] = max( $state['total'], $state['done'] );
		self::save( $state );
		return $state;
	}

	/**
	 * Answers the dashboard: starts a scan when asked, then runs one step.
	 */
	public static function ajax(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );

		Store::install();
		if ( ! Store::ready() ) {
			wp_send_json_error( array( 'message' => __( 'The table of scores could not be created.', 'seosonar' ) ), 500 );
		}
		if ( ! empty( $_POST['start'] ) ) {
			$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'missing';
			self::start( $mode );
		}
		$state = self::step();

		wp_send_json_success(
			array(
				'done'     => $state['done'],
				'total'    => $state['total'],
				'finished' => 'done' === $state['phase'],
			)
		);
	}
}
