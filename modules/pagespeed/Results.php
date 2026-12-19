<?php
/**
 * PageSpeed: the pages to test, the tests still to run and what was found.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Pagespeed;

use SEOsonar\Resolver;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps, in the plugin's own storage, the last result of each page for
 * a phone and for a computer, and runs the tests one at a time: a test
 * is one question to Google and takes it about twenty seconds.
 */
final class Results {

	const ID          = 'pagespeed';
	const ROW         = 'seosonar_pagespeed';
	const RUN         = 'seosonar_pagespeed_queue';
	const LOCK        = 'seosonar_pagespeed_lock';
	const CRON_WEEKLY = 'seosonar_pagespeed_weekly';
	const CRON_RUN    = 'seosonar_pagespeed_run';
	const MAX_LIST    = 10;
	const MAX_KEPT    = 40;

	/**
	 * Settings of the module.
	 *
	 * @return array{pages:string[],auto:bool,source:string}
	 */
	public static function settings(): array {
		$stored = Settings::module(
			self::ID,
			array(
				'pages'  => array(),
				'auto'   => false,
				'source' => '', // How the tests are run, when an add-on offers another way: own, relay, or not chosen yet.
			)
		);
		$pages  = array();
		foreach ( is_array( $stored['pages'] ) ? $stored['pages'] : array() as $page ) {
			$path = self::clean_path( $page );
			if ( '' !== $path && ! in_array( $path, $pages, true ) ) {
				$pages[] = $path;
			}
		}
		return array(
			'pages'  => array_slice( $pages, 0, self::MAX_LIST ),
			'auto'   => (bool) $stored['auto'],
			'source' => isset( $stored['source'] ) && in_array( $stored['source'], array( 'own', 'relay' ), true ) ? $stored['source'] : '',
		);
	}

