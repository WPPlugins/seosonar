<?php
/**
 * XML sitemaps.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Sitemaps written as plain files: an index, then one set of files per
 * content type, announced at /sitemap.xml. The web server can also hand the
 * files out without running PHP, which is what a headless front needs.
 *
 * Only the type that changed is rewritten. Every write is checked, and a
 * failure is kept and shown instead of a false "done".
 */
final class Sitemaps {

	const FOLDER     = 'seosonar/sitemaps';
	const INDEX      = 'sitemap.xml';
	const STATE      = 'seosonar_sitemap_state';
	const DIRTY      = 'seosonar_sitemap_dirty';
	const LOCK       = 'seosonar_sitemap_lock';
	const WRITING    = 'seosonar_sitemap_writing';
	const LISTED     = 'seosonar_sitemap_listed_';
	const CRON_DAILY = 'seosonar_sitemaps_daily';
	const CRON_SOON  = 'seosonar_sitemaps_refresh';
	const EXTRA      = 'extra';
	const VIDEO      = 'video';
	const NEWS       = 'news';

	/** The longest a build may ask for, in seconds, on a server that allows less. */
	const BUILD_SECONDS = 300;
	const LOCK_LIFE  = 300;
	const DELAY      = 300;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( self::CRON_DAILY, array( __CLASS__, 'rebuild' ), 10, 0 );
		add_action( self::CRON_SOON, array( __CLASS__, 'rebuild_dirty' ), 10, 0 );

		// The files stay in the uploads folder, where the web server hands them out by itself. Once the sitemaps are
		// switched off, or another SEO plugin makes its own, nothing here keeps them right any more: a page made
		// private afterwards would stay in them for good. So they are removed (1.3.6), in the request that switches
		// them off and, should that be missed, at the end of the next request of the admin or of a background task.
		add_action( 'seosonar_settings_updated', array( __CLASS__, 'clear_when_off' ), 30, 0 );
		if ( ! self::active() ) {
			if ( is_admin() || wp_doing_cron() ) {
				add_action( 'shutdown', array( __CLASS__, 'clear_when_off' ), 20, 0 );
			}
			return;
		}

