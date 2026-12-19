<?php
/**
 * Settings storage and sanitising.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * One small row of the plugin's own storage holds every core setting; it
 * is read with the first thing asked of the storage, in the same query.
 */
final class Settings {

	const OPTION = 'seosonar_settings';

	/**
	 * Title separators offered in the UI.
	 */
	const SEPARATORS = array( '|', '-', '–', '—', '·', '•', '/', '»', '›' );

	/**
	 * Robots flags. "index" and "follow" are tri-state (true, false, inherit),
	 * the others are restrictions that are either on or inherited.
	 */
	const ROBOTS_FLAGS = array( 'index', 'follow', 'noarchive', 'nosnippet', 'noimageindex' );

	const POSITIONS = array( 'before', 'after', 'none' );

	/**
	 * Per-site cache of the merged settings.
	 *
	 * @var array<int,array>
	 */
	private static $cache = array();

	/**
	 * Default values.
	 */
	public static function defaults(): array {
		return array(
			'render_enabled'           => true,
			'separator'                => '|',
			'site_name'                => '',
			'site_name_position'       => 'after',
			'max_title_length'         => 70,
			'max_description_length'   => 155,
			'truncate_title'           => false,
			'truncate_description'     => true,
			'always_include_canonical' => false,
			'lowercase_canonical'      => false,
			'allowed_url_params'       => array(),
			'remove_generator'         => false,
			'headers_enabled'          => true,
			'inspector_enabled'        => false,
			'admin_bar_enabled'        => true,
			'sitemaps'                 => self::sitemap_defaults(),
			'social'                   => Social::defaults(),
			'identity'                 => Identity::defaults(),
			'external_links'           => External_Links::defaults(),
			'delete_data_on_uninstall' => false,
			'global'                   => array(
				'title'       => '%title%',
				'description' => '%excerpt%',
				'robots'      => array(),
			),
			'types'                    => array(),
			'modules'                  => array(),
		);
	}

	/**
	 * Default sitemap settings.
	 */
	public static function sitemap_defaults(): array {
		return array(
			'enabled'        => true,
			'images'         => true,
			'page_size'      => 500,
			'template_date'  => '',
			'excluded_types' => array(),
			'extra_urls'     => array(),
			'extra_sitemaps' => array(),
			// The videos found in the pages (1.3.0): a sitemap of their own, and their structured data.
			'video'          => true,
			'video_remote'   => true,
			// The articles of the last two days, for Google News (1.3.0). Off unless the site is a news site.
			'news'           => false,
			'news_name'      => '',
			'news_types'     => array( 'post' ),
			'news_terms'     => array(),
		);
	}

	/**
	 * Boolean setting keys.
	 */
	private static function bool_keys(): array {
		return array(
			'render_enabled',
			'truncate_title',
			'truncate_description',
			'always_include_canonical',
			'lowercase_canonical',
			'remove_generator',
			'headers_enabled',
			'inspector_enabled',
			'admin_bar_enabled',
			'delete_data_on_uninstall',
		);
	}