	/**
	 * The address visitors type, without its path: the one of a separate
	 * front when the site has one, the one of WordPress otherwise.
	 */
	public static function origin(): string {
		$origin = Settings::public_origin();
		if ( '' === $origin ) {
			$home   = wp_parse_url( home_url( '/' ) );
			$origin = is_array( $home ) && ! empty( $home['host'] ) ? ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) : '';
		}
		return untrailingslashit( $origin );
	}

	/**
	 * The path of the home page.
	 */
	public static function home_path(): string {
		if ( '' !== Settings::public_origin() ) {
			return '/';
		}
		$path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return '' !== $path ? $path : '/';
	}

	/**
	 * The pages tested: the home page first, then those the owner listed.
	 *
	 * @return string[] Paths.
	 */
	public static function pages(): array {
		return array_slice( array_values( array_unique( array_merge( array( self::home_path() ), self::settings()['pages'] ) ) ), 0, self::MAX_LIST + 1 );
	}

	/**
	 * The pages a run tests: the whole list, always.
	 *
	 * @return string[]
	 */
	public static function run_pages(): array {
		return self::pages();
	}

	/**
	 * An address of this site as a path. Empty when it is not one: a test
	 * is only ever asked for a page of this site.
	 *
	 * @param mixed $raw Path, or whole address.
	 */
	public static function clean_path( $raw ): string {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $raw || strlen( $raw ) > 400 || 1 === preg_match( '/[\x00-\x20\x7F<>"\'`\x5C]/', $raw ) || '' === wp_check_invalid_utf8( $raw ) ) {
			return '';
		}
		if ( 1 === preg_match( '~^https?://~i', $raw ) ) {
			$parts = wp_parse_url( $raw );
			$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
			$bare  = static function ( $name ) {
				return (string) preg_replace( '/^www\./', '', strtolower( (string) $name ) );
			};
			$own   = array( $bare( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ), $bare( wp_parse_url( self::origin(), PHP_URL_HOST ) ) );
			if ( '' === $host || ! in_array( $bare( $host ), $own, true ) ) {
				return '';
			}
			$raw = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}
		$raw = (string) strtok( $raw, '#' );
		if ( '' === $raw || '/' !== $raw[0] || 0 === strpos( $raw, '//' ) ) {
			return '';
		}
		return substr( $raw, 0, 300 );
	}

	/**
	 * The whole address of a path.
	 *
	 * @param string $path Path.
	 */
	public static function url( string $path ): string {
		return self::origin() . $path;
	}

	/**
	 * The path of a page or of a category of the site.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	public static function path_of( string $object_type, int $object_id ): string {
		$url = 'term' === $object_type ? get_term_link( $object_id ) : get_permalink( $object_id );
		return is_string( $url ) && '' !== $url ? self::clean_path( (string) Resolver::public_url( $url ) ) : '';
	}

	/**
	 * Everything kept: path => mobile and desktop results.
	 *
	 * @return array<string,array>
	 */
	public static function all(): array {
		$stored = \SEOsonar\Store::get( self::ROW, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * What is kept for one page.
	 *
	 * @param string $path Path.
	 * @return array{mobile?:array,desktop?:array}
	 */
	public static function of( string $path ): array {
		$all = self::all();
		return isset( $all[ $path ] ) && is_array( $all[ $path ] ) ? $all[ $path ] : array();
	}

	/**
	 * Keeps the result of one test, or why it failed.
	 *
	 * @param string          $path     Path.
	 * @param string          $strategy mobile or desktop.
	 * @param array|\WP_Error $result   What Insights::run() gave.
	 */
	public static function keep( string $path, string $strategy, $result ): void {
		$all    = self::all();
		$before = isset( $all[ $path ][ $strategy ] ) && is_array( $all[ $path ][ $strategy ] ) ? $all[ $path ][ $strategy ] : array();
		if ( is_wp_error( $result ) ) {
			// The last good figures stay; the reason is shown beside them.
			$entry          = $before;
			$entry['error'] = $result->get_error_message();
		} else {
			$entry         = $result;
			$entry['prev'] = isset( $before['score'] ) ? (int) $before['score'] : -1;
		}
		$entry['at'] = time();
		$page = isset( $all[ $path ] ) && is_array( $all[ $path ] ) ? $all[ $path ] : array();
		unset( $all[ $path ] ); // Put back last: the most recent is at the end.
		$all[ $path ] = array_merge( $page, array( $strategy => $entry ) );

		// The listed pages are always kept; of the others, the most recent.
		if ( count( $all ) > self::MAX_KEPT ) {
			$listed = self::pages();
			foreach ( array_keys( $all ) as $known ) {
				if ( count( $all ) <= self::MAX_KEPT ) {
					break;
				}
				if ( ! in_array( $known, $listed, true ) ) {
					unset( $all[ $known ] );
				}
			}
		}
		\SEOsonar\Store::set( self::ROW, $all, false );
	}

	/**
	 * Forgets what is kept for a page.
	 *
	 * @param string $path Path.
	 */
	public static function forget( string $path ): void {
		$all = self::all();
		if ( isset( $all[ $path ] ) ) {
			unset( $all[ $path ] );
			\SEOsonar\Store::set( self::ROW, $all, false );
		}
	}

	/**
	 * Where the tests stand.
	 *
	 * @return array{phase:string,queue:array,done:int,total:int,started_at:int}
	 */
	public static function state(): array {
		$stored = \SEOsonar\Store::get( self::RUN, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$queue  = array();
		foreach ( isset( $stored['queue'] ) && is_array( $stored['queue'] ) ? $stored['queue'] : array() as $item ) {
			if ( is_array( $item ) && isset( $item[0], $item[1] ) && is_string( $item[0] ) && in_array( $item[1], array( 'mobile', 'desktop' ), true ) ) {
				$queue[] = array( $item[0], $item[1] );
			}
		}
		$phase = isset( $stored['phase'] ) && in_array( $stored['phase'], array( 'ready', 'running', 'done' ), true ) ? $stored['phase'] : 'done';
		return array(
			'phase'      => empty( $queue ) ? 'done' : $phase,
			'queue'      => $queue,
			'done'       => isset( $stored['done'] ) ? max( 0, (int) $stored['done'] ) : 0,
			'total'      => isset( $stored['total'] ) ? max( 0, (int) $stored['total'] ) : 0,
			'started_at' => isset( $stored['started_at'] ) ? (int) $stored['started_at'] : 0,
		);
	}

	/**
	 * Lines up the tests of some pages: each one for a phone, then for a
	 * computer.
	 *
	 * @param string[] $paths Paths; none means the pages of a run.
	 * @param string   $phase ready (waits for its start) or running.
	 */
	public static function start( array $paths = array(), string $phase = 'running' ): array {
		$queue = array();
		foreach ( empty( $paths ) ? self::run_pages() : $paths as $path ) {
			$path = self::clean_path( $path );
			if ( '' !== $path ) {
				$queue[] = array( $path, 'mobile' );
				$queue[] = array( $path, 'desktop' );
			}
		}
		$state = array(
			'phase'      => empty( $queue ) ? 'done' : ( 'ready' === $phase ? 'ready' : 'running' ),
			'queue'      => $queue,
			'done'       => 0,
			'total'      => count( $queue ),
			'started_at' => time(),
		);
		\SEOsonar\Store::set( self::RUN, $state, false );
		return $state;
	}

	/**
	 * Runs the next test.
	 */
	public static function step(): array {
		$state = self::state();
		if ( empty( $state['queue'] ) ) {
			return $state;
		}
		list( $path, $strategy ) = array_shift( $state['queue'] );
		$url                     = self::url( $path );
		if ( ! Insights::is_public( $url ) ) {
			$result = new \WP_Error( 'seosonar_pagespeed_private', __( 'Google runs the test from its own servers and cannot open an address on a private network. Test a site that is online.', 'seosonar' ) );
		} else {
			$result = Insights::run( $url, $strategy );
		}
		self::keep( $path, $strategy, $result );

		// Every test would be refused for the same reason (key, allowance): no need to ask again for the rest.
		/**
		 * Filters the refusals that end a run: error codes that would be the same for every page.
		 *
		 * @param string[] $codes Error codes.
		 */
		$final = apply_filters( 'seosonar_pagespeed_final_codes', array( 'seosonar_pagespeed_429', 'seosonar_pagespeed_403', 'seosonar_pagespeed_key', 'seosonar_pagespeed_private' ) );
		$fatal = is_wp_error( $result ) && in_array( $result->get_error_code(), is_array( $final ) ? $final : array(), true );
		if ( $fatal ) {
			foreach ( $state['queue'] as $left ) {
				self::keep( $left[0], $left[1], $result );
			}
			$state['done']  = $state['total'];
			$state['queue'] = array();
		} else {
			++$state['done'];
		}
		$state['phase'] = empty( $state['queue'] ) ? 'done' : 'running';
		\SEOsonar\Store::set( self::RUN, $state, false );
		return $state;
	}

	/**
	 * One step for the screen, never two at once.
	 *
	 * @param bool $restart Whether the tests start: a list made ready a
	 *                      moment ago is run as it is, any other is rebuilt.
	 */
	public static function turn( bool $restart ): array {
		if ( ! \SEOsonar\Store::take_temp( self::LOCK, 2 * MINUTE_IN_SECONDS ) ) {
			sleep( 2 );
			return self::state();
		}
		try {
			if ( $restart ) {
				$state = self::state();
				if ( 'ready' !== $state['phase'] || time() - $state['started_at'] > 10 * MINUTE_IN_SECONDS ) {
					self::start();
				}
			}
			$state = self::step();
		} finally {
			\SEOsonar\Store::delete_temp( self::LOCK );
		}
		return $state;
	}

	/**
	 * Keeps the weekly event in step with the setting.
	 */
	public static function schedule(): void {
		$wanted = self::settings()['auto'];
		$next   = wp_next_scheduled( self::CRON_WEEKLY );
		if ( $wanted && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::CRON_WEEKLY );
		} elseif ( ! $wanted && $next ) {
			wp_clear_scheduled_hook( self::CRON_WEEKLY );
		}
	}

	/**
	 * Clears the background events.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_WEEKLY );
		wp_clear_scheduled_hook( self::CRON_RUN );
	}

	/**
	 * Weekly: lines up the listed pages and runs the first test.
	 */
	public static function cron_start(): void {
		if ( ! self::settings()['auto'] ) {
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
	 * One test per background run, then the next a minute later.
	 */
	public static function cron_run(): void {
		if ( ! \SEOsonar\Store::take_temp( self::LOCK, 2 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		try {
			$state = self::step();
		} finally {
			\SEOsonar\Store::delete_temp( self::LOCK );
		}
		if ( 'done' !== $state['phase'] && ! wp_next_scheduled( self::CRON_RUN ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_RUN );
		}
	}
}
