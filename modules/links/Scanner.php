<?php
/**
 * The scan of the links.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the links of every page, a few pages at a time, each request
 * taking up where the last one stopped. Then asks once, over HTTP, for
 * each address WordPress could not find, to make sure.
 *
 * Nothing runs in the background: the screen asks for one step after
 * the other while it is open. A scan left unfinished is taken up again
 * by the next click.
 */
final class Scanner {

	const ACTION = 'seosonar_links_scan';
	const STATE  = 'seosonar_links_scan';

	/** Pages read in one step at most, and seconds a step may last. */
	const BATCH  = 40;
	const BUDGET = 2.0;

	/** Addresses asked for over HTTP in one step at most. */
	const CONFIRMS = 4;

	/** The background events: the weekly scan, its next steps, the confirmation of links just found broken. */
	const CRON_WEEKLY  = 'seosonar_links_weekly';
	const CRON_RUN     = 'seosonar_links_run';
	const CRON_CONFIRM = 'seosonar_links_confirm_soon';

	/** Seconds one background run may last, and the name of its lock. */
	const RUN_BUDGET = 20.0;
	const LOCK       = 'seosonar_links_lock';

	const ID       = 'links';
	const DEFAULTS = array( 'auto_scan' => true );

	/**
	 * The settings of the module.
	 *
	 * @return array{auto_scan:bool}
	 */
	public static function settings(): array {
		$settings = \SEOsonar\Settings::module( self::ID, self::DEFAULTS );
		return array( 'auto_scan' => ! empty( $settings['auto_scan'] ) );
	}