	/**
	 * All settings, merged over the defaults.
	 */
	public static function all(): array {
		$blog_id = get_current_blog_id();
		if ( isset( self::$cache[ $blog_id ] ) ) {
			return self::$cache[ $blog_id ];
		}

		$defaults = self::defaults();
		$stored   = \SEOsonar\Store::get( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$settings = array_merge( $defaults, array_intersect_key( $stored, $defaults ) );

		$settings['global'] = array_merge(
			$defaults['global'],
			is_array( $settings['global'] ) ? array_intersect_key( $settings['global'], $defaults['global'] ) : array()
		);
		if ( ! is_array( $settings['global']['robots'] ) ) {
			$settings['global']['robots'] = array();
		}
		$settings['social'] = array_merge(
			$defaults['social'],
			is_array( $settings['social'] ) ? array_intersect_key( $settings['social'], $defaults['social'] ) : array()
		);
		$settings['identity'] = array_merge(
			$defaults['identity'],
			is_array( $settings['identity'] ) ? array_intersect_key( $settings['identity'], $defaults['identity'] ) : array()
		);
		if ( ! is_array( $settings['types'] ) ) {
			$settings['types'] = array();
		}
		if ( ! is_array( $settings['allowed_url_params'] ) ) {
			$settings['allowed_url_params'] = array();
		}
		if ( ! is_array( $settings['modules'] ) ) {
			$settings['modules'] = array();
		}
		$settings['sitemaps'] = array_merge(
			self::sitemap_defaults(),
			is_array( $settings['sitemaps'] ) ? array_intersect_key( $settings['sitemaps'], self::sitemap_defaults() ) : array()
		);
		foreach ( array( 'excluded_types', 'extra_urls', 'extra_sitemaps', 'news_types', 'news_terms' ) as $list ) {
			if ( ! is_array( $settings['sitemaps'][ $list ] ) ) {
				$settings['sitemaps'][ $list ] = array();
			}
		}

		self::$cache[ $blog_id ] = $settings;
		return $settings;
	}

	/**
	 * One setting.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Returned when the key does not exist.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Whether a save of this request was refused by the database.
	 *
	 * @var bool
	 */
	private static $failed = false;

	/**
	 * Whether a save was refused by the database since this was last asked.
	 * A screen asks before it says "saved": a switch the person believes is
	 * off (a public route, a rule that keeps pages out of search engines)
	 * must not stay on unsaid.
	 */
	public static function failed(): bool {
		$failed       = self::$failed;
		self::$failed = false;
		return $failed;
	}

	/**
	 * Notes that something saved with the settings was refused by the
	 * database (the roles, a card another part adds to a screen).
	 */
	public static function mark_failed(): void {
		self::$failed = true;
	}

	/**
	 * Sanitises and saves. Keys missing from $raw keep their current value,
	 * so the same method serves the settings form and partial REST updates.
	 *
	 * @param array $raw Unslashed input.
	 * @return array The saved settings.
	 */
	public static function update( array $raw ): array {
		// The settings are read again now, and sanitize() builds on that reading: a screen sends its own fields
		// only, and the fields it did not send keep the values of this moment, not those of when the request began.
		\SEOsonar\Store::refresh( self::OPTION );
		self::flush();
		$read  = \SEOsonar\Store::get( self::OPTION, null );
		$clean = self::sanitize( $raw );
		// A save the database refused is said to the person, never passed off as done (1.3.2): see failed().
		// So is a save made on settings another request has changed since they were read (1.3.3): written, it
		// would put back the older value of every field that other request changed (a switch someone just turned off).
		if ( ! \SEOsonar\Store::swap( self::OPTION, $read, $clean, true ) ) {
			self::$failed = true;
		}
		self::flush();
		Meta_Store::touch();

		/**
		 * Fires after the settings were saved.
		 */
		do_action( 'seosonar_settings_updated' );

		return self::all();
	}

	/**
	 * Clears the in-memory cache.
	 */
	public static function flush(): void {
		self::$cache = array();
	}

	/**
	 * Reads the settings again from the table: what this request remembers
	 * of them is let go first (1.3.5). For a decision that must stand on the
	 * settings as they are stored at this moment, in a request that runs
	 * long enough for someone else to have changed them.
	 */
	public static function reload(): array {
		\SEOsonar\Store::refresh( self::OPTION );
		self::flush();
		return self::all();
	}

	/**
	 * Sanitises raw input against the current settings.
	 *
	 * @param array $raw Unslashed input.
	 */
	public static function sanitize( array $raw ): array {
		$out = self::all();

		foreach ( self::bool_keys() as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$out[ $key ] = wp_validate_boolean( $raw[ $key ] );
			}
		}

		if ( isset( $raw['separator'] ) && in_array( $raw['separator'], self::SEPARATORS, true ) ) {
			$out['separator'] = $raw['separator'];
		}

		if ( array_key_exists( 'site_name', $raw ) ) {
			$out['site_name'] = self::clean_text( $raw['site_name'], 100 );
		}

		if ( isset( $raw['site_name_position'] ) && in_array( $raw['site_name_position'], self::POSITIONS, true ) ) {
			$out['site_name_position'] = $raw['site_name_position'];
		}

		if ( isset( $raw['max_title_length'] ) && is_scalar( $raw['max_title_length'] ) ) {
			$out['max_title_length'] = min( 120, max( 30, absint( $raw['max_title_length'] ) ) );
		}

		if ( isset( $raw['max_description_length'] ) && is_scalar( $raw['max_description_length'] ) ) {
			$out['max_description_length'] = min( 320, max( 50, absint( $raw['max_description_length'] ) ) );
		}

		if ( array_key_exists( 'external_links', $raw ) ) {
			$out['external_links'] = External_Links::sanitize( $raw['external_links'] );
		}

		if ( array_key_exists( 'allowed_url_params', $raw ) ) {
			$out['allowed_url_params'] = self::sanitize_params( $raw['allowed_url_params'] );
		}

		// Modules first: the sitemap addresses below are checked against the
		// public address a module may be saving in this same request.
		if ( isset( $raw['modules'] ) && is_array( $raw['modules'] ) ) {
			/**
			 * Lets each module sanitise its own settings. A module reads its
			 * part of $raw and returns the full, cleaned modules array. Input
			 * no module claims is never stored.
			 *
			 * @param array $modules Stored module settings.
			 * @param array $raw     Raw module settings from the request.
			 */
			$modules        = apply_filters( 'seosonar_sanitize_modules', $out['modules'], $raw['modules'] );
			$out['modules'] = self::scalar_tree( $modules );
		}

		if ( isset( $raw['sitemaps'] ) && is_array( $raw['sitemaps'] ) ) {
			$out['sitemaps'] = self::sanitize_sitemaps( $out['sitemaps'], $raw['sitemaps'], self::public_origin( $out['modules'] ) );
		}

		if ( array_key_exists( 'social', $raw ) ) {
			$out['social'] = Social::sanitize( is_array( $out['social'] ) ? $out['social'] : array(), $raw['social'] );
		}

		if ( array_key_exists( 'identity', $raw ) ) {
			$out['identity'] = Identity::sanitize( isset( $out['identity'] ) && is_array( $out['identity'] ) ? $out['identity'] : array(), $raw['identity'] );
		}

		if ( isset( $raw['global'] ) && is_array( $raw['global'] ) ) {
			if ( array_key_exists( 'title', $raw['global'] ) ) {
				$title                  = self::clean_text( $raw['global']['title'], 300 );
				$out['global']['title'] = '' !== $title ? $title : '%title%';
			}
			if ( array_key_exists( 'description', $raw['global'] ) ) {
				$out['global']['description'] = self::clean_text( $raw['global']['description'], 500 );
			}
			if ( array_key_exists( 'robots', $raw['global'] ) ) {
				$out['global']['robots'] = self::merge_robots( $out['global']['robots'], $raw['global']['robots'] );
			}
		}

		if ( isset( $raw['types'] ) && is_array( $raw['types'] ) ) {
			$known = self::type_keys();
			foreach ( $raw['types'] as $type_key => $fields ) {
				if ( ! is_string( $type_key ) || ! isset( $known[ $type_key ] ) || ! is_array( $fields ) ) {
					continue;
				}
				$current = isset( $out['types'][ $type_key ] ) && is_array( $out['types'][ $type_key ] ) ? $out['types'][ $type_key ] : array();

				if ( array_key_exists( 'title', $fields ) ) {
					$current['title'] = self::clean_text( $fields['title'], 300 );
				}
				if ( array_key_exists( 'description', $fields ) ) {
					$current['description'] = self::clean_text( $fields['description'], 500 );
				}
				if ( array_key_exists( 'site_name_position', $fields ) ) {
					$current['site_name_position'] = in_array( $fields['site_name_position'], self::POSITIONS, true ) ? $fields['site_name_position'] : '';
				}
				if ( array_key_exists( 'robots', $fields ) ) {
					$current['robots'] = self::merge_robots( isset( $current['robots'] ) && is_array( $current['robots'] ) ? $current['robots'] : array(), $fields['robots'] );
				}

				// Keep the option small: drop empty fields and empty types.
				$current = array_filter(
					$current,
					static function ( $value ) {
						return array() !== $value && '' !== $value;
					}
				);
				if ( empty( $current ) ) {
					unset( $out['types'][ $type_key ] );
				} else {
					$out['types'][ $type_key ] = $current;
				}
			}
		}

		// Types that no longer exist are harmless, but never store unknown keys.
		$out = array_intersect_key( $out, self::defaults() );

		return $out;
	}

