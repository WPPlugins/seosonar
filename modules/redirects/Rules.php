<?php
/**
 * Redirections: the rules, the addresses visitors did not find, and the
 * rules written by themselves when an address changes.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Redirects;

use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Storage and matching of the redirections.
 */
final class Rules {

	const ID         = 'redirects';
	const DEFAULTS   = array(
		'auto' => true,
		'log'  => true,
	);
	const DB_OPTION  = 'seosonar_redirects_db';
	const DB_VERSION = 1;
	const INDEX      = 'seosonar_redirects_index';

	// How the address of a rule is compared with the one asked for.
	const EXACT  = 1;
	const PREFIX = 2;
	const REGEX  = 3;

	// Where a rule comes from.
	const MANUAL = 1;
	const AUTO   = 2;
	const IMPORT = 3;

	const CODES     = array( 301, 302, 307, 410 );
	const MAX_LOG   = 500;
	const MAX_PATH  = 500;
	const MAX_QUERY = 400;
	const MAX_PAIRS = 20;

	/**
	 * Tags that ads, newsletters and social networks add to an address.
	 * They never decide where a visitor goes: they are left out when an
	 * address is compared, and follow the visitor to the new address.
	 */
	const TRACKING = '/^(utm_[a-z0-9_]+|gclid|gclsrc|gad_source|gad_campaignid|gbraid|wbraid|dclid|fbclid|msclkid|yclid|twclid|ttclid|li_fat_id|mc_cid|mc_eid|_ga|_gl|srsltid|igshid|_hsenc|_hsmi)$/';

	/**
	 * Addresses of terms just before they are saved: term ID => path.
	 *
	 * @var array<int,string>
	 */
	private static $term_before = array();

