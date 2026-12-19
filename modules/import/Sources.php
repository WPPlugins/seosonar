<?php
/**
 * Import: reads what another SEO plugin saved on this site, in the
 * places that plugin keeps it. Nothing of the other plugin is ever
 * changed or removed.
 *
 * The places and names below were taken from the code of each plugin
 * (Yoast SEO, Rank Math, All in One SEO, SEOPress, Redirection). Three
 * redirect managers are paid add-ons whose code is not public (Yoast
 * Premium, All in One SEO Pro): those are read in their known format.
 *
 * The SEO Framework (5.2.1) and Slim SEO (4.11.6) were measured on a
 * real site (17/11/2026): data saved with each plugin's own code, read
 * back from the database, and the tags of the public pages compared
 * before and after the import.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Import;

use SEOsonar\Meta_Store;
use SEOsonar\Modules\Redirects\Rules;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The other plugins, as sources.
 */
final class Sources {

	/**
	 * The sources and their names.
	 *
	 * @return array<string,string>
	 */
	public static function all(): array {
		return array(
			'yoast'       => 'Yoast SEO',
			'rankmath'    => 'Rank Math',
			'aioseo'      => 'All in One SEO',
			'seopress'    => 'SEOPress',
			'tsf'         => 'The SEO Framework',
			'slimseo'     => 'Slim SEO',
			'smartcrawl'  => 'SmartCrawl',
			'siteseo'     => 'SiteSEO',
			'surerank'    => 'SureRank',
			'wpbakery'    => 'WPBakery SEO',
			'redirection' => 'Redirection',
		);
	}

	/**
	 * Where The SEO Framework keeps all it holds for a term, and where
	 * Slim SEO keeps all it holds for a post or a term: one row, a list.
	 */
	const TSF_TERM = 'autodescription-term-settings';
	const SLIM     = 'slim_seo';

	/**
	 * Where SmartCrawl keeps what it holds for every category (one option
	 * for all, by taxonomy then by term), and the names of what it keeps
	 * on a page besides its plain fields.
	 */
	const SMART_TERMS = 'wds_taxonomy_meta';

	/**
	 * Where WPBakery Page Builder keeps what is typed in its own "SEO"
	 * panel for a page: one row, a JSON text (measured with WPBakery 8.0).
	 */
	const WPB = '_wpb_post_custom_seo_settings';

	/**
	 * Where SureRank keeps what is typed for a page or a category: two
	 * rows that are lists (its texts and its canonical address; what it
	 * shows when the page is shared) and two plain marks, "yes" or "no"
	 * (measured with SureRank 1.11.1: its own box sends only the fields
	 * that were changed, and a page saved with nothing typed gets no row).
	 */
	const SURE        = 'surerank_settings_general';
	const SURE_SOCIAL = 'surerank_settings_social';
	const SURE_MARKS  = array( 'surerank_settings_post_no_index', 'surerank_settings_post_no_follow' );

	/**
	 * The one option that holds its settings for the whole site, and what
	 * it gives a page or a category when that option says nothing.
	 */
	const SURE_SITE     = 'surerank_settings';
	const SURE_DEFAULTS = array(
		'separator'        => '-',
		'page_title'       => '%title% - %site_name%',
		'page_description' => '%content%',
	);
	const SMART_MORE  = array( '_wds_opengraph', '_wds_meta-robots-index', '_wds_meta-robots-follow' );

	/**
	 * The names under which a source keeps something for a post or a term.
	 *
	 * @param string $source Source.
	 * @param string $type   post or term.
	 * @return string[]
	 */
	private static function meta_keys( string $source, string $type ): array {
		if ( 'slimseo' === $source ) {
			return array( self::SLIM );
		}
		if ( 'tsf' === $source && 'term' === $type ) {
			return array( self::TSF_TERM );
		}
		if ( 'wpbakery' === $source ) {
			// Its panel exists for pages only.
			return 'post' === $type ? array( self::WPB ) : array();
		}
		if ( 'surerank' === $source ) {
			// The same rows for a page and for a category.
			return array_merge( array( self::SURE, self::SURE_SOCIAL ), self::SURE_MARKS );
		}
		if ( 'smartcrawl' === $source ) {
			// Its categories are not in the table of terms: see term_refs().
			return 'post' === $type ? array_merge( array_values( self::keys( $source ) ), self::SMART_MORE ) : array();
		}
		return array_values( self::keys( $source ) );
	}

