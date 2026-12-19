<?php
/**
 * The plugin's own storage for what other plugins keep in the options
 * table of WordPress: settings, saved states, sealed keys and the values
 * remembered for a while.
 *
 * Everything lives in one table of the plugin's own, so the tables of
 * WordPress receive no row from SEOsonar. Rows marked "autoload" are read
 * together, in one query, the first time anything is asked for; with a
 * persistent object cache that query is not even made.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Key and value storage in the plugin's own table.
 */
final class Store {

	const GROUP   = 'seosonar';

	/** Seconds a record read from the table stays in a lasting object cache (1.3.6). */
	const CACHE_LIFE = 300;
	const BUNDLE  = '~autoload';
	const PREFIX  = 'seosonar_';
	const TEMP    = 't:';
	const VERSION = 1;

	/**
	 * Rows read during this request: name => array( value, expires ) or false when the row does not exist.
	 *
	 * @var array<string,array{0:mixed,1:int}|false>
	 */
	private static $rows = array();

	/**
	 * Whether the autoloaded rows were read during this request.
	 *
	 * @var bool
	 */
	private static $loaded = false;

	/**
	 * Whether the table was created during this request (once at most).
	 *
	 * @var bool
	 */
	private static $installed = false;

	/**
	 * Name of the table for the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_store';
	}

	/**
	 * The name of a row: the name the code uses, without the plugin's prefix.
	 *
	 * @param mixed $name Name, with or without the prefix.
	 */
	private static function row_name( $name ): string {
		$name = is_scalar( $name ) ? (string) $name : '';
		if ( 0 === strpos( $name, self::PREFIX ) ) {
			$name = substr( $name, strlen( self::PREFIX ) );
		}
		return substr( $name, 0, 180 );
	}

	/**
	 * Creates the table. Called when a read finds no table: on the first
	 * request after the plugin arrives, whichever request that is.
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::$installed ) {
			return;
		}
		self::$installed = true;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			name varchar(180) NOT NULL,
			value longtext NOT NULL,
			autoload tinyint(1) unsigned NOT NULL DEFAULT 0,
			expires bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (name),
			KEY autoload (autoload)
		) {$charset};"
		);
	}

	/**
	 * Forgets this request's in-memory view of the storage.
	 *
	 * The table is named for the current site, so in a multisite a switch
	 * to another blog must not keep serving the first blog's rows. Registered
	 * on switch_blog; the in-memory rows and the "loaded" flag are cleared so
	 * the next read hits the switched-to site's own table and object cache.
	 */
	public static function on_switch_blog(): void {
		self::$loaded    = false;
		self::$installed = false;
		self::$rows      = array();
	}

	/**
	 * Reads the autoloaded rows, once per request, from the object cache
	 * when there is one.
	 */
	private static function load(): void {
		global $wpdb;
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;

		$bundle = wp_cache_get( self::BUNDLE, self::GROUP );
		if ( ! is_array( $bundle ) ) {
			$bundle = self::read_autoload();
			if ( null === $bundle ) {
				// No table yet: it is created, and there is nothing to read.
				self::install();
				$bundle = array();
			}
			wp_cache_set( self::BUNDLE, $bundle, self::GROUP, self::CACHE_LIFE );
		}
		foreach ( $bundle as $name => $json ) {
			if ( ! array_key_exists( $name, self::$rows ) ) {
				self::$rows[ $name ] = array( json_decode( (string) $json, true ), 0 );
			}
		}
	}

