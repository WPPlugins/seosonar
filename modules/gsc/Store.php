<?php
/**
 * The figures of Search Console, kept in a table.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Gsc;

use SEOsonar\Resolver;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches the last 28 days of Search Console, a request at a time, and
 * keeps them: per page, per search, and per page and search together.
 * The 28 days before are kept beside them, to tell what moved.
 *
 * A fetch writes its rows under its own number and only takes the place
 * of the old ones once it is whole: a fetch that fails halfway leaves
 * the figures as they were.
 */
final class Store {

	const DB_OPTION  = 'seosonar_gsc_db';
	const DB_VERSION = 1;
	const STATE      = 'seosonar_gsc_fetch';

	const ID       = 'gsc';
	const DEFAULTS = array(
		'property' => '',
		'auto'     => true,
	);

	const PAGE  = 1;
	const QUERY = 2;
	const PAIR  = 3;

	/** Rows asked for in one request, and the most rows kept of each kind. */
	const ROWS      = 5000;
	const MAX_PAGES = 50000;
	const MAX_PAIRS = 20000;
	const MAX_QUERY = 1000;
	const MAX_PREV  = 2000;

	/** Google's figures are whole about three days after the day they describe. */
	const LAG  = 3;
	const DAYS = 28;

	const CRON_DAILY = 'seosonar_gsc_daily';
	const CRON_RUN   = 'seosonar_gsc_run';
	const LOCK       = 'seosonar_gsc_lock';

	/**
	 * The settings of the module.
	 *
	 * @return array{property:string,auto:bool}
	 */
	public static function settings(): array {
		$settings = Settings::module( self::ID, self::DEFAULTS );
		return array(
			'property' => Google::clean_property( $settings['property'] ),
			'auto'     => ! empty( $settings['auto'] ),
		);
	}

	/**
	 * Whether a key and a property are set: the module can fetch.
	 */
	public static function connected(): bool {
		// The property first: it is read with the settings, at no cost, so a site that never connected asks the database nothing.
		return '' !== self::settings()['property'] && '' !== Google::account();
	}