	/**
	 * Table of the rules.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_redirects';
	}

	/**
	 * Table of the addresses that were not found.
	 */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_404';
	}

	/**
	 * Whether the tables exist.
	 */
	public static function ready(): bool {
		return (int) Store::get( self::DB_OPTION, 0 ) >= self::DB_VERSION;
	}

	/**
	 * Settings of the module.
	 *
	 * @return array{auto:bool,log:bool}
	 */
	public static function settings(): array {
		$stored = Settings::module( self::ID, self::DEFAULTS );
		return array(
			'auto' => ! empty( $stored['auto'] ),
			'log'  => ! empty( $stored['log'] ),
		);
	}

	/**
	 * Cleans the settings the screen posts.
	 *
	 * @param mixed $modules Module settings, cleaned so far.
	 * @param mixed $raw     What was posted.
	 * @return mixed
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( is_array( $raw ) && isset( $raw[ self::ID ] ) && is_array( $raw[ self::ID ] ) ) {
			$current = self::settings();
			foreach ( array( 'auto', 'log' ) as $key ) {
				if ( array_key_exists( $key, $raw[ self::ID ] ) ) {
					$current[ $key ] = wp_validate_boolean( $raw[ self::ID ][ $key ] );
				}
			}
			$modules[ self::ID ] = $current;
		}
		return $modules;
	}

	/**
	 * Creates the two tables.
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::ready() || false !== Store::get_temp( 'seosonar_redirects_failed' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$rules   = self::table();
		$log     = self::log_table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$rules} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(600) NOT NULL DEFAULT '',
			source_hash char(32) NOT NULL DEFAULT '',
			kind tinyint(1) unsigned NOT NULL DEFAULT 1,
			target varchar(2000) NOT NULL DEFAULT '',
			code smallint(3) unsigned NOT NULL DEFAULT 301,
			enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
			origin tinyint(1) unsigned NOT NULL DEFAULT 1,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			last_hit datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY lookup (source_hash,kind,enabled),
			KEY kind (kind,enabled)
		) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(32) NOT NULL DEFAULT '',
			url varchar(600) NOT NULL DEFAULT '',
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			removed tinyint(1) unsigned NOT NULL DEFAULT 0,
			first_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			last_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY last_seen (last_seen)
		) {$charset};"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a look at the schema, once.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $rules ) ) );
		if ( $found === $rules ) {
			Store::set( self::DB_OPTION, self::DB_VERSION, true );
			self::refresh_index();
		} else {
			Store::set_temp( 'seosonar_redirects_failed', 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * An address as the rules know it: the path on this site, with its
	 * first slash, without its last one, in small letters, without a
	 * query. A full address of this site is accepted.
	 *
	 * @param mixed $raw Address or path.
	 * @return string Empty when it is not an address of this site.
	 */
	public static function normalize( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > 2000 || false !== strpos( $raw, "\0" ) ) {
			return '';
		}
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $raw ) || 0 === strpos( $raw, '//' ) ) {
			$host = strtolower( (string) wp_parse_url( $raw, PHP_URL_HOST ) );
			$own  = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
			$bare = static function ( string $name ): string {
				return 0 === strpos( $name, 'www.' ) ? substr( $name, 4 ) : $name;
			};
			if ( 1 !== preg_match( '#^(https?:)?//#i', $raw ) || '' === $host || $bare( $host ) !== $bare( $own ) ) {
				return '';
			}
			$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
		} else {
			$cut  = strcspn( $raw, '?#' );
			$path = substr( $raw, 0, $cut );
		}
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $home && 0 === stripos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		} elseif ( '' !== $home && 0 === strcasecmp( $path, $home ) ) {
			$path = '/';
		}
		$path = rawurldecode( $path );
		// No control sign, and no markup either (1.11.4): a path that still holds "<", ">" or a double quote once decoded is no address of a page.
		if ( ( '' !== $path && '' === wp_check_invalid_utf8( $path ) ) || 1 === preg_match( '/[\x00-\x1F\x7F<>"]/', $path ) ) {
			return '';
		}
		$path = '/' . ltrim( (string) preg_replace( '#/{2,}#', '/', $path ), '/' );
		$path = mb_strtolower( $path );
		if ( strlen( $path ) > 1 ) {
			$path = rtrim( $path, '/' );
		}
		return strlen( $path ) > self::MAX_PATH ? '' : $path;
	}

	/**
	 * The part after the question mark, as the rules compare it: tags of
	 * ads taken out, every name and value decoded and in small letters,
	 * in alphabetical order, encoded the same way every time. So
	 * "?b=2&a=1&utm_source=x" and "?A=1&b=2" are the same address.
	 *
	 * @param mixed $raw Query, with or without its question mark.
	 * @return string Empty when there is none, or when it is too long to be a rule.
	 */
	public static function query( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = ltrim( $raw, '?' );
		$cut = strpos( $raw, '#' );
		$raw = false === $cut ? $raw : substr( $raw, 0, $cut );
		if ( '' === $raw || strlen( $raw ) > 2000 ) {
			return '';
		}
		$pairs = array();
		foreach ( explode( '&', $raw ) as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$bits  = explode( '=', $part, 2 );
			$name  = mb_strtolower( rawurldecode( str_replace( '+', ' ', $bits[0] ) ) );
			$value = isset( $bits[1] ) ? mb_strtolower( rawurldecode( str_replace( '+', ' ', $bits[1] ) ) ) : null;
			if ( '' === $name || 1 === preg_match( self::TRACKING, $name ) ) {
				continue;
			}
			foreach ( array( $name, (string) $value ) as $text ) {
				if ( '' === wp_check_invalid_utf8( $text ) && '' !== $text || 1 === preg_match( '/[\x00-\x1F\x7F]/', $text ) ) {
					return '';
				}
			}
			$pairs[] = array( $name, $value );
		}
		if ( empty( $pairs ) || count( $pairs ) > self::MAX_PAIRS ) {
			return '';
		}
		usort(
			$pairs,
			static function ( $a, $b ) {
				return array( $a[0], (string) $a[1] ) <=> array( $b[0], (string) $b[1] );
			}
		);
		$out = array();
		foreach ( $pairs as $pair ) {
			$out[] = rawurlencode( $pair[0] ) . ( null === $pair[1] ? '' : '=' . rawurlencode( $pair[1] ) );
		}
		$query = implode( '&', $out );
		return strlen( $query ) > self::MAX_QUERY ? '' : $query;
	}

	/**
	 * Only the tags of ads of a query, as they came: they follow the
	 * visitor when a rule took the rest of the query.
	 *
	 * @param mixed $raw Query, without its question mark.
	 */
	public static function tracking( $raw ): string {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > 1500 ) {
			return '';
		}
		$kept = array();
		foreach ( explode( '&', $raw ) as $part ) {
			$name = mb_strtolower( rawurldecode( str_replace( '+', ' ', explode( '=', $part, 2 )[0] ) ) );
			if ( '' !== $name && 1 === preg_match( self::TRACKING, $name ) ) {
				$kept[] = $part;
			}
		}
		return implode( '&', $kept );
	}

	/**
	 * An address as an exact rule keeps it: its path, and its query when
	 * it has one that counts ("/?product=12").
	 *
	 * @param mixed $raw Address or path.
	 * @return string Empty when it is not an address of this site.
	 */
	public static function address( $raw ): string {
		$path = self::normalize( $raw );
		if ( '' === $path ) {
			return '';
		}
		$raw  = trim( (string) $raw );
		$mark = strpos( $raw, '?' );
		$hash = strpos( $raw, '#' );
		$q    = false === $mark || ( false !== $hash && $hash < $mark ) ? '' : self::query( substr( $raw, $mark + 1 ) );
		return '' === $q ? $path : $path . '?' . $q;
	}

	/**
	 * The path of an address an exact rule keeps.
	 *
	 * @param string $address Address, as address() gives it.
	 */
	public static function path_of( string $address ): string {
		$mark = strpos( $address, '?' );
		return false === $mark ? $address : substr( $address, 0, $mark );
	}

	/**
	 * Where a rule sends to: a path of this site or a full address.
	 *
	 * @param mixed $raw Target.
	 * @return string Empty when it is neither.
	 */
	public static function clean_target( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > 2000 || 1 === preg_match( '#[\x00-\x20\x7F<>"\'`\x5C]#', $raw ) ) {
			return '';
		}
		if ( '/' === $raw[0] && ( 1 === strlen( $raw ) || '/' !== $raw[1] ) ) {
			return $raw;
		}
		if ( 1 === preg_match( '~^https?://[^/\s?#]+~i', $raw ) ) {
			return (string) esc_url_raw( $raw, array( 'http', 'https' ) );
		}
		return '';
	}

	/**
	 * Addresses no rule may take away: the home page and the doors of WordPress.
	 *
	 * @param string $path Normalized path.
	 */
	private static function is_protected( string $path ): bool {
		return '/' === $path || self::is_door( $path );
	}

	/**
	 * The doors of WordPress: never redirected, whatever follows them.
	 *
	 * @param string $path Normalized path.
	 */
	private static function is_door( string $path ): bool {
		return 1 === preg_match( '#^/(wp-admin|wp-login\.php|wp-json|wp-cron\.php|xmlrpc\.php|wp-includes|wp-content)(/|$)#', $path );
	}

	/**
	 * A regular expression as it was typed, without what no pattern holds:
	 * broken letters, control signs, and anything past its longest size.
	 *
	 * @param mixed $raw What was typed.
	 */
	public static function clean_pattern( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $raw ) );
		return substr( trim( $raw ), 0, 600 );
	}

	/**
	 * A regular expression as the engine runs it.
	 *
	 * @param string $source Pattern, without delimiters.
	 */
	public static function pattern( string $source ): string {
		// A "#" already escaped by the writer is left as it is; a bare one is escaped, since it closes the pattern.
		return '#' . preg_replace( '~(?<!\\\\)((?:\\\\\\\\)*)#~', '$1\\\\#', $source ) . '#iu';
	}

	/**
	 * Saves a rule.
	 *
	 * @param array $raw source, kind, target, code, enabled, origin.
	 * @param int   $id  Rule to change; 0 for a new one.
	 * @return int|\WP_Error ID of the rule.
	 */
	public static function save( array $raw, int $id = 0 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return new \WP_Error( 'seosonar_redirects_table', __( 'The table of redirections could not be created.', 'seosonar' ) );
		}
		$kind = isset( $raw['kind'] ) && in_array( (int) $raw['kind'], array( self::EXACT, self::PREFIX, self::REGEX ), true ) ? (int) $raw['kind'] : self::EXACT;
		$code = isset( $raw['code'] ) && in_array( (int) $raw['code'], self::CODES, true ) ? (int) $raw['code'] : 301;

		if ( self::REGEX === $kind ) {
			$source = isset( $raw['source'] ) && is_string( $raw['source'] ) ? trim( $raw['source'] ) : '';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern that does not compile answers false, which is what is tested.
			if ( '' === $source || strlen( $source ) > 300 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $source ) || false === @preg_match( self::pattern( $source ), '/' ) ) {
				return new \WP_Error( 'seosonar_redirects_source', __( 'This regular expression cannot be read. Check its brackets, or choose "exactly this address".', 'seosonar' ) );
			}
			if ( 1 === preg_match( self::pattern( $source ), '/' ) || 1 === preg_match( self::pattern( $source ), '/wp-admin' ) || 1 === preg_match( self::pattern( $source ), '/wp-login.php' ) ) {
				return new \WP_Error( 'seosonar_redirects_source', __( 'This expression would also take the home page or the admin of the site. Make it narrower.', 'seosonar' ) );
			}
		} else {
			// An exact address keeps its query ("/?product=12"); a start of
			// addresses is a path only.
			$source = self::EXACT === $kind ? self::address( $raw['source'] ?? '' ) : self::normalize( $raw['source'] ?? '' );
			if ( '' === $source ) {
				return new \WP_Error( 'seosonar_redirects_source', __( 'Give the old address as a path of this site, such as /old-page/.', 'seosonar' ) );
			}
			if ( strlen( $source ) > 600 ) {
				return new \WP_Error( 'seosonar_redirects_source', __( 'This address is too long to be kept.', 'seosonar' ) );
			}
			$path = self::path_of( $source );
			if ( self::is_door( $path ) || ( '/' === $path && $path === $source ) ) {
				return new \WP_Error( 'seosonar_redirects_source', __( 'The home page and the admin of the site cannot be redirected.', 'seosonar' ) );
			}
			// A page that is online today would be hidden: only on purpose.
			if ( self::EXACT === $kind && empty( $raw['allow_live'] ) ) {
				$live = self::live( array( $source ) );
				if ( isset( $live[ $source ] ) ) {
					return new \WP_Error( 'seosonar_redirects_live', __( 'The old address is a live page of the site: a redirection would hide it from visitors and search engines.', 'seosonar' ), $live[ $source ] );
				}
			}
		}

		$target = '';
		if ( 410 !== $code ) {
			$target = self::clean_target( $raw['target'] ?? '' );
			if ( '' === $target ) {
				return new \WP_Error( 'seosonar_redirects_target', __( 'Give the new address: a path of this site, such as /new-page/, or a full address with https://.', 'seosonar' ) );
			}
			$lands = self::EXACT === $kind ? self::address( $target ) : self::normalize( $target );
			if ( self::REGEX !== $kind && '' !== $lands && ( $lands === $source || ( self::PREFIX === $kind && 0 === strpos( $lands . '/', $source . '/' ) ) ) ) {
				return new \WP_Error( 'seosonar_redirects_loop', __( 'The new address is the old one: this redirection would turn in a circle.', 'seosonar' ) );
			}
			if ( self::EXACT === $kind && '' !== $lands ) {
				$back = self::exact( $lands );
				if ( null !== $back && (int) $back['id'] !== $id && self::normalize( $back['target'] ) === $source ) {
					return new \WP_Error( 'seosonar_redirects_loop', __( 'Another redirection already sends the new address back to the old one: together they would turn in a circle.', 'seosonar' ) );
				}
			}
		}

		$hash = md5( $source );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$twin = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_hash = %s AND kind = %d AND id <> %d LIMIT 1', self::table(), $hash, $kind, $id ) );
		if ( $twin > 0 ) {
			if ( empty( $raw['replace'] ) ) {
				return new \WP_Error( 'seosonar_redirects_twin', __( 'This address already has a redirection. Change that one instead.', 'seosonar' ) );
			}
			$id = $twin;
		}

		$data = array(
			'source'      => $source,
			'source_hash' => $hash,
			'kind'        => $kind,
			'target'      => $target,
			'code'        => $code,
			'enabled'     => isset( $raw['enabled'] ) && ! $raw['enabled'] ? 0 : 1,
		);
		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$done = $wpdb->update( self::table(), $data, array( 'id' => $id ), array( '%s', '%s', '%d', '%s', '%d', '%d' ), array( '%d' ) );
		} else {
			$data['origin']     = isset( $raw['origin'] ) && in_array( (int) $raw['origin'], array( self::MANUAL, self::AUTO, self::IMPORT ), true ) ? (int) $raw['origin'] : self::MANUAL;
			$data['created_at'] = current_time( 'mysql', true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$done = $wpdb->insert( self::table(), $data, array( '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%s' ) );
			$id   = (int) $wpdb->insert_id;
		}
		if ( false === $done || $id < 1 ) {
			return new \WP_Error( 'seosonar_redirects_write', __( 'The redirection could not be saved.', 'seosonar' ) );
		}
		// An address that is redirected is no longer a missing one.
		if ( self::REGEX !== $kind ) {
			self::forget_missing_url( $source );
		}
		self::refresh_index();
		return $id;
	}

	/**
	 * Removes a rule.
	 *
	 * @param int $id Rule.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		self::refresh_index();
	}

	/**
	 * Switches a rule on or off.
	 *
	 * @param int  $id Rule.
	 * @param bool $on New state.
	 */
	public static function toggle( int $id, bool $on ): void {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->update( self::table(), array( 'enabled' => $on ? 1 : 0 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
		self::refresh_index();
	}

	/**
	 * One rule.
	 *
	 * @param int $id Rule.
	 * @return array|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		if ( ! self::ready() || $id < 1 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * A row with its types.
	 *
	 * @param array $row Row.
	 */
	private static function shape( array $row ): array {
		return array(
			'id'       => (int) ( $row['id'] ?? 0 ),
			'source'   => (string) ( $row['source'] ?? '' ),
			'kind'     => (int) ( $row['kind'] ?? self::EXACT ),
			'target'   => (string) ( $row['target'] ?? '' ),
			'code'     => (int) ( $row['code'] ?? 301 ),
			'enabled'  => ! empty( $row['enabled'] ),
			'origin'   => (int) ( $row['origin'] ?? self::MANUAL ),
			'hits'     => (int) ( $row['hits'] ?? 0 ),
			'last_hit' => (string) ( $row['last_hit'] ?? '' ),
		);
	}

	/**
	 * The rules, most recent first.
	 *
	 * @param string $search Text looked for in either address.
	 * @param int    $page   Page, from 1.
	 * @param int    $per    Rules per page.
	 * @return array{rows:array,total:int}
	 */
	public static function listing( string $search = '', int $page = 1, int $per = 50 ): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}
		$per  = max( 1, min( 5000, $per ) );
		$from = ( max( 1, $page ) - 1 ) * $per;
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source LIKE %s OR target LIKE %s', self::table(), $like, $like ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE source LIKE %s OR target LIKE %s ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $like, $like, $per, $from ), ARRAY_A );
		return array(
			'rows'  => array_map( array( __CLASS__, 'shape' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * What the public side reads with the settings, at no cost: how many
	 * rules are switched on, and the few that are not exact addresses.
	 */
	public static function refresh_index(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled = 1', self::table() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$queries = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled = 1 AND kind = %d AND source LIKE %s', self::table(), self::EXACT, '%' . $wpdb->esc_like( '?' ) . '%' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, kind, target, code FROM %i WHERE enabled = 1 AND kind <> %d ORDER BY kind ASC, CHAR_LENGTH(source) DESC, id ASC LIMIT 200', self::table(), self::EXACT ), ARRAY_A );
		$patterns = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$patterns[] = array( (int) $row['id'], (int) $row['kind'], (string) $row['source'], (string) $row['target'], (int) $row['code'] );
		}
		Store::set(
			self::INDEX,
			array(
				'count'    => $count,
				'queries'  => $queries,
				'patterns' => $patterns,
			),
			true
		);

		/**
		 * Fires after the redirections changed: a separate front that
		 * applies them reads them again.
		 */
		do_action( 'seosonar_redirects_changed' );
	}

	/**
	 * The index, as the public side reads it.
	 *
	 * @return array{count:int,queries:int,patterns:array}
	 */
	public static function index(): array {
		$index = Store::get( self::INDEX, array() );
		return array(
			'count'    => is_array( $index ) && isset( $index['count'] ) ? (int) $index['count'] : 0,
			// Unknown in an index written before 0.34.0: looked for, to be safe.
			'queries'  => is_array( $index ) && isset( $index['queries'] ) ? (int) $index['queries'] : 1,
			'patterns' => is_array( $index ) && isset( $index['patterns'] ) && is_array( $index['patterns'] ) ? $index['patterns'] : array(),
		);
	}

	/**
	 * The rule switched on for exactly this address.
	 *
	 * @param string $path Normalized path.
	 * @return array|null
	 */
	private static function exact( string $path ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; one indexed read.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, source, kind, target, code FROM %i WHERE source_hash = %s AND kind = %d AND enabled = 1 LIMIT 1', self::table(), md5( $path ), self::EXACT ), ARRAY_A );
		return is_array( $row ) && $row['source'] === $path ? $row : null;
	}

	/**
	 * Which of these addresses are live pages of the site: a published
	 * post, page or product, or a category or tag with content, answering
	 * at exactly that address today. Two queries, whatever the number of
	 * addresses; the address of each match is checked as WordPress builds it.
	 *
	 * @param string[] $paths Normalized paths, without a query.
	 * @return array<string,array{type:string,id:int,title:string}> Path => what lives there.
	 */
	public static function live( array $paths ): array {
		global $wpdb;
		$wanted = array();
		$slugs  = array();
		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || '' === $path || '/' === $path || false !== strpos( $path, '?' ) ) {
				continue;
			}
			$wanted[ $path ] = true;
			$last            = (string) substr( (string) strrchr( $path, '/' ), 1 );
			if ( '' !== $last ) {
				// Stored as WordPress writes slugs: accents encoded, in small letters.
				$slugs[ $last ]                               = true;
				$slugs[ strtolower( rawurlencode( $last ) ) ] = true;
			}
		}
		if ( empty( $slugs ) ) {
			return array();
		}
		$types = array_values( array_filter( get_post_types( array( 'public' => true ) ), 'is_post_type_viewable' ) );
		$taxes = array_values( array_filter( get_taxonomies( array( 'public' => true ) ), 'is_taxonomy_viewable' ) );
		$found = array();
		foreach ( array_chunk( array_keys( $slugs ), 400 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			if ( ! empty( $types ) ) {
				$tmarks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- read only; one placeholder per slug and per type.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND LENGTH(post_password) = 0 AND post_name IN ({$marks}) AND post_type IN ({$tmarks}) LIMIT 2000", array_merge( $chunk, $types ) ), ARRAY_A );
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$link = get_permalink( (int) $row['ID'] );
					$at   = is_string( $link ) ? self::normalize( $link ) : '';
					if ( isset( $wanted[ $at ] ) && ! isset( $found[ $at ] ) ) {
						$found[ $at ] = array(
							'type'  => 'post',
							'id'    => (int) $row['ID'],
							'title' => wp_strip_all_tags( (string) get_the_title( (int) $row['ID'] ) ),
						);
					}
				}
			}
			if ( ! empty( $taxes ) ) {
				$xmarks = implode( ',', array_fill( 0, count( $taxes ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- read only; one placeholder per slug and per taxonomy.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.slug IN ({$marks}) AND tt.taxonomy IN ({$xmarks}) AND tt.count > 0 LIMIT 2000", array_merge( $chunk, $taxes ) ), ARRAY_A );
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$term = get_term( (int) $row['term_id'] );
					$link = $term instanceof \WP_Term ? get_term_link( $term ) : '';
					$at   = is_string( $link ) ? self::normalize( $link ) : '';
					if ( isset( $wanted[ $at ] ) && ! isset( $found[ $at ] ) ) {
						$found[ $at ] = array(
							'type'  => 'term',
							'id'    => (int) $term->term_id,
							'title' => wp_strip_all_tags( (string) $term->name ),
						);
					}
				}
			}
		}
		return $found;
	}

	/**
	 * The rules switched on that hide a live page of the site.
	 *
	 * @return array<int,array{source:string,type:string,id:int,title:string}> Rule ID => what it hides.
	 */
	public static function hiding(): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source FROM %i WHERE enabled = 1 AND kind = %d LIMIT 20000', self::table(), self::EXACT ), ARRAY_A );
		$by   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by[ (string) $row['source'] ][] = (int) $row['id'];
		}
		$out = array();
		foreach ( self::live( array_keys( $by ) ) as $path => $what ) {
			foreach ( $by[ $path ] as $id ) {
				$out[ $id ] = array( 'source' => $path ) + $what;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Among new addresses, those that are themselves the old address of
	 * another rule: a visitor would be sent twice.
	 *
	 * @param string[] $targets New addresses.
	 * @return array<string,true> Target => true, for those sent on again.
	 */
	public static function chained( array $targets ): array {
		global $wpdb;
		$by = array();
		foreach ( $targets as $target ) {
			if ( is_string( $target ) && '' !== $target ) {
				$address = self::address( $target );
				if ( '' !== $address ) {
					$by[ md5( $address ) ][] = $target;
				}
			}
		}
		if ( empty( $by ) || ! self::ready() ) {
			return array();
		}
		$hashes = array_keys( $by );
		$marks  = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table; one placeholder per hash.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT source_hash FROM %i WHERE enabled = 1 AND kind = %d AND source_hash IN ({$marks})", array_merge( array( self::table(), self::EXACT ), $hashes ) ) );
		$out   = array();
		foreach ( is_array( $found ) ? $found : array() as $hash ) {
			foreach ( $by[ $hash ] ?? array() as $target ) {
				$out[ $target ] = true;
			}
		}
		return $out;
	}

	/**
	 * Where an address is sent.
	 *
	 * @param string $path  Normalized path.
	 * @param string $query Query, as query() gives it.
	 * @return array{id:int,code:int,target:string,query:bool}|null Null when no rule takes it.
	 */
	public static function find( string $path, string $query = '' ): ?array {
		$index = self::index();
		if ( '' === $path || $index['count'] < 1 || self::is_door( $path ) ) {
			return null;
		}
		// The address with its query first: "/?product=12" is its own address.
		if ( '' !== $query && $index['queries'] > 0 ) {
			$row = self::exact( $path . '?' . $query );
			if ( null !== $row ) {
				return array(
					'id'     => (int) $row['id'],
					'code'   => (int) $row['code'],
					'target' => (string) $row['target'],
					'query'  => true,
				);
			}
		}
		if ( self::is_protected( $path ) ) {
			return null;
		}
		$row = self::exact( $path );
		if ( null !== $row ) {
			return array(
				'id'     => (int) $row['id'],
				'code'   => (int) $row['code'],
				'target' => (string) $row['target'],
				'query'  => false,
			);
		}
		foreach ( $index['patterns'] as $rule ) {
			if ( ! is_array( $rule ) || 5 !== count( $rule ) ) {
				continue;
			}
			list( $id, $kind, $source, $target, $code ) = $rule;
			if ( self::PREFIX === (int) $kind ) {
				if ( $path === $source || 0 === strpos( $path, $source . '/' ) ) {
					// What follows the old start follows the new one.
					$rest = (string) substr( $path, strlen( (string) $source ) );
					return array(
						'id'     => (int) $id,
						'code'   => (int) $code,
						'target' => '' === $target ? '' : untrailingslashit( (string) $target ) . $rest . ( '/' === substr( (string) $target, -1 ) ? '/' : '' ),
						'query'  => false,
					);
				}
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern that fails answers false and is passed over.
			if ( 1 === @preg_match( self::pattern( (string) $source ), $path ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the same.
				$sent = '' === $target ? '' : @preg_replace( self::pattern( (string) $source ), (string) $target, $path, 1 );
				return array(
					'id'     => (int) $id,
					'code'   => (int) $code,
					'target' => is_string( $sent ) ? self::clean_target( $sent ) : '',
					'query'  => false,
				);
			}
		}
		return null;
	}

	/**
	 * Counts one use of a rule.
	 *
	 * @param int $id Rule.
	 */
	public static function hit( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', self::table(), current_time( 'mysql', true ), $id ) );
	}

	/**
	 * Notes an address that was not found. No visitor data is kept: the
	 * address, how many times, and when.
	 *
	 * @param string $path    Normalized path.
	 * @param bool   $removed True when the page was taken away, before anyone asked for it.
	 */
	public static function log_missing( string $path, bool $removed = false ): void {
		global $wpdb;
		if ( ! self::ready() || '' === $path || self::is_protected( $path ) ) {
			return;
		}
		$now  = current_time( 'mysql', true );
		$hash = md5( $path );
		$more = $removed ? 0 : 1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$seen = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + %d, last_seen = %s WHERE url_hash = %s', self::log_table(), $more, $now, $hash ) );
		if ( $seen ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (url_hash, url, hits, removed, first_seen, last_seen) VALUES (%s, %s, %d, %d, %s, %s)', self::log_table(), $hash, $path, $more, $removed ? 1 : 0, $now, $now ) );
		// Now and then the list is cut back to its most recent addresses.
		if ( 0 === wp_rand( 0, 49 ) ) {
			self::trim_log();
		}
	}

	/**
	 * Keeps the most recent addresses of the list only.
	 */
	public static function trim_log(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$edge = $wpdb->get_var( $wpdb->prepare( 'SELECT last_seen FROM %i ORDER BY last_seen DESC, id DESC LIMIT 1 OFFSET %d', self::log_table(), self::MAX_LOG ) );
		if ( is_string( $edge ) && '' !== $edge ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen <= %s', self::log_table(), $edge ) );
		}
	}

	/**
	 * The addresses that were not found, the most asked for first.
	 *
	 * @param int $limit Rows.
	 * @return array<int,array{id:int,url:string,hits:int,removed:bool,last_seen:string}>
	 */
	public static function missing( int $limit = 50 ): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, url, hits, removed, last_seen FROM %i ORDER BY removed DESC, hits DESC, last_seen DESC LIMIT %d', self::log_table(), max( 1, min( 500, $limit ) ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'        => (int) $row['id'],
				'url'       => (string) $row['url'],
				'hits'      => (int) $row['hits'],
				'removed'   => ! empty( $row['removed'] ),
				'last_seen' => (string) $row['last_seen'],
			);
		}
		return $out;
	}

	/**
	 * How many addresses visitors asked for and did not find are kept.
	 */
	public static function missing_count(): int {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::log_table() ) );
	}

	/**
	 * Takes an address out of the list of missing ones.
	 *
	 * @param int $id Row; 0 for all.
	 */
	public static function forget_missing( int $id ): void {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->delete( self::log_table(), array( 'id' => $id ), array( '%d' ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::log_table() ) );
		}
	}

	/**
	 * Takes an address out of the list of missing ones, by its path.
	 *
	 * @param string $path Normalized path.
	 */
	public static function forget_missing_url( string $path ): void {
		global $wpdb;
		if ( self::ready() && '' !== $path ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->delete( self::log_table(), array( 'url_hash' => md5( $path ) ), array( '%s' ) );
		}
	}

	/**
	 * An address moved: the old one now leads to the new one. Rules that
	 * led to the old address lead to the new one directly, and a rule that
	 * took the new address away is removed, so nothing turns in a circle.
	 *
	 * @param string $old Normalized path before.
	 * @param string $new Normalized path now.
	 */
	public static function moved( string $old, string $new ): void {
		global $wpdb;
		if ( ! self::ready() || '' === $old || '' === $new || $old === $new || self::is_protected( $old ) ) {
			return;
		}
		// Only the rules this plugin wrote by itself are touched here (1.3.6). A rename is made by whoever may edit the
		// page; a redirection typed by someone with the right to, or imported, is theirs: it is neither removed because
		// a page takes its address, nor replaced because a page leaves it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete(
			self::table(),
			array(
				'source_hash' => md5( $new ),
				'kind'        => self::EXACT,
				'origin'      => self::AUTO,
			),
			array( '%s', '%d', '%d' )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$theirs = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source_hash = %s AND kind = %d AND origin <> %d', self::table(), md5( $old ), self::EXACT, self::AUTO ) );
		if ( $theirs > 0 ) {
			self::forget_missing_url( $new );
			return;
		}
		$lands = user_trailingslashit( $new );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$chain = $wpdb->get_results( $wpdb->prepare( 'SELECT id, target FROM %i WHERE kind = %d AND origin = %d AND target <> %s', self::table(), self::EXACT, self::AUTO, '' ), ARRAY_A );
		foreach ( is_array( $chain ) ? $chain : array() as $row ) {
			if ( self::normalize( (string) $row['target'] ) === $old ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				$wpdb->update( self::table(), array( 'target' => $lands ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
			}
		}
		self::save(
			array(
				'source'  => $old,
				'kind'    => self::EXACT,
				'target'  => $lands,
				'code'    => 301,
				'origin'  => self::AUTO,
				'replace' => true,
			)
		);
		self::forget_missing_url( $new );
	}

	/**
	 * The path of a post as visitors know it.
	 *
	 * @param \WP_Post $post Post, as it is or as it was.
	 */
	private static function post_path( \WP_Post $post ): string {
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! is_post_type_viewable( $type ) ) {
			return '';
		}
		$link = get_permalink( $post );
		// A plain address (?p=12) is not a path a rule could hold.
		return is_string( $link ) && false === strpos( $link, '?' ) ? self::normalize( $link ) : '';
	}

	/**
	 * A published page changed its address.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $after   Post now.
	 * @param mixed $before  Post before.
	 */
	public static function on_post_updated( $post_id, $after, $before ): void {
		unset( $post_id );
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || ! self::ready() || ! self::settings()['auto'] ) {
			return;
		}
		if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status ) {
			return;
		}
		if ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent ) {
			return;
		}
		self::moved( self::post_path( $before ), self::post_path( $after ) );
	}

	/**
	 * A published page goes away, or comes back.
	 *
	 * @param mixed $new_status Status now.
	 * @param mixed $old_status Status before.
	 * @param mixed $post       Post.
	 */
	public static function on_status( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || $new_status === $old_status || ! self::ready() ) {
			return;
		}
		if ( 'publish' === $old_status && 'publish' !== $new_status && self::settings()['log'] ) {
			// As it was when visitors could reach it: published, and without the mark the trash adds to its name.
			$was              = clone $post;
			$was->post_status = 'publish';
			$was->post_name   = (string) preg_replace( '/__trashed$/', '', (string) $post->post_name );
			$path             = self::post_path( $was );
			if ( '' !== $path && null === self::find( $path ) ) {
				self::log_missing( $path, true );
			}
		} elseif ( 'publish' === $new_status ) {
			self::forget_missing_url( self::post_path( $post ) );
		}
	}

	/**
	 * Remembers the address of a term just before it is saved.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function before_term( $term_id, $taxonomy ): void {
		if ( ! self::ready() || ! self::settings()['auto'] || ! is_string( $taxonomy ) || ! is_taxonomy_viewable( $taxonomy ) ) {
			return;
		}
		$link = get_term_link( (int) $term_id, $taxonomy );
		if ( is_string( $link ) && false === strpos( $link, '?' ) ) {
			self::$term_before[ (int) $term_id ] = self::normalize( $link );
		}
	}

	/**
	 * A term was saved: when its address changed, the old one leads to the new one.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function after_term( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );
		$term_id = (int) $term_id;
		if ( ! isset( self::$term_before[ $term_id ] ) || ! is_string( $taxonomy ) ) {
			return;
		}
		$old = self::$term_before[ $term_id ];
		unset( self::$term_before[ $term_id ] );
		$link = get_term_link( $term_id, $taxonomy );
		if ( is_string( $link ) && false === strpos( $link, '?' ) ) {
			self::moved( $old, self::normalize( $link ) );
		}
	}
}