		// Ours replace the sitemaps WordPress makes on its own.
		add_filter( 'wp_sitemaps_enabled', '__return_false' );
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 20, 2 );
		add_action( 'init', array( __CLASS__, 'serve' ), 1 );
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );

		add_action( 'save_post', array( __CLASS__, 'on_post' ), 20, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_post' ), 20, 2 );
		add_action( 'created_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'edited_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'delete_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'seosonar_meta_changed', array( __CLASS__, 'on_meta' ), 10, 2 );
		add_action( 'seosonar_settings_updated', array( __CLASS__, 'mark_all' ), 10, 0 );

		Video_Sitemap::init();
		News_Sitemap::init();
		// A page that stops being public leaves the sitemaps in the same request (1.3.1, every sitemap since 1.3.2).
		add_action( 'seosonar_page_hidden', array( __CLASS__, 'hide_now' ), 10, 1 );
	}

	/**
	 * The sitemaps of a kind of their own, beside the content types: the
	 * videos found in the pages, and the articles of the last two days.
	 *
	 * @return array<string,string> Key => label.
	 */
	public static function specials(): array {
		return array(
			self::VIDEO => __( 'Videos', 'seosonar' ),
			self::NEWS  => __( 'News', 'seosonar' ),
		);
	}

	/**
	 * Whether a sitemap of a kind of its own is switched on.
	 *
	 * @param string $key video or news.
	 */
	public static function special_on( string $key ): bool {
		$settings = Settings::all()['sitemaps'];
		return self::VIDEO === $key ? ! empty( $settings['video'] ) : ( self::NEWS === $key && ! empty( $settings['news'] ) );
	}

	/**
	 * Every key a rebuild knows: the content types, the other addresses, the videos, the news.
	 *
	 * @return string[]
	 */
	private static function keys(): array {
		return array_merge( array_keys( self::types() ), array( self::EXTRA ), array_keys( self::specials() ) );
	}

	/**
	 * The published items of a content type the sitemap lists: none when the
	 * type is left out or set to noindex, and never an item set to noindex.
	 *
	 * @param string $post_type Post type.
	 * @return array<int,string> Post ID => date of the last change (GMT).
	 */
	public static function listed( string $post_type ): array {
		if ( '' !== self::type_excluded( 'post:' . $post_type ) ) {
			return array();
		}
		return array_column( self::post_rows( $post_type ), 'modified', 'ID' );
	}

	/**
	 * Sitemaps are made when switched on and no other SEO plugin is active:
	 * two sets of sitemaps on one site confuse search engines.
	 */
	public static function active(): bool {
		$settings = Settings::all();
		return ! empty( $settings['sitemaps']['enabled'] ) && empty( Installer::detect_conflicts() );
	}

	/*
	 * What goes in.
	 */

	/**
	 * Content types that can have a sitemap.
	 *
	 * @return array<string,string> Type key => label.
	 */
	public static function types(): array {
		$out = array();
		foreach ( Settings::type_keys() as $key => $label ) {
			if ( ! is_string( $key ) || 'post:attachment' === $key ) {
				continue;
			}
			if ( 0 === strpos( $key, 'post:' ) || 0 === strpos( $key, 'tax:' ) ) {
				$out[ $key ] = (string) $label;
			}
		}
		return $out;
	}

	/**
	 * True when the templates of a type let search engines index it.
	 *
	 * @param string $type_key Type key.
	 */
	public static function type_indexable( string $type_key ): bool {
		$settings = Settings::all();
		$config   = Settings::type_config( $type_key );
		$index    = true;
		foreach ( array( (array) $settings['global']['robots'], $config['robots_builtin'], $config['robots_stored'] ) as $map ) {
			if ( isset( $map['index'] ) ) {
				$index = (bool) $map['index'];
			}
		}
		return $index;
	}

	/**
	 * Why a type is left out, or an empty string when it is in.
	 *
	 * @param string $type_key Type key.
	 * @return string "", "off" (switched off) or "noindex".
	 */
	public static function type_excluded( string $type_key ): string {
		$settings = Settings::all();
		if ( in_array( $type_key, (array) $settings['sitemaps']['excluded_types'], true ) ) {
			return 'off';
		}
		return self::type_indexable( $type_key ) ? '' : 'noindex';
	}

	/**
	 * Taxonomies behind a "tax:" type key. A module can group several
	 * taxonomies under one key.
	 *
	 * @param string $type_key Type key.
	 * @return string[]
	 */
	private static function taxonomies( string $type_key ): array {
		$taxonomy = substr( $type_key, 4 );
		$found    = taxonomy_exists( $taxonomy ) ? array( $taxonomy ) : array();

		/**
		 * Filters the taxonomies listed under a sitemap type.
		 *
		 * @param string[] $found    Taxonomy names.
		 * @param string   $type_key Type key.
		 */
		$found = apply_filters( 'seosonar_sitemap_taxonomies', $found, $type_key );
		return is_array( $found ) ? array_values( array_filter( $found, 'taxonomy_exists' ) ) : array();
	}

	/**
	 * The sitemap type a taxonomy belongs to.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	private static function term_type_key( string $taxonomy ): string {
		/**
		 * Filters the sitemap type of a taxonomy.
		 *
		 * @param string $type_key Type key.
		 * @param string $taxonomy Taxonomy name.
		 */
		$key = apply_filters( 'seosonar_sitemap_term_type_key', 'tax:' . $taxonomy, $taxonomy );
		return is_string( $key ) ? $key : 'tax:' . $taxonomy;
	}

	/*
	 * Where the files live.
	 */

	/**
	 * Folder of the files, with a trailing slash. Empty when uploads are unusable.
	 */
	public static function dir(): string {
		$uploads = wp_upload_dir();
		if ( ! is_array( $uploads ) || empty( $uploads['basedir'] ) || ! empty( $uploads['error'] ) ) {
			return '';
		}
		return trailingslashit( (string) $uploads['basedir'] ) . self::FOLDER . '/';
	}

	/**
	 * Public address the sitemaps are announced at, with a trailing slash:
	 * the root of the site (/sitemap.xml), where WordPress hands the files
	 * out. A module may announce the files' own address instead, for a site
	 * whose public pages are not served by WordPress.
	 */
	public static function base_url(): string {
		$uploads = wp_upload_dir();
		$files   = is_array( $uploads ) && ! empty( $uploads['baseurl'] ) ? trailingslashit( (string) $uploads['baseurl'] ) . self::FOLDER . '/' : '';
		$base    = home_url( '/' );

		/**
		 * Filters the public address of the sitemap folder.
		 *
		 * @param string $base  Address used.
		 * @param string $files Address of the files themselves.
		 */
		$filtered = apply_filters( 'seosonar_sitemap_base_url', $base, $files );
		return is_string( $filtered ) && '' !== $filtered ? trailingslashit( $filtered ) : $base;
	}

	/**
	 * Public address of the index.
	 */
	public static function index_url(): string {
		return self::base_url() . self::INDEX;
	}

	/**
	 * File-name part of a type: "post:product" gives "post-product".
	 *
	 * @param string $type_key Type key.
	 */
	public static function slug( string $type_key ): string {
		return substr( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( $type_key ) ), 0, 60 );
	}

	/*
	 * State.
	 */

	/**
	 * What the last builds did.
	 *
	 * @return array{built:int,error:string,types:array}
	 */
	public static function state(): array {
		$state = \SEOsonar\Store::get( self::STATE, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'built' => isset( $state['built'] ) ? (int) $state['built'] : 0,
			'error' => isset( $state['error'] ) ? (string) $state['error'] : '',
			'types' => isset( $state['types'] ) && is_array( $state['types'] ) ? $state['types'] : array(),
		);
	}

	/**
	 * First error of the last build, or an empty string.
	 */
	public static function last_error(): string {
		$state = self::state();
		if ( '' !== $state['error'] ) {
			return $state['error'];
		}
		foreach ( $state['types'] as $type ) {
			if ( is_array( $type ) && ! empty( $type['error'] ) ) {
				return (string) $type['error'];
			}
		}
		return '';
	}

	/*
	 * Building.
	 */

	/**
	 * Rebuilds some types, or everything, then the index.
	 *
	 * @param string[]|null $keys  Type keys (and "extra"), or null for all.
	 * @param bool          $prune Also remove the files of types that no longer
	 *                             exist. Always done when everything is rebuilt.
	 * @return array The new state, with "locked" set when another build is running.
	 */
	public static function rebuild( ?array $keys = null, bool $prune = false ): array {
		if ( ! self::active() ) {
			return self::state();
		}
		$turn = self::lock();
		if ( '' === $turn ) {
			return self::state() + array( 'locked' => true );
		}

		// A large catalogue takes a while. More time is asked for this build only, never without an end
		// (1.11.4): five minutes at most, nothing when the server already allows that much, and the limit
		// of the server is put back when the build ends, for whatever runs after it in the same request.
		$allowed = (int) ini_get( 'max_execution_time' );
		$raised  = false;

		try {
			if ( function_exists( 'set_time_limit' ) && $allowed > 0 && $allowed < self::BUILD_SECONDS ) {
				$raised = @set_time_limit( self::BUILD_SECONDS ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- refused on some hosts, which is fine.
			}

			$state = self::state();
			$dir   = self::dir();

			if ( '' === $dir || ! wp_mkdir_p( $dir ) || ! self::writable( $dir ) ) {
				$state['error'] = __( 'The sitemap folder cannot be written. Check the owner and the rights of the uploads folder.', 'seosonar' );
				\SEOsonar\Store::set( self::STATE, $state, false );
				return $state;
			}
			$state['error'] = '';

			$all = self::keys();
			if ( null === $keys ) {
				$keys  = $all;
				$prune = true;
			}
			if ( $prune ) {
				// A type that no longer exists leaves no file behind.
				foreach ( array_diff( array_keys( $state['types'] ), $all ) as $gone ) {
					self::remove_files( $dir, self::slug( (string) $gone ), array() );
					unset( $state['types'][ $gone ] );
				}
			}

			foreach ( array_intersect( $all, $keys ) as $key ) {
				$state['types'][ $key ] = self::build_type( $key, $dir );
			}

			if ( ! self::write_index( $dir, $state ) ) {
				$state['error'] = __( 'The sitemap index could not be written.', 'seosonar' );
			}
			$state['built'] = time();

			\SEOsonar\Store::set( self::STATE, $state, false );

			// Only what was just rebuilt stops waiting for a rebuild.
			$dirty = \SEOsonar\Store::get( self::DIRTY, array() );
			$dirty = is_array( $dirty ) ? array_values( array_diff( $dirty, array_diff( $keys, self::$again ) ) ) : array();
			if ( ! empty( self::$again ) ) {
				$dirty       = array_values( array_unique( array_merge( $dirty, self::$again ) ) );
				self::$again = array();
				if ( ! wp_next_scheduled( self::CRON_SOON ) ) {
					wp_schedule_single_event( time() + self::DELAY, self::CRON_SOON );
				}
			}
			if ( empty( $dirty ) ) {
				\SEOsonar\Store::delete( self::DIRTY );
			} else {
				\SEOsonar\Store::set( self::DIRTY, $dirty, false );
			}
			return $state;
		} finally {
			// Only its own turn: a build that ran longer than a turn lasts never ends the turn of the next one (1.3.2).
			\SEOsonar\Store::let_go( self::LOCK, $turn );
			if ( $raised ) {
				@set_time_limit( $allowed ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- the limit of the server, put back.
			}
		}
	}

	/**
	 * Rebuilds the types marked as changed.
	 */
	public static function rebuild_dirty(): void {
		$dirty = \SEOsonar\Store::get( self::DIRTY, array() );
		if ( is_array( $dirty ) && ! empty( $dirty ) ) {
			self::rebuild( array_values( array_filter( $dirty, 'is_string' ) ) );
		}
	}

	/**
	 * Builds the files of one type.
	 *
	 * Each file is written under a short turn, after a look at the number
	 * Visibility raises when a page is hidden (1.3.2): if a page was hidden
	 * since the list of this type was read, the list is read again and the
	 * type starts over, so that a build under way never puts back what the
	 * request that hid the page has just taken out.
	 *
	 * @param string $key Type key or "extra".
	 * @param string $dir Folder.
	 * @return array{included:bool,reason:string,urls:int,files:array,built:int,error:string}
	 */
	private static function build_type( string $key, string $dir ): array {
		$slug  = self::slug( $key );
		$blank = array(
			'included' => true,
			'reason'   => '',
			'urls'     => 0,
			'files'    => array(),
			'built'    => time(),
			'error'    => '',
		);

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			// Each try reads the site again, not what this process remembers of it (1.3.4): its settings
			// (which content types are public) and what WordPress keeps in memory of the pages.
			Visibility::forget();
			$epoch  = Visibility::epoch();
			$result = $blank;
			$stale  = false;

			if ( isset( self::specials()[ $key ] ) ) {
				if ( ! self::special_on( $key ) ) {
					self::remove_files( $dir, $slug, array() );
					\SEOsonar\Store::delete( self::LISTED . $key );
					$result['included'] = false;
					$result['reason']   = 'off';
					return $result;
				}
				$size = (int) Settings::all()['sitemaps']['page_size'];
				$docs = self::VIDEO === $key ? Video_Sitemap::documents( $size ) : News_Sitemap::documents();
				$ids  = self::VIDEO === $key ? Video_Sitemap::listed_ids() : News_Sitemap::listed_ids();
				// The whole of a special sitemap goes in one turn, with the list of the pages it names:
				// the request that hides a page reads that list, under the same turn, to know whether to act.
				$turn = \SEOsonar\Store::acquire( self::WRITING, 5000, 60 );
				if ( '' === $turn ) {
					$stale = true;
				} else {
					try {
						if ( Visibility::epoch() !== $epoch ) {
							$stale = true;
						} elseif ( ! \SEOsonar\Store::set( self::LISTED . $key, array_values( array_map( 'intval', $ids ) ), false ) ) {
							// Without the list of the pages it names, a page hidden later could not be found in it:
							// no file is written, and with no list every hidden page is taken to be named.
							self::remove_files( $dir, $slug, array() );
							\SEOsonar\Store::delete( self::LISTED . $key );
							/* translators: %s: file name. */
							$result['error'] = sprintf( __( 'The file %s could not be written.', 'seosonar' ), 'sitemap-' . $slug . '-1.xml' );
							self::$again[]   = $key;
						} else {
							$number = 0;
							foreach ( $docs as $doc ) {
								++$number;
								$file = 'sitemap-' . $slug . '-' . $number . '.xml';
								if ( ! self::write( $dir . $file, (string) $doc['xml'] ) ) {
									/* translators: %s: file name. */
									$result['error'] = sprintf( __( 'The file %s could not be written.', 'seosonar' ), $file );
									break;
								}
								$result['files'][ $file ] = (string) $doc['lastmod'];
								$result['urls']          += (int) $doc['urls'];
							}
							self::remove_files( $dir, $slug, array_keys( $result['files'] ) );
						}
					} finally {
						\SEOsonar\Store::let_go( self::WRITING, $turn );
					}
				}
				if ( ! $stale ) {
					return $result;
				}
				continue;
			}

			$reason = self::EXTRA === $key ? '' : self::type_excluded( $key );
			if ( '' !== $reason ) {
				self::remove_files( $dir, $slug, array() );
				$result['included'] = false;
				$result['reason']   = $reason;
				return $result;
			}

			$settings = Settings::all()['sitemaps'];
			$size     = (int) $settings['page_size'];

			if ( self::EXTRA === $key ) {
				$rows    = self::extra_entries();
				$resolve = null;
			} elseif ( 0 === strpos( $key, 'post:' ) ) {
				$post_type = substr( $key, 5 );
				$rows      = self::post_rows( $post_type );
				$images    = ! empty( $settings['images'] );
				$resolve   = static function ( array $chunk ) use ( $key, $images ) {
					return self::post_entries( $chunk, $key, $images );
				};
			} else {
				$rows    = self::term_entries( self::taxonomies( $key ) );
				$resolve = null;
			}

			$number = 0;
			foreach ( array_chunk( $rows, max( 1, $size ) ) as $chunk ) {
				$entries = null === $resolve ? $chunk : $resolve( $chunk );
				if ( empty( $entries ) ) {
					continue;
				}
				++$number;
				$file = 'sitemap-' . $slug . '-' . $number . '.xml';
				$put  = self::put( $dir . $file, self::urlset( $entries ), $epoch );
				if ( null === $put ) {
					$stale = true;
					break;
				}
				if ( ! $put ) {
					/* translators: %s: file name. */
					$result['error'] = sprintf( __( 'The file %s could not be written.', 'seosonar' ), $file );
					break;
				}
				$result['files'][ $file ] = self::latest( $entries );
				$result['urls']          += count( $entries );
			}
			if ( $stale ) {
				continue;
			}

			// Pages that no longer exist (the type shrank) are removed.
			self::remove_files( $dir, $slug, array_keys( $result['files'] ) );
			return $result;
		}

		// Pages were hidden again and again while this type was being built: nothing more is written from
		// a list that may be out of date. The files stay as the requests that hid those pages left them,
		// and the type is built at the next run.
		$kept = self::state()['types'];
		$kept = isset( $kept[ $key ] ) && is_array( $kept[ $key ] ) ? array_merge( $blank, $kept[ $key ] ) : $blank;
		if ( isset( self::specials()[ $key ] ) ) {
			// A special sitemap carries words of the pages: rather none than one that may be out of date.
			self::remove_files( $dir, $slug, array() );
			\SEOsonar\Store::delete( self::LISTED . $key );
			$kept['files'] = array();
			$kept['urls']  = 0;
		}
		$kept['error'] = __( 'Pages were changing while this sitemap was being made. It is made again in a few minutes.', 'seosonar' );
		self::$again[] = $key;
		return $kept;
	}

	/**
	 * Types whose build was given up because pages kept changing: they
	 * stay marked for the next run.
	 *
	 * @var string[]
	 */
	private static $again = array();

	/**
	 * Writes a file of a type, unless a page was hidden since the list it
	 * was made from was read.
	 *
	 * @param string $path    File path.
	 * @param string $content Content.
	 * @param int    $epoch   The number of Visibility when the list was read.
	 * @return bool|null True when written, false when the file could not be written, null when the list is out of date.
	 */
	private static function put( string $path, string $content, int $epoch ): ?bool {
		$turn = \SEOsonar\Store::acquire( self::WRITING, 5000, 60 );
		if ( '' === $turn ) {
			return null;
		}
		try {
			if ( Visibility::epoch() !== $epoch ) {
				return null;
			}
			return self::write( $path, $content );
		} finally {
			\SEOsonar\Store::let_go( self::WRITING, $turn );
		}
	}

	/**
	 * A page has just stopped being public (unpublished, deleted, put behind
	 * a password, kept out of search engines): it leaves the sitemaps in the
	 * same request, without waiting for the rebuild of a few minutes later.
	 *
	 * Its line (its address, its image) is taken out of the file of its
	 * content type. The video and the news sitemaps, which carry words of
	 * the page, are removed when they name it, then made again without it at
	 * the end of the request; if that cannot run now, no file is better than
	 * one that still names the page.
	 *
	 * All of it happens under the turn the builds write under, so that a
	 * build never writes the page back after this (see build_type()).
	 *
	 * @param mixed $post Page, as the action `seosonar_page_hidden` gives it; null when a setting hid many pages at once.
	 */
	public static function hide_now( $post ): void {
		if ( ! self::active() ) {
			return;
		}
		$dir = self::dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$post = $post instanceof \WP_Post ? $post : null;
		// Without the turn (a writer that never let go), everything below still happens: removing too much is the safe side.
		$turn = \SEOsonar\Store::acquire( self::WRITING, 5000, 60 );
		try {
			foreach ( array_keys( self::specials() ) as $key ) {
				if ( ! self::special_on( $key ) ) {
					continue;
				}
				$listed = \SEOsonar\Store::read_now( self::LISTED . $key );
				// No list (files made before 1.3.2): the page may be in them.
				if ( null !== $post && is_array( $listed ) && ! in_array( (int) $post->ID, array_map( 'intval', $listed ), true ) ) {
					continue;
				}
				if ( is_array( $listed ) && empty( $listed ) ) {
					continue;
				}
				self::remove_files( $dir, self::slug( $key ), array() );
				\SEOsonar\Store::delete( self::LISTED . $key );
				self::$later[ $key ] = true;
			}

			if ( null !== $post ) {
				self::drop_lines( $dir, 'post:' . $post->post_type, Visibility::addresses( $post ) );
			} else {
				// A setting took whole content types out: their files go now, not at the next rebuild.
				foreach ( array_keys( self::state()['types'] ) as $key ) {
					$key = (string) $key;
					if ( self::EXTRA !== $key && ! isset( self::specials()[ $key ] ) && '' !== self::type_excluded( $key ) ) {
						self::remove_files( $dir, self::slug( $key ), array() );
					}
				}
			}
		} finally {
			\SEOsonar\Store::let_go( self::WRITING, $turn );
		}

		if ( ! empty( self::$later ) ) {
			self::mark( array_keys( self::$later ) );
			if ( ! self::$planned ) {
				self::$planned = true;
				add_action( 'shutdown', array( __CLASS__, 'rebuild_later' ), 5, 0 );
			}
		}
	}

	/**
	 * Special sitemaps to make again at the end of this request.
	 *
	 * @var array<string,bool>
	 */
	private static $later = array();

	/**
	 * Whether rebuild_later() is planned.
	 *
	 * @var bool
	 */
	private static $planned = false;

	/**
	 * End of a request that hid pages: the special sitemaps removed by
	 * hide_now() are made again, once, asking nothing of Vimeo. If another
	 * build is running, they stay removed until the run already planned.
	 */
	public static function rebuild_later(): void {
		$keys        = array_keys( self::$later );
		self::$later = array();
		if ( empty( $keys ) ) {
			return;
		}
		Video_Sitemap::quiet( true );
		try {
			self::rebuild( $keys );
		} finally {
			Video_Sitemap::quiet( false );
		}
	}

	/**
	 * Takes the lines of some addresses out of the files of a type.
	 *
	 * @param string   $dir  Folder.
	 * @param string   $key  Type key.
	 * @param string[] $urls Addresses.
	 */
	private static function drop_lines( string $dir, string $key, array $urls ): void {
		$marks = array();
		foreach ( $urls as $url ) {
			if ( is_string( $url ) && '' !== $url ) {
				$marks[] = '<loc>' . self::x( $url ) . '</loc>';
			}
		}
		if ( empty( $marks ) ) {
			return;
		}
		$slug  = self::slug( $key );
		$files = glob( $dir . 'sitemap-' . $slug . '-*.xml' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( 1 !== preg_match( '/^sitemap-' . preg_quote( $slug, '/' ) . '-\d+\.xml$/', basename( $file ) ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own generated file, on this server.
			$xml = file_get_contents( $file );
			if ( ! is_string( $xml ) ) {
				continue;
			}
			$new = $xml;
			foreach ( $marks as $mark ) {
				$at = strpos( $new, $mark );
				while ( false !== $at ) {
					$from = strrpos( substr( $new, 0, $at ), '<url>' );
					$to   = strpos( $new, '</url>', $at );
					if ( false === $from || false === $to ) {
						break;
					}
					// The line, with the tab before it and the line break after it.
					$from = $from > 0 && "\t" === $new[ $from - 1 ] ? $from - 1 : $from;
					$to  += 6;
					$to   = isset( $new[ $to ] ) && "\n" === $new[ $to ] ? $to + 1 : $to;
					$new  = substr( $new, 0, $from ) . substr( $new, $to );
					$at   = strpos( $new, $mark );
				}
			}
			if ( $new !== $xml && ! self::write( $file, $new ) ) {
				// The line could not be taken out: the file goes, and comes back at the next rebuild.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's own generated file.
				@unlink( $file );
			}
		}
	}

	/**
	 * Published, unprotected posts of a type that may be indexed.
	 *
	 * @param string $post_type Post type.
	 * @return array<int,array{ID:int,modified:string}>
	 */
	private static function post_rows( string $post_type ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- two columns of one type, read during a background build.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_modified_gmt FROM %i WHERE post_type = %s AND post_status = 'publish' AND LENGTH(post_password) = 0 ORDER BY ID ASC",
				$wpdb->posts,
				$post_type
			),
			ARRAY_A
		);

		$skip = self::noindex_ids( 'post' );

		/**
		 * Filters the IDs of posts left out of the sitemap, on top of the
		 * ones set to noindex. Modules use it for pages such as cart or account.
		 *
		 * @param int[]  $ids       Post IDs.
		 * @param string $post_type Post type.
		 */
		$more = apply_filters( 'seosonar_sitemap_excluded_posts', array(), $post_type );
		if ( is_array( $more ) ) {
			$skip = array_merge( $skip, array_map( 'intval', $more ) );
		}
		$skip = array_flip( $skip );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$id = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
			if ( $id > 0 && ! isset( $skip[ $id ] ) ) {
				$out[] = array(
					'ID'       => $id,
					'modified' => isset( $row['post_modified_gmt'] ) ? (string) $row['post_modified_gmt'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * Turns a chunk of post rows into sitemap entries.
	 *
	 * @param array  $chunk    Rows of post_rows().
	 * @param string $type_key Type key.
	 * @param bool   $images   Whether to add the main image.
	 */
	private static function post_entries( array $chunk, string $type_key, bool $images ): array {
		$ids = array_column( $chunk, 'ID' );
		// One query for the posts (and their image IDs) instead of one per post.
		_prime_post_caches( $ids, true, $images );

		$thumbs = array();
		if ( $images ) {
			foreach ( $ids as $id ) {
				$thumb = (int) get_post_thumbnail_id( $id );
				if ( $thumb > 0 ) {
					$thumbs[ $id ] = $thumb;
				}
			}
			if ( ! empty( $thumbs ) ) {
				_prime_post_caches( array_values( array_unique( $thumbs ) ), false, true );
			}
		}

		$floor   = self::template_gmt();
		$entries = array();
		foreach ( $chunk as $row ) {
			$loc = get_permalink( $row['ID'] );
			if ( ! is_string( $loc ) || '' === $loc ) {
				continue;
			}
			$entry = array(
				'loc'     => Resolver::public_url( $loc ),
				'lastmod' => self::w3c( self::later( $row['modified'], $floor ) ),
			);
			if ( isset( $thumbs[ $row['ID'] ] ) ) {
				$image = wp_get_attachment_url( $thumbs[ $row['ID'] ] );
				if ( is_string( $image ) && '' !== $image ) {
					$entry['image'] = $image;
				}
			}

			/**
			 * Filters one sitemap entry. Return null to leave the item out.
			 *
			 * @param array  $entry    loc, lastmod, image.
			 * @param string $type_key Type key.
			 * @param int    $id       Post ID.
			 */
			$entry = apply_filters( 'seosonar_sitemap_entry', $entry, $type_key, $row['ID'] );
			if ( is_array( $entry ) && ! empty( $entry['loc'] ) && is_string( $entry['loc'] ) ) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * Entries of the non-empty terms of some taxonomies.
	 *
	 * The date of a term is the date of its most recently changed published
	 * item, never "now": a date that moves at every build teaches search
	 * engines to ignore all of them.
	 *
	 * @param string[] $taxonomies Taxonomy names.
	 */
	private static function term_entries( array $taxonomies ): array {
		global $wpdb;

		$skip    = array_flip( self::noindex_ids( 'term' ) );
		$floor   = self::template_gmt();
		$entries = array();

		foreach ( $taxonomies as $taxonomy ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one grouped query per taxonomy, read during a background build.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT tt.term_id AS term_id, MAX(p.post_modified_gmt) AS modified FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i p ON p.ID = tr.object_id WHERE tt.taxonomy = %s AND p.post_status = 'publish' GROUP BY tt.term_id",
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$wpdb->posts,
					$taxonomy
				),
				ARRAY_A
			);
			$latest = array();
			foreach ( (array) $rows as $row ) {
				$latest[ (int) $row['term_id'] ] = (string) $row['modified'];
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
				)
			);
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				if ( ! $term instanceof \WP_Term || isset( $skip[ (int) $term->term_id ] ) ) {
					continue;
				}
				$link = get_term_link( $term );
				if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) {
					continue;
				}
				$modified  = isset( $latest[ (int) $term->term_id ] ) ? $latest[ (int) $term->term_id ] : '';
				$entries[] = array(
					'loc'     => Resolver::public_url( $link ),
					'lastmod' => self::w3c( self::later( $modified, $floor ) ),
				);
			}
		}
		return $entries;
	}

	/**
	 * Addresses that belong to no content type: the home page when it is
	 * the list of posts, post type archives, the addresses the owner added,
	 * and whatever the modules add.
	 */
	private static function extra_entries(): array {
		$settings = Settings::all();
		$locs     = array();

		if ( 'page' !== get_option( 'show_on_front' ) ) {
			$locs[] = Resolver::public_url( home_url( '/' ) );
		}

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( empty( $post_type->has_archive ) || ! is_post_type_viewable( $post_type ) || ! self::type_indexable( 'archive:' . $post_type->name ) ) {
				continue;
			}
			$link = get_post_type_archive_link( $post_type->name );
			if ( is_string( $link ) && '' !== $link ) {
				$locs[ 'archive:' . $post_type->name ] = Resolver::public_url( $link );
			}
		}

		foreach ( (array) $settings['sitemaps']['extra_urls'] as $url ) {
			$locs[] = (string) $url;
		}

		/**
		 * Filters the extra addresses of the sitemap. Keys starting with
		 * "archive:" are post type archives; a module removes one by unsetting it.
		 *
		 * @param string[] $locs Absolute URLs.
		 */
		$filtered = apply_filters( 'seosonar_sitemap_extra_urls', $locs );
		$locs     = is_array( $filtered ) ? $filtered : $locs;

		$entries = array();
		$seen    = array();
		foreach ( array_unique( array_filter( $locs, 'is_string' ) ) as $loc ) {
			$loc = esc_url_raw( $loc, array( 'http', 'https' ) );
			if ( '' !== $loc ) {
				$seen[ $loc ] = true;
				$entries[]    = array(
					'loc'     => $loc,
					'lastmod' => '',
				);
			}
		}

		/**
		 * Filters addresses added with their date of change, such as the
		 * pages of a separate front.
		 *
		 * @param array $more Entries: loc (absolute URL), lastmod (W3C date or empty).
		 */
		$more = apply_filters( 'seosonar_sitemap_extra_entries', array() );
		foreach ( is_array( $more ) ? $more : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['loc'] ) || ! is_string( $entry['loc'] ) ) {
				continue;
			}
			$loc = esc_url_raw( $entry['loc'], array( 'http', 'https' ) );
			if ( '' === $loc || isset( $seen[ $loc ] ) ) {
				continue;
			}
			$lastmod      = isset( $entry['lastmod'] ) && is_string( $entry['lastmod'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $entry['lastmod'] ) ? $entry['lastmod'] : '';
			$seen[ $loc ] = true;
			$entries[]    = array(
				'loc'     => $loc,
				'lastmod' => $lastmod,
			);
		}
		return $entries;
	}

	/**
	 * IDs of the items set to noindex in their own SEO panel.
	 *
	 * @param string $object_type post or term.
	 * @return int[]
	 */
	private static function noindex_ids( string $object_type ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, read during a background build.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT object_id FROM %i WHERE object_type = %s AND robots LIKE %s',
				Installer::table(),
				$object_type,
				$wpdb->esc_like( 'noindex' ) . '%'
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/*
	 * Dates.
	 */

	/**
	 * The "pages changed on" date as a GMT date-time, or empty.
	 * When the design of the pages changes, the owner sets this date so
	 * every page is announced as changed that day at the earliest.
	 */
	private static function template_gmt(): string {
		$date = (string) Settings::all()['sitemaps']['template_date'];
		return '' !== $date ? $date . ' 00:00:00' : '';
	}

	/**
	 * The later of two GMT date-times (either may be empty).
	 *
	 * @param string $a Date-time.
	 * @param string $b Date-time.
	 */
	private static function later( string $a, string $b ): string {
		if ( 0 === strpos( $a, '0000' ) ) {
			$a = '';
		}
		return strcmp( $a, $b ) >= 0 ? $a : $b;
	}

	/**
	 * A GMT date-time in the format sitemaps want.
	 *
	 * @param string $gmt Y-m-d H:i:s, GMT.
	 */
	public static function w3c( string $gmt ): string {
		if ( '' === $gmt ) {
			return '';
		}
		$time = strtotime( $gmt . ' UTC' );
		return false === $time ? '' : gmdate( 'Y-m-d\TH:i:s\+00:00', $time );
	}

	/**
	 * Latest date among entries.
	 *
	 * @param array $entries Entries.
	 */
	private static function latest( array $entries ): string {
		$max = '';
		foreach ( $entries as $entry ) {
			if ( ! empty( $entry['lastmod'] ) && strcmp( (string) $entry['lastmod'], $max ) > 0 ) {
				$max = (string) $entry['lastmod'];
			}
		}
		return $max;
	}

	/*
	 * XML and files.
	 */

	/**
	 * Escapes a value for XML.
	 *
	 * @param string $value Value.
	 */
	public static function x( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * A <urlset> document.
	 *
	 * @param array $entries Entries.
	 */
	private static function urlset( array $entries ): string {
		$with_images = false;
		foreach ( $entries as $entry ) {
			if ( ! empty( $entry['image'] ) ) {
				$with_images = true;
				break;
			}
		}

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . ( $with_images ? ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"' : '' ) . '>' . "\n";
		foreach ( $entries as $entry ) {
			$xml .= "\t<url>\n\t\t<loc>" . self::x( (string) $entry['loc'] ) . "</loc>\n";
			if ( ! empty( $entry['lastmod'] ) ) {
				$xml .= "\t\t<lastmod>" . self::x( (string) $entry['lastmod'] ) . "</lastmod>\n";
			}
			if ( ! empty( $entry['image'] ) && is_string( $entry['image'] ) ) {
				$xml .= "\t\t<image:image><image:loc>" . self::x( $entry['image'] ) . "</image:loc></image:image>\n";
			}
			$xml .= "\t</url>\n";
		}
		return $xml . '</urlset>' . "\n";
	}

	/**
	 * Writes the index from the state.
	 *
	 * @param string $dir   Folder.
	 * @param array  $state State.
	 */
	private static function write_index( string $dir, array $state ): bool {
		$base = self::base_url();
		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

		foreach ( $state['types'] as $type ) {
			if ( ! is_array( $type ) || empty( $type['included'] ) || empty( $type['files'] ) || ! is_array( $type['files'] ) ) {
				continue;
			}
			foreach ( $type['files'] as $file => $lastmod ) {
				$xml .= "\t<sitemap>\n\t\t<loc>" . self::x( $base . $file ) . "</loc>\n";
				if ( '' !== (string) $lastmod ) {
					$xml .= "\t\t<lastmod>" . self::x( (string) $lastmod ) . "</lastmod>\n";
				}
				$xml .= "\t</sitemap>\n";
			}
		}

		$extra = (array) Settings::all()['sitemaps']['extra_sitemaps'];

		/**
		 * Filters the sitemaps added to the index from outside WordPress.
		 *
		 * @param string[] $extra Absolute URLs.
		 */
		$filtered = apply_filters( 'seosonar_sitemap_index_entries', $extra );
		foreach ( array_unique( array_filter( is_array( $filtered ) ? $filtered : $extra, 'is_string' ) ) as $url ) {
			$url = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( '' !== $url ) {
				$xml .= "\t<sitemap>\n\t\t<loc>" . self::x( $url ) . "</loc>\n\t</sitemap>\n";
			}
		}

		return self::write( $dir . self::INDEX, $xml . '</sitemapindex>' . "\n" );
	}

	/**
	 * True when a folder accepts new files.
	 *
	 * @param string $dir Folder.
	 */
	private static function writable( string $dir ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- plain check on the plugin's own folder.
		return is_dir( $dir ) && is_writable( $dir );
	}

	/**
	 * Writes a file in one move, and says whether it really happened.
	 * A visitor never sees a half-written file: the content goes to a
	 * temporary file first, which then takes the place of the old one.
	 *
	 * @param string $path    File path.
	 * @param string $content Content.
	 */
	private static function write( string $path, string $content ): bool {
		$tmp = $path . '.tmp';

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- direct writes to the plugin's own folder; failures are checked and reported.
		$bytes = @file_put_contents( $tmp, $content );
		if ( false === $bytes || strlen( $content ) !== $bytes ) {
			@unlink( $tmp );
			return false;
		}
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		// phpcs:enable
		return true;
	}

	/**
	 * Removes the files of a type, except the ones just written.
	 *
	 * @param string   $dir  Folder.
	 * @param string   $slug Type slug.
	 * @param string[] $keep File names to keep.
	 */
	private static function remove_files( string $dir, string $slug, array $keep ): void {
		if ( '' === $dir || '' === $slug ) {
			return;
		}
		$files = glob( $dir . 'sitemap-' . $slug . '-*.xml' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			// "post-page" must not take the files of "post-page_extra" with it.
			if ( 1 === preg_match( '/^sitemap-' . preg_quote( $slug, '/' ) . '-\d+\.xml$/', basename( $file ) ) && ! in_array( basename( $file ), $keep, true ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's own generated file.
				@unlink( $file );
			}
		}
	}

	/**
	 * Removes the files when the sitemaps of this plugin are not in use.
	 */
	public static function clear_when_off(): void {
		if ( ! self::active() ) {
			self::remove_all();
		}
	}

	/**
	 * Removes every file and the folder. Used on uninstall, on deactivation and when the sitemaps are switched off.
	 */
	public static function remove_all(): void {
		$dir = self::dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$files = glob( $dir . 'sitemap*.xml*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's own generated files.
			@unlink( $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's own folder of sitemap files, in uploads; PHP only removes it when it is empty.
		@rmdir( $dir );
	}

	/*
	 * Locking and scheduling.
	 */

	/**
	 * Takes the build lock: one build at a time. Of two builds started at
	 * the same moment one only gets it, also when both find a lock left by
	 * a build that died (1.3.2).
	 *
	 * @return string What to give back when the build ends, or '' when another build is running.
	 */
	private static function lock(): string {
		return \SEOsonar\Store::acquire( self::LOCK, 0, self::LOCK_LIFE );
	}

	/**
	 * Plans the daily full rebuild.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_DAILY );
		}
	}

	/**
	 * Removes the planned rebuilds. Used on deactivation.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_DAILY );
		wp_clear_scheduled_hook( self::CRON_SOON );
	}

	/**
	 * Marks types as changed and plans one rebuild a few minutes later.
	 * A burst of changes (an import, a stock sync) gives a single rebuild.
	 *
	 * @param string[] $keys Type keys.
	 */
	public static function mark( array $keys ): void {
		$keys = array_intersect( $keys, self::keys() );
		if ( empty( $keys ) ) {
			return;
		}
		$dirty  = \SEOsonar\Store::get( self::DIRTY, array() );
		$dirty  = is_array( $dirty ) ? $dirty : array();
		$merged = array_values( array_unique( array_merge( $dirty, $keys ) ) );
		if ( $merged !== $dirty ) {
			\SEOsonar\Store::set( self::DIRTY, $merged, false );
		}
		if ( ! wp_next_scheduled( self::CRON_SOON ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::CRON_SOON );
		}
	}

	/**
	 * Marks everything as changed.
	 */
	public static function mark_all(): void {
		self::mark( self::keys() );
	}

	/**
	 * A post was saved or deleted.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 */
	public static function on_post( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		$keys = array( 'post:' . $post->post_type );
		// The date of a term follows its items.
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$keys[] = self::term_type_key( (string) $taxonomy );
		}
		// A page that changed may have gained or lost a video; a new article belongs to the news.
		if ( self::special_on( self::VIDEO ) ) {
			$keys[] = self::VIDEO;
		}
		if ( News_Sitemap::concerns( $post ) ) {
			$keys[] = self::NEWS;
		}
		self::mark( $keys );
	}

	/**
	 * A term was created, edited or deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_term( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		if ( is_string( $taxonomy ) && '' !== $taxonomy ) {
			self::mark( array( self::term_type_key( $taxonomy ) ) );
		}
	}

	/**
	 * The SEO fields of an item changed (it may have become noindex).
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	public static function on_meta( $object_type, $object_id ): void {
		if ( 'post' === $object_type ) {
			$post = get_post( (int) $object_id );
			if ( $post instanceof \WP_Post ) {

				$keys = array( 'post:' . $post->post_type );
				// A page set to noindex leaves the videos and the news too.
				if ( self::special_on( self::VIDEO ) ) {
					$keys[] = self::VIDEO;
				}
				if ( News_Sitemap::concerns( $post ) ) {
					$keys[] = self::NEWS;
				}
				self::mark( $keys );
			}
		} elseif ( 'term' === $object_type ) {
			$term = get_term( (int) $object_id );
			if ( $term instanceof \WP_Term ) {
				self::mark( array( self::term_type_key( (string) $term->taxonomy ) ) );
			}
		}
	}

	/*
	 * Serving.
	 */

	/**
	 * Adds the index to robots.txt, on sites search engines may visit.
	 *
	 * @param mixed $output robots.txt content.
	 * @param mixed $public Whether the site is public.
	 * @return mixed
	 */
	public static function robots_txt( $output, $public = true ) {
		if ( ! is_string( $output ) || ! $public || Settings::is_forced_noindex() ) {
			return $output;
		}
		$index = self::index_url();
		if ( false === strpos( $output, $index ) ) {
			$output = rtrim( $output ) . "\n\nSitemap: " . $index . "\n";
		}
		return $output;
	}

	/**
	 * The file a request path asks for, or an empty string.
	 * Only names this class writes are accepted; nothing of the request
	 * ever reaches the file system unchecked.
	 *
	 * @param string $path Request path.
	 */
	public static function requested_file( string $path ): string {
		$home = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );
		$home = '/' . trim( $home, '/' );
		$path = '/' . ltrim( $path, '/' );
		if ( '/' !== $home && 0 === strpos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		if ( 1 !== preg_match( '#^/(sitemap(?:-[a-z0-9_]+(?:-[a-z0-9_]+)*-[0-9]{1,5})?\.xml)$#', $path, $m ) ) {
			return '';
		}
		return $m[1];
	}

	/**
	 * Answers /sitemap.xml and its pages by handing out the files.
	 */
	public static function serve(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$file = self::requested_file( (string) wp_parse_url( (string) $uri, PHP_URL_PATH ) );
		$dir  = self::dir();
		if ( '' === $file || '' === $dir ) {
			return;
		}

		// First visit before any build: make the files now.
		if ( self::INDEX === $file && ! is_file( $dir . $file ) && 0 === self::state()['built'] ) {
			self::rebuild();
		}
		if ( ! is_file( $dir . $file ) ) {
			return;
		}

		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: application/xml; charset=UTF-8' );
			header( 'X-Robots-Tag: noindex, follow', true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- the plugin's own generated XML file, name validated above.
		readfile( $dir . $file );
		exit;
	}
}
