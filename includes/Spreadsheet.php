<?php
/**
 * SEO titles, descriptions, keyphrases and index rules in a spreadsheet:
 * out to a CSV file, back from it.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One line per item. The columns "type" and "id" say which item a line is
 * about; "name" and "address" are there to read and are never imported. Only
 * the columns present in the file are imported: a column left out changes
 * nothing, an empty cell gives the item back to the template of its type.
 */
final class Spreadsheet {

	const COLUMNS   = array( 'type', 'id', 'name', 'address', 'seo_title', 'seo_description', 'keyphrase', 'index' );
	const EDITABLE  = array( 'seo_title', 'seo_description', 'keyphrase', 'index' );
	const MAX_BYTES = 5242880;
	const MAX_ROWS  = 50000;
	const STATUSES  = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Types that can go out: post types and taxonomies with an address.
	 *
	 * @return array<string,string> Type key => label.
	 */
	public static function types(): array {
		$out = array();
		foreach ( Settings::type_keys() as $key => $label ) {
			if ( ( 0 === strpos( $key, 'post:' ) && 'post:attachment' !== $key ) || 0 === strpos( $key, 'tax:' ) ) {
				$out[ $key ] = (string) $label;
			}
		}
		return $out;
	}

	/**
	 * Separator Excel expects for the site's language: a semicolon where the
	 * decimal mark is a comma (French, German, Spanish…), a comma elsewhere.
	 */
	public static function default_separator(): string {
		return false !== strpos( number_format_i18n( 1.5, 1 ), ',' ) ? ';' : ',';
	}

	/**
	 * A value ready for a spreadsheet cell: a value that a spreadsheet would
	 * take for a formula gets an apostrophe in front.
	 *
	 * @param string $value Value.
	 */
	public static function cell_out( string $value ): string {
		return '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}

	/**
	 * A cell read back: the apostrophe put in front of a formula sign is taken off.
	 *
	 * @param string $value Cell.
	 */
	public static function cell_in( string $value ): string {
		$value = trim( $value );
		return strlen( $value ) > 1 && "'" === $value[0] && false !== strpos( "=+-@\t\r", $value[1] ) ? substr( $value, 1 ) : $value;
	}

	/**
	 * The line of one item.
	 *
	 * @param string $type_key Type key (post:product, tax:product_cat…).
	 * @param int    $id       Item ID.
	 * @return array<string,string>
	 */
	public static function row( string $type_key, int $id ): array {
		$object_type = 0 === strpos( $type_key, 'tax:' ) ? 'term' : 'post';
		$cells       = self::cells( $object_type, $id );
		if ( 'term' === $object_type ) {
			$term    = get_term( $id );
			$name    = $term instanceof \WP_Term ? $term->name : '';
			$address = $term instanceof \WP_Term ? get_term_link( $term ) : '';
		} else {
			$name    = (string) get_the_title( $id );
			$address = get_permalink( $id );
		}
		return array_merge(
			array(
				'type'    => $type_key,
				'id'      => (string) $id,
				'name'    => html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ),
				'address' => is_string( $address ) ? Resolver::public_url( $address ) : '',
			),
			$cells
		);
	}

	/**
	 * The four cells of an item a file can change, as they are stored.
	 *
	 * @param string $object_type "post" or "term".
	 * @param int    $id          Item ID.
	 * @param bool   $fresh       Read from the table now, not from what this request remembers (1.3.5).
	 * @return array<string,string>
	 */
	private static function cells( string $object_type, int $id, bool $fresh = false ): array {
		$stored = $fresh ? Meta_Store::fresh( $object_type, $id ) : Meta_Store::get( $object_type, $id );
		$index  = '';
		if ( isset( $stored['robots']['index'] ) ) {
			$index = $stored['robots']['index'] ? 'index' : 'noindex';
		}
		return array(
			'seo_title'       => (string) $stored['title'],
			'seo_description' => (string) $stored['description'],
			'keyphrase'       => isset( $stored['extra']['keyphrase'] ) ? (string) $stored['extra']['keyphrase'] : '',
			'index'           => $index,
		);
	}

