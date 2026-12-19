<?php
/**
 * Schema: what each page holds, in a table of the plugin.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Schema;

use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * One row per page that has its own choice: "none", or the schemas
 * chosen for it with their fields. A page without a row follows the
 * default of its content type. A small count, loaded with the other
 * settings, spares a public page the question while no page has a row.
 */
final class Data {

	const DB_OPTION  = 'seosonar_schema_db';
	const DB_VERSION = 1;
	const COUNT      = 'seosonar_schema_count';
	const MODES      = array( 'default', 'custom', 'none' );

	/**
	 * Name of the table.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_schema';
	}

	/**
	 * Whether the table is there.
	 */
	public static function ready(): bool {
		return (int) Store::get( self::DB_OPTION, 0 ) >= self::DB_VERSION;
	}

	/**
	 * Creates the table.
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::ready() || false !== Store::get_temp( 'seosonar_schema_failed' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			object_id bigint(20) unsigned NOT NULL,
			data longtext NOT NULL,
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (object_id)
		) {$charset};"
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a look at the schema, once.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			Store::set( self::DB_OPTION, self::DB_VERSION, true );
			self::recount();
		} else {
			Store::set_temp( 'seosonar_schema_failed', 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * How many pages have their own choice.
	 */
	public static function count(): int {
		return (int) Store::get( self::COUNT, 0 );
	}