	/**
	 * Cleans the settings of the module when a screen is saved.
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
		$current = self::settings();
		if ( array_key_exists( 'auto_scan', $raw[ self::ID ] ) ) {
			$current['auto_scan'] = wp_validate_boolean( $raw[ self::ID ]['auto_scan'] );
		}
		$modules[ self::ID ] = $current;
		return $modules;
	}

	/**
	 * Keeps the weekly event in step with the setting. Called on admin
	 * pages only: the list of events is already in memory, so this
	 * costs no query unless something has to change.
	 */
	public static function schedule(): void {
		$wanted = Store::ready() && self::settings()['auto_scan'];
		$next   = wp_next_scheduled( self::CRON_WEEKLY );
		if ( $wanted && ! $next ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::CRON_WEEKLY );
		} elseif ( ! $wanted && $next ) {
			wp_clear_scheduled_hook( self::CRON_WEEKLY );
		}
	}

	/**
	 * Removes every background event of the module.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_WEEKLY );
		wp_clear_scheduled_hook( self::CRON_RUN );
		wp_clear_scheduled_hook( self::CRON_CONFIRM );
	}

	/**
	 * Asks, a moment from now and in the background, for the links just
	 * found broken. Booked once: the list of events is in memory, so
	 * asking again costs nothing.
	 */
	public static function confirm_soon(): void {
		if ( ! wp_next_scheduled( self::CRON_CONFIRM ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_CONFIRM );
		}
	}

	/**
	 * Whether a background run may start: one at a time.
	 */
	private static function lock(): bool {
		return \SEOsonar\Store::take_temp( self::LOCK, 2 * MINUTE_IN_SECONDS );
	}

	/**
	 * The weekly event: starts a scan, unless one is under way.
	 */
	public static function cron_start(): void {
		if ( ! Store::ready() || ! self::settings()['auto_scan'] ) {
			return;
		}
		$state = self::state();
		// A scan started less than an hour ago and not finished is someone's: left alone.
		if ( 'done' !== $state['phase'] && time() - $state['started_at'] < HOUR_IN_SECONDS ) {
			return;
		}
		self::start();
		self::cron_run();
	}

	/**
	 * Runs the scan for a few seconds, then hands over to the next run.
	 */
	public static function cron_run(): void {
		if ( ! Store::ready() || ! self::lock() ) {
			return;
		}
		// A page put behind a password, or unpublished, by a way that saved nothing here: what is kept of it leaves now (1.3.1).
		Store::prune();
		$began = microtime( true );
		try {
			do {
				$state = self::step();
			} while ( 'done' !== $state['phase'] && microtime( true ) - $began < self::RUN_BUDGET );
		} finally {
			\SEOsonar\Store::delete_temp( self::LOCK );
		}
		if ( 'done' !== $state['phase'] && ! wp_next_scheduled( self::CRON_RUN ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_RUN );
		}
	}

	/**
	 * Asks over HTTP for the links found broken since the last scan,
	 * a few at a time.
	 */
	public static function cron_confirm(): void {
		if ( ! Store::ready() || 'done' !== self::state()['phase'] || ! self::lock() ) {
			return;
		}
		// A page put behind a password, or unpublished, by a way that saved nothing here: what is kept of it leaves now (1.3.1).
		Store::prune();
		$began = microtime( true );
		try {
			do {
				$batch = Store::to_confirm( self::CONFIRMS );
				foreach ( $batch as $hash => $url ) {
					Store::confirmed( $hash, Store::confirm( $url ) );
				}
			} while ( ! empty( $batch ) && microtime( true ) - $began < self::RUN_BUDGET );
		} finally {
			\SEOsonar\Store::delete_temp( self::LOCK );
		}
		if ( Store::count_to_confirm() > 0 && ! wp_next_scheduled( self::CRON_CONFIRM ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_CONFIRM );
		}
	}

	/**
	 * Where the scan stands.
	 *
	 * @return array{phase:string,last_id:int,done:int,total:int,started_at:int,finished_at:int}
	 */
	public static function state(): array {
		$stored = \SEOsonar\Store::get( self::STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'phase'       => isset( $stored['phase'] ) && in_array( $stored['phase'], array( 'post', 'term', 'confirm', 'done' ), true ) ? $stored['phase'] : 'done',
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
	 * The part of a query that names the pages of one phase.
	 *
	 * @param string $phase post or term.
	 * @return array{0:string,1:array,2:string}|null SQL after FROM, its values and the ID column; null when there is no such content.
	 */
	private static function source( string $phase ): ?array {
		global $wpdb;
		$types = Store::types();
		$names = 'term' === $phase ? $types['term'] : $types['post'];
		if ( empty( $names ) ) {
			return null;
		}
		$marks = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		if ( 'term' === $phase ) {
			return array( "{$wpdb->term_taxonomy} WHERE taxonomy IN ({$marks}) AND description <> ''", $names, 'term_id' );
		}
		return array( "{$wpdb->posts} WHERE post_status = 'publish' AND LENGTH(post_password) = 0 AND post_type IN ({$marks})", $names, 'ID' );
	}

	/**
	 * How many pages a scan reads.
	 */
	public static function count(): int {
		global $wpdb;
		$total = 0;
		foreach ( array( 'post', 'term' ) as $phase ) {
			$source = self::source( $phase );
			if ( null !== $source ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- built in source() from fixed text and placeholders only.
				$total += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$source[0]}", $source[1] ) );
			}
		}
		return $total;
	}

	/**
	 * Starts a scan.
	 */
	public static function start(): array {
		if ( ! Store::ready() ) {
			return self::state();
		}
		Store::prune();
		$state = array(
			'phase'       => 'post',
			'last_id'     => 0,
			'done'        => 0,
			'total'       => self::count(),
			'started_at'  => time(),
			'finished_at' => 0,
		);
		self::save( $state );
		return $state;
	}

	/**
	 * Reads the next pages, or asks for the next addresses to confirm.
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

		// What this scan already looked up is not looked up twice.
		Store::$since = gmdate( 'Y-m-d H:i:s', $state['started_at'] );

		while ( $left > 0 && in_array( $state['phase'], array( 'post', 'term' ), true ) && microtime( true ) - $began < self::BUDGET ) {
			$source = self::source( $state['phase'] );
			$ids    = array();
			if ( null !== $source ) {
				$args = array_merge( $source[1], array( $state['last_id'], $left ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- built in source() from fixed text and placeholders only.
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$source[2]} FROM {$source[0]} AND {$source[2]} > %d ORDER BY {$source[2]} ASC LIMIT %d", $args ) );
				$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
			}
			if ( empty( $ids ) ) {
				// This kind of content is finished: on to the next.
				$state['phase']   = 'post' === $state['phase'] ? 'term' : 'confirm';
				$state['last_id'] = 0;
				if ( 'confirm' === $state['phase'] ) {
					$state['total'] = $state['done'] + Store::count_to_confirm();
				}
				continue;
			}
			foreach ( $ids as $id ) {
				Store::index( $state['phase'], $id );
				$state['last_id'] = $id;
				++$state['done'];
				--$left;
				if ( microtime( true ) - $began >= self::BUDGET ) {
					break;
				}
			}
		}

		if ( 'confirm' === $state['phase'] && microtime( true ) - $began < self::BUDGET ) {
			$asked = 0;
			foreach ( Store::to_confirm( self::CONFIRMS ) as $hash => $url ) {
				Store::confirmed( $hash, Store::confirm( $url ) );
				++$state['done'];
				++$asked;
				if ( microtime( true ) - $began >= self::BUDGET * 3 ) {
					break;
				}
			}
			if ( 0 === $asked || 0 === Store::count_to_confirm() ) {
				$state['phase'] = 'done';
			}
		}
		Store::$since = '';

		if ( 'done' === $state['phase'] ) {
			$state['finished_at'] = time();
		}
		// Pages added while the scan runs: the bar never goes past its end.
		$state['total'] = max( $state['total'], $state['done'] );
		self::save( $state );
		return $state;
	}

	/**
	 * Answers the screen: starts a scan when asked, then runs one step.
	 */
	public static function ajax(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );

		Store::install();
		if ( ! Store::ready() ) {
			wp_send_json_error( array( 'message' => __( 'The table of links could not be created.', 'seosonar' ) ), 500 );
		}
		if ( ! empty( $_POST['start'] ) ) {
			self::start();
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