	/**
	 * IDs of the items of a type the person may edit, in batches.
	 *
	 * @param string $type_key Type key.
	 * @return \Generator<int>
	 */
	public static function ids( string $type_key ): \Generator {
		if ( 0 === strpos( $type_key, 'tax:' ) ) {
			$taxonomy = substr( $type_key, 4 );
			$terms    = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'ids',
					'orderby'    => 'term_id',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $id ) {
				if ( current_user_can( 'edit_term', (int) $id ) ) {
					yield (int) $id;
				}
			}
			return;
		}
		$post_type = substr( $type_key, 5 );
		$page      = 1;
		do {
			$batch = get_posts(
				array(
					'post_type'              => $post_type,
					'post_status'            => self::STATUSES,
					'posts_per_page'         => 500,
					'paged'                  => $page++,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'suppress_filters'       => false,
				)
			);
			foreach ( $batch as $id ) {
				if ( current_user_can( 'edit_post', (int) $id ) ) {
					yield (int) $id;
				}
			}
		} while ( count( $batch ) === 500 );
	}

	/**
	 * Writes the CSV of some types to a stream.
	 *
	 * @param resource $out       Stream.
	 * @param string[] $types     Type keys.
	 * @param string   $separator Separator.
	 * @return int Lines written, header left out.
	 */
	public static function export( $out, array $types, string $separator ): int {
		$known = self::types();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the stream the caller opened on php://output (the download itself), not a file on the disk: WP_Filesystem has no stream.
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, self::COLUMNS, $separator, '"', '' );
		$count = 0;
		foreach ( $types as $type_key ) {
			if ( ! isset( $known[ $type_key ] ) ) {
				continue;
			}
			foreach ( self::ids( $type_key ) as $id ) {
				fputcsv( $out, array_map( array( __CLASS__, 'cell_out' ), array_values( self::row( $type_key, $id ) ) ), $separator, '"', '' );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Reads a CSV text: the separator is found from the first line, the BOM
	 * is dropped, the columns are named by the first line.
	 *
	 * @param string $text Content of the file.
	 * @return array{columns:string[],rows:array<int,array<string,string>>,error:string}
	 */
	public static function parse( string $text ): array {
		$fail = static function ( string $message ): array {
			return array(
				'columns' => array(),
				'rows'    => array(),
				'error'   => $message,
			);
		};
		if ( strlen( $text ) > self::MAX_BYTES ) {
			return $fail( __( 'The file is too big: 5 MB at most.', 'seosonar' ) );
		}
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}
		if ( ! preg_match( '//u', $text ) ) {
			// Saved by an old Excel in Windows-1252: read as such.
			$text = function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' ) : '';
		}
		$first = strtok( $text, "\n" );
		$first = is_string( $first ) ? $first : '';
		$seps  = array(
			';'  => substr_count( $first, ';' ),
			','  => substr_count( $first, ',' ),
			"\t" => substr_count( $first, "\t" ),
		);
		arsort( $seps );
		$separator = (string) array_key_first( $seps );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a stream in memory, to read the uploaded text as CSV: no file is opened or written on the disk.
		$stream = fopen( 'php://temp', 'r+' );
		if ( false === $stream ) {
			return $fail( __( 'The file could not be read.', 'seosonar' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the stream in memory opened above, not a file.
		fwrite( $stream, $text );
		rewind( $stream );
		$header = fgetcsv( $stream, 0, $separator, '"', '' );
		if ( ! is_array( $header ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the stream in memory opened above, not a file.
			fclose( $stream );
			return $fail( __( 'The file is empty.', 'seosonar' ) );
		}
		$columns = array();
		foreach ( $header as $index => $name ) {
			$columns[ $index ] = strtolower( trim( (string) $name ) );
		}
		if ( ! in_array( 'type', $columns, true ) || ! in_array( 'id', $columns, true ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the stream in memory opened above, not a file.
			fclose( $stream );
			return $fail( __( 'The first line must name the columns, with at least "type" and "id", as in a file exported here.', 'seosonar' ) );
		}
		$rows = array();
		$line = 1;
		while ( false !== ( $cells = fgetcsv( $stream, 0, $separator, '"', '' ) ) ) {
			++$line;
			if ( ! is_array( $cells ) || array( null ) === $cells ) {
				continue;
			}
			$row = array();
			foreach ( $columns as $index => $name ) {
				if ( in_array( $name, self::COLUMNS, true ) ) {
					$row[ $name ] = self::cell_in( isset( $cells[ $index ] ) ? (string) $cells[ $index ] : '' );
				}
			}
			$rows[ $line ] = $row;
			if ( count( $rows ) > self::MAX_ROWS ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the stream in memory opened above, not a file.
				fclose( $stream );
				/* translators: %s: number of lines. */
				return $fail( sprintf( __( 'The file has too many lines: %s at most.', 'seosonar' ), number_format_i18n( self::MAX_ROWS ) ) );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the stream in memory opened above, not a file.
		fclose( $stream );
		return array(
			'columns' => array_values( array_intersect( $columns, self::EDITABLE ) ),
			'rows'    => $rows,
			'error'   => '',
		);
	}

	/**
	 * Works out what a parsed file would change, without writing anything.
	 *
	 * @param array $parsed Result of parse().
	 * @return array{changes:array,unchanged:int,errors:array<int,array{line:int,message:string}>,columns:string[]}
	 */
	public static function plan( array $parsed ): array {
		$known   = self::types();
		$changes = array();
		$errors  = array();
		$seen    = array();
		$same    = 0;
		foreach ( $parsed['rows'] as $line => $row ) {
			$type_key = isset( $row['type'] ) ? $row['type'] : '';
			$id       = isset( $row['id'] ) && ctype_digit( $row['id'] ) ? (int) $row['id'] : 0;
			if ( ! isset( $known[ $type_key ] ) || $id < 1 || ! self::exists( $type_key, $id ) ) {
				$errors[] = array(
					'line'    => (int) $line,
					'message' => __( 'No such item: check the type and the ID.', 'seosonar' ),
				);
				continue;
			}
			$object_type = 0 === strpos( $type_key, 'tax:' ) ? 'term' : 'post';
			if ( ! current_user_can( 'term' === $object_type ? 'edit_term' : 'edit_post', $id ) ) {
				$errors[] = array(
					'line'    => (int) $line,
					'message' => __( 'You may not edit this item.', 'seosonar' ),
				);
				continue;
			}
			if ( isset( $seen[ $object_type . $id ] ) ) {
				$errors[] = array(
					'line'    => (int) $line,
					/* translators: %d: line number. */
					'message' => sprintf( __( 'Already on line %d: this line is left out.', 'seosonar' ), $seen[ $object_type . $id ] ),
				);
				continue;
			}
			$seen[ $object_type . $id ] = (int) $line;

			$now  = self::row( $type_key, $id );
			$diff = array();
			foreach ( $parsed['columns'] as $column ) {
				$new = isset( $row[ $column ] ) ? $row[ $column ] : '';
				if ( 'index' === $column ) {
					$new = strtolower( $new );
					if ( ! in_array( $new, array( '', 'index', 'noindex' ), true ) ) {
						$errors[] = array(
							'line'    => (int) $line,
							'message' => __( 'The index column takes "index", "noindex" or nothing: that cell is left out.', 'seosonar' ),
						);
						continue;
					}
				} elseif ( 'keyphrase' === $column ) {
					$clean = Meta_Store::sanitize_extra( array( 'keyphrase' => $new ) );
					$new   = isset( $clean['keyphrase'] ) ? (string) $clean['keyphrase'] : '';
				} else {
					$new = Settings::clean_text( $new, 'seo_title' === $column ? 300 : 1000 );
				}
				if ( $new !== $now[ $column ] ) {
					$diff[ $column ] = array( $now[ $column ], $new );
				}
			}
			if ( array() === $diff ) {
				++$same;
				continue;
			}
			$changes[] = array(
				'type' => $type_key,
				'id'   => $id,
				'name' => $now['name'],
				'diff' => $diff,
			);
		}
		return array(
			'changes'   => $changes,
			'unchanged' => $same,
			'errors'    => $errors,
			'columns'   => $parsed['columns'],
		);
	}

	/**
	 * Whether an item of that type exists.
	 *
	 * @param string $type_key Type key.
	 * @param int    $id       ID.
	 */
	public static function exists( string $type_key, int $id ): bool {
		if ( 0 === strpos( $type_key, 'tax:' ) ) {
			$term = get_term( $id );
			return $term instanceof \WP_Term && substr( $type_key, 4 ) === $term->taxonomy;
		}
		$post = get_post( $id );
		return $post instanceof \WP_Post && substr( $type_key, 5 ) === $post->post_type && in_array( $post->post_status, self::STATUSES, true );
	}

	/**
	 * Writes one planned change. The rights are checked again: the file was
	 * read a moment ago, the item may have changed hands since.
	 *
	 * @param array $change One entry of plan()['changes'].
	 */
	public static function apply( array $change ): bool {
		return 'written' === self::write( $change );
	}

	/**
	 * Writes one planned change, and says what became of it.
	 *
	 * The line is written only if each cell it changes still holds what the
	 * check screen showed as "Now" (1.3.5). The person confirmed a change
	 * from that value: if someone else has changed the cell since, the line
	 * is left out, theirs is not written over, and the file has to be sent
	 * again to see what it would do now. The cells are read from the table
	 * at this moment, not from what the request remembers.
	 *
	 * @param array $change One entry of plan()['changes'].
	 * @return string "written", "changed" (left out: the item is no longer as checked) or "refused" (no such item, no right, nothing to write).
	 */
	public static function write( array $change ): string {
		$type_key    = isset( $change['type'] ) ? (string) $change['type'] : '';
		$id          = isset( $change['id'] ) ? (int) $change['id'] : 0;
		$object_type = 0 === strpos( $type_key, 'tax:' ) ? 'term' : 'post';
		if ( ! isset( self::types()[ $type_key ] ) || ! self::exists( $type_key, $id ) || ! current_user_can( 'term' === $object_type ? 'edit_term' : 'edit_post', $id ) || ! isset( $change['diff'] ) || ! is_array( $change['diff'] ) ) {
			return 'refused';
		}
		$now = self::cells( $object_type, $id, true );
		foreach ( $change['diff'] as $column => $pair ) {
			if ( ! is_string( $column ) || ! isset( $now[ $column ] ) || ! is_array( $pair ) || ! isset( $pair[0], $pair[1] ) || ! is_string( $pair[0] ) || ! is_string( $pair[1] ) ) {
				return 'refused';
			}
			if ( $now[ $column ] !== $pair[0] ) {
				return 'changed';
			}
		}
		$stored = Meta_Store::get( $object_type, $id );
		$raw    = array();
		foreach ( $change['diff'] as $column => $pair ) {
			$new = is_array( $pair ) && isset( $pair[1] ) && is_string( $pair[1] ) ? $pair[1] : '';
			if ( 'seo_title' === $column ) {
				$raw['title'] = $new;
			} elseif ( 'seo_description' === $column ) {
				$raw['description'] = $new;
			} elseif ( 'keyphrase' === $column ) {
				$extra              = isset( $raw['extra'] ) ? $raw['extra'] : $stored['extra'];
				$extra['keyphrase'] = $new;
				$raw['extra']       = $extra;
			} elseif ( 'index' === $column ) {
				// Only the index rule changes: the other robots rules of the item stay.
				$robots = $stored['robots'];
				unset( $robots['index'] );
				if ( '' !== $new ) {
					$robots['index'] = 'index' === $new;
				}
				$raw['robots'] = $robots;
			}
		}
		if ( array() === $raw ) {
			return 'refused';
		}
		Meta_Store::save( $object_type, $id, $raw );
		return 'written';
	}
}