	/**
	 * Counts the rows again.
	 */
	public static function recount(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$count = self::ready() ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) ) : 0;
		Store::set( self::COUNT, $count, true );
	}

	/**
	 * What a page holds.
	 *
	 * @param int $post_id Post ID.
	 * @return array{mode:string,items:array}
	 */
	public static function get( int $post_id ): array {
		global $wpdb;
		$none = array(
			'mode'  => 'default',
			'items' => array(),
		);
		if ( $post_id < 1 || ! self::ready() || 0 === self::count() ) {
			return $none;
		}
		$cached = wp_cache_get( 'schema:' . $post_id, 'seosonar' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, cached just below.
		$raw  = $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE object_id = %d', self::table(), $post_id ) );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$out  = is_array( $data ) ? self::sanitize( $data, (string) get_post_type( $post_id ) ) : $none;
		wp_cache_set( 'schema:' . $post_id, $out, 'seosonar' );
		return $out;
	}

	/**
	 * Saves what a page holds. "default" with nothing else removes the row.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $raw     What was posted.
	 */
	public static function save( int $post_id, $raw ): void {
		global $wpdb;
		if ( $post_id < 1 ) {
			return;
		}
		self::install();
		if ( ! self::ready() ) {
			return;
		}
		$clean = self::sanitize( $raw, (string) get_post_type( $post_id ) );
		wp_cache_delete( 'schema:' . $post_id, 'seosonar' );
		if ( 'default' === $clean['mode'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->delete( self::table(), array( 'object_id' => $post_id ), array( '%d' ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->replace(
				self::table(),
				array(
					'object_id'  => $post_id,
					'data'       => (string) wp_json_encode( $clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'updated_at' => current_time( 'mysql', true ),
				),
				array( '%d', '%s', '%s' )
			);
		}
		self::recount();
	}

	/**
	 * Forgets a page.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function forget( $post_id ): void {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( $post_id < 1 || ! self::ready() ) {
			return;
		}
		wp_cache_delete( 'schema:' . $post_id, 'seosonar' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		if ( $wpdb->delete( self::table(), array( 'object_id' => $post_id ), array( '%d' ) ) ) {
			self::recount();
		}
	}

	/**
	 * Keeps what the description of each type allows, nothing else.
	 *
	 * @param mixed  $raw       Raw choice.
	 * @param string $post_type Content type of the page.
	 * @return array{mode:string,items:array}
	 */
	public static function sanitize( $raw, string $post_type = '' ): array {
		$raw   = is_array( $raw ) ? $raw : array();
		$mode  = isset( $raw['mode'] ) && in_array( $raw['mode'], self::MODES, true ) ? $raw['mode'] : 'default';
		$items = array();
		if ( 'custom' === $mode ) {
			$offered = Types::offered( $post_type );
			foreach ( isset( $raw['items'] ) && is_array( $raw['items'] ) ? array_slice( array_values( $raw['items'] ), 0, 50 ) : array() as $item ) {
				if ( count( $items ) >= Types::MAX_ITEMS ) {
					break;
				}
				$key  = is_array( $item ) && isset( $item['type'] ) && is_string( $item['type'] ) ? $item['type'] : '';
				$type = Types::get( $key );
				if ( null === $type || ! isset( $offered[ $key ] ) ) {
					continue;
				}
				$subtype = '';
				if ( ! empty( $type['subtypes'] ) ) {
					$subtype = isset( $item['subtype'] ) && is_string( $item['subtype'] ) && isset( $type['subtypes'][ $item['subtype'] ] ) ? $item['subtype'] : (string) array_key_first( $type['subtypes'] );
				}
				$items[] = array(
					'type'    => $key,
					'subtype' => $subtype,
					'fields'  => self::fields( $type['fields'], isset( $item['fields'] ) && is_array( $item['fields'] ) ? $item['fields'] : array() ),
				);
			}
			if ( empty( $items ) ) {
				// Nothing chosen after all: the page follows its default again.
				$mode = 'default';
			}
		}
		return array(
			'mode'  => $mode,
			'items' => $items,
		);
	}

	/**
	 * Cleans the values of a list of fields. Empty values are left out.
	 *
	 * @param array $fields Description of the fields.
	 * @param array $raw    Values.
	 * @return array<string,mixed>
	 */
	public static function fields( array $fields, array $raw ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$key = isset( $field['key'] ) ? (string) $field['key'] : '';
			if ( '' === $key || ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			$value = self::value( $field, $raw[ $key ] );
			if ( '' !== $value && array() !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * One value, cleaned by its kind.
	 *
	 * @param array $field Description of the field.
	 * @param mixed $raw   Value.
	 * @return string|array Empty when it is not a value of its kind.
	 */
	public static function value( array $field, $raw ) {
		$kind = isset( $field['kind'] ) ? (string) $field['kind'] : 'text';
		$max  = isset( $field['max'] ) ? max( 1, (int) $field['max'] ) : 300;

		if ( 'list' === $kind ) {
			$rows = array();
			foreach ( is_array( $raw ) ? array_slice( array_values( $raw ), 0, Types::MAX_ROWS ) : array() as $row ) {
				$clean = self::fields( isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : array(), is_array( $row ) ? $row : array() );
				if ( ! empty( $clean ) ) {
					$rows[] = $clean;
				}
			}
			return $rows;
		}
		if ( 'lines' === $kind && is_array( $raw ) ) {
			// As stored: already a list.
			$raw = implode( "\n", array_filter( array_slice( $raw, 0, Types::MAX_ROWS ), 'is_scalar' ) );
		}
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}

		switch ( $kind ) {
			case 'textarea':
				$text = sanitize_textarea_field( $raw );
				$text = trim( (string) preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', $text ) ) );
				return mb_substr( $text, 0, isset( $field['max'] ) ? $max : 1000 );
			case 'url':
				return self::url( $raw );
			case 'email':
				$email = sanitize_email( $raw );
				return is_email( $email ) ? $email : '';
			case 'tel':
				return 1 === preg_match( '/^[0-9+().\/ \-]{3,40}$/', $raw ) ? $raw : '';
			case 'date':
				return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $raw : '';
			case 'datetime':
				return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d)$/', $raw, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $raw : '';
			case 'time':
				return 1 === preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $raw ) ? $raw : '';
			case 'number':
				$raw = str_replace( array( ' ', "\u{00A0}", ',' ), array( '', '', '.' ), $raw );
				return 1 === preg_match( '/^-?\d{1,12}(\.\d{1,6})?$/', $raw ) ? $raw : '';
			case 'duration':
				return 1 === preg_match( '/^\d{1,6}$/', $raw ) && (int) $raw > 0 ? (string) (int) $raw : '';
			case 'clock':
				return 1 === preg_match( '/^(\d{1,3}:)?[0-5]?\d:[0-5]\d$/', $raw ) ? $raw : '';
			case 'select':
				return isset( $field['options'] ) && is_array( $field['options'] ) && array_key_exists( $raw, $field['options'] ) ? $raw : '';
			case 'image':
				$id = absint( $raw );
				return $id > 0 && wp_attachment_is_image( $id ) ? (string) $id : '';
			case 'check':
				return wp_validate_boolean( $raw ) ? '1' : '';
			case 'lines':
				$lines = array();
				foreach ( array_slice( preg_split( '/\r\n|\r|\n/', $raw ), 0, Types::MAX_ROWS ) as $line ) {
					$line = ! empty( $field['url'] ) ? self::url( $line ) : Settings::clean_text( $line, $max );
					if ( '' !== $line ) {
						$lines[] = $line;
					}
				}
				return $lines;
			default:
				return Settings::clean_text( $raw, $max );
		}
	}

	/**
	 * An http(s) address, or nothing.
	 *
	 * @param string $raw Address.
	 */
	public static function url( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > 2000 || 1 !== preg_match( '~^https?://[^\s/?#]+~i', $raw ) ) {
			return '';
		}
		return esc_url_raw( $raw, array( 'http', 'https' ) );
	}
}