	/**
	 * The autoloaded rows as stored.
	 *
	 * @return array<string,string>|null Null when the table does not exist.
	 */
	private static function read_autoload(): ?array {
		global $wpdb;
		$shown = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; cached just above.
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT name, value FROM %i WHERE autoload = 1', self::table() ), ARRAY_A );
		$error = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $shown );
		if ( $error || ! is_array( $found ) ) {
			return null;
		}
		$bundle = array();
		foreach ( $found as $row ) {
			$bundle[ (string) $row['name'] ] = (string) $row['value'];
		}
		return $bundle;
	}

	/**
	 * One row: its value and when it ends, or false when there is none.
	 *
	 * @param string $name Row name.
	 * @return array{0:mixed,1:int}|false
	 */
	private static function row( string $name ) {
		global $wpdb;
		self::load();
		if ( array_key_exists( $name, self::$rows ) ) {
			return self::$rows[ $name ];
		}
		$cached = wp_cache_get( $name, self::GROUP );
		if ( is_array( $cached ) && array_key_exists( 0, $cached ) && isset( $cached[1] ) ) {
			self::$rows[ $name ] = $cached;
			return $cached;
		}
		if ( 'none' === $cached ) {
			self::$rows[ $name ] = false;
			return false;
		}
		$shown = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; cached just above and below.
		$found  = $wpdb->get_row( $wpdb->prepare( 'SELECT value, expires FROM %i WHERE name = %s', self::table(), $name ), ARRAY_A );
		$failed = ! is_array( $found ) && '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $shown );

		if ( $failed ) {
			// The table did not answer: that is not "no such record" (1.3.6). Nothing is remembered of it, here or in
			// the object cache, and whoever decides something from this record is told (troubled()): the lock reads as closed.
			self::$troubled = true;
			return false;
		}
		$row = is_array( $found ) ? array( json_decode( (string) $found['value'], true ), (int) $found['expires'] ) : false;
		self::$rows[ $name ] = $row;
		// Kept by a lasting object cache for a few minutes at most (1.3.6): a copy stored by a request that read just before another one wrote does not outlive them for long.
		wp_cache_set( $name, false === $row ? 'none' : $row, self::GROUP, self::CACHE_LIFE );
		return $row;
	}

	/**
	 * Whether a read of the table failed during this request.
	 *
	 * @var bool
	 */
	private static $troubled = false;

	/**
	 * Whether a record could not be read from the table during this request:
	 * what was answered then ("no such record") may be wrong.
	 */
	public static function troubled(): bool {
		return self::$troubled;
	}

	/**
	 * Writes one row.
	 *
	 * @param string $name     Row name.
	 * @param mixed  $value    Value: text, number, true or false, or a list of those.
	 * @param bool   $autoload Read with every request.
	 * @param int    $expires  Time it ends at; 0 for never.
	 */
	private static function write( string $name, $value, bool $autoload, int $expires ): bool {
		global $wpdb;
		if ( '' === $name ) {
			return false;
		}
		$json = wp_json_encode( $value );
		if ( false === $json ) {
			return false;
		}
		self::load();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->replace(
			self::table(),
			array(
				'name'     => $name,
				'value'    => $json,
				'autoload' => $autoload ? 1 : 0,
				'expires'  => max( 0, $expires ),
			),
			array( '%s', '%s', '%d', '%d' )
		);
		if ( false === $done ) {
			return false;
		}
		// Kept as it will be read back: through JSON, like every later request.
		self::$rows[ $name ] = array( json_decode( $json, true ), max( 0, $expires ) );
		wp_cache_delete( $name, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
		return true;
	}

	/**
	 * Whether a row should be read with every request, as WordPress words it.
	 *
	 * @param mixed $autoload true, false, null, "yes", "no", "on", "off".
	 */
	private static function wants_autoload( $autoload ): bool {
		return true === $autoload || in_array( $autoload, array( 'yes', 'on', 'auto', 'auto-on', 1, '1' ), true );
	}

	/**
	 * Reads a value.
	 *
	 * @param mixed $name          Name, as the code knows it.
	 * @param mixed $default_value Returned when nothing is stored.
	 * @return mixed
	 */
	public static function get( $name, $default_value = false ) {
		$row = self::row( self::row_name( $name ) );
		return false === $row ? $default_value : $row[0];
	}

	/**
	 * Writes a value. A row that exists keeps its "autoload" mark unless one is given.
	 *
	 * @param mixed $name     Name.
	 * @param mixed $value    Value.
	 * @param mixed $autoload true to read it with every request; null keeps the mark it has.
	 */
	public static function set( $name, $value, $autoload = null ): bool {
		global $wpdb;
		$row = self::row_name( $name );
		if ( null === $autoload ) {
			$shown = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$mark = $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE name = %s', self::table(), $row ) );
			$wpdb->suppress_errors( $shown );
			$autoload = null !== $mark && 1 === (int) $mark;
		}
		return self::write( $row, $value, self::wants_autoload( $autoload ), 0 );
	}

	/**
	 * Writes a value only when none is stored under that name.
	 *
	 * @param mixed $name     Name.
	 * @param mixed $value    Value.
	 * @param mixed $unused   Kept so the call reads like the one of WordPress.
	 * @param mixed $autoload true to read it with every request.
	 */
	public static function add( $name, $value, $unused = '', $autoload = false ): bool {
		global $wpdb;
		unset( $unused );
		$row  = self::row_name( $name );
		$json = wp_json_encode( $value );
		if ( '' === $row || false === $json ) {
			return false;
		}
		self::load();
		// One statement, refused by the table itself when the name is taken:
		// of two requests that add the same name at once, one only succeeds.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (name, value, autoload, expires) VALUES (%s, %s, %d, 0)', self::table(), $row, $json, self::wants_autoload( $autoload ) ? 1 : 0 ) );
		if ( 1 !== (int) $done ) {
			return false;
		}
		self::$rows[ $row ] = array( json_decode( $json, true ), 0 );
		wp_cache_delete( $row, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
		return true;
	}

	/**
	 * Removes a value.
	 *
	 * @param mixed $name Name.
	 */
	public static function delete( $name ): bool {
		return self::remove( self::row_name( $name ) );
	}

	/**
	 * Reads a value from the table itself, past what this request remembers:
	 * for a value another request may have just changed (a turn being held).
	 *
	 * @param string $name Name.
	 * @return mixed|null Null when there is none.
	 */
	public static function read_now( $name ) {
		global $wpdb;
		$row = self::row_name( $name );
		if ( '' === $row ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read uncached on purpose.
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE name = %s', self::table(), $row ) );
		return is_string( $json ) ? json_decode( $json, true ) : null;
	}

	/**
	 * Puts a new value in place of an old one, in one statement, only if the
	 * old one is still there: of two requests that try at once, one succeeds.
	 *
	 * @param string $name Name.
	 * @param mixed  $old  Value expected.
	 * @param mixed  $new  Value to put.
	 */
	public static function replace_if( $name, $old, $new ): bool {
		global $wpdb;
		$row  = self::row_name( $name );
		$was  = wp_json_encode( $old );
		$json = wp_json_encode( $new );
		if ( '' === $row || false === $was || false === $json ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE name = %s AND value = %s', self::table(), $json, $row, $was ) );
		self::$rows[ $row ] = false;
		unset( self::$rows[ $row ] );
		wp_cache_delete( $row, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
		return 1 === (int) $done;
	}

	/**
	 * Lets go of what this request remembers of a value, so that the next
	 * read asks the table again (1.3.3).
	 *
	 * @param string $name Name.
	 */
	public static function refresh( $name ): void {
		$row = self::row_name( $name );
		unset( self::$rows[ $row ] );
		wp_cache_delete( $row, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
	}

	/**
	 * Writes a record only if what is stored is still what this request
	 * read (1.3.3). For a record several requests may rewrite whole (the
	 * lock, the settings, the roles): the one that read an older state does
	 * not write over what another has stored since; it is told so, and the
	 * person tries again on what is there now.
	 *
	 * The stored text itself is what the statement compares, so nothing
	 * depends on a value being written twice the same way.
	 *
	 * @param string $name     Name.
	 * @param mixed  $was      What this request read: the value, or null (or false) when there was none.
	 * @param mixed  $new      Value to store.
	 * @param mixed  $autoload For a record that does not exist yet: whether it is read with every request.
	 * @return bool False when the record changed meanwhile, or when the database refused.
	 */
	public static function swap( $name, $was, $new, $autoload = false ): bool {
		global $wpdb;
		$row  = self::row_name( $name );
		$json = wp_json_encode( $new );
		if ( '' === $row || false === $json ) {
			return false;
		}
		$expected = wp_json_encode( $was );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read uncached on purpose.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE name = %s', self::table(), $row ) );
		if ( ! is_string( $raw ) ) {
			// None now. Right if there was none when it was read: added, which the table refuses if another
			// request adds one at the same instant. Wrong if this request had read one: it was removed since.
			return ( null === $was || false === $was ) && self::add( $name, $new, '', $autoload );
		}
		if ( false === $expected || wp_json_encode( json_decode( $raw, true ) ) !== $expected ) {
			return false; // No longer what this request read.
		}
		if ( $raw === $json ) {
			return true; // Already what is asked: nothing to write, and nothing changed meanwhile.
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE name = %s AND value = %s', self::table(), $json, $row, $raw ) );
		unset( self::$rows[ $row ] );
		wp_cache_delete( $row, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
		return 1 === (int) $done;
	}

	/**
	 * Removes a value, in one statement, only if it is still the one given:
	 * a request never removes what another request has put since.
	 *
	 * @param string $name  Name.
	 * @param mixed  $value Value expected.
	 */
	public static function delete_if( $name, $value ): bool {
		global $wpdb;
		$row  = self::row_name( $name );
		$json = wp_json_encode( $value );
		if ( '' === $row || false === $json ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE name = %s AND value = %s', self::table(), $row, $json ) );
		unset( self::$rows[ $row ] );
		wp_cache_delete( $row, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
		return 1 === (int) $done;
	}

	/**
	 * Removes a value and says whether it is really gone (1.3.2): true when
	 * the row is no longer there (removed now, or never there), false when
	 * the database refused. For what must not be believed removed when it is
	 * not: a key, a secret.
	 *
	 * @param string $name Name.
	 */
	public static function erase( $name ): bool {
		global $wpdb;
		$row = self::row_name( $name );
		if ( '' === $row ) {
			return false;
		}
		$shown = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->delete( self::table(), array( 'name' => $row ), array( '%s' ) );
		$wpdb->suppress_errors( $shown );
		self::$rows[ $row ] = false;
		wp_cache_delete( $row, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
		return false !== $done && null === self::read_now( $name );
	}

	/**
	 * Adds to a number kept in a row, and returns what it has become. No
	 * two requests ever start from the same value: the new number is only
	 * written over the one that was read, in one statement, and the whole
	 * is tried again when another request came first (1.3.2).
	 *
	 * @param string $row     Name of the row, as stored.
	 * @param int    $by      What to add; may be negative, the number never goes under 0.
	 * @param int    $seconds 0 for a number that stays; otherwise it starts again from 0 once that long has passed since its last change.
	 * @return int|null The new number, or null when it could not be written: whoever counts with it must then refuse.
	 */
	private static function count_up( string $row, int $by, int $seconds ): ?int {
		global $wpdb;
		if ( '' === $row ) {
			return null;
		}
		$table = self::table();
		for ( $try = 0; $try < 8; $try++ ) {
			$now  = time();
			$ends = $seconds > 0 ? $now + $seconds : 0;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read uncached on purpose.
			$was = $wpdb->get_row( $wpdb->prepare( 'SELECT value, expires FROM %i WHERE name = %s', $table, $row ), ARRAY_A );
			if ( ! is_array( $was ) ) {
				$new = max( 0, $by );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				$done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (name, value, autoload, expires) VALUES (%s, %s, 0, %d)', $table, $row, (string) $new, $ends ) );
			} else {
				$over = (int) $was['expires'] > 0 && (int) $was['expires'] <= $now;
				$old  = json_decode( (string) $was['value'], true );
				$new  = max( 0, ( $over || ! is_numeric( $old ) ? 0 : (int) $old ) + $by );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s, expires = %d WHERE name = %s AND value = %s AND expires = %d', $table, (string) $new, $ends, $row, (string) $was['value'], (int) $was['expires'] ) );
				if ( 0 === (int) $done && (string) $new === (string) $was['value'] && $ends === (int) $was['expires'] ) {
					// Nothing to change (the same number, the same end): the database says "0 rows" although the row is right.
					$done = 1;
				}
			}
			unset( self::$rows[ $row ] );
			wp_cache_delete( $row, self::GROUP );
			wp_cache_delete( self::BUNDLE, self::GROUP );
			if ( 1 === (int) $done ) {
				return $new;
			}
			if ( false === $done ) {
				return null;
			}
			// Another request wrote between the read and the write: start again from what it left.
			usleep( wp_rand( 2000, 15000 ) );
		}
		return null;
	}

	/**
	 * Adds to a number that stays (see count_up()).
	 *
	 * @param string $name Name.
	 * @param int    $by   What to add.
	 * @return int|null The new number, or null when it could not be written.
	 */
	public static function bump( $name, int $by = 1 ): ?int {
		return self::count_up( self::row_name( $name ), $by, 0 );
	}

	/**
	 * Adds to a number that is forgotten after a while (see count_up()).
	 *
	 * @param string $name    Name.
	 * @param int    $by      What to add.
	 * @param int    $seconds How long the number is kept after this change.
	 * @return int|null The new number, or null when it could not be written.
	 */
	public static function bump_temp( $name, int $by, int $seconds ): ?int {
		$row = self::row_name( $name );
		return '' === $row ? null : self::count_up( self::TEMP . $row, $by, max( 1, $seconds ) );
	}

	/**
	 * Takes, for a while, a mark that only one request can take: of two
	 * requests that ask at the same instant, one gets it. It frees itself
	 * when its time is over, so a request that died never blocks the next
	 * ones for long. Replaces "read the mark, then write it" (1.3.2), which
	 * let two requests through when they read before either wrote.
	 *
	 * @param string $name    Name.
	 * @param int    $seconds How long the mark holds if it is not given back.
	 * @return bool Whether this request holds it.
	 */
	public static function take_temp( $name, int $seconds ): bool {
		global $wpdb;
		$row = self::row_name( $name );
		if ( '' === $row ) {
			return false;
		}
		$row   = self::TEMP . $row;
		$table = self::table();
		$now   = time();
		$ends  = $now + max( 1, $seconds );
		unset( self::$rows[ $row ] );
		wp_cache_delete( $row, self::GROUP );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (name, value, autoload, expires) VALUES (%s, %s, 0, %d)', $table, $row, '1', $ends ) );
		if ( 1 === (int) $done ) {
			return true;
		}
		// Taken already: only one that is over can be taken again, and by one request only.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s, expires = %d WHERE name = %s AND expires > 0 AND expires <= %d', $table, '1', $ends, $row, $now ) );
		return 1 === (int) $done;
	}

	/**
	 * Takes a turn that only one request holds at a time, waiting a little
	 * for the one that holds it. A turn left by a request that died is
	 * taken over, by one request only, once it is older than $stale.
	 *
	 * @param string $name    Name of the turn.
	 * @param int    $wait_ms How long to wait for it, in milliseconds.
	 * @param int    $stale   Seconds after which a turn that was never let go counts as abandoned.
	 * @return string What to give back to let_go(), or '' when the turn could not be taken.
	 */
	public static function acquire( $name, int $wait_ms = 3000, int $stale = 60 ): string {
		$mine  = time() . '|' . wp_generate_password( 20, false );
		$until = microtime( true ) + max( 0, $wait_ms ) / 1000;
		do {
			if ( self::add( $name, $mine ) ) {
				return $mine;
			}
			$theirs = self::read_now( $name );
			if ( null === $theirs ) {
				continue; // Let go between the two statements: try at once.
			}
			if ( is_string( $theirs ) && time() - (int) $theirs >= max( 1, $stale ) && self::replace_if( $name, $theirs, $mine ) ) {
				return $mine;
			}
			usleep( 40000 );
		} while ( microtime( true ) < $until );
		return '';
	}

	/**
	 * Lets go of a turn taken by acquire(), if it is still this request's.
	 *
	 * @param string $name Name of the turn.
	 * @param string $mine What acquire() returned.
	 */
	public static function let_go( $name, string $mine ): void {
		if ( '' !== $mine ) {
			self::delete_if( $name, $mine );
		}
	}

	/**
	 * Removes one row.
	 *
	 * @param string $name Row name.
	 */
	private static function remove( string $name ): bool {
		global $wpdb;
		self::load();
		$shown = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$done = $wpdb->delete( self::table(), array( 'name' => $name ), array( '%s' ) );
		$wpdb->suppress_errors( $shown );
		self::$rows[ $name ] = false;
		wp_cache_delete( $name, self::GROUP );
		wp_cache_delete( self::BUNDLE, self::GROUP );
		return (bool) $done;
	}

	/**
	 * Reads a value remembered for a while.
	 *
	 * @param mixed $name Name.
	 * @return mixed False when nothing is remembered, or no longer.
	 */
	public static function get_temp( $name ) {
		$name = self::TEMP . self::row_name( $name );
		$row  = self::row( $name );
		if ( false === $row ) {
			return false;
		}
		if ( $row[1] > 0 && $row[1] <= time() ) {
			self::remove( $name );
			return false;
		}
		return $row[0];
	}

	/**
	 * Remembers a value for a while.
	 *
	 * @param mixed $name    Name.
	 * @param mixed $value   Value.
	 * @param int   $seconds How long; 0 for until it is removed.
	 */
	public static function set_temp( $name, $value, $seconds = 0 ): bool {
		$seconds = (int) $seconds;
		$done    = self::write( self::TEMP . self::row_name( $name ), $value, false, $seconds > 0 ? time() + $seconds : 0 );
		// Now and then, the rows whose time is over are swept out.
		if ( $done && 0 === wp_rand( 0, 49 ) ) {
			self::sweep();
		}
		return $done;
	}

	/**
	 * Forgets a value remembered for a while.
	 *
	 * @param mixed $name Name.
	 */
	public static function delete_temp( $name ): bool {
		// A screen read in the background leaves the messages said once where they are: the person has not seen them.
		if ( self::$peek ) {
			return false;
		}
		return self::remove( self::TEMP . self::row_name( $name ) );
	}

	/**
	 * Whether this request only looks at a screen (1.1.0): after a save, the
	 * script asks for the screen in the background to compare it with the
	 * one shown. What a screen says once and then forgets (a key refused, a
	 * file left out) must still be there if the page is then loaded for the
	 * person: while this is on, delete_temp() forgets nothing.
	 *
	 * @var bool
	 */
	private static $peek = false;

	/**
	 * Turns the look-only mode on or off for this request.
	 *
	 * @param bool $on On or off.
	 */
	public static function peek( bool $on ): void {
		self::$peek = $on;
	}

	/**
	 * The numbers that end the names of the values remembered for a while
	 * under one start of name: "ai_draft/post:product/" gives the IDs of
	 * the products that have a draft. Values whose time is over are left out.
	 *
	 * @param string $prefix Start of the names: small letters, digits, ":", "/", "-" and "_".
	 * @param int    $limit  Most numbers returned.
	 * @return int[] In rising order.
	 */
	public static function temp_numbers( string $prefix, int $limit = 20000 ): array {
		global $wpdb;
		if ( 1 !== preg_match( '#^[a-z0-9:/_\-]{3,120}$#', $prefix ) ) {
			return array();
		}
		$start = self::TEMP . $prefix;
		$shown = $wpdb->suppress_errors( true );
		// Given to LIKE as it is: an underscore of the start can only let more names through, and each name is checked again below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; a list of what is remembered right now, which a cache would make stale.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT name FROM %i WHERE name LIKE %s AND ( expires = 0 OR expires > %d ) LIMIT %d', self::table(), $start . '%', time(), max( 1, min( 50000, $limit * 2 ) ) ) );
		$wpdb->suppress_errors( $shown );

		$out = array();
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$rest = is_string( $name ) && 0 === strpos( $name, $start ) ? substr( $name, strlen( $start ) ) : '';
			if ( '' !== $rest && strlen( $rest ) < 19 && ctype_digit( $rest ) && (int) $rest > 0 ) {
				$out[] = (int) $rest;
			}
		}
		sort( $out, SORT_NUMERIC );
		return array_slice( array_values( array_unique( $out ) ), 0, max( 1, $limit ) );
	}

	/**
	 * Removes the remembered values whose time is over.
	 */
	public static function sweep(): void {
		global $wpdb;
		$shown = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires > 0 AND expires <= %d', self::table(), time() ) );
		$wpdb->suppress_errors( $shown );
	}

	/**
	 * Forgets what this request read, so the next read asks the table again.
	 */
	public static function forget(): void {
		self::$rows   = array();
		self::$loaded = false;
		wp_cache_delete( self::BUNDLE, self::GROUP );
	}
}