	/**
	 * The list a source keeps in one row, read without ever building an
	 * object from it.
	 *
	 * @param string $type post or term.
	 * @param int    $id   Object ID.
	 * @param string $key  Name of the row.
	 * @return array
	 */
	private static function list_of( string $type, int $id, string $key ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the row of another plugin, read only, and never unserialized by WordPress.
		$stored = 'post' === $type ? $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $id, $key ) ) : $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key = %s LIMIT 1", $id, $key ) );
		if ( ! is_string( $stored ) || '' === $stored || strlen( $stored ) > 100000 ) {
			return array();
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- the format the other plugin stores; objects are refused.
		$list = @unserialize( $stored, array( 'allowed_classes' => false ) );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * "Yes", "no" or "as the site says", the way The SEO Framework
	 * keeps it: 1, -1 or 0.
	 *
	 * @param mixed $value Stored value.
	 * @return bool|null True: its "no" is on (noindex). False: forced off. Null: left to the site.
	 */
	private static function qubit( $value ): ?bool {
		$number = is_scalar( $value ) ? (int) $value : 0;
		return 1 === $number ? true : ( -1 === $number ? false : null );
	}

	/**
	 * The fields of a page or a term, by source: our name => theirs.
	 *
	 * @param string $source Source.
	 * @return array<string,string>
	 */
	private static function keys( string $source ): array {
		switch ( $source ) {
			case 'yoast':
				return array(
					'title'              => '_yoast_wpseo_title',
					'description'        => '_yoast_wpseo_metadesc',
					'keyphrase'          => '_yoast_wpseo_focuskw',
					'canonical'          => '_yoast_wpseo_canonical',
					'noindex'            => '_yoast_wpseo_meta-robots-noindex',
					'nofollow'           => '_yoast_wpseo_meta-robots-nofollow',
					'social_title'       => '_yoast_wpseo_opengraph-title',
					'social_description' => '_yoast_wpseo_opengraph-description',
					'social_image_id'    => '_yoast_wpseo_opengraph-image-id',
					'social_image_url'   => '_yoast_wpseo_opengraph-image',
				);
			case 'rankmath':
				return array(
					'title'              => 'rank_math_title',
					'description'        => 'rank_math_description',
					'keyphrase'          => 'rank_math_focus_keyword',
					'canonical'          => 'rank_math_canonical_url',
					'robots'             => 'rank_math_robots',
					'social_title'       => 'rank_math_facebook_title',
					'social_description' => 'rank_math_facebook_description',
					'social_image_id'    => 'rank_math_facebook_image_id',
					'social_image_url'   => 'rank_math_facebook_image',
				);
			case 'tsf':
				return array(
					'title'              => '_genesis_title',
					'description'        => '_genesis_description',
					'canonical'          => '_genesis_canonical_uri',
					'noindex'            => '_genesis_noindex',
					'nofollow'           => '_genesis_nofollow',
					'social_title'       => '_open_graph_title',
					'social_description' => '_open_graph_description',
					'social_image_id'    => '_social_image_id',
					'social_image_url'   => '_social_image_url',
				);
			case 'seopress':
				return array(
					'title'              => '_seopress_titles_title',
					'description'        => '_seopress_titles_desc',
					'keyphrase'          => '_seopress_analysis_target_kw',
					'canonical'          => '_seopress_robots_canonical',
					'noindex'            => '_seopress_robots_index',
					'nofollow'           => '_seopress_robots_follow',
					'social_title'       => '_seopress_social_fb_title',
					'social_description' => '_seopress_social_fb_desc',
					'social_image_url'   => '_seopress_social_fb_img',
				);
			case 'siteseo':
				// It descends from SEOPress: the same fields, under its own names.
				return array(
					'title'              => '_siteseo_titles_title',
					'description'        => '_siteseo_titles_desc',
					'keyphrase'          => '_siteseo_analysis_target_kw',
					'canonical'          => '_siteseo_robots_canonical',
					'noindex'            => '_siteseo_robots_index',
					'nofollow'           => '_siteseo_robots_follow',
					'social_title'       => '_siteseo_social_fb_title',
					'social_description' => '_siteseo_social_fb_desc',
					'social_image_url'   => '_siteseo_social_fb_img',
				);
			case 'smartcrawl':
				return array(
					'title'       => '_wds_title',
					'description' => '_wds_metadesc',
					'keyphrase'   => '_wds_focus-keywords',
					'canonical'   => '_wds_canonical',
					'noindex'     => '_wds_meta-robots-noindex',
					'nofollow'    => '_wds_meta-robots-nofollow',
				);
		}
		return array();
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 */
	private static function has_table( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a look at the schema.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * The posts that hold something of a source, by rising ID.
	 *
	 * @param string $source Source.
	 * @param int    $after  Last ID already read.
	 * @param int    $limit  How many.
	 * @return int[]
	 */
	public static function post_ids( string $source, int $after, int $limit ): array {
		global $wpdb;
		if ( 'aioseo' === $source ) {
			$table = $wpdb->prefix . 'aioseo_posts';
			if ( ! self::has_table( $table ) ) {
				return array();
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table of another plugin, read only.
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE post_id > %d ORDER BY post_id ASC LIMIT %d', $table, $after, $limit ) ) );
		}
		if ( 'wpbakery' === $source ) {
			// WPBakery writes its row on every page saved in its editor, also when nothing was typed in its SEO panel
			// (measured with 8.0: the address of the page and "0" for the pictures are always there). Only the pages
			// whose row says something are listed: the rows are read a few hundred at a time until enough are found.
			$ids  = array();
			$from = $after;
			for ( $turn = 0; $turn < 400 && count( $ids ) < $limit; $turn++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the rows of another plugin, read only.
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value <> '' AND m.post_id > %d AND ( p.ID IS NULL OR p.post_type <> 'revision' ) ORDER BY m.post_id ASC LIMIT 500", self::WPB, $from ), ARRAY_A );
				foreach ( $rows as $row ) {
					$from = (int) $row['post_id'];
					if ( ( empty( $ids ) || end( $ids ) !== $from ) && array() !== self::wpb_said( self::wpb_fields( (string) $row['meta_value'] ) ) ) {
						$ids[] = $from;
						if ( count( $ids ) >= $limit ) {
							break 2;
						}
					}
				}
				if ( count( $rows ) < 500 ) {
					break;
				}
			}
			return $ids;
		}
		$keys = self::meta_keys( $source, 'post' );
		if ( empty( $keys ) ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// A copy WordPress keeps of an older text (a revision) is not a page: Slim SEO writes its row on those copies too
		// (measured with Slim SEO 4.11.6: three pages saved once each left six rows). A row whose post is gone is still listed, to be told.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- read only; one placeholder per field name.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key IN ({$marks}) AND m.meta_value <> '' AND m.post_id > %d AND ( p.ID IS NULL OR p.post_type <> 'revision' ) ORDER BY m.post_id ASC LIMIT %d", array_merge( $keys, array( $after, $limit ) ) ) ) );
	}

	/**
	 * The terms that hold something of a source: "taxonomy:term ID", in a fixed order.
	 *
	 * @param string $source Source.
	 * @return string[]
	 */
	public static function term_refs( string $source ): array {
		global $wpdb;
		$refs = array();
		if ( 'yoast' === $source ) {
			$all = get_option( 'wpseo_taxonomy_meta', array() );
			foreach ( is_array( $all ) ? $all : array() as $taxonomy => $terms ) {
				foreach ( array_keys( is_array( $terms ) ? $terms : array() ) as $term_id ) {
					$refs[] = sanitize_key( (string) $taxonomy ) . ':' . (int) $term_id;
				}
			}
		} elseif ( 'smartcrawl' === $source ) {
			// It writes a row for every category that was saved, even with nothing typed: only those that say something are listed.
			$all = get_option( self::SMART_TERMS, array() );
			foreach ( is_array( $all ) ? $all : array() as $taxonomy => $terms ) {
				foreach ( is_array( $terms ) ? $terms : array() as $term_id => $found ) {
					if ( count( $refs ) < 20000 && array() !== self::smart_term( $found ) ) {
						$refs[] = sanitize_key( (string) $taxonomy ) . ':' . (int) $term_id;
					}
				}
			}
		} elseif ( 'aioseo' === $source ) {
			$table = $wpdb->prefix . 'aioseo_terms';
			if ( self::has_table( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table of another plugin, read only.
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT term_id FROM %i ORDER BY term_id ASC LIMIT 20000', $table ) ) as $term_id ) {
					$refs[] = ':' . (int) $term_id;
				}
			}
		} else {
			$keys = self::meta_keys( $source, 'term' );
			if ( ! empty( $keys ) ) {
				$marks = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- read only; one placeholder per field name.
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT term_id FROM {$wpdb->termmeta} WHERE meta_key IN ({$marks}) AND meta_value <> '' ORDER BY term_id ASC LIMIT 20000", $keys ) ) as $term_id ) {
					$refs[] = ':' . (int) $term_id;
				}
			}
		}
		return $refs;
	}

	/**
	 * What a source holds for one post or term, in our words. Empty
	 * values are left out; "index" and "follow" are only set when the
	 * source says something else than its default.
	 *
	 * @param string $source Source.
	 * @param string $type   post or term.
	 * @param int    $id     Object ID.
	 * @param string $group  Taxonomy, for a Yoast term.
	 * @return array<string,mixed>
	 */
	public static function row( string $source, string $type, int $id, string $group = '' ): array {
		global $wpdb;
		$raw = array();
		if ( 'aioseo' === $source ) {
			$table = $wpdb->prefix . ( 'post' === $type ? 'aioseo_posts' : 'aioseo_terms' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table of another plugin, read only.
			$found = self::has_table( $table ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %d LIMIT 1', $table, 'post' === $type ? 'post_id' : 'term_id', $id ), ARRAY_A ) : null;
			if ( is_array( $found ) ) {
				$phrases = json_decode( (string) ( $found['keyphrases'] ?? '' ), true );
				$raw     = array(
					'title'              => $found['title'] ?? '',
					'description'        => $found['description'] ?? '',
					'canonical'          => $found['canonical_url'] ?? '',
					'keyphrase'          => is_array( $phrases ) && isset( $phrases['focus']['keyphrase'] ) ? $phrases['focus']['keyphrase'] : '',
					'related'            => is_array( $phrases ) && isset( $phrases['additional'] ) && is_array( $phrases['additional'] ) ? array_column( array_filter( $phrases['additional'], 'is_array' ), 'keyphrase' ) : array(),
					'social_title'       => $found['og_title'] ?? '',
					'social_description' => $found['og_description'] ?? '',
					'social_image_url'   => isset( $found['og_image_type'] ) && 'custom_image' === $found['og_image_type'] ? ( $found['og_image_custom_url'] ?? '' ) : '',
				);
				// Their own rule applies only when "use the default" is switched off.
				if ( isset( $found['robots_default'] ) && 0 === (int) $found['robots_default'] ) {
					$raw['index']  = empty( $found['robots_noindex'] );
					$raw['follow'] = empty( $found['robots_nofollow'] );
				}
			}
		} elseif ( 'yoast' === $source && 'term' === $type ) {
			$all   = get_option( 'wpseo_taxonomy_meta', array() );
			$found = is_array( $all ) && isset( $all[ $group ][ $id ] ) && is_array( $all[ $group ][ $id ] ) ? $all[ $group ][ $id ] : array();
			$raw   = array(
				'title'              => $found['wpseo_title'] ?? '',
				'description'        => $found['wpseo_desc'] ?? '',
				'keyphrase'          => $found['wpseo_focuskw'] ?? '',
				'related'            => self::yoast_related( $found['wpseo_focuskeywords'] ?? '' ),
				'canonical'          => $found['wpseo_canonical'] ?? '',
				'social_title'       => $found['wpseo_opengraph-title'] ?? '',
				'social_description' => $found['wpseo_opengraph-description'] ?? '',
				'social_image_url'   => $found['wpseo_opengraph-image'] ?? '',
			);
			if ( isset( $found['wpseo_noindex'] ) && in_array( $found['wpseo_noindex'], array( 'noindex', 'index' ), true ) ) {
				$raw['index'] = 'index' === $found['wpseo_noindex'];
			}
		} elseif ( 'smartcrawl' === $source && 'term' === $type ) {
			$raw = self::smart_term( self::deep( get_option( self::SMART_TERMS, array() ), $group, $id ) );
		} elseif ( 'smartcrawl' === $source ) {
			foreach ( self::keys( $source ) as $ours => $theirs ) {
				$raw[ $ours ] = get_post_meta( $id, $theirs, true );
			}
			// A plain mark for "no"; the opposite mark exists where the whole content type is set to "no".
			$raw += self::smart_marks( $raw['noindex'], get_post_meta( $id, '_wds_meta-robots-index', true ), $raw['nofollow'], get_post_meta( $id, '_wds_meta-robots-follow', true ) );
			$raw += self::smart_social( self::list_of( 'post', $id, '_wds_opengraph' ) );
		} elseif ( 'wpbakery' === $source ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the row of another plugin, read only, as it is stored.
			$raw = 'post' === $type ? self::wpb_said( self::wpb_fields( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $id, self::WPB ) ) ) ) : array();
			if ( isset( $raw['title'] ) ) {
				// Its title is the whole title of the page. SEOsonar adds the name of the site itself: typed at one end, it is taken off.
				$typed        = trim( wp_strip_all_tags( $raw['title'] ) );
				$raw['title'] = Convert::without_site_name( $raw['title'] );
				$raw['plain'] = $raw['title'] === $typed;
			}
		} elseif ( 'surerank' === $source ) {
			$raw = self::sure_said( $type, $id );
		} elseif ( 'slimseo' === $source ) {
			// One list for a post or a term. A title or a description may hold its variables: {{ post.title }}.
			$found = self::list_of( $type, $id, self::SLIM );
			$raw   = array(
				'title'            => $found['title'] ?? '',
				'description'      => $found['description'] ?? '',
				'canonical'        => $found['canonical'] ?? '',
				'social_image_url' => $found['facebook_image'] ?? '',
			);
			// Its "no" is a plain mark: anything that is not one is not read as a "no".
			if ( isset( $found['noindex'] ) && is_scalar( $found['noindex'] ) && ! empty( $found['noindex'] ) ) {
				$raw['index'] = false;
			}
		} elseif ( 'tsf' === $source && 'term' === $type ) {
			$found = self::list_of( 'term', $id, self::TSF_TERM );
			$raw   = array(
				'title'              => $found['doctitle'] ?? '',
				'description'        => $found['description'] ?? '',
				'canonical'          => $found['canonical'] ?? '',
				'social_title'       => $found['og_title'] ?? '',
				'social_description' => $found['og_description'] ?? '',
				'social_image_id'    => $found['social_image_id'] ?? 0,
				'social_image_url'   => $found['social_image_url'] ?? '',
			);
			// Its tick "Remove the site title?" of that category.
			$raw['plain'] = isset( $found['title_no_blog_name'] ) && is_scalar( $found['title_no_blog_name'] ) && 1 === (int) $found['title_no_blog_name'];
			if ( null !== self::qubit( $found['noindex'] ?? 0 ) ) {
				$raw['index'] = ! self::qubit( $found['noindex'] );
			}
			if ( null !== self::qubit( $found['nofollow'] ?? 0 ) ) {
				$raw['follow'] = ! self::qubit( $found['nofollow'] );
			}
		} else {
			$read = 'post' === $type ? 'get_post_meta' : 'get_term_meta';
			foreach ( self::keys( $source ) as $ours => $theirs ) {
				$raw[ $ours ] = $read( $id, $theirs, true );
			}
			if ( 'tsf' === $source ) {
				// Its tick "Remove the site title?" of that page.
				$no_name      = get_post_meta( $id, '_tsf_title_no_blogname', true );
				$raw['plain'] = is_scalar( $no_name ) && 1 === (int) $no_name;
				// 1 is "noindex", -1 is "index whatever the site says", 0 or nothing leaves it to the site.
				if ( null !== self::qubit( $raw['noindex'] ) ) {
					$raw['index'] = ! self::qubit( $raw['noindex'] );
				}
				if ( null !== self::qubit( $raw['nofollow'] ) ) {
					$raw['follow'] = ! self::qubit( $raw['nofollow'] );
				}
			}
			if ( 'yoast' === $source ) {
				// 1 is "no", 2 is "yes", anything else is "as the content type says".
				if ( in_array( (string) $raw['noindex'], array( '1', '2' ), true ) ) {
					$raw['index'] = '2' === (string) $raw['noindex'];
				}
				if ( '1' === (string) $raw['nofollow'] ) {
					$raw['follow'] = false;
				}
			} elseif ( 'seopress' === $source || 'siteseo' === $source ) {
				if ( 'yes' === $raw['noindex'] ) {
					$raw['index'] = false;
				}
				if ( 'yes' === $raw['nofollow'] ) {
					$raw['follow'] = false;
				}
			} elseif ( 'rankmath' === $source && is_array( $raw['robots'] ) && ! empty( $raw['robots'] ) ) {
				if ( in_array( 'noindex', $raw['robots'], true ) || in_array( 'index', $raw['robots'], true ) ) {
					$raw['index'] = ! in_array( 'noindex', $raw['robots'], true );
				}
				if ( in_array( 'nofollow', $raw['robots'], true ) ) {
					$raw['follow'] = false;
				}
			}
			if ( 'siteseo' === $source || 'seopress' === $source ) {
				// The picture it kept from the media library, by its number (SEOPress 10.4 keeps it the same way as SiteSEO).
				$raw['social_image_id'] = $read( $id, '_' . $source . '_social_fb_img_attachment_id', true );
			}
			// Yoast Premium keeps its related keyphrases beside the main one.
			if ( 'yoast' === $source ) {
				$raw['related'] = self::yoast_related( 'post' === $type ? get_post_meta( $id, '_yoast_wpseo_focuskeywords', true ) : '' );
			}
		}

		// Rank Math, SEOPress, SiteSEO and SmartCrawl keep several keyphrases in one field, the main one first.
		if ( in_array( $source, array( 'rankmath', 'seopress', 'siteseo', 'smartcrawl' ), true ) && isset( $raw['keyphrase'] ) && is_string( $raw['keyphrase'] ) ) {
			$all              = array_values( array_filter( array_map( 'trim', explode( ',', $raw['keyphrase'] ) ), 'strlen' ) );
			$raw['keyphrase'] = isset( $all[0] ) ? $all[0] : '';
			$raw['related']   = array_slice( $all, 1 );
		}

		$out = array();
		foreach ( array( 'title', 'description', 'social_title', 'social_description' ) as $field ) {
			$text = isset( $raw[ $field ] ) && is_scalar( $raw[ $field ] ) ? Convert::text( (string) $raw[ $field ], $source, 'title' === $field || 'social_title' === $field ) : '';
			if ( '' !== $text ) {
				$out[ $field ] = $text;
			}
		}
		foreach ( array( 'canonical', 'keyphrase' ) as $field ) {
			if ( isset( $raw[ $field ] ) && is_scalar( $raw[ $field ] ) && '' !== trim( (string) $raw[ $field ] ) ) {
				$out[ $field ] = trim( (string) $raw[ $field ] );
			}
		}
		foreach ( array( 'index', 'follow' ) as $field ) {
			if ( isset( $raw[ $field ] ) ) {
				$out[ $field ] = (bool) $raw[ $field ];
			}
		}
		// Up to four related keyphrases, as plain text, none twice and none the same as the main one.
		$related = array();
		$taken   = isset( $out['keyphrase'] ) ? array( mb_strtolower( $out['keyphrase'] ) ) : array();
		foreach ( isset( $raw['related'] ) && is_array( $raw['related'] ) ? $raw['related'] : array() as $phrase ) {
			$phrase = is_scalar( $phrase ) ? Settings::clean_text( (string) $phrase, 120 ) : '';
			if ( '' !== $phrase && ! in_array( mb_strtolower( $phrase ), $taken, true ) ) {
				$taken[]   = mb_strtolower( $phrase );
				$related[] = $phrase;
			}
		}
		if ( ! empty( $related ) ) {
			$out['related'] = array_slice( $related, 0, count( Meta_Store::related_keys() ) );
		}
		// The picture: its ID when the source kept it, found from its address otherwise.
		$image = isset( $raw['social_image_id'] ) && is_scalar( $raw['social_image_id'] ) ? absint( $raw['social_image_id'] ) : 0;
		if ( $image < 1 && isset( $raw['social_image_url'] ) && is_string( $raw['social_image_url'] ) && '' !== $raw['social_image_url'] ) {
			$image = (int) attachment_url_to_postid( $raw['social_image_url'] );
		}
		if ( $image > 0 && wp_attachment_is_image( $image ) ) {
			$out['social_image'] = $image;
		}
		if ( isset( $out['title'] ) && self::showed_plain( $source, $raw, $out['title'] ) ) {
			$out['plain_title'] = true;
		}
		return $out;
	}

	/**
	 * Whether the other plugin showed that typed title without the name
	 * of the site. SEOsonar adds the name of the site to every title by
	 * one rule; a page that went without it keeps going without it, by
	 * the tick "Leave the site name out of the title of this page", so
	 * that a search engine reads the same title after the move (0.75.0).
	 *
	 * The SEO Framework adds the name of the site to a typed title by
	 * itself, unless told not to for that page or for the whole site. The
	 * others show a typed title as it was typed: it went without the
	 * name of the site when the name was not written in it.
	 *
	 * @param string $source Source.
	 * @param array  $raw    What the source holds, in its own words.
	 * @param string $title  The title as SEOsonar will keep it.
	 */
	private static function showed_plain( string $source, array $raw, string $title ): bool {
		if ( 'tsf' === $source ) {
			$site = get_option( 'autodescription-site-settings', array() );
			return ! empty( $raw['plain'] ) || ( is_array( $site ) && isset( $site['title_rem_additions'] ) && is_scalar( $site['title_rem_additions'] ) && 1 === (int) $site['title_rem_additions'] );
		}
		if ( 'wpbakery' === $source ) {
			return ! empty( $raw['plain'] );
		}
		// Read once more without taking the name of the site off its ends: the same text means there was none to take off.
		$whole = isset( $raw['title'] ) && is_scalar( $raw['title'] ) ? Convert::text( (string) $raw['title'], $source, false ) : '';
		return $whole === $title && false === strpos( $whole, '%sitename%' );
	}

	/**
	 * What SureRank gives every page of the site by its settings: the
	 * template of the titles, the one of the descriptions and the sign
	 * between the parts of a title, with its own defaults where the
	 * option says nothing.
	 *
	 * @return array{separator:string,page_title:string,page_description:string,saved:bool}
	 */
	private static function sure_site(): array {
		$stored = get_option( self::SURE_SITE, null );
		$out    = self::SURE_DEFAULTS;
		foreach ( array_keys( $out ) as $name ) {
			if ( is_array( $stored ) && isset( $stored[ $name ] ) && is_string( $stored[ $name ] ) && '' !== trim( $stored[ $name ] ) && strlen( $stored[ $name ] ) <= 4000 ) {
				$out[ $name ] = trim( $stored[ $name ] );
			}
		}
		$out['saved'] = is_array( $stored );
		return $out;
	}

	/**
	 * What was typed in SureRank for one page or one category, under our
	 * names and still in its own words.
	 *
	 * Its box stores only what was changed. Other ways to fill its rows
	 * (its own imports, its bulk tools) may copy into a page what the
	 * site already gives it: its template of the titles, its template of
	 * the descriptions, the address of the page itself as "canonical". A
	 * value that only repeats what the page gets anyway is not something
	 * typed for that page, and is left out.
	 *
	 * @param string $type post or term.
	 * @param int    $id   Object ID.
	 * @return array<string,mixed>
	 */
	private static function sure_said( string $type, int $id ): array {
		$general = self::list_of( $type, $id, self::SURE );
		$social  = self::list_of( $type, $id, self::SURE_SOCIAL );
		$text    = static function ( array $list, string $name ): string {
			return isset( $list[ $name ] ) && is_string( $list[ $name ] ) ? trim( $list[ $name ] ) : '';
		};
		$site         = self::sure_site();
		$titles       = array( $site['page_title'], self::SURE_DEFAULTS['page_title'], '%term_title% - %site_name%' );
		$descriptions = array( $site['page_description'], self::SURE_DEFAULTS['page_description'], '%term_description%' );

		$title       = $text( $general, 'page_title' );
		$description = $text( $general, 'page_description' );
		$canonical   = $text( $general, 'canonical_url' );
		if ( '' !== $canonical ) {
			$own = 'post' === $type ? get_permalink( $id ) : get_term_link( $id );
			if ( is_string( $own ) && untrailingslashit( $own ) === untrailingslashit( $canonical ) ) {
				$canonical = '';
			}
		}
		$social_title       = $text( $social, 'facebook_title' );
		$social_description = $text( $social, 'facebook_description' );

		$raw = array(
			'title'              => in_array( $title, $titles, true ) ? '' : $title,
			'description'        => in_array( $description, $descriptions, true ) ? '' : $description,
			'canonical'          => $canonical,
			'keyphrase'          => $text( $general, 'focus_keyword' ),
			// What is shown when the page is shared is its own only when it says something else than the page.
			'social_title'       => $social_title === $title || in_array( $social_title, $titles, true ) ? '' : $social_title,
			'social_description' => $social_description === $description || in_array( $social_description, $descriptions, true ) ? '' : $social_description,
			'social_image_id'    => isset( $social['facebook_image_id'] ) && is_scalar( $social['facebook_image_id'] ) ? $social['facebook_image_id'] : 0,
			'social_image_url'   => $text( $social, 'facebook_image_url' ),
		);

		// Two plain marks: "yes" switches indexing (or following the links) off for the page, "no" forces it on whatever the site says.
		$read = 'post' === $type ? 'get_post_meta' : 'get_term_meta';
		foreach ( array( 'index', 'follow' ) as $place => $ours ) {
			$mark = $read( $id, self::SURE_MARKS[ $place ], true );
			if ( 'yes' === $mark || 'no' === $mark ) {
				$raw[ $ours ] = 'no' === $mark;
			}
		}
		return $raw;
	}

	/**
	 * How many published pages hold, in WPBakery's own SEO panel, a text
	 * that SEOsonar does not have: what an import would bring over. On a
	 * site where SEOsonar writes the tags, those texts are shown nowhere.
	 * Counted over the first 2,000 pages whose panel says something, and
	 * kept an hour: it is counted again as soon as a panel of WPBakery is
	 * saved, an import ends or the settings are saved.
	 */
	public static function wpbakery_waiting(): int {
		$kept = \SEOsonar\Store::get_temp( \SEOsonar\Wpbakery_Seo::TEMP );
		if ( is_numeric( $kept ) ) {
			return max( 0, (int) $kept );
		}
		$count = 0;
		$after = 0;
		for ( $turn = 0; $turn < 10; $turn++ ) {
			$ids = self::post_ids( 'wpbakery', $after, 200 );
			foreach ( $ids as $id ) {
				$after = $id;
				if ( 'publish' !== get_post_status( $id ) ) {
					continue;
				}
				$theirs = self::row( 'wpbakery', 'post', $id );
				$ours   = Meta_Store::get( 'post', $id );
				foreach ( $theirs as $field => $value ) {
					if ( 'plain_title' === $field ) {
						// Not a text: how the title was shown.
						continue;
					}
					$held = in_array( $field, array( 'title', 'description' ), true ) ? (string) $ours[ $field ] : ( isset( $ours['extra'][ $field ] ) ? (string) $ours['extra'][ $field ] : '' );
					if ( '' === $held ) {
						++$count;
						break;
					}
				}
			}
			if ( count( $ids ) < 200 ) {
				break;
			}
		}
		\SEOsonar\Store::set_temp( \SEOsonar\Wpbakery_Seo::TEMP, $count, HOUR_IN_SECONDS );
		return $count;
	}

	/**
	 * What WPBakery keeps for a page, read from its JSON text. Never more
	 * than plain texts and numbers: anything else in the row is left out.
	 *
	 * @param string $stored The row, as stored.
	 * @return array<string,string>
	 */
	private static function wpb_fields( string $stored ): array {
		if ( '' === $stored || strlen( $stored ) > 100000 ) {
			return array();
		}
		$list = json_decode( $stored, true, 4 );
		if ( ! is_array( $list ) ) {
			// Written by hand with its quotes escaped, as WordPress escapes what a form sends.
			$list = json_decode( stripslashes( $stored ), true, 4 );
		}
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $name => $value ) {
			if ( is_string( $name ) && is_scalar( $value ) && strlen( $name ) <= 60 ) {
				$out[ $name ] = trim( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * What such a row says, in our words; nothing when its panel was left
	 * empty. Its panel has one set of fields for Facebook and one for X:
	 * the first one that is filled is taken. It copies the title and the
	 * description into them by itself (measured): a social text that only
	 * repeats the title or the description is not kept, SEOsonar shares
	 * the title and the description when nothing else is written.
	 *
	 * @param array<string,string> $found What wpb_fields() read.
	 * @return array<string,mixed>
	 */
	private static function wpb_said( array $found ): array {
		$first = static function ( string ...$names ) use ( $found ): string {
			foreach ( $names as $name ) {
				if ( isset( $found[ $name ] ) && '' !== $found[ $name ] ) {
					return $found[ $name ];
				}
			}
			return '';
		};
		$raw = array(
			'title'              => $first( 'title' ),
			'description'        => $first( 'description' ),
			'keyphrase'          => $first( 'focus-keyphrase' ),
			'social_title'       => $first( 'social-title-facebook', 'social-title-x' ),
			'social_description' => $first( 'social-description-facebook', 'social-description-x' ),
			'social_image_id'    => 0,
		);
		foreach ( array( 'social-image-facebook', 'social-image-x', 'social-image-twitter' ) as $name ) {
			if ( 0 === $raw['social_image_id'] && isset( $found[ $name ] ) && ctype_digit( $found[ $name ] ) && (int) $found[ $name ] > 0 ) {
				$raw['social_image_id'] = (int) $found[ $name ];
			}
		}
		if ( $raw['social_title'] === $raw['title'] ) {
			$raw['social_title'] = '';
		}
		if ( $raw['social_description'] === $raw['description'] ) {
			$raw['social_description'] = '';
		}
		return array_filter( $raw );
	}

	/**
	 * "Index" and "follow" the way SmartCrawl keeps them: a mark for "no",
	 * and, where the whole content type or taxonomy is set to "no", the
	 * opposite mark that brings one item back.
	 *
	 * @param mixed $noindex  Its "noindex" mark.
	 * @param mixed $index    Its "index anyway" mark.
	 * @param mixed $nofollow Its "nofollow" mark.
	 * @param mixed $follow   Its "follow anyway" mark.
	 * @return array{index?:bool,follow?:bool}
	 */
	private static function smart_marks( $noindex, $index, $nofollow, $follow ): array {
		$on  = static function ( $mark ): bool {
			return is_scalar( $mark ) && ! empty( $mark );
		};
		$out = array();
		if ( $on( $noindex ) || $on( $index ) ) {
			$out['index'] = ! $on( $noindex );
		}
		if ( $on( $nofollow ) || $on( $follow ) ) {
			$out['follow'] = ! $on( $nofollow );
		}
		return $out;
	}

	/**
	 * What SmartCrawl keeps for sharing: a title, a description and
	 * pictures, each a number of the media library or an address.
	 *
	 * @param mixed $found Its list.
	 * @return array<string,mixed>
	 */
	private static function smart_social( $found ): array {
		if ( ! is_array( $found ) || ( isset( $found['disabled'] ) && is_scalar( $found['disabled'] ) && ! empty( $found['disabled'] ) ) ) {
			return array();
		}
		$out   = array(
			'social_title'       => $found['title'] ?? '',
			'social_description' => $found['description'] ?? '',
		);
		$first = isset( $found['images'] ) && is_array( $found['images'] ) ? reset( $found['images'] ) : '';
		if ( is_scalar( $first ) && is_numeric( $first ) ) {
			$out['social_image_id'] = (int) $first;
		} elseif ( is_string( $first ) ) {
			$out['social_image_url'] = $first;
		}
		return $out;
	}

	/**
	 * On the page of a category or a tag, SmartCrawl's "category" and
	 * "tag" are the name of that term (its own templates for taxonomies
	 * are written with them). On a page they are the categories of the
	 * page: so this is only applied to what belongs to a taxonomy.
	 *
	 * @param mixed $text A title or a description of a term or of a taxonomy.
	 * @return mixed The same, with those two written as the name of the term.
	 */
	private static function smart_words( $text ) {
		return is_string( $text ) ? str_ireplace( array( '%%category%%', '%%tag%%' ), '%%term_title%%', $text ) : $text;
	}

	/**
	 * What SmartCrawl keeps for one category, in the words row() reads.
	 * Empty when it says nothing.
	 *
	 * @param mixed $found Its list for the term.
	 * @return array<string,mixed>
	 */
	private static function smart_term( $found ): array {
		if ( ! is_array( $found ) ) {
			return array();
		}
		$raw  = array(
			'title'       => $found['wds_title'] ?? '',
			'description' => $found['wds_desc'] ?? '',
			'canonical'   => $found['wds_canonical'] ?? '',
		);
		$raw += self::smart_marks( $found['wds_noindex'] ?? '', $found['wds_override_noindex'] ?? '', $found['wds_nofollow'] ?? '', $found['wds_override_nofollow'] ?? '' );
		$raw += self::smart_social( $found['opengraph'] ?? array() );
		foreach ( array( 'title', 'description', 'social_title', 'social_description' ) as $field ) {
			$raw[ $field ] = self::smart_words( $raw[ $field ] ?? '' );
		}
		foreach ( $raw as $value ) {
			if ( is_bool( $value ) || ( is_scalar( $value ) && '' !== trim( (string) $value ) && 0 !== $value ) ) {
				return $raw;
			}
		}
		return array();
	}

	/**
	 * The related keyphrases Yoast Premium keeps: a JSON list of
	 * {"keyword": …, "score": …}.
	 *
	 * @param mixed $raw Stored value.
	 * @return string[]
	 */
	private static function yoast_related( $raw ): array {
		$list = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : null );
		$out  = array();
		foreach ( is_array( $list ) ? array_slice( $list, 0, 20 ) : array() as $item ) {
			if ( is_array( $item ) && isset( $item['keyword'] ) && is_string( $item['keyword'] ) ) {
				$out[] = $item['keyword'];
			}
		}
		return $out;
	}

	/**
	 * The separator and the templates of a source, in our words.
	 *
	 * @param string $source Source.
	 * @return array{separator:string,types:array<string,array{title?:string,description?:string}>}
	 */
	public static function settings( string $source ): array {
		$separator = '';
		$types     = array();
		$post_keys = array();
		$tax_keys  = array();
		foreach ( array_keys( \SEOsonar\Settings::type_keys() ) as $key ) {
			if ( 0 === strpos( $key, 'post:' ) ) {
				$post_keys[ substr( $key, 5 ) ] = $key;
			} elseif ( 0 === strpos( $key, 'tax:' ) ) {
				$tax_keys[ substr( $key, 4 ) ] = $key;
			}
		}
		$pick = static function ( $value ) {
			return is_scalar( $value ) ? (string) $value : '';
		};
		$read = array();

		if ( 'yoast' === $source ) {
			$o    = get_option( 'wpseo_titles', array() );
			$o    = is_array( $o ) ? $o : array();
			$map  = array( 'sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':', 'sc-middot' => '·', 'sc-bull' => '•', 'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|', 'sc-tilde' => '~', 'sc-laquo' => '«', 'sc-raquo' => '»', 'sc-lt' => '<', 'sc-gt' => '>' );
			$name = $pick( $o['separator'] ?? '' );
			$separator = $map[ $name ] ?? '';
			foreach ( $post_keys as $pt => $key ) {
				$read[ $key ] = array( $pick( $o[ 'title-' . $pt ] ?? '' ), $pick( $o[ 'metadesc-' . $pt ] ?? '' ) );
			}
			foreach ( $tax_keys as $tax => $key ) {
				$read[ $key ] = array( $pick( $o[ 'title-tax-' . $tax ] ?? '' ), $pick( $o[ 'metadesc-tax-' . $tax ] ?? '' ) );
			}
		} elseif ( 'rankmath' === $source ) {
			$o         = get_option( 'rank-math-options-titles', array() );
			$o         = is_array( $o ) ? $o : array();
			$separator = $pick( $o['title_separator'] ?? '' );
			foreach ( $post_keys as $pt => $key ) {
				$read[ $key ] = array( $pick( $o[ 'pt_' . $pt . '_title' ] ?? '' ), $pick( $o[ 'pt_' . $pt . '_description' ] ?? '' ) );
			}
			foreach ( $tax_keys as $tax => $key ) {
				$read[ $key ] = array( $pick( $o[ 'tax_' . $tax . '_title' ] ?? '' ), $pick( $o[ 'tax_' . $tax . '_description' ] ?? '' ) );
			}
		} elseif ( 'aioseo' === $source ) {
			// It stores text (JSON). An option that holds anything else is not read.
			$main      = get_option( 'aioseo_options', '' );
			$main      = is_string( $main ) ? json_decode( $main, true ) : null;
			$dynamic   = get_option( 'aioseo_options_dynamic', '' );
			$dynamic   = is_string( $dynamic ) ? json_decode( $dynamic, true ) : null;
			$separator = $pick( $main['searchAppearance']['global']['separator'] ?? '' );
			foreach ( $post_keys as $pt => $key ) {
				$read[ $key ] = array( $pick( $dynamic['searchAppearance']['postTypes'][ $pt ]['title'] ?? '' ), $pick( $dynamic['searchAppearance']['postTypes'][ $pt ]['metaDescription'] ?? '' ) );
			}
			foreach ( $tax_keys as $tax => $key ) {
				$read[ $key ] = array( $pick( $dynamic['searchAppearance']['taxonomies'][ $tax ]['title'] ?? '' ), $pick( $dynamic['searchAppearance']['taxonomies'][ $tax ]['metaDescription'] ?? '' ) );
			}
		} elseif ( 'tsf' === $source ) {
			// It has no templates: a title is the name of the page, a sign, the name of the site. Its sign is kept by name.
			$o         = get_option( 'autodescription-site-settings', array() );
			$signs     = array( 'hyphen' => '-', 'pipe' => '|', 'ndash' => '–', 'mdash' => '—', 'bull' => '•', 'middot' => '·', 'lsaquo' => '‹', 'rsaquo' => '›', 'frasl' => '⁄', 'laquo' => '«', 'raquo' => '»', 'le' => '≤', 'ge' => '≥', 'lt' => '<', 'gt' => '>' );
			$name      = is_array( $o ) ? $pick( $o['title_separator'] ?? '' ) : '';
			$separator = $signs[ $name ] ?? '';
		} elseif ( 'surerank' === $source ) {
			// One template of the titles and one of the descriptions for every kind of page and every taxonomy (measured with
			// SureRank 1.11.1: a category with nothing typed follows the same template as a page). Where its option was never
			// saved, its own defaults are what the site shows: they are read as long as SureRank left something typed on the site.
			$site = self::sure_site();
			if ( $site['saved'] || ! empty( self::post_ids( $source, 0, 1 ) ) || ! empty( self::term_refs( $source ) ) ) {
				$separator = $site['separator'];
				foreach ( array_merge( array_values( $post_keys ), array_values( $tax_keys ) ) as $key ) {
					$read[ $key ] = array( $site['page_title'], $site['page_description'] );
				}
			}
		} elseif ( 'slimseo' === $source ) {
			// One option, a list by content type and by taxonomy. Its sign is the one of the theme: nothing to take.
			$o = get_option( 'slim_seo', array() );
			$o = is_array( $o ) ? $o : array();
			foreach ( $post_keys as $pt => $key ) {
				$read[ $key ] = array( $pick( self::deep( $o, $pt, 'title' ) ), $pick( self::deep( $o, $pt, 'description' ) ) );
			}
			foreach ( $tax_keys as $tax => $key ) {
				// A taxonomy named like a content type keeps the settings of the content type: left as it is.
				if ( ! isset( $post_keys[ $tax ] ) ) {
					$read[ $key ] = array( $pick( self::deep( $o, $tax, 'title' ) ), $pick( self::deep( $o, $tax, 'description' ) ) );
				}
			}
		} elseif ( 'smartcrawl' === $source ) {
			// One flat option: "title-post", "metadesc-post", "title-category"… Its sign: the one typed, or else the one chosen by name.
			$o         = get_option( 'wds_onpage_options', array() );
			$o         = is_array( $o ) ? $o : array();
			$signs     = array( 'dot' => '·', 'dot-l' => '•', 'dash' => '-', 'dash-l' => '—', 'pipe' => '|', 'forward-slash' => '/', 'back-slash' => '\\', 'tilde' => '~', 'greater-than' => '>', 'less-than' => '<', 'caret-right' => '›', 'caret-left' => '‹', 'arrow-right' => '→', 'arrow-left' => '←' );
			$typed     = trim( $pick( $o['separator'] ?? '' ) );
			$separator = '' !== $typed ? $typed : ( $signs[ $pick( $o['preset-separator'] ?? '' ) ] ?? '' );
			foreach ( $post_keys as $pt => $key ) {
				$read[ $key ] = array( $pick( $o[ 'title-' . $pt ] ?? '' ), $pick( $o[ 'metadesc-' . $pt ] ?? '' ) );
			}
			foreach ( $tax_keys as $tax => $key ) {
				// A taxonomy named like a content type shares its two names: left as it is.
				if ( ! isset( $post_keys[ $tax ] ) ) {
					$read[ $key ] = array( self::smart_words( $pick( $o[ 'title-' . $tax ] ?? '' ) ), self::smart_words( $pick( $o[ 'metadesc-' . $tax ] ?? '' ) ) );
				}
			}
		} elseif ( 'siteseo' === $source ) {
			$o         = get_option( 'siteseo_titles_option_name', array() );
			$o         = is_array( $o ) ? $o : array();
			$separator = $pick( $o['titles_sep'] ?? '' );
			foreach ( $post_keys as $pt => $key ) {
				$read[ $key ] = array( $pick( self::deep( $o, 'titles_single_titles', $pt, 'title' ) ), $pick( self::deep( $o, 'titles_single_titles', $pt, 'description' ) ) );
			}
			foreach ( $tax_keys as $tax => $key ) {
				$read[ $key ] = array( $pick( self::deep( $o, 'titles_tax_titles', $tax, 'title' ) ), $pick( self::deep( $o, 'titles_tax_titles', $tax, 'description' ) ) );
			}
		} elseif ( 'seopress' === $source ) {
			$o         = get_option( 'seopress_titles_option_name', array() );
			$o         = is_array( $o ) ? $o : array();
			$separator = $pick( $o['seopress_titles_sep'] ?? '' );
			foreach ( $post_keys as $pt => $key ) {
				$read[ $key ] = array( $pick( self::deep( $o, 'seopress_titles_single_titles', $pt, 'title' ) ), $pick( self::deep( $o, 'seopress_titles_single_titles', $pt, 'description' ) ) );
			}
			foreach ( $tax_keys as $tax => $key ) {
				$read[ $key ] = array( $pick( self::deep( $o, 'seopress_titles_tax_titles', $tax, 'title' ) ), $pick( self::deep( $o, 'seopress_titles_tax_titles', $tax, 'description' ) ) );
			}
		}

		foreach ( $read as $key => $pair ) {
			$title = Convert::text( $pair[0], $source, true );
			$desc  = Convert::text( $pair[1], $source, false );
			if ( '' !== $title || '' !== $desc ) {
				$types[ $key ] = array_filter(
					array(
						'title'       => $title,
						'description' => $desc,
					),
					'strlen'
				);
			}
		}
		$separator = trim( html_entity_decode( $separator, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return array(
			// Only a separator SEOsonar offers is taken; any other leaves ours as it is.
			'separator' => in_array( $separator, \SEOsonar\Settings::SEPARATORS, true ) ? $separator : '',
			'types'     => $types,
		);
	}

	/**
	 * A rule of another plugin that sends every address starting with,
	 * ending with or holding some words to one fixed place, as a pattern
	 * of ours.
	 *
	 * Those plugins compare the words with the address and send the
	 * visitor to the place given, whatever the rest of the address is.
	 * A pattern of ours puts the new place where the pattern matched: so
	 * the pattern takes the whole address, and nothing of it is left
	 * around the new place. (Until 0.59.0 the pattern was the words
	 * alone: "/sale/promo/shoes" went to "/sale//new-place//shoes".)
	 *
	 * @param string $words What the address is compared with.
	 * @param string $how   start, end or contains.
	 */
	public static function whole( string $words, string $how ): string {
		if ( 'start' === $how ) {
			// Those plugins read an address without its first slash.
			return '^/?' . preg_quote( ltrim( $words, '/' ), '#' ) . '.*$';
		}
		if ( 'end' === $how ) {
			return '^.*' . preg_quote( rtrim( $words, '/' ), '#' ) . '/?$';
		}
		return '^.*' . preg_quote( $words, '#' ) . '.*$';
	}

	/**
	 * A value some levels down in what another plugin stored. A level that
	 * is not a list (an option can hold anything) gives nothing, never an
	 * error.
	 *
	 * @param mixed      $list    What was stored.
	 * @param string|int ...$path The names to follow, one per level.
	 * @return mixed The value, or an empty string.
	 */
	private static function deep( $list, ...$path ) {
		foreach ( $path as $step ) {
			if ( ! is_array( $list ) || ! array_key_exists( $step, $list ) ) {
				return '';
			}
			$list = $list[ $step ];
		}
		return $list;
	}

	/**
	 * A pattern written for a plugin that reads an address without its
	 * first slash ("^old/(.*)"), made right for ours, which reads it
	 * with that slash.
	 *
	 * @param string $pattern Their pattern.
	 */
	public static function anchored( string $pattern ): string {
		return 1 === preg_match( '~^\^(?!/|\\/|\(|\.|\[)~', $pattern ) ? '^/?' . substr( $pattern, 1 ) : $pattern;
	}

	/**
	 * A pattern SmartCrawl compared with the whole address of a visit
	 * ("https://site.com/old/(.*)"), made right for ours, which is
	 * compared with the path alone ("/old/x").
	 *
	 * Two forms can be said safely. A pattern that starts with "anything"
	 * (a dot and a star, then "/old/…") already takes the start of the
	 * address: it is kept.
	 * A pattern that starts with the address of this site has that part
	 * taken off. Any other pattern is not brought: one written as a path
	 * ("/old/(.*)") never matched a whole address there, and one of
	 * another site is not ours to apply.
	 *
	 * @param string $pattern Their pattern.
	 * @return string Ours, from the first to the last sign of the path, or empty.
	 */
	public static function from_url( string $pattern ): string {
		$body = 0 === strpos( $pattern, '^' ) ? substr( $pattern, 1 ) : $pattern;
		$body = '$' === substr( $body, -1 ) && '\\$' !== substr( $body, -2 ) ? substr( $body, 0, -1 ) : $body;
		if ( '' === $body ) {
			return '';
		}
		if ( 1 === preg_match( '~^\.[*+]~', $body ) ) {
			return '^' . $body . '$';
		}
		$home = wp_parse_url( home_url( '/' ) );
		$host = is_array( $home ) && isset( $home['host'] ) ? (string) preg_replace( '~^www\.~i', '', $home['host'] ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) : '';
		if ( '' === $host ) {
			return '';
		}
		// Each sign of the name of the site, written as it is or with the backslash a pattern puts before a dot.
		$name = '';
		foreach ( str_split( $host ) as $sign ) {
			$name .= ctype_alnum( $sign ) ? $sign : '\\\\?' . preg_quote( $sign, '~' );
		}
		if ( 1 !== preg_match( '~^(?:\(\?:https\?\)|https\?|https|http):(?:\\\\?/){2}(?:www\\\\?\.)?' . $name . '~i', $body, $found ) ) {
			return '';
		}
		$rest = substr( $body, strlen( $found[0] ) );
		// What follows must be a path, as it is written or as a pattern.
		return 1 === preg_match( '~^(/|\\\\/|\(|\[|\.)~', $rest ) ? '^' . $rest . '$' : '';
	}

	/**
	 * Where a redirection of SmartCrawl sends: an address, or a page of
	 * the site kept by its number.
	 *
	 * @param mixed $stored What its table holds (JSON).
	 * @return string|null The place; empty when none is given; null when the page is gone or the place is not an address.
	 */
	private static function smart_place( $stored ): ?string {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		$place = json_decode( $stored, true );
		if ( is_array( $place ) ) {
			$id   = isset( $place['id'] ) && is_scalar( $place['id'] ) ? (int) $place['id'] : 0;
			$link = $id > 0 && get_post( $id ) instanceof \WP_Post ? get_permalink( $id ) : '';
			return is_string( $link ) && '' !== $link ? $link : null;
		}
		// It keeps a place as a full address or as a path that starts with a slash: anything else is not a place.
		$place = is_string( $place ) ? trim( $place ) : '';
		return 1 === preg_match( '~^(https?://|/)~i', $place ) ? $place : ( '' === $place ? '' : null );
	}

	/**
	 * The pages and categories that send their own visitors elsewhere,
	 * as rules: the address of each, the place it sends to.
	 *
	 * @param callable $add    Adds a rule.
	 * @param string   $type   post or term.
	 * @param array    $places Object ID => array( place, code ).
	 */
	private static function own_redirects( callable $add, string $type, array $places ): void {
		foreach ( $places as $id => $place ) {
			list( $to, $code ) = $place;
			if ( ! is_string( $to ) || 1 !== preg_match( '~^(https?://|/)~i', trim( $to ) ) ) {
				continue;
			}
			if ( 'post' === $type ) {
				$post = get_post( (int) $id );
				$kind = $post instanceof \WP_Post ? get_post_type_object( $post->post_type ) : null;
				$link = $post instanceof \WP_Post && 'publish' === $post->post_status && $kind && is_post_type_viewable( $kind ) ? get_permalink( $post ) : '';
			} else {
				$term = get_term( (int) $id );
				$link = $term instanceof \WP_Term ? get_term_link( $term ) : '';
			}
			$path = is_string( $link ) && '' !== $link ? (string) wp_parse_url( $link, PHP_URL_PATH ) : '';
			if ( '' !== $path && '/' !== $path ) {
				$add( $path, trim( $to ), $code, Rules::EXACT, true );
			}
		}
	}

	/**
	 * The pages and the categories that send their own visitors elsewhere,
	 * switched on one by one in the SEO box of SEOPress or of SiteSEO, which
	 * descends from it: the same rows under each one's own names.
	 *
	 * @param callable $add    Adds one rule.
	 * @param string   $prefix Start of the names of the rows: "_seopress_redirections_" or "_siteseo_redirections_".
	 */
	private static function box_redirects( callable $add, string $prefix ): void {
		global $wpdb;
		foreach ( array( 'post' => array( $wpdb->postmeta, 'post_id', 'get_post_meta' ), 'term' => array( $wpdb->termmeta, 'term_id', 'get_term_meta' ) ) as $type => $where ) {
			list( $table, $column, $read ) = $where;
			$places                        = array();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read only.
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT %i FROM %i WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' ORDER BY %i ASC LIMIT 5000", $column, $table, $prefix . 'enabled', $column ) ) as $id ) {
				$id = (int) $id;
				// An entry of the list of redirections of SEOPress carries the same rows: it is read with that list, not here.
				if ( 'post' === $type && 'seopress_404' === get_post_type( $id ) ) {
					continue;
				}
				// One it applies only to visitors who are logged in, or only to those who are not, is not a rule for everybody: left there.
				if ( in_array( $read( $id, $prefix . 'logged_status', true ), array( 'only_logged_in', 'only_not_logged_in' ), true ) ) {
					continue;
				}
				$code          = $read( $id, $prefix . 'type', true );
				$places[ $id ] = array( $read( $id, $prefix . 'value', true ), is_scalar( $code ) && (int) $code > 0 ? (int) $code : 301 );
			}
			self::own_redirects( $add, $type, $places );
		}
	}

	/**
	 * The redirections a source holds, as rules of ours.
	 *
	 * @param string $source Source.
	 * @return array<int,array{source:string,target:string,code:int,kind:int}>
	 */
	public static function redirects( string $source ): array {
		global $wpdb;
		$out = array();
		$add = static function ( $from, $to, $code, int $kind, bool $live = false, bool $on = true ) use ( &$out ) {
			$code = in_array( (int) $code, Rules::CODES, true ) ? (int) $code : ( 451 === (int) $code || 404 === (int) $code ? 410 : 301 );
			if ( is_string( $from ) && '' !== trim( $from ) && count( $out ) < 5000 ) {
				$from = trim( $from );
				$rule = array(
					// The other plugins write a path without its first slash.
					'source' => Rules::REGEX === $kind || 1 === preg_match( '~^(/|https?://)~i', $from ) ? $from : '/' . $from,
					'target' => is_string( $to ) ? ( '' === trim( $to ) || 1 === preg_match( '~^(/|https?://)~i', trim( $to ) ) ? trim( $to ) : '/' . trim( $to ) ) : '',
					'code'   => $code,
					'kind'   => $kind,
				);
				// A page its owner chose to send elsewhere: the rule hides that live page on purpose.
				if ( $live ) {
					$rule['allow_live'] = true;
				}
				if ( ! $on ) {
					$rule['enabled'] = false;
				}
				$out[] = $rule;
			}
		};

		if ( 'rankmath' === $source ) {
			$table = $wpdb->prefix . 'rank_math_redirections';
			if ( self::has_table( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table of another plugin, read only.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT sources, url_to, header_code FROM %i WHERE status = %s LIMIT 5000', $table, 'active' ), ARRAY_A ) as $row ) {
					// Their list of old addresses: read without ever building an object from it.
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- the format Rank Math stores; objects are refused.
					$sources = @unserialize( (string) $row['sources'], array( 'allowed_classes' => false ) );
					foreach ( is_array( $sources ) ? $sources : array() as $one ) {
						$pattern = is_array( $one ) && isset( $one['pattern'] ) && is_string( $one['pattern'] ) ? $one['pattern'] : '';
						$how     = is_array( $one ) && isset( $one['comparison'] ) ? (string) $one['comparison'] : 'exact';
						if ( 'regex' === $how ) {
							$add( self::anchored( $pattern ), $row['url_to'], $row['header_code'], Rules::REGEX );
						} elseif ( in_array( $how, array( 'contains', 'end', 'start' ), true ) ) {
							// One fixed place for every address that matches (their code: class-redirector.php, set_redirect_to).
							$add( self::whole( $pattern, $how ), $row['url_to'], $row['header_code'], Rules::REGEX );
						} else {
							$add( $pattern, $row['url_to'], $row['header_code'], Rules::EXACT );
						}
					}
				}
			}
		} elseif ( 'redirection' === $source ) {
			$table = $wpdb->prefix . 'redirection_items';
			if ( self::has_table( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table of another plugin, read only.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, regex, action_type, action_code, action_data FROM %i WHERE status = %s AND match_type = %s LIMIT 5000', $table, 'enabled', 'url' ), ARRAY_A ) as $row ) {
					if ( 'url' === $row['action_type'] ) {
						$add( $row['url'], $row['action_data'], $row['action_code'], ! empty( $row['regex'] ) ? Rules::REGEX : Rules::EXACT );
					} elseif ( 'error' === $row['action_type'] && 410 === (int) $row['action_code'] ) {
						$add( $row['url'], '', 410, ! empty( $row['regex'] ) ? Rules::REGEX : Rules::EXACT );
					}
				}
			}
		} elseif ( 'yoast' === $source ) {
			foreach ( (array) get_option( 'wpseo-premium-redirects-base', array() ) as $row ) {
				if ( is_array( $row ) && isset( $row['origin'] ) ) {
					$add( $row['origin'], $row['url'] ?? '', $row['type'] ?? 301, isset( $row['format'] ) && 'regex' === $row['format'] ? Rules::REGEX : Rules::EXACT );
				}
			}
		} elseif ( 'seopress' === $source ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read only.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s ORDER BY ID ASC LIMIT 5000", 'seopress_404', 'publish' ), ARRAY_A ) as $row ) {
				$id = (int) $row['ID'];
				if ( 'yes' === get_post_meta( $id, '_seopress_redirections_enabled', true ) ) {
					$add( (string) $row['post_title'], (string) get_post_meta( $id, '_seopress_redirections_value', true ), get_post_meta( $id, '_seopress_redirections_type', true ), 'yes' === get_post_meta( $id, '_seopress_redirections_enabled_regex', true ) ? Rules::REGEX : Rules::EXACT );
				}
			}
			// SiteSEO descends from it: a page or a category can also send its own visitors elsewhere, switched on from its SEO box
			// (measured with the real SEOPress 10.4, free: the page answers 302 or 301). The entries of its list above are left
			// out there, so none is read twice.
			self::box_redirects( $add, '_seopress_redirections_' );
		} elseif ( 'slimseo' === $source ) {
			// One option: a list of { from, to, type, condition, enable }. "from" and "to" are kept without their first slash.
			$list = get_option( 'ss_redirects', array() );
			foreach ( is_array( $list ) ? array_slice( $list, 0, 5000 ) : array() as $row ) {
				if ( ! is_array( $row ) || empty( $row['enable'] ) || ! isset( $row['from'] ) || ! is_string( $row['from'] ) ) {
					continue;
				}
				$from = $row['from'];
				$to   = isset( $row['to'] ) && is_string( $row['to'] ) ? $row['to'] : '';
				$code = $row['type'] ?? 301;
				$how  = isset( $row['condition'] ) && is_string( $row['condition'] ) ? $row['condition'] : 'exact-match';
				// A place kept without its first slash is an address of this site.
				$to = '' === $to || 1 === preg_match( '~^(/|https?://)~i', $to ) ? $to : '/' . $to;
				if ( 'regex' === $how ) {
					$add( self::anchored( $from ), $to, $code, Rules::REGEX );
				} elseif ( in_array( $how, array( 'contain', 'end-with', 'start-with' ), true ) ) {
					// One fixed place for every address that matches (its code: Redirection.php).
					$add( self::whole( $from, 'contain' === $how ? 'contains' : ( 'end-with' === $how ? 'end' : 'start' ) ), $to, $code, Rules::REGEX );
				} else {
					$add( $from, $to, $code, Rules::EXACT );
				}
			}
		} elseif ( 'tsf' === $source && is_array( get_option( 'autodescription-site-settings', null ) ) ) {
			// It has no list of redirections: a page or a category can send its own visitors elsewhere (301).
			// The name of that field for a post is a plain "redirect": it is only read on a site where The SEO Framework kept its settings.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read only.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' ORDER BY post_id ASC LIMIT 5000", 'redirect' ), ARRAY_A ) as $row ) {
				$post = get_post( (int) $row['post_id'] );
				$type = $post instanceof \WP_Post ? get_post_type_object( $post->post_type ) : null;
				if ( $post instanceof \WP_Post && 'publish' === $post->post_status && $type && is_post_type_viewable( $type ) && 1 === preg_match( '~^https?://~i', (string) $row['meta_value'] ) ) {
					$path = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
					if ( '' !== $path && '/' !== $path ) {
						// That field is an ordinary custom field: whoever may edit the post can write it, with no right over
						// the redirections of the site. So what it says is brought in switched off (1.3.6), for someone with
						// that right to read and switch on in the list.
						$add( $path, (string) $row['meta_value'], 301, Rules::EXACT, true, false );
					}
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read only.
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = %s ORDER BY term_id ASC LIMIT 20000", self::TSF_TERM ) ) as $term_id ) {
				$found  = self::list_of( 'term', (int) $term_id, self::TSF_TERM );
				$target = isset( $found['redirect'] ) && is_string( $found['redirect'] ) ? $found['redirect'] : '';
				$term   = '' !== $target ? get_term( (int) $term_id ) : null;
				$link   = $term instanceof \WP_Term ? get_term_link( $term ) : '';
				if ( is_string( $link ) && '' !== $link && 1 === preg_match( '~^https?://~i', $target ) ) {
					$path = (string) wp_parse_url( $link, PHP_URL_PATH );
					if ( '' !== $path && '/' !== $path ) {
						$add( $path, $target, 301, Rules::EXACT, true, false );
					}
				}
			}
		} elseif ( 'smartcrawl' === $source ) {
			$table = $wpdb->prefix . 'smartcrawl_redirects';
			if ( self::has_table( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table of another plugin, read only.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source, path, destination, type, options FROM %i ORDER BY id ASC LIMIT 5000', $table ), ARRAY_A ) as $row ) {
					$code = (int) $row['type'];
					$gone = in_array( $code, array( 410, 451 ), true );
					$to   = $gone ? '' : self::smart_place( $row['destination'] );
					// Nothing to bring: a row it does not apply (no code), no place (one chosen by country only), a page that no longer exists, a place that is not an address.
					if ( $code < 300 || null === $to || ( '' === $to && ! $gone ) ) {
						continue;
					}
					if ( 'regex' === $row['path'] || in_array( 'regex', explode( '|', (string) $row['options'] ), true ) ) {
						$pattern = self::from_url( (string) $row['source'] );
						if ( '' !== $pattern ) {
							$add( $pattern, $to, $code, Rules::REGEX );
						}
					} else {
						// Its "path": the address without the name of the site, in small letters, without a last slash.
						$add( (string) $row['path'], $to, $code, Rules::EXACT );
					}
				}
			}
			// A page can also send its own visitors elsewhere (301), from its SEO box.
			$places = array();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read only.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' ORDER BY post_id ASC LIMIT 5000", '_wds_redirect' ), ARRAY_A ) as $row ) {
				$places[ (int) $row['post_id'] ] = array( (string) $row['meta_value'], 301 );
			}
			self::own_redirects( $add, 'post', $places );
		} elseif ( 'siteseo' === $source ) {
			// It has no list: a page or a category sends its own visitors elsewhere, switched on from its SEO box.
			self::box_redirects( $add, '_siteseo_redirections_' );
		} elseif ( 'aioseo' === $source ) {
			$table = $wpdb->prefix . 'aioseo_redirects';
			if ( self::has_table( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table of another plugin, read only.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT 5000', $table ), ARRAY_A ) as $row ) {
					if ( isset( $row['source_url'] ) && ( ! isset( $row['enabled'] ) || ! empty( $row['enabled'] ) ) ) {
						$add( (string) $row['source_url'], (string) ( $row['target_url'] ?? '' ), $row['type'] ?? 301, ! empty( $row['regex'] ) ? Rules::REGEX : Rules::EXACT );
					}
				}
			}
		}
		return $out;
	}

	/**
	 * What a source holds on this site, counted.
	 *
	 * @param string $source Source.
	 * @return array{posts:int,terms:int,templates:int,redirects:int}
	 */
	public static function counts( string $source ): array {
		$posts = 0;
		$after = 0;
		do {
			$ids    = self::post_ids( $source, $after, 2000 );
			$posts += count( $ids );
			$after  = empty( $ids ) ? $after : (int) end( $ids );
		} while ( 2000 === count( $ids ) && $posts < 200000 );
		$settings = 'redirection' === $source ? array( 'types' => array(), 'separator' => '' ) : self::settings( $source );
		return array(
			'posts'     => $posts,
			'terms'     => 'redirection' === $source ? 0 : count( self::term_refs( $source ) ),
			'templates' => count( $settings['types'] ) + ( '' !== $settings['separator'] ? 1 : 0 ),
			'redirects' => count( self::redirects( $source ) ),
		);
	}
}