	/**
	 * Settings of one module, merged over its defaults.
	 *
	 * @param string $module   Module ID.
	 * @param array  $defaults Module defaults.
	 */
	public static function module( string $module, array $defaults = array() ): array {
		$all    = self::all();
		$stored = isset( $all['modules'][ $module ] ) && is_array( $all['modules'][ $module ] ) ? $all['modules'][ $module ] : array();
		return array_merge( $defaults, array_intersect_key( $stored, $defaults ) );
	}

	/**
	 * Public address of the site when it is not the WordPress address, as
	 * scheme://host[:port]. Empty on an ordinary site: only a module that
	 * knows of a separate front gives one.
	 *
	 * @param array|null $modules Module settings to read, when they are being
	 *                            saved and are not stored yet.
	 */
	public static function public_origin( ?array $modules = null ): string {
		/**
		 * Filters the public address of the site.
		 *
		 * @param string $origin  Empty: the site is served by WordPress itself.
		 * @param array  $modules Settings of every module.
		 */
		$origin = apply_filters( 'seosonar_public_origin', '', null === $modules ? self::all()['modules'] : $modules );
		return is_string( $origin ) ? self::sanitize_origin( $origin ) : '';
	}

	/**
	 * Last line of defence for module settings: whatever a module returns,
	 * only small trees of plain keys, scalar values and short lists of
	 * scalar values are stored.
	 *
	 * @param mixed $value Value returned by the modules.
	 * @param int   $depth Current depth.
	 */
	private static function scalar_tree( $value, int $depth = 0 ): array {
		$out = array();
		if ( ! is_array( $value ) || $depth > 2 ) {
			return $out;
		}
		foreach ( array_slice( $value, 0, 100, true ) as $key => $item ) {
			// A list: its items are kept in order, under fresh numeric keys.
			if ( is_int( $key ) ) {
				if ( $depth > 0 && is_scalar( $item ) && ! is_bool( $item ) ) {
					$out[] = is_int( $item ) ? $item : self::clean_text( $item, 300 );
				}
				continue;
			}
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
				continue;
			}
			if ( is_array( $item ) ) {
				$out[ $key ] = self::scalar_tree( $item, $depth + 1 );
			} elseif ( is_bool( $item ) || is_int( $item ) ) {
				$out[ $key ] = $item;
			} elseif ( is_scalar( $item ) ) {
				$out[ $key ] = self::clean_text( $item, 300 );
			}
		}
		return $out;
	}

	/**
	 * The fields of the settings that are the text of a file served as plain text: kept as typed, not stripped of
	 * tags as every other field is when a form or a route is read (1.11.8). A module names its own through the
	 * filter; each is a list of keys from the root of the settings down to the text, with the longest text taken.
	 *
	 * @return array<int,array{path:string[],max:int}>
	 */
	public static function typed_texts(): array {
		/**
		 * Filters the fields of the settings kept as typed.
		 *
		 * @param array $fields Each: 'path' (keys from the root of the settings), 'max' (bytes).
		 */
		$fields = apply_filters( 'seosonar_typed_texts', array() );
		$out    = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			if ( ! is_array( $field ) || empty( $field['path'] ) || ! is_array( $field['path'] ) || empty( $field['max'] ) ) {
				continue;
			}
			$path = array_values( array_filter( $field['path'], 'is_string' ) );
			if ( count( $path ) === count( $field['path'] ) && count( $path ) <= 6 ) {
				$out[] = array(
					'path' => $path,
					'max'  => max( 1, min( 200000, (int) $field['max'] ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Puts a value at a place of a tree of settings that already has that place.
	 *
	 * @param array    $tree  Settings read from a form or a route.
	 * @param string[] $path  Keys down to the value.
	 * @param string   $value Value.
	 * @return array
	 */
	public static function put( array $tree, array $path, string $value ): array {
		$node = &$tree;
		foreach ( $path as $key ) {
			if ( ! is_array( $node ) || ! array_key_exists( $key, $node ) ) {
				return $tree;
			}
			$node = &$node[ $key ];
		}
		$node = $value;
		return $tree;
	}

	/**
	 * Takes a place out of a tree of settings read from a form or a route: what is stored there then stays as it is.
	 *
	 * @param array    $tree Settings read from a form or a route.
	 * @param string[] $path Keys down to the value.
	 * @return array
	 */
	public static function drop( array $tree, array $path ): array {
		$last = array_pop( $path );
		$node = &$tree;
		foreach ( $path as $key ) {
			if ( ! is_array( $node ) || ! array_key_exists( $key, $node ) ) {
				return $tree;
			}
			$node = &$node[ $key ];
		}
		if ( is_array( $node ) && is_string( $last ) ) {
			unset( $node[ $last ] );
		}
		return $tree;
	}

	/**
	 * Plain single-line text: no tags, no control characters, bounded length.
	 *
	 * Deliberately not sanitize_text_field(): that function strips "%da", "%ca"
	 * and other percent-encoded octets, which would destroy tokens such as
	 * %date% and %category%.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Maximum length in characters.
	 */
	public static function clean_text( $value, int $max = 300 ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = wp_check_invalid_utf8( (string) $value );
		$value = wp_strip_all_tags( $value, true );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		return mb_substr( $value, 0, $max );
	}

	/**
	 * Robots map: only known flags, booleans only, absent means "inherit".
	 *
	 * @param mixed $raw Raw map, values '', '1', '0', true, false.
	 */
	public static function sanitize_robots( $raw ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( self::ROBOTS_FLAGS as $flag ) {
			if ( ! array_key_exists( $flag, $raw ) ) {
				continue;
			}
			$value = $raw[ $flag ];
			if ( '' === $value || null === $value || ! is_scalar( $value ) ) {
				continue;
			}
			$bool = wp_validate_boolean( $value );
			// Restrictions are stored only when switched on.
			if ( ! in_array( $flag, array( 'index', 'follow' ), true ) && ! $bool ) {
				continue;
			}
			$out[ $flag ] = $bool;
		}
		return $out;
	}

	/**
	 * Applies a partial robots map onto a stored one: flags present in the
	 * input replace the stored ones (an empty value clears the flag), flags
	 * absent from the input are left as they are.
	 *
	 * @param array $existing Stored map.
	 * @param mixed $raw      Raw partial map.
	 */
	public static function merge_robots( array $existing, $raw ): array {
		if ( ! is_array( $raw ) ) {
			return $existing;
		}
		$clean = self::sanitize_robots( $raw );
		foreach ( self::ROBOTS_FLAGS as $flag ) {
			if ( ! array_key_exists( $flag, $raw ) ) {
				continue;
			}
			unset( $existing[ $flag ] );
			if ( isset( $clean[ $flag ] ) ) {
				$existing[ $flag ] = $clean[ $flag ];
			}
		}
		return array_intersect_key( $existing, array_flip( self::ROBOTS_FLAGS ) );
	}

	/**
	 * Query parameter names kept in canonical URLs.
	 *
	 * @param mixed $raw Array or comma-separated string.
	 */
	public static function sanitize_params( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $param ) {
			if ( ! is_scalar( $param ) ) {
				continue;
			}
			$param = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $param );
			if ( '' !== $param && strlen( $param ) <= 40 ) {
				$out[ $param ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, 20 );
	}

	/**
	 * Sitemap settings: the posted values applied onto the stored ones.
	 *
	 * @param array  $current Stored sitemap settings.
	 * @param array  $raw     Posted sitemap settings.
	 * @param string $origin  Front origin being saved with them.
	 */
	private static function sanitize_sitemaps( array $current, array $raw, string $origin ): array {
		foreach ( array( 'enabled', 'images', 'video', 'video_remote', 'news' ) as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$current[ $key ] = wp_validate_boolean( $raw[ $key ] );
			}
		}
		if ( array_key_exists( 'news_name', $raw ) ) {
			$current['news_name'] = self::clean_text( $raw['news_name'], 100 );
		}
		// The content types of the news: only types the sitemap knows.
		if ( array_key_exists( 'news_types', $raw ) ) {
			$types = array();
			foreach ( is_array( $raw['news_types'] ) ? $raw['news_types'] : array() as $type ) {
				if ( is_string( $type ) && isset( Sitemaps::types()[ 'post:' . $type ] ) ) {
					$types[ $type ] = $type;
				}
			}
			$current['news_types'] = array_values( $types );
		}
		// The categories of the news: none ticked means all of them.
		if ( array_key_exists( 'news_terms', $raw ) ) {
			$terms = array();
			foreach ( is_array( $raw['news_terms'] ) ? $raw['news_terms'] : array() as $term ) {
				if ( is_scalar( $term ) && (int) $term > 0 ) {
					$terms[ (int) $term ] = (int) $term;
				}
			}
			$current['news_terms'] = array_slice( array_values( $terms ), 0, 100 );
		}
		if ( isset( $raw['page_size'] ) && is_scalar( $raw['page_size'] ) ) {
			$current['page_size'] = min( 5000, max( 100, absint( $raw['page_size'] ) ) );
		}
		if ( array_key_exists( 'template_date', $raw ) ) {
			$current['template_date'] = self::sanitize_date( $raw['template_date'] );
		}
		// One switch per content type; only the types switched off are stored.
		if ( isset( $raw['types'] ) && is_array( $raw['types'] ) ) {
			$excluded = array_flip( (array) $current['excluded_types'] );
			foreach ( Sitemaps::types() as $type_key => $label ) {
				if ( array_key_exists( $type_key, $raw['types'] ) ) {
					if ( wp_validate_boolean( $raw['types'][ $type_key ] ) ) {
						unset( $excluded[ $type_key ] );
					} else {
						$excluded[ $type_key ] = true;
					}
				}
			}
			$current['excluded_types'] = array_values( array_filter( array_keys( $excluded ), 'is_string' ) );
		}
		if ( array_key_exists( 'extra_urls', $raw ) ) {
			$current['extra_urls'] = self::sanitize_own_urls( $raw['extra_urls'], 200, $origin );
		}
		if ( array_key_exists( 'extra_sitemaps', $raw ) ) {
			$current['extra_sitemaps'] = self::sanitize_own_urls( $raw['extra_sitemaps'], 20, $origin );
		}
		return $current;
	}

	/**
	 * A past or present date as YYYY-MM-DD, or an empty string.
	 *
	 * @param mixed $raw Raw date.
	 */
	public static function sanitize_date( $raw ): string {
		if ( ! is_string( $raw ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', trim( $raw ), $m ) ) {
			return '';
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		$date = $m[1] . '-' . $m[2] . '-' . $m[3];
		// A date in the future would tell search engines a page changed tomorrow.
		return ( $date >= '2000-01-01' && $date <= gmdate( 'Y-m-d' ) ) ? $date : '';
	}

	/**
	 * Addresses of this site, one per line: a path ("/promotions/") or a full
	 * URL on the WordPress host or on the front host. Anything else is dropped.
	 * Stored as absolute URLs, written exactly as typed.
	 *
	 * @param mixed  $raw    Array, or one address per line.
	 * @param int    $max    Most addresses kept.
	 * @param string $origin Front origin, or empty.
	 * @return string[]
	 */
	public static function sanitize_own_urls( $raw, int $max, string $origin = '' ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\r\n]+/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$hosts = Resolver::own_hosts();
		if ( '' !== $origin ) {
			$hosts[] = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		}
		$base = '' !== $origin ? $origin : untrailingslashit( (string) get_option( 'home' ) );

		$out = array();
		foreach ( $raw as $line ) {
			if ( ! is_scalar( $line ) ) {
				continue;
			}
			$line = self::clean_text( $line, 2000 );
			if ( '' === $line ) {
				continue;
			}
			if ( '/' === $line[0] && ( ! isset( $line[1] ) || '/' !== $line[1] ) ) {
				$line = $base . $line;
			}
			$url  = esc_url_raw( $line, array( 'http', 'https' ) );
			$host = '' !== $url ? wp_parse_url( $url, PHP_URL_HOST ) : '';
			if ( '' === $url || ! is_string( $host ) || ! in_array( strtolower( $host ), $hosts, true ) ) {
				continue;
			}
			$out[ $url ] = true;
		}
		return array_slice( array_keys( $out ), 0, $max );
	}

	/**
	 * A list of paths of this site, one per line.
	 * Stored as clean paths without slashes at the ends: "panier", "mon/espace".
	 *
	 * @param mixed $raw Array, or one path per line.
	 * @return string[]
	 */
	public static function sanitize_paths( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\r\n,]+/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $path ) {
			if ( ! is_scalar( $path ) ) {
				continue;
			}
			$path = self::clean_text( $path, 300 );
			// A full URL is reduced to its path; query and fragment are dropped.
			$parsed = wp_parse_url( $path, PHP_URL_PATH );
			$path   = trim( is_string( $parsed ) ? $parsed : '', '/' );
			if ( '' === $path || strlen( $path ) > 200 || false !== strpos( $path, '..' ) || 1 !== preg_match( '#^[A-Za-z0-9_\-./%~]+$#', $path ) ) {
				continue;
			}
			$out[ strtolower( $path ) ] = $path;
		}
		return array_slice( array_values( $out ), 0, 50 );
	}

	/**
	 * Reduces an address to its origin: scheme://host[:port], nothing else.
	 *
	 * @param mixed $raw Raw URL.
	 */
	public static function sanitize_origin( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$url = esc_url_raw( trim( (string) $raw ), array( 'http', 'https' ) );
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$origin = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] );
		if ( ! empty( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}
		return $origin;
	}

	/**
	 * Every content type the engine can address, with a label.
	 * Call after "init": post types and taxonomies must be registered.
	 *
	 * @return array<string,string>
	 */
	public static function type_keys(): array {
		$keys = array(
			'special:home' => __( 'Home page', 'seosonar' ),
		);

		$templates = self::template_post_types();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( ! is_post_type_viewable( $post_type ) || in_array( $post_type->name, $templates, true ) ) {
				continue;
			}
			$keys[ 'post:' . $post_type->name ] = $post_type->labels->name;
			if ( ! empty( $post_type->has_archive ) ) {
				/* translators: %s: post type name, e.g. Products. */
				$keys[ 'archive:' . $post_type->name ] = sprintf( __( '%s archive', 'seosonar' ), $post_type->labels->name );
			}
		}

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( 'post_format' === $taxonomy->name || ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}
			$keys[ 'tax:' . $taxonomy->name ] = $taxonomy->labels->name;
		}

		$keys['special:author'] = __( 'Author archives', 'seosonar' );
		$keys['special:date']   = __( 'Date archives', 'seosonar' );
		$keys['special:search'] = __( 'Search results', 'seosonar' );
		$keys['special:404']    = __( '404 page', 'seosonar' );

		/**
		 * Filters the addressable content types.
		 *
		 * @param array<string,string> $keys Type key => label.
		 */
		return (array) apply_filters( 'seosonar_type_keys', $keys );
	}

	/**
	 * Post types a page builder keeps its own templates in. WordPress is
	 * told they are public, so that the builder can show them to their
	 * author, but they are not pages of the site: they get no SEO
	 * settings, no score and no line in a sitemap.
	 *
	 * Seen with the real Elementor 4.4.1 (17/11/2026): "My Templates"
	 * (elementor_library, which also holds the site's kit) and "Floating
	 * Elements" (e-floating-buttons) stood among the content types, and
	 * the kit was listed in a sitemap although its address sends visitors
	 * elsewhere.
	 *
	 * @return string[]
	 */
	public static function template_post_types(): array {
		/**
		 * Filters the post types that hold templates of a page builder.
		 *
		 * @param string[] $types Post type names.
		 */
		$types = apply_filters( 'seosonar_template_post_types', array( 'elementor_library', 'e-floating-buttons' ) );
		return array_values( array_filter( is_array( $types ) ? $types : array(), 'is_string' ) );
	}

	/**
	 * Built-in defaults of a type, used when the site owner set nothing.
	 *
	 * @param string $type_key Type key.
	 */
	public static function type_defaults( string $type_key ): array {
		switch ( $type_key ) {
			case 'special:home':
				$defaults = array(
					'title'              => '%sitename% %sep% %tagline%',
					'description'        => '%tagline%',
					'site_name_position' => 'none',
				);
				break;
			case 'special:search':
				$defaults = array(
					/* translators: %s: the search phrase token. */
					'title'  => sprintf( __( 'Search results for %s', 'seosonar' ), '%searchphrase%' ),
					'robots' => array( 'index' => false ),
				);
				break;
			case 'special:404':
				$defaults = array(
					'title'  => __( 'Page not found', 'seosonar' ),
					'robots' => array( 'index' => false ),
				);
				break;
			case 'post:attachment':
				$defaults = array(
					'robots' => array( 'index' => false ),
				);
				break;
			default:
				$defaults = array();
		}

		/**
		 * Filters the built-in defaults of a content type.
		 *
		 * @param array  $defaults Defaults.
		 * @param string $type_key Type key.
		 */
		return (array) apply_filters( 'seosonar_type_defaults', $defaults, $type_key );
	}

	/**
	 * Effective configuration of a type: stored values over built-in defaults.
	 * Empty strings mean "inherit from the global level".
	 *
	 * @param string $type_key Type key.
	 */
	public static function type_config( string $type_key ): array {
		$all     = self::all();
		$builtin = self::type_defaults( $type_key );
		$stored  = isset( $all['types'][ $type_key ] ) && is_array( $all['types'][ $type_key ] ) ? $all['types'][ $type_key ] : array();

		$out = array(
			'title'              => '',
			'description'        => '',
			'site_name_position' => '',
		);
		foreach ( array_keys( $out ) as $field ) {
			if ( ! empty( $stored[ $field ] ) && is_string( $stored[ $field ] ) ) {
				$out[ $field ] = $stored[ $field ];
			} elseif ( ! empty( $builtin[ $field ] ) && is_string( $builtin[ $field ] ) ) {
				$out[ $field ] = $builtin[ $field ];
			}
		}

		$out['robots_builtin'] = isset( $builtin['robots'] ) && is_array( $builtin['robots'] ) ? $builtin['robots'] : array();
		$out['robots_stored']  = isset( $stored['robots'] ) && is_array( $stored['robots'] ) ? $stored['robots'] : array();

		return $out;
	}

	/**
	 * Site name used in titles.
	 */
	public static function site_name(): string {
		$name = (string) self::get( 'site_name', '' );
		if ( '' === $name ) {
			$name = wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES );
		}
		return $name;
	}

	/**
	 * True when search engines must be kept out whatever the settings say:
	 * the site is not in production, or WordPress is set to discourage them.
	 */
	public static function is_forced_noindex(): bool {
		$forced = 'production' !== wp_get_environment_type() || '0' === (string) get_option( 'blog_public', '1' );

		/**
		 * Filters the forced-noindex decision.
		 *
		 * @param bool $forced Whether noindex is forced.
		 */
		return (bool) apply_filters( 'seosonar_forced_noindex', $forced );
	}
}
