<?php
/**
 * Per-item SEO values.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes one row per object in the plugin's own table.
 */
final class Meta_Store {

	const GROUP        = 'seosonar';
	const OBJECT_TYPES = array( 'post', 'term', 'user' );

	/**
	 * The extra value that says "the title of this page is shown without
	 * the name of the site". Kept as "1"; absent otherwise.
	 */
	const NO_SITE_NAME = 'no_site_name';

	/** The switch "key page of the site" (cornerstone) of a post, kept with its other values: "1" when on. */
	const CORNERSTONE = 'cornerstone';

	/**
	 * Registers clean-up hooks.
	 */
	public static function hooks(): void {
		add_action( 'delete_post', array( __CLASS__, 'on_delete_post' ), 10, 2 );
		add_action( 'delete_term', array( __CLASS__, 'on_delete_term' ), 10, 1 );
		add_action( 'deleted_user', array( __CLASS__, 'on_delete_user' ), 10, 1 );
	}

	/**
	 * An empty row.
	 */
	public static function empty_row(): array {
		return array(
			'title'       => '',
			'description' => '',
			'canonical'   => '',
			'robots'      => array(),
			'extra'       => array(),
		);
	}

	/**
	 * The stored values of an object as the table holds them at this moment:
	 * what this request remembers of them is let go first (1.3.5). For a
	 * check made just before a write, in a request that runs long enough
	 * for someone else to have changed the object.
	 *
	 * @param string $object_type "post" or "term".
	 * @param int    $object_id   Object ID.
	 * @return array
	 */
	public static function fresh( string $object_type, int $object_id ): array {
		if ( $object_id > 0 && in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			wp_cache_delete( $object_type . ':' . $object_id, self::GROUP );
		}
		return self::get( $object_type, $object_id );
	}

	/**
	 * Stored values of one object. One query, then cached.
	 *
	 * @param string $object_type post, term or user.
	 * @param int    $object_id   Object ID.
	 */
	public static function get( string $object_type, int $object_id ): array {
		global $wpdb;

		if ( $object_id < 1 || ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			return self::empty_row();
		}

		$key    = $object_type . ':' . $object_id;
		$cached = wp_cache_get( $key, self::GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, cached just below.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT title, description, canonical, robots, extra FROM %i WHERE object_type = %s AND object_id = %d',
				Installer::table(),
				$object_type,
				$object_id
			),
			ARRAY_A
		);

		$out = self::empty_row();
		if ( is_array( $row ) ) {
			$out['title']       = (string) $row['title'];
			$out['description'] = (string) $row['description'];
			$out['canonical']   = (string) $row['canonical'];
			$out['robots']      = self::decode_robots( (string) $row['robots'] );
			$extra              = json_decode( (string) $row['extra'], true );
			$out['extra']       = is_array( $extra ) ? $extra : array();
		}