	/**
	 * Name of the table.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_gsc';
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
		if ( self::ready() || false !== \SEOsonar\Store::get_temp( 'seosonar_gsc_failed' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			batch int(10) unsigned NOT NULL DEFAULT 0,
			kind tinyint(3) unsigned NOT NULL DEFAULT 1,
			url_hash char(32) NOT NULL DEFAULT '',
			url text NOT NULL,
			query varchar(255) NOT NULL DEFAULT '',
			clicks int(10) unsigned NOT NULL DEFAULT 0,
			impressions int(10) unsigned NOT NULL DEFAULT 0,
			position decimal(7,2) NOT NULL DEFAULT 0,
			prev_clicks int(10) unsigned NOT NULL DEFAULT 0,
			prev_impressions int(10) unsigned NOT NULL DEFAULT 0,
			prev_position decimal(7,2) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY lookup (batch,kind,url_hash),
			KEY top (batch,kind,clicks)
		) {$charset};"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a look at the schema, once.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $found === $table ) {
			\SEOsonar\Store::set( self::DB_OPTION, self::DB_VERSION, true );
		} else {
			\SEOsonar\Store::set_temp( 'seosonar_gsc_failed', 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Where the fetch stands.
	 *
	 * @return array{phase:string,row:int,batch:int,live:int,done:int,total:int,started_at:int,finished_at:int,end:string,error:string,sums:array,next:array}
	 */
	public static function state(): array {
		$stored = \SEOsonar\Store::get( self::STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$phases = array( 'sums', 'sums_prev', 'days', 'pages', 'pages_prev', 'queries', 'queries_prev', 'pairs', 'done' );
		return array(
			'phase'       => isset( $stored['phase'] ) && in_array( $stored['phase'], $phases, true ) ? $stored['phase'] : 'done',
			'row'         => isset( $stored['row'] ) ? max( 0, (int) $stored['row'] ) : 0,
			// The number of the fetch under way, and of the one whose figures are shown.
			'batch'       => isset( $stored['batch'] ) ? max( 0, (int) $stored['batch'] ) : 0,
			'live'        => isset( $stored['live'] ) ? max( 0, (int) $stored['live'] ) : 0,
			'done'        => isset( $stored['done'] ) ? max( 0, (int) $stored['done'] ) : 0,
			'total'       => isset( $stored['total'] ) ? max( 0, (int) $stored['total'] ) : 0,
			'started_at'  => isset( $stored['started_at'] ) ? (int) $stored['started_at'] : 0,
			'finished_at' => isset( $stored['finished_at'] ) ? (int) $stored['finished_at'] : 0,
			'end'         => isset( $stored['end'] ) && is_string( $stored['end'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $stored['end'] ) ? $stored['end'] : '',
			'error'       => isset( $stored['error'] ) && is_string( $stored['error'] ) ? Settings::clean_text( $stored['error'], 400 ) : '',
			// The sums of the property: the ones shown, and the ones of the fetch under way.
			'sums'        => self::sums( $stored['sums'] ?? null ),
			'next'        => self::sums( $stored['next'] ?? null ),
			// Day by day, for the curve of the dashboard (1.1.0): the days shown, and the ones of the fetch under way.
			'days'        => self::series( $stored['days'] ?? null ),
			'next_days'   => self::series( $stored['next_days'] ?? null ),
		);
	}

	/**
	 * Clicks and impressions day by day, cleaned: at most 31 days, in order.
	 *
	 * @param mixed $raw Stored days.
	 * @return array<string,array{0:int,1:int}> Day (Y-m-d) => clicks, impressions.
	 */
	private static function series( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $day => $pair ) {
			if ( is_string( $day ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) && is_array( $pair ) ) {
				$out[ $day ] = array( isset( $pair[0] ) ? max( 0, (int) $pair[0] ) : 0, isset( $pair[1] ) ? max( 0, (int) $pair[1] ) : 0 );
			}
		}
		ksort( $out );
		return array_slice( $out, -31, null, true );
	}

	/**
	 * Clicks and impressions of each day of the period shown.
	 *
	 * @return array<string,array{0:int,1:int}> Day (Y-m-d) => clicks, impressions. Empty until a fetch brought them.
	 */
	public static function days(): array {
		$state = self::state();
		return self::ready() && $state['live'] > 0 ? $state['days'] : array();
	}

	/**
	 * The sums of the two periods, with their types.
	 *
	 * @param mixed $raw Stored sums.
	 * @return array{clicks:int,impressions:int,position:float,prev_clicks:int,prev_impressions:int,prev_position:float}
	 */
	private static function sums( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( array( 'clicks', 'impressions', 'prev_clicks', 'prev_impressions' ) as $key ) {
			$out[ $key ] = isset( $raw[ $key ] ) ? max( 0, (int) $raw[ $key ] ) : 0;
		}
		foreach ( array( 'position', 'prev_position' ) as $key ) {
			$out[ $key ] = isset( $raw[ $key ] ) ? max( 0.0, min( 1000.0, (float) $raw[ $key ] ) ) : 0.0;
		}
		return $out;
	}

	/**
	 * Keeps where the fetch stands.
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
	 * The two periods of a fetch.
	 *
	 * @param string $end Last day of the current period, Y-m-d.
	 * @return array{0:array{0:string,1:string},1:array{0:string,1:string}} Current, previous: first and last day.
	 */
	public static function periods( string $end ): array {
		$last  = (int) strtotime( $end . ' 00:00:00 UTC' );
		$day   = DAY_IN_SECONDS;
		$first = $last - ( self::DAYS - 1 ) * $day;
		return array(
			array( gmdate( 'Y-m-d', $first ), gmdate( 'Y-m-d', $last ) ),
			array( gmdate( 'Y-m-d', $first - self::DAYS * $day ), gmdate( 'Y-m-d', $first - $day ) ),
		);
	}

	/**
	 * Starts a fetch.
	 */
	public static function start(): array {
		$before = self::state();
		$state  = array(
			'phase'       => 'sums',
			'row'         => 0,
			'batch'       => max( time(), $before['batch'] + 1, $before['live'] + 1 ),
			'live'        => $before['live'],
			'sums'        => $before['sums'],
			'next'        => self::sums( null ),
			'days'        => $before['days'],
			'next_days'   => array(),
			'done'        => 0,
			'total'       => 9,
			'started_at'  => time(),
			'finished_at' => $before['finished_at'],
			'end'         => gmdate( 'Y-m-d', time() - self::LAG * DAY_IN_SECONDS ),
			'error'       => '',
		);
		self::save( $state );
		return $state;
	}

	/**
	 * Writes rows, many at a time.
	 *
	 * @param int   $batch Number of the fetch.
	 * @param int   $kind  PAGE, QUERY or PAIR.
	 * @param array $rows  Rows of Google.
	 */
	private static function write( int $batch, int $kind, array $rows ): void {
		global $wpdb;
		$table = self::table();
		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			$marks  = array();
			$values = array();
			foreach ( $chunk as $row ) {
				$url   = self::PAGE === $kind || self::PAIR === $kind ? self::clean_url( $row['keys'][0] ?? '' ) : '';
				$query = '';
				if ( self::QUERY === $kind ) {
					$query = self::clean_query( $row['keys'][0] ?? '' );
				} elseif ( self::PAIR === $kind ) {
					$query = self::clean_query( $row['keys'][1] ?? '' );
				}
				if ( ( self::QUERY !== $kind && '' === $url ) || ( self::PAGE !== $kind && '' === $query ) ) {
					continue;
				}
				$marks[] = '(%d,%d,%s,%s,%s,%d,%d,%f)';
				array_push( $values, $batch, $kind, self::QUERY === $kind ? md5( $query ) : md5( $url ), $url, $query, $row['clicks'], $row['impressions'], $row['position'] );
			}
			if ( ! empty( $marks ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; the placeholders are built above, one set per row.
				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (batch,kind,url_hash,url,query,clicks,impressions,position) VALUES ' . implode( ',', $marks ), array_merge( array( $table ), $values ) ) );
			}
		}
	}

	/**
	 * Writes the figures of the 28 days before beside the current ones.
	 *
	 * @param int   $batch Number of the fetch.
	 * @param int   $kind  PAGE or QUERY.
	 * @param array $rows  Rows of Google.
	 */
	private static function write_prev( int $batch, int $kind, array $rows ): void {
		global $wpdb;
		foreach ( $rows as $row ) {
			$key = self::PAGE === $kind ? self::clean_url( $row['keys'][0] ?? '' ) : self::clean_query( $row['keys'][0] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->update(
				self::table(),
				array(
					'prev_clicks'      => $row['clicks'],
					'prev_impressions' => $row['impressions'],
					'prev_position'    => $row['position'],
				),
				array(
					'batch'    => $batch,
					'kind'     => $kind,
					'url_hash' => md5( $key ),
				),
				array( '%d', '%d', '%f' ),
				array( '%d', '%d', '%s' )
			);
		}
	}

	/**
	 * An address as Google gives it, kept only when it is one.
	 *
	 * @param mixed $raw Address.
	 */
	public static function clean_url( $raw ): string {
		if ( ! is_string( $raw ) || strlen( $raw ) > 2000 || 1 !== preg_match( '#^https?://#i', $raw ) ) {
			return '';
		}
		$hash = strpos( $raw, '#' );
		if ( false !== $hash ) {
			$raw = substr( $raw, 0, $hash );
		}
		return (string) esc_url_raw( $raw, array( 'http', 'https' ) );
	}

	/**
	 * A search as Google gives it, in one line.
	 *
	 * @param mixed $raw Search.
	 */
	public static function clean_query( $raw ): string {
		if ( ! is_string( $raw ) || strlen( $raw ) > 2000 ) {
			return '';
		}
		// Kept as it was typed in Google, signs included: it is escaped wherever it is shown.
		$text = wp_check_invalid_utf8( $raw );
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_substr( $text, 0, 250 );
	}

	/**
	 * Does the next request of the fetch.
	 *
	 * @return array State after the step.
	 */
	public static function step(): array {
		global $wpdb;
		$state = self::state();
		if ( 'done' === $state['phase'] || ! self::ready() ) {
			return $state;
		}
		$property = self::settings()['property'];
		if ( '' === $property || '' === $state['end'] ) {
			$state['phase'] = 'done';
			$state['error'] = __( 'No property is chosen.', 'seosonar' );
			self::save( $state );
			return $state;
		}
		list( $now, $before ) = self::periods( $state['end'] );

		$plan = array(
			// The whole property first: the very figures Search Console shows at the top of its report.
			'sums'         => array( $now, array(), 1 ),
			'sums_prev'    => array( $before, array(), 1 ),
			// Day by day, for the curve of the dashboard: one row per day of the period.
			'days'         => array( $now, array( 'date' ), 100 ),
			'pages'        => array( $now, array( 'page' ), self::ROWS ),
			'pages_prev'   => array( $before, array( 'page' ), self::MAX_PREV ),
			'queries'      => array( $now, array( 'query' ), self::MAX_QUERY ),
			'queries_prev' => array( $before, array( 'query' ), self::MAX_QUERY ),
			'pairs'        => array( $now, array( 'page', 'query' ), self::ROWS ),
		);
		$step = $plan[ $state['phase'] ];
		$rows = Google::analytics( $property, $step[0][0], $step[0][1], $step[1], $state['row'], $step[2] );
		if ( is_wp_error( $rows ) ) {
			// The rows of this fetch are dropped; the figures shown stay as they were.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->delete( self::table(), array( 'batch' => $state['batch'] ), array( '%d' ) );
			$state['phase'] = 'done';
			$state['error'] = $rows->get_error_message();
			self::save( $state );
			return $state;
		}

		++$state['done'];
		$more = false;
		switch ( $state['phase'] ) {
			case 'sums':
			case 'sums_prev':
				$mark = 'sums' === $state['phase'] ? '' : 'prev_';
				$sum  = isset( $rows[0] ) ? $rows[0] : array( 'clicks' => 0, 'impressions' => 0, 'position' => 0.0 );
				$state['next'][ $mark . 'clicks' ]      = $sum['clicks'];
				$state['next'][ $mark . 'impressions' ] = $sum['impressions'];
				$state['next'][ $mark . 'position' ]    = $sum['position'];
				break;
			case 'days':
				$days = array();
				foreach ( $rows as $row ) {
					$day = isset( $row['keys'][0] ) && is_string( $row['keys'][0] ) ? $row['keys'][0] : '';
					if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
						$days[ $day ] = array( (int) $row['clicks'], (int) $row['impressions'] );
					}
				}
				$state['next_days'] = self::series( $days );
				break;
			case 'pages':
				self::write( $state['batch'], self::PAGE, $rows );
				$more = count( $rows ) >= self::ROWS && $state['row'] + self::ROWS < self::MAX_PAGES;
				break;
			case 'pages_prev':
				self::write_prev( $state['batch'], self::PAGE, $rows );
				break;
			case 'queries':
				self::write( $state['batch'], self::QUERY, $rows );
				break;
			case 'queries_prev':
				self::write_prev( $state['batch'], self::QUERY, $rows );
				break;
			case 'pairs':
				self::write( $state['batch'], self::PAIR, $rows );
				$more = count( $rows ) >= self::ROWS && $state['row'] + self::ROWS < self::MAX_PAIRS;
				break;
		}

		if ( $more ) {
			$state['row'] += self::ROWS;
			++$state['total'];
		} else {
			$order          = array_keys( $plan );
			$next           = array_search( $state['phase'], $order, true ) + 1;
			$state['phase'] = isset( $order[ $next ] ) ? $order[ $next ] : 'done';
			$state['row']   = 0;
		}

		if ( 'done' === $state['phase'] ) {
			// Whole: this fetch takes the place of the one before.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE batch <> %d', self::table(), $state['batch'] ) );
			$state['live']        = $state['batch'];
			$state['sums']        = $state['next'];
			$state['days']        = $state['next_days'];
			$state['next_days']   = array();
			$state['finished_at'] = time();
			$state['total']       = $state['done'];
		}
		$state['total'] = max( $state['total'], $state['done'] + ( 'done' === $state['phase'] ? 0 : 1 ) );
		self::save( $state );
		return $state;
	}

	/**
	 * One request for the screen. The screen and the daily run never work
	 * at the same time: a click made while the daily run fetches follows
	 * that fetch instead of starting another over it.
	 *
	 * @param bool $restart True for the first request of a click.
	 * @return array State after the turn.
	 */
	public static function turn( bool $restart ): array {
		if ( ! \SEOsonar\Store::take_temp( self::LOCK, 2 * MINUTE_IN_SECONDS ) ) {
			usleep( 700000 );
			return self::state();
		}
		try {
			if ( $restart ) {
				self::start();
			}
			$state = self::step();
		} finally {
			\SEOsonar\Store::delete_temp( self::LOCK );
		}
		return $state;
	}

	/**
	 * The sums of the two periods, for the whole property, and the number of pages Google showed.
	 *
	 * @return array{clicks:int,impressions:int,position:float,prev_clicks:int,prev_impressions:int,prev_position:float,pages:int}|null Null when nothing was fetched yet.
	 */
	public static function totals(): ?array {
		global $wpdb;
		$state = self::state();
		if ( ! self::ready() || $state['live'] < 1 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$pages = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE batch = %d AND kind = %d', self::table(), $state['live'], self::PAGE ) );
		$sums  = $state['sums'];
		return array(
			'clicks'           => $sums['clicks'],
			'impressions'      => $sums['impressions'],
			'position'         => round( $sums['position'], 1 ),
			'prev_clicks'      => $sums['prev_clicks'],
			'prev_impressions' => $sums['prev_impressions'],
			'prev_position'    => round( $sums['prev_position'], 1 ),
			'pages'            => $pages,
		);
	}

	/**
	 * The pages or the searches with the most clicks.
	 *
	 * @param int $kind  PAGE or QUERY.
	 * @param int $limit Rows.
	 * @return array<int,array{url:string,query:string,clicks:int,impressions:int,position:float,prev_clicks:int,prev_position:float}>
	 */
	public static function top( int $kind, int $limit ): array {
		global $wpdb;
		$live = self::state()['live'];
		if ( ! self::ready() || $live < 1 ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT url, query, clicks, impressions, position, prev_clicks, prev_position FROM %i WHERE batch = %d AND kind = %d ORDER BY clicks DESC, impressions DESC, id ASC LIMIT %d', self::table(), $live, self::QUERY === $kind ? self::QUERY : self::PAGE, max( 1, min( 200, $limit ) ) ), ARRAY_A );
		return array_map( array( __CLASS__, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * A row of the table, with its types.
	 *
	 * @param mixed $row Row.
	 */
	private static function shape( $row ): array {
		$row = is_array( $row ) ? $row : array();
		return array(
			'url'           => isset( $row['url'] ) ? (string) $row['url'] : '',
			'query'         => isset( $row['query'] ) ? (string) $row['query'] : '',
			'clicks'        => isset( $row['clicks'] ) ? (int) $row['clicks'] : 0,
			'impressions'   => isset( $row['impressions'] ) ? (int) $row['impressions'] : 0,
			'position'      => isset( $row['position'] ) ? round( (float) $row['position'], 1 ) : 0.0,
			'prev_clicks'   => isset( $row['prev_clicks'] ) ? (int) $row['prev_clicks'] : 0,
			'prev_position' => isset( $row['prev_position'] ) ? round( (float) $row['prev_position'], 1 ) : 0.0,
		);
	}

	/**
	 * The figures of one page: its own, and the searches that led to it.
	 *
	 * @param string $url Public address of the page.
	 * @return array{page:array|null,queries:array}|null Null when nothing was fetched yet.
	 */
	public static function of_url( string $url ): ?array {
		global $wpdb;
		$live = self::state()['live'];
		if ( ! self::ready() || $live < 1 || '' === $url ) {
			return null;
		}
		$hashes = array();
		foreach ( array_unique( array( $url, trailingslashit( $url ), untrailingslashit( $url ) ) ) as $spelling ) {
			$hashes[] = md5( self::clean_url( $spelling ) );
		}
		$marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table; one placeholder per spelling of the address.
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT kind, url, query, clicks, impressions, position, prev_clicks, prev_position FROM %i WHERE batch = %d AND kind IN (%d,%d) AND url_hash IN ({$marks}) ORDER BY kind ASC, clicks DESC, impressions DESC LIMIT 60", array_merge( array( self::table(), $live, self::PAGE, self::PAIR ), $hashes ) ), ARRAY_A );
		$page    = null;
		$queries = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( self::PAGE === (int) $row['kind'] ) {
				$page = null === $page ? self::shape( $row ) : $page;
			} else {
				$queries[] = self::shape( $row );
			}
		}
		return array(
			'page'    => $page,
			'queries' => $queries,
		);
	}

	/**
	 * The public address of a post or a term, as Google knows it.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	public static function address( string $object_type, int $object_id ): string {
		$url = 'term' === $object_type ? get_term_link( $object_id ) : get_permalink( $object_id );
		return is_string( $url ) && '' !== $url ? (string) Resolver::public_url( $url ) : '';
	}

	/**
	 * Keeps the daily event in step with the settings. Called on admin
	 * pages only.
	 */
	public static function schedule(): void {
		$wanted = self::ready() && self::connected() && self::settings()['auto'];
		$next   = wp_next_scheduled( self::CRON_DAILY );
		if ( $wanted && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_DAILY );
		} elseif ( ! $wanted && $next ) {
			wp_clear_scheduled_hook( self::CRON_DAILY );
		}
	}

	/**
	 * Removes the background events of the module.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_DAILY );
		wp_clear_scheduled_hook( self::CRON_RUN );
	}

	/**
	 * The daily event: starts a fetch, unless one is under way.
	 */
	public static function cron_start(): void {
		if ( ! self::ready() || ! self::connected() || ! self::settings()['auto'] ) {
			return;
		}
		$state = self::state();
		if ( 'done' !== $state['phase'] && time() - $state['started_at'] < HOUR_IN_SECONDS ) {
			return;
		}
		self::start();
		self::cron_run();
	}

	/**
	 * Runs the fetch for a few seconds, then hands over to the next run.
	 */
	public static function cron_run(): void {
		if ( ! self::ready() || ! \SEOsonar\Store::take_temp( self::LOCK, 2 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		$began = microtime( true );
		try {
			do {
				$state = self::step();
			} while ( 'done' !== $state['phase'] && microtime( true ) - $began < 20 );
		} finally {
			\SEOsonar\Store::delete_temp( self::LOCK );
		}
		if ( 'done' !== $state['phase'] && ! wp_next_scheduled( self::CRON_RUN ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_RUN );
		}
	}
}