		wp_cache_set( $key, $out, self::GROUP );
		return $out;
	}

	/**
	 * Other objects that hold exactly this text under an extra key.
	 * Used to tell when two pages aim at the same keyphrase.
	 *
	 * @param string $key         Extra key.
	 * @param string $value       Text looked for, as it is stored.
	 * @param string $object_type Type of the object asking, left out.
	 * @param int    $object_id   ID of the object asking, left out.
	 * @param int    $limit       Most objects returned.
	 * @return array<int,array{object_type:string,object_id:int}>
	 */
	public static function others_with_extra( string $key, string $value, string $object_type, int $object_id, int $limit = 5 ): array {
		global $wpdb;

		$key   = sanitize_key( $key );
		$value = trim( $value );
		if ( '' === $key || '' === $value ) {
			return array();
		}
		$limit = max( 1, min( 20, $limit ) );

		// The value as the table holds it, inside the JSON of the row.
		$fragment = substr( (string) wp_json_encode( array( $key => $value ) ), 1, -1 );
		if ( '' === $fragment ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; asked once per preview, the answer changes with every save.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT object_type, object_id, extra FROM %i WHERE extra LIKE %s AND NOT ( object_type = %s AND object_id = %d ) ORDER BY object_type, object_id LIMIT %d',
				Installer::table(),
				'%' . $wpdb->esc_like( $fragment ) . '%',
				$object_type,
				$object_id,
				$limit * 3
			),
			ARRAY_A
		);

		$lower = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
		$out   = array();
		foreach ( (array) $rows as $row ) {
			// LIKE only narrows the search: the decoded value decides.
			$extra = json_decode( (string) $row['extra'], true );
			if ( ! is_array( $extra ) || ! isset( $extra[ $key ] ) || ! is_string( $extra[ $key ] ) ) {
				continue;
			}
			if ( $lower( trim( $extra[ $key ] ) ) !== $lower( $value ) ) {
				continue;
			}
			if ( ! in_array( (string) $row['object_type'], self::OBJECT_TYPES, true ) ) {
				continue;
			}
			$out[] = array(
				'object_type' => (string) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Sanitises and saves the values of one object.
	 * A row with nothing in it is deleted, so the table only holds overrides.
	 *
	 * @param string $object_type post, term or user.
	 * @param int    $object_id   Object ID.
	 * @param array  $raw         Unslashed input. Missing keys keep their value.
	 * @return array The stored row.
	 */
	public static function save( string $object_type, int $object_id, array $raw ): array {
		global $wpdb;

		if ( $object_id < 1 || ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			return self::empty_row();
		}

		$row = array_merge( self::get( $object_type, $object_id ), self::sanitize( $raw ) );

		$is_empty = '' === $row['title'] && '' === $row['description'] && '' === $row['canonical']
			&& empty( $row['robots'] ) && empty( $row['extra'] );

		if ( $is_empty ) {
			self::delete( $object_type, $object_id );
			return self::empty_row();
		}

		$table = Installer::table();
		$data  = array(
			'title'       => $row['title'],
			'description' => $row['description'],
			'canonical'   => $row['canonical'],
			'robots'      => self::encode_robots( $row['robots'] ),
			'extra'       => empty( $row['extra'] ) ? '' : wp_json_encode( $row['extra'] ),
			'updated_at'  => current_time( 'mysql', true ),
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom table; cache invalidated below.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE object_type = %s AND object_id = %d',
				$table,
				$object_type,
				$object_id
			)
		);

		if ( $existing ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $existing ), '%s', '%d' );
		} else {
			$data['object_type'] = $object_type;
			$data['object_id']   = $object_id;
			$wpdb->insert( $table, $data, array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		wp_cache_delete( $object_type . ':' . $object_id, self::GROUP );
		self::touch();

		/**
		 * Fires when the SEO fields of an item were saved or removed.
		 *
		 * @param string $object_type post, term or user.
		 * @param int    $object_id   Object ID.
		 */
		do_action( 'seosonar_meta_changed', $object_type, $object_id );

		return $row;
	}

	/**
	 * Deletes the row of one object.
	 *
	 * @param string $object_type post, term or user.
	 * @param int    $object_id   Object ID.
	 */
	public static function delete( string $object_type, int $object_id ): void {
		global $wpdb;

		if ( $object_id < 1 || ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; cache invalidated below.
		$wpdb->delete(
			Installer::table(),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);

		wp_cache_delete( $object_type . ':' . $object_id, self::GROUP );
		self::touch();

		/**
		 * Fires when the SEO fields of an item were saved or removed.
		 *
		 * @param string $object_type post, term or user.
		 * @param int    $object_id   Object ID.
		 */
		do_action( 'seosonar_meta_changed', $object_type, $object_id );
	}

	/**
	 * Sanitises the editable fields. Only keys present in $raw are returned.
	 *
	 * @param array $raw Unslashed input.
	 */
	public static function sanitize( array $raw ): array {
		$out = array();

		if ( array_key_exists( 'title', $raw ) ) {
			$out['title'] = Settings::clean_text( $raw['title'], 300 );
		}
		if ( array_key_exists( 'description', $raw ) ) {
			$out['description'] = Settings::clean_text( $raw['description'], 1000 );
		}
		if ( array_key_exists( 'canonical', $raw ) ) {
			$out['canonical'] = self::sanitize_url( $raw['canonical'] );
		}
		if ( array_key_exists( 'robots', $raw ) ) {
			$out['robots'] = Settings::sanitize_robots( $raw['robots'] );
		}
		if ( array_key_exists( 'extra', $raw ) ) {
			$out['extra'] = self::sanitize_extra( $raw['extra'] );
		}

		return $out;
	}

	/**
	 * The small plain-text values kept beside the main fields, and the
	 * longest each may be.
	 *
	 * @return array<string,int> Key => maximum length.
	 */
	public static function extra_keys(): array {
		$keys = array(
			'keyphrase'          => 120,
			'breadcrumb_title'   => 120,
			'social_title'       => 300,
			'social_description' => 500,
			'social_image'       => 12,
			// The manufacturer code of a product. Known here, not added by the
			// WooCommerce module, so that no save can ever drop it.
			'mpn'                => 70,
			// The templates a category gives to its own pages (see Item_Templates).
			Item_Templates::TITLE       => 300,
			Item_Templates::DESCRIPTION => 500,
			// A switch, not a text: "1" or nothing (see sanitize_extra()).
			self::NO_SITE_NAME          => 1,
			self::CORNERSTONE           => 1,
		);

		// The related keyphrases, beside the focus one.
		foreach ( self::related_keys() as $related ) {
			$keys[ $related ] = 120;
		}

		/**
		 * Filters the extra values an item may carry. A module adds a key and
		 * the maximum length of its value; values are stored as plain text.
		 *
		 * @param array<string,int> $keys Key => maximum length.
		 */
		$filtered = apply_filters( 'seosonar_extra_keys', $keys );
		return is_array( $filtered ) ? $filtered : $keys;
	}

	/**
	 * Related keyphrases a page may have beside its focus one, unless a
	 * filter says otherwise: ten keyphrases in all.
	 */
	const RELATED_DEFAULT = 9;

	/**
	 * Most related keyphrases a filter may ask for.
	 */
	const RELATED_MAX = 19;

	/**
	 * The keys of the related keyphrases, in their order: keyphrase_2,
	 * keyphrase_3 and so on.
	 *
	 * @return string[]
	 */
	public static function related_keys(): array {
		/**
		 * Filters how many related keyphrases a page may have beside its
		 * focus keyphrase: nine by default, nineteen at most.
		 *
		 * @param int $count Number of related keyphrases.
		 */
		$count = (int) apply_filters( 'seosonar_related_keyphrases', self::RELATED_DEFAULT );
		$count = max( 1, min( self::RELATED_MAX, $count ) );
		$keys  = array();
		for ( $i = 2; $i <= $count + 1; $i++ ) {
			$keys[] = 'keyphrase_' . $i;
		}
		return $keys;
	}


	/**
	 * Keeps the known extra values, as short plain text. Empty ones are dropped.
	 *
	 * @param mixed $raw Raw values.
	 */
	public static function sanitize_extra( $raw ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( self::extra_keys() as $key => $max ) {
			if ( ! is_string( $key ) || ! isset( $raw[ $key ] ) || ! is_scalar( $raw[ $key ] ) ) {
				continue;
			}
			if ( in_array( $key, array( self::NO_SITE_NAME, self::CORNERSTONE ), true ) && '1' !== trim( (string) $raw[ $key ] ) ) {
				// A switch, not a text: "1" and nothing else turns it on; off, it is not stored at all.
				continue;
			}
			$value = Settings::clean_text( $raw[ $key ], max( 1, min( 500, (int) $max ) ) );
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Whether a row says that the title of its page is shown without the
	 * name of the site.
	 *
	 * @param mixed $row Stored row, or values not saved yet.
	 */
	public static function no_site_name( $row ): bool {
		return is_array( $row ) && isset( $row['extra'] ) && is_array( $row['extra'] )
			&& isset( $row['extra'][ self::NO_SITE_NAME ] ) && is_scalar( $row['extra'][ self::NO_SITE_NAME ] )
			&& '1' === (string) $row['extra'][ self::NO_SITE_NAME ];
	}

	/**
	 * Whether a row of stored values marks its page as a key page of the
	 * site.
	 *
	 * @param mixed $row Row, as get() returns it.
	 */
	public static function cornerstone( $row ): bool {
		return is_array( $row ) && isset( $row['extra'] ) && is_array( $row['extra'] )
			&& isset( $row['extra'][ self::CORNERSTONE ] ) && is_scalar( $row['extra'][ self::CORNERSTONE ] )
			&& '1' === (string) $row['extra'][ self::CORNERSTONE ];
	}

	/**
	 * Absolute http(s) URL, or a site-relative path made absolute.
	 *
	 * @param mixed $raw Raw value.
	 */
	public static function sanitize_url( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$raw = trim( (string) $raw );
		if ( '' === $raw || strlen( $raw ) > 2083 ) {
			return '';
		}
		if ( '/' === $raw[0] && ( ! isset( $raw[1] ) || '/' !== $raw[1] ) ) {
			$raw = home_url( $raw );
		}
		$url   = esc_url_raw( $raw, array( 'http', 'https' ) );
		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Map to token string: "noindex,follow,noarchive".
	 *
	 * @param array $map Robots map.
	 */
	public static function encode_robots( array $map ): string {
		$tokens = array();
		if ( isset( $map['index'] ) ) {
			$tokens[] = $map['index'] ? 'index' : 'noindex';
		}
		if ( isset( $map['follow'] ) ) {
			$tokens[] = $map['follow'] ? 'follow' : 'nofollow';
		}
		foreach ( array( 'noarchive', 'nosnippet', 'noimageindex' ) as $flag ) {
			if ( ! empty( $map[ $flag ] ) ) {
				$tokens[] = $flag;
			}
		}
		return implode( ',', $tokens );
	}

	/**
	 * Token string to map.
	 *
	 * @param string $value Stored value.
	 */
	public static function decode_robots( string $value ): array {
		$map = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $value ) ) ) as $token ) {
			switch ( $token ) {
				case 'index':
					$map['index'] = true;
					break;
				case 'noindex':
					$map['index'] = false;
					break;
				case 'follow':
					$map['follow'] = true;
					break;
				case 'nofollow':
					$map['follow'] = false;
					break;
				case 'noarchive':
				case 'nosnippet':
				case 'noimageindex':
					$map[ $token ] = true;
					break;
			}
		}
		return $map;
	}

	/**
	 * Marks every cached response as stale.
	 */
	public static function touch(): void {
		wp_cache_set( 'last_changed', microtime(), self::GROUP );
	}

	/**
	 * Salt that changes whenever SEO data, posts or terms change.
	 */
	public static function last_changed(): string {
		$own = wp_cache_get( 'last_changed', self::GROUP );
		if ( ! $own ) {
			$own = microtime();
			wp_cache_set( 'last_changed', $own, self::GROUP );
		}
		return md5( $own . wp_cache_get_last_changed( 'posts' ) . wp_cache_get_last_changed( 'terms' ) );
	}

	/**
	 * Removes the row of a deleted post.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object.
	 */
	public static function on_delete_post( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && 'revision' === $post->post_type ) {
			return;
		}
		self::delete( 'post', (int) $post_id );
	}

	/**
	 * Removes the row of a deleted term.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function on_delete_term( $term_id ): void {
		self::delete( 'term', (int) $term_id );
	}

	/**
	 * Removes the row of a deleted user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function on_delete_user( $user_id ): void {
		self::delete( 'user', (int) $user_id );
	}
}
