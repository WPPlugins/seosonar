<?php
/**
 * The links of the pages, in a table.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Links;

use SEOsonar\Resolver;
use SEOsonar\Rest;
use SEOsonar\Settings;
use SEOsonar\Uri_Resolver;
use SEOsonar\Visitor;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the links and the images of a page, keeps them, and looks up
 * where each one leads.
 *
 * A link to this site is looked up the way WordPress answers a visitor:
 * through its own rules, or on the disk for a file. No request is sent
 * for it. Only a link found broken that way is asked for once over
 * HTTP, during a scan, to make sure nothing else (a redirect set by
 * another plugin) answers for it. Links to other sites are kept and
 * counted; they are not checked.
 */
final class Store {

	const DB_OPTION  = 'seosonar_links_db';
	const DB_VERSION = 2;

	const LINK  = 1;
	const IMAGE = 2;

	const INTERNAL = 1;
	const EXTERNAL = 2;

	/** Most links kept for one page, and most text read from it. */
	const MAX_LINKS = 500;
	const MAX_TEXT  = 400000;

	/** "Asked over HTTP, no usable answer": not asked again in the same scan. */
	const NO_ANSWER = 1;

	/**
	 * Stored in place of an HTTP status when the whole site asks every
	 * visitor for a password: the call then says nothing of the address,
	 * and what WordPress found stands.
	 */
	const ASKS_PASSWORD = 2;

	/** The same when the site refuses the call itself (a firewall, a rule on addresses). */
	const REFUSES = 3;

	/** Where the state of the door of the site is remembered for a few minutes. */
	const DOOR = 'seosonar_links_door';

	/** For how long, in seconds. */
	const DOOR_FOR = 300;

	/**
	 * Answers already found during this request: address => result.
	 *
	 * @var array<string,array>
	 */
	private static $known = array();

	/**
	 * When the running scan started, in the format of the table; empty
	 * outside a scan. An address checked since then is not checked again.
	 *
	 * @var string
	 */
	public static $since = '';

	/**
	 * Name of the table.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_links';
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
		if ( self::ready() ) {
			return;
		}
		// A failed attempt is not repeated on every admin page.
		if ( false !== \SEOsonar\Store::get_temp( 'seosonar_links_failed' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source_type varchar(8) NOT NULL DEFAULT 'post',
			source_id bigint(20) unsigned NOT NULL DEFAULT 0,
			kind tinyint(3) unsigned NOT NULL DEFAULT 1,
			scope tinyint(3) unsigned NOT NULL DEFAULT 1,
			url text NOT NULL,
			url_hash char(32) NOT NULL DEFAULT '',
			anchor varchar(255) NOT NULL DEFAULT '',
			target_type varchar(8) NOT NULL DEFAULT '',
			target_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status smallint(5) unsigned NOT NULL DEFAULT 0,
			http smallint(5) unsigned NOT NULL DEFAULT 0,
			checked_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY source (source_type,source_id),
			KEY state (scope,status),
			KEY url_hash (url_hash),
			KEY target (target_type,target_id)
		) {$charset};";
		dbDelta( $sql );

		// Only a table that is really there counts: some hosts do not let a plugin create one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a look at the schema, once.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $found === $table ) {
			\SEOsonar\Store::set( self::DB_OPTION, self::DB_VERSION, true );
			// Coming from a version that read the pages behind a password: what was kept of them is removed.
			self::prune();
		} else {
			\SEOsonar\Store::set_temp( 'seosonar_links_failed', 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * The content that is read: what has a page of its own. Media pages
	 * are left out.
	 *
	 * @return array{post:string[],term:string[]} Post types, taxonomies.
	 */
	public static function types(): array {
		$types = array(
			'post' => array(),
			'term' => array(),
		);
		foreach ( array_keys( Settings::type_keys() ) as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( 0 === strpos( $key, 'post:' ) && 'post:attachment' !== $key ) {
				$types['post'][] = substr( $key, 5 );
			} elseif ( 0 === strpos( $key, 'tax:' ) ) {
				$types['term'][] = substr( $key, 4 );
			}
		}
		return $types;
	}

	/**
	 * The links and the images written in a text.
	 *
	 * Read in one pass over the tags, so a long or badly closed text
	 * costs no more than its length.
	 *
	 * @param string $html Markup.
	 * @return array<int,array{kind:int,url:string,anchor:string}>
	 */
	public static function extract( string $html ): array {
		$out = array();
		if ( '' === $html || false === stripos( $html, '<a' ) && false === stripos( $html, '<img' ) ) {
			return $out;
		}
		$html = substr( $html, 0, self::MAX_TEXT );
		if ( ! preg_match_all( '#<(a|img)\b([^<>]*)>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $tags as $tag ) {
			if ( count( $out ) >= self::MAX_LINKS ) {
				break;
			}
			$image = 'img' === strtolower( $tag[1][0] );
			$name  = $image ? 'src' : 'href';
			if ( ! preg_match( '#(?:^|\s)' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#i', $tag[2][0], $attr ) ) {
				continue;
			}
			$url = '';
			foreach ( array( 1, 2, 3 ) as $group ) {
				if ( isset( $attr[ $group ] ) && '' !== $attr[ $group ] ) {
					$url = $attr[ $group ];
					break;
				}
			}
			$url = trim( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $url ) {
				continue;
			}

			$anchor = '';
			if ( $image ) {
				if ( preg_match( '#(?:^|\s)alt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $tag[2][0], $alt ) ) {
					$anchor = isset( $alt[2] ) && '' !== $alt[2] ? $alt[2] : $alt[1];
				}
			} else {
				// The words of the link: what stands before its end, looked for close by only.
				$after = substr( $html, $tag[0][1] + strlen( $tag[0][0] ), 600 );
				$end   = stripos( $after, '</a' );
				$inner = false === $end ? '' : substr( $after, 0, $end );
				if ( '' !== $inner && preg_match( '#<img\b[^<>]*\balt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $inner, $alt ) && '' === trim( wp_strip_all_tags( $inner ) ) ) {
					$inner = isset( $alt[2] ) && '' !== $alt[2] ? $alt[2] : $alt[1];
				}
				$anchor = $inner;
			}
			$anchor = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( $anchor, ENT_QUOTES, 'UTF-8' ) ) ) );

			$out[] = array(
				'kind'   => $image ? self::IMAGE : self::LINK,
				'url'    => $url,
				'anchor' => mb_substr( $anchor, 0, 200 ),
			);
		}
		return $out;
	}

	/**
	 * What kind of address this is.
	 *
	 * @param string $url Address as written in the page.
	 * @return array{scope:int,url:string,hash:string}|null Null for what is not a page address: a mark in the page, an e-mail, a phone number.
	 */
	public static function classify( string $url ): ?array {
		$url = trim( $url );
		if ( '' === $url || '#' === $url[0] || strlen( $url ) > 2000 || preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
			return null;
		}
		// Another scheme than the web's: nothing to look up.
		if ( preg_match( '#^([a-z][a-z0-9+.-]*):#i', $url, $scheme ) && ! in_array( strtolower( $scheme[1] ), array( 'http', 'https' ), true ) ) {
			return null;
		}

		$home = wp_parse_url( home_url( '/' ) );
		$base = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		if ( 0 === strpos( $url, '//' ) ) {
			$url = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . ':' . $url;
		} elseif ( '/' === $url[0] ) {
			$url = $base . $url;
		} elseif ( ! preg_match( '#^https?://#i', $url ) ) {
			// Written from where the page stands: read from the root of the site, the only place known here.
			$url = trailingslashit( home_url( '/' ) ) . ltrim( $url, './' );
		}

		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( (string) $parts['host'] );

		$own   = Resolver::own_hosts();
		$front = wp_parse_url( Settings::public_origin(), PHP_URL_HOST );
		if ( is_string( $front ) && '' !== $front ) {
			$own[] = strtolower( $front );
		}

		return array(
			'scope' => in_array( $host, $own, true ) ? self::INTERNAL : self::EXTERNAL,
			'url'   => $url,
			'hash'  => md5( $url ),
		);
	}

	/**
	 * What was really written in the page, when a link found broken is
	 * not an address at all.
	 *
	 * A link whose address does not start like one ("href=", "www.shop.com",
	 * "http//shop.com") is read by a browser as a page of this very site:
	 * classify() does the same, so the list showed "https://site/href=",
	 * an address nobody typed (seen on 17/11/2026). This gives back the
	 * words as they stand in the page, so that the list can say so.
	 *
	 * Three mistakes are told apart, each one sure: the name of an
	 * attribute in place of the address, a web address without its
	 * "http://", and "http" with its colon or its slashes missing.
	 *
	 * @param string $url Address of the list, as classify() built it.
	 * @return string The words written in the page, or empty when the address is a plain one.
	 */
	public static function mistyped( string $url ): string {
		$roots = array( trailingslashit( home_url( '/' ) ) );
		$front = Settings::public_origin();
		if ( '' !== $front ) {
			$roots[] = trailingslashit( $front );
		}
		foreach ( $roots as $root ) {
			if ( 0 !== stripos( $url, $root ) ) {
				continue;
			}
			$typed = rawurldecode( substr( $url, strlen( $root ) ) );
			if ( self::scripted( $typed ) || 1 === preg_match( '#^(?:(?:href|src|url|link)\s*=|www\.[a-z0-9-]+\.[a-z]{2,}|https?(?://|:/(?!/)|:(?!/)))#i', $typed ) ) {
				return mb_substr( $typed, 0, 120 );
			}
			return '';
		}
		return '';
	}

	/**
	 * Whether what stands in a page in place of an address is a piece of
	 * script: "void(0);" where "javascript:void(0);" was meant, or
	 * "javascript" followed by another sign than its colon. A browser
	 * takes it for the address of a page (seen on a real shop on
	 * 18/11/2026: a "Learn more" link written href="void(0);").
	 *
	 * The name of a page cannot be mistaken for it: a parenthesis has to
	 * be there, where the name of a page has none.
	 *
	 * @param string $typed What is written in the page, as mistyped() gives it.
	 */
	public static function scripted( string $typed ): bool {
		return 1 === preg_match( '#^(?:void\(\d*\);?|javascript[;,.][^/\s(]*\([^/\s]*)$#i', $typed );
	}

	/**
	 * Where an address of this site leads, as WordPress answers a
	 * visitor. No request is sent.
	 *
	 * @param string $url Full address, on this site.
	 * @return array{status:int,target_type:string,target_id:int} status 0: not an address that can be looked up here.
	 */
	public static function check( string $url ): array {
		$unknown = array(
			'status'      => 0,
			'target_type' => '',
			'target_id'   => 0,
		);
		if ( isset( self::$known[ $url ] ) ) {
			return self::$known[ $url ];
		}
		$uri = Rest::normalize_uri( $url );
		if ( is_wp_error( $uri ) ) {
			return $unknown;
		}
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		// Answered by WordPress outside its pages: the admin, the login, the REST API, feeds.
		if ( preg_match( '#/(wp-admin|wp-json|wp-includes)(/|$)|/(wp-login|xmlrpc|wp-cron|wp-comments-post|wp-signup|wp-activate)\.php$|/feed/?$#i', $path ) ) {
			return self::$known[ $url ] = $unknown;
		}

		$result = $unknown;
		$file   = self::file_of( $path );
		if ( null !== $file ) {
			$result['status'] = $file ? 200 : 404;
		} elseif ( preg_match( '/\.(xml|xsl|txt|json|ico|css|js|map|php|pdf|zip|jpe?g|png|gif|webp|avif|svg)$/i', $path ) ) {
			// A file outside the content folder: often written on the fly, the disk cannot tell. Left unchecked.
			return self::$known[ $url ] = $unknown;
		} else {
			$found = Visitor::run(
				static function () use ( $uri ) {
					return Uri_Resolver::resolve( $uri );
				}
			);
			$result['status'] = 200 === (int) $found['status'] ? 200 : 404;
			$object           = isset( $found['context']->object ) ? $found['context']->object : null;
			if ( 200 === $result['status'] && $object instanceof \WP_Post ) {
				$result['target_type'] = 'post';
				$result['target_id']   = (int) $object->ID;
			} elseif ( 200 === $result['status'] && $object instanceof \WP_Term ) {
				$result['target_type'] = 'term';
				$result['target_id']   = (int) $object->term_id;
			} elseif ( 404 === $result['status'] ) {
				// A page whose address changed: WordPress sends its visitors on to the new one.
				$moved = self::moved_to( $path );
				if ( $moved > 0 ) {
					$result = array(
						'status'      => 301,
						'target_type' => 'post',
						'target_id'   => $moved,
					);
				}
			}
		}

		if ( count( self::$known ) > 2000 ) {
			self::$known = array();
		}
		return self::$known[ $url ] = $result;
	}

	/**
	 * Whether a path is a file kept in the content folder of the site,
	 * and whether that file is there.
	 *
	 * Only that folder is looked at: an address elsewhere that ends like
	 * a file (sitemap.xml, robots.txt) is often written by WordPress or
	 * a plugin on the fly, and no file on the disk says whether it exists.
	 *
	 * @param string $path Path of the address.
	 * @return bool|null True: the file is there. False: it is not. Null: not such a file, the disk has no answer.
	 */
	private static function file_of( string $path ): ?bool {
		$path = rawurldecode( $path );
		if ( ! preg_match( '/\.[a-z0-9]{2,5}$/i', $path ) || false !== strpos( $path, "\0" ) ) {
			return null;
		}

		$roots   = array();
		$uploads = wp_get_upload_dir();
		if ( is_array( $uploads ) && ! empty( $uploads['baseurl'] ) && ! empty( $uploads['basedir'] ) ) {
			$roots[ untrailingslashit( (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ) ) ] = untrailingslashit( (string) $uploads['basedir'] );
		}
		$roots[ untrailingslashit( (string) wp_parse_url( content_url(), PHP_URL_PATH ) ) ] = untrailingslashit( WP_CONTENT_DIR );

		foreach ( $roots as $prefix => $dir ) {
			if ( '' !== $prefix && 0 === strpos( $path, $prefix . '/' ) ) {
				// Never out of the folder, whatever the address says.
				if ( false !== strpos( $path, '..' ) ) {
					return false;
				}
				return is_file( $dir . substr( $path, strlen( $prefix ) ) );
			}
		}
		return null;
	}

	/**
	 * The published page that used to have this address, if any: the one
	 * WordPress redirects an old address to.
	 *
	 * @param string $path Path of the address.
	 * @return int Post ID, 0 when none.
	 */
	private static function moved_to( string $path ): int {
		global $wpdb;
		$slug = sanitize_title( basename( untrailingslashit( rawurldecode( $path ) ) ) );
		if ( '' === $slug ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one indexed look-up, kept for the request in self::$known.
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_wp_old_slug' AND m.meta_value = %s AND p.post_status = 'publish' LIMIT 1", $slug ) );
		return $id > 0 ? $id : 0;
	}

	/**
	 * Asks for an address of this site once, as a visitor without a
	 * session, to see what the server really answers.
	 *
	 * Only ever sent to this site's own address: the address is checked
	 * against it here, whatever the caller did.
	 *
	 * A site that stands behind a password answers "password asked" for
	 * every address, a page or not: the call then teaches nothing. When
	 * the answer is such a refusal, the home page is asked for once; if
	 * it is refused the same way, ASKS_PASSWORD or REFUSES comes back
	 * instead of the status, and what WordPress found is kept.
	 *
	 * @param string $url Full address.
	 * @return int HTTP status; NO_ANSWER when nothing usable came back; ASKS_PASSWORD or REFUSES when the site is closed to visitors.
	 */
	public static function confirm( string $url ): int {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || ! in_array( strtolower( $host ), Resolver::own_hosts(), true ) ) {
			return self::NO_ANSWER;
		}

		/**
		 * Filters whether a link found broken is asked for once over HTTP.
		 * Return false on a site that cannot reach itself.
		 *
		 * @param bool   $ask Whether to ask.
		 * @param string $url Address.
		 */
		if ( ! apply_filters( 'seosonar_links_confirm', true, $url ) ) {
			return self::NO_ANSWER;
		}

		$args = array(
			'timeout'            => 4,
			'redirection'        => 0,
			'reject_unsafe_urls' => true,
			'cookies'            => array(),
			'user-agent'         => 'SEOsonar link check; ' . home_url( '/' ),
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, for a request the site sends to itself.
			'sslverify'          => (bool) apply_filters( 'https_local_ssl_verify', true ),
		);
		$code = self::ask( $url, $args );
		if ( in_array( $code, array( 401, 403, 407 ), true ) ) {
			$door = self::door( $url, $args );
			if ( 0 !== $door ) {
				return $door;
			}
		}
		return $code >= 100 && $code < 600 ? $code : self::NO_ANSWER;
	}

	/**
	 * One request, and the status that came back (0 for none).
	 *
	 * @param string              $url  Full address, already checked by the caller.
	 * @param array<string,mixed> $args Arguments of the request.
	 */
	private static function ask( string $url, array $args ): int {
		$answer = wp_safe_remote_head( $url, $args );
		$code   = is_wp_error( $answer ) ? 0 : (int) wp_remote_retrieve_response_code( $answer );
		// A server that does not answer HEAD: the start of the page is asked for instead.
		if ( in_array( $code, array( 405, 501 ), true ) ) {
			$args['limit_response_size'] = 512;
			$answer                      = wp_safe_remote_get( $url, $args );
			$code                        = is_wp_error( $answer ) ? 0 : (int) wp_remote_retrieve_response_code( $answer );
		}
		return $code;
	}

	/**
	 * Whether the site an address belongs to is closed to visitors as a
	 * whole: its home page is asked for once, and the answer is kept a
	 * few minutes, so a scan asks once and not for every link.
	 *
	 * @param string              $url  An address of this site, already checked by the caller.
	 * @param array<string,mixed> $args Arguments of the request.
	 * @return int ASKS_PASSWORD, REFUSES, or 0 when the home page is open.
	 */
	private static function door( string $url, array $args ): int {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return 0;
		}
		$origin = strtolower( $parts['scheme'] . '://' . $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		$kept   = \SEOsonar\Store::get_temp( self::DOOR );
		$kept   = is_array( $kept ) ? $kept : array();
		// Only the three answers this function writes are trusted; anything else is asked for again.
		if ( ! isset( $kept[ $origin ] ) || ! in_array( $kept[ $origin ], array( 0, self::ASKS_PASSWORD, self::REFUSES ), true ) ) {
			// WordPress may live in a folder of its host: its own home page is the one to ask for.
			$home            = home_url( '/' );
			$same            = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) ) === strtolower( $parts['host'] );
			$code            = self::ask( $same ? $home : $origin . '/', $args );
			$kept[ $origin ] = in_array( $code, array( 401, 407 ), true ) ? self::ASKS_PASSWORD : ( 403 === $code ? self::REFUSES : 0 );
			\SEOsonar\Store::set_temp( self::DOOR, array_slice( $kept, -8, null, true ), self::DOOR_FOR );
		}
		return (int) $kept[ $origin ];
	}

	/**
	 * The text of a page, where its links are written.
	 *
	 * @param string $source_type post or term.
	 * @param int    $source_id   Object ID.
	 * @return string|null Null when the page is not one that is read: not published, or of a kind without a page.
	 */
	private static function text( string $source_type, int $source_id ): ?string {
		$types = self::types();
		if ( 'term' === $source_type ) {
			$term = get_term( $source_id );
			if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, $types['term'], true ) ) {
				return null;
			}
			return (string) $term->description;
		}
		$post = get_post( $source_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! in_array( $post->post_type, $types['post'], true ) ) {
			return null;
		}
		// A page behind a password is not read (1.3.0): what it links to is part of what the password protects.
		if ( '' !== (string) $post->post_password ) {
			return null;
		}
		return (string) $post->post_excerpt . "\n" . \SEOsonar\Content::html( $post );
	}

	/**
	 * Reads a page again: its links are written anew, each with where it leads.
	 *
	 * @param string $source_type post or term.
	 * @param int    $source_id   Object ID.
	 * @return int Number of links kept.
	 */
	public static function index( string $source_type, int $source_id ): int {
		global $wpdb;
		if ( ! self::ready() || $source_id < 1 ) {
			return 0;
		}
		$source_type = 'term' === $source_type ? 'term' : 'post';
		self::forget( $source_type, $source_id );

		$text = self::text( $source_type, $source_id );
		if ( null === $text || '' === trim( $text ) ) {
			return 0;
		}

		$now    = current_time( 'mysql', true );
		$seen   = array();
		$kept   = 0;
		$unsure = false;
		foreach ( self::extract( $text ) as $link ) {
			$class = self::classify( $link['url'] );
			if ( null === $class ) {
				continue;
			}
			// The same address twice in a page, as a link or as an image: kept once.
			$key = $link['kind'] . ':' . $class['hash'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$row = array(
				'source_type' => $source_type,
				'source_id'   => $source_id,
				'kind'        => $link['kind'],
				'scope'       => $class['scope'],
				'url'         => $class['url'],
				'url_hash'    => $class['hash'],
				'anchor'      => $link['anchor'],
				'target_type' => '',
				'target_id'   => 0,
				'status'      => 0,
				'http'        => 0,
				'checked_at'  => $now,
			);
			if ( self::INTERNAL === $class['scope'] ) {
				$row = array_merge( $row, self::result( $class['url'], $class['hash'] ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			if ( false !== $wpdb->insert( self::table(), $row, array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' ) ) ) {
				++$kept;
			}
			$unsure = $unsure || ( $row['status'] >= 400 && 0 === (int) $row['http'] );
		}
		// Outside a scan, what was just found broken is asked for over HTTP a moment later, in the background.
		if ( $unsure && '' === self::$since ) {
			Scanner::confirm_soon();
		}
		return $kept;
	}

	/**
	 * Where an internal address leads: what the running scan already
	 * found for it, else a fresh look-up.
	 *
	 * @param string $url  Full address.
	 * @param string $hash Its hash.
	 * @return array{status:int,http:int,target_type:string,target_id:int}
	 */
	private static function result( string $url, string $hash ): array {
		global $wpdb;
		if ( '' !== self::$since && ! isset( self::$known[ $url ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, http, target_type, target_id FROM %i WHERE url_hash = %s AND scope = %d AND checked_at >= %s LIMIT 1', self::table(), $hash, self::INTERNAL, self::$since ), ARRAY_A );
			if ( is_array( $row ) ) {
				return array(
					'status'      => (int) $row['status'],
					'http'        => (int) $row['http'],
					'target_type' => (string) $row['target_type'],
					'target_id'   => (int) $row['target_id'],
				);
			}
		}
		return array_merge( array( 'http' => 0 ), self::check( $url ) );
	}

	/**
	 * Forgets the links of a page.
	 *
	 * @param string $source_type post or term.
	 * @param int    $source_id   Object ID.
	 */
	public static function forget( string $source_type, int $source_id ): void {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete(
			self::table(),
			array(
				'source_type' => 'term' === $source_type ? 'term' : 'post',
				'source_id'   => $source_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Looks up again a set of addresses, and writes the answer on every
	 * page that holds one of them.
	 *
	 * @param array<string,string> $urls Hash => address.
	 * @return int Addresses looked up.
	 */
	private static function recheck( array $urls ): int {
		global $wpdb;
		$now    = current_time( 'mysql', true );
		$unsure = false;
		foreach ( $urls as $hash => $url ) {
			unset( self::$known[ $url ] );
			$result = self::check( $url );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->update(
				self::table(),
				array(
					'status'      => $result['status'],
					'http'        => 0,
					'target_type' => $result['target_type'],
					'target_id'   => $result['target_id'],
					'checked_at'  => $now,
				),
				array(
					'url_hash' => (string) $hash,
					'scope'    => self::INTERNAL,
				)
			);
			$unsure = $unsure || $result['status'] >= 400;
		}
		if ( $unsure && '' === self::$since ) {
			Scanner::confirm_soon();
		}
		return count( $urls );
	}

	/**
	 * A page went offline, was deleted or changed address: every link
	 * that led to it is looked up again, wherever it is written. The
	 * table knows which links those are; no page is read.
	 *
	 * @param string $target_type post or term.
	 * @param int    $target_id   Object ID.
	 * @return int Addresses looked up.
	 */
	public static function recheck_target( string $target_type, int $target_id ): int {
		global $wpdb;
		if ( ! self::ready() || $target_id < 1 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT url_hash, MIN(url) AS url FROM %i WHERE scope = %d AND target_type = %s AND target_id = %d AND ( source_type <> \'post\' OR source_id IN ( SELECT ID FROM %i WHERE post_status = \'publish\' AND LENGTH(post_password) = 0 ) ) GROUP BY url_hash LIMIT 200', self::table(), self::INTERNAL, 'term' === $target_type ? 'term' : 'post', $target_id, $wpdb->posts ), ARRAY_A );
		$urls = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$urls[ (string) $row['url_hash'] ] = (string) $row['url'];
		}
		return empty( $urls ) ? 0 : self::recheck( $urls );
	}

	/**
	 * A page is published, or published again: the broken links written
	 * to its address are looked up again.
	 *
	 * @param string $url Address of the page.
	 * @return int Addresses looked up.
	 */
	public static function recheck_url( string $url ): int {
		global $wpdb;
		if ( ! self::ready() || '' === $url ) {
			return 0;
		}
		$urls = array();
		foreach ( array_unique( array( $url, trailingslashit( $url ), untrailingslashit( $url ) ) ) as $spelling ) {
			$class = self::classify( $spelling );
			if ( null === $class || self::INTERNAL !== $class['scope'] ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE url_hash = %s AND scope = %d AND status >= 400 LIMIT 1', self::table(), $class['hash'], self::INTERNAL ) );
			if ( $found ) {
				$urls[ $class['hash'] ] = $class['url'];
			}
		}
		return empty( $urls ) ? 0 : self::recheck( $urls );
	}

	/*
	 * Every read of the table below carries one condition (1.3.2): the links
	 * of a post count only while the post is published and without a
	 * password. A row left behind by a change made past WordPress (an import,
	 * a direct change in the database) is then never listed, counted or
	 * looked up again, even before prune() removes it. The condition is
	 * written whole in each statement, the table of the posts as a placeholder.
	 */

	/**
	 * Forgets the links of pages that are gone or no longer published by
	 * another way than their edit screen (an import, a direct change).
	 */
	public static function prune(): void {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE source_type = 'post' AND source_id NOT IN (SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND LENGTH(post_password) = 0)", $table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE source_type = 'term' AND source_id NOT IN (SELECT term_id FROM {$wpdb->term_taxonomy})", $table ) );
	}

	/**
	 * Addresses found broken by WordPress and not asked for over HTTP yet.
	 *
	 * @param int $limit Most addresses to return.
	 * @return array<string,string> Hash => address.
	 */
	public static function to_confirm( int $limit ): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT url_hash, MIN(url) AS url FROM %i WHERE scope = %d AND status >= 400 AND http = 0 AND ( source_type <> \'post\' OR source_id IN ( SELECT ID FROM %i WHERE post_status = \'publish\' AND LENGTH(post_password) = 0 ) ) GROUP BY url_hash ORDER BY url_hash ASC LIMIT %d', self::table(), self::INTERNAL, $wpdb->posts, max( 1, $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['url_hash'] ] = (string) $row['url'];
		}
		return $out;
	}

	/**
	 * How many such addresses there are.
	 */
	public static function count_to_confirm(): int {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE scope = %d AND status >= 400 AND http = 0 AND ( source_type <> \'post\' OR source_id IN ( SELECT ID FROM %i WHERE post_status = \'publish\' AND LENGTH(post_password) = 0 ) )', self::table(), self::INTERNAL, $wpdb->posts ) );
	}

	/**
	 * Writes what the server answered for an address, on every page
	 * that holds it. An answer that is a page or a redirect clears the
	 * link; any other leaves it broken.
	 *
	 * @param string $hash Hash of the address.
	 * @param int    $code HTTP status, or NO_ANSWER.
	 */
	public static function confirmed( string $hash, int $code ): void {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		$data = array( 'http' => $code );
		if ( $code >= 200 && $code < 400 ) {
			$data['status'] = $code;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->update(
			self::table(),
			$data,
			array(
				'url_hash' => $hash,
				'scope'    => self::INTERNAL,
			)
		);
	}

	/**
	 * The figures of the screen.
	 *
	 * @return array{pages:int,links:int,internal:int,external:int,broken:int,redirected:int}
	 */
	public static function summary(): array {
		global $wpdb;
		$out = array(
			'pages'      => 0,
			'links'      => 0,
			'internal'   => 0,
			'external'   => 0,
			'broken'     => 0,
			'redirected' => 0,
		);
		if ( ! self::ready() ) {
			return $out;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT scope, CASE WHEN status >= 400 THEN 4 WHEN status >= 300 THEN 3 ELSE 2 END AS state, COUNT(*) AS n FROM %i WHERE ( source_type <> \'post\' OR source_id IN ( SELECT ID FROM %i WHERE post_status = \'publish\' AND LENGTH(post_password) = 0 ) ) GROUP BY scope, state', $table, $wpdb->posts ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$count         = (int) $row['n'];
			$out['links'] += $count;
			if ( self::INTERNAL === (int) $row['scope'] ) {
				$out['internal'] += $count;
				if ( 4 === (int) $row['state'] ) {
					$out['broken'] += $count;
				} elseif ( 3 === (int) $row['state'] ) {
					$out['redirected'] += $count;
				}
			} else {
				$out['external'] += $count;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$out['pages'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE ( source_type <> \'post\' OR source_id IN ( SELECT ID FROM %i WHERE post_status = \'publish\' AND LENGTH(post_password) = 0 ) ) GROUP BY source_type, source_id) AS pages', $table, $wpdb->posts ) );
		return $out;
	}

	/**
	 * The broken links, one page of the list.
	 *
	 * @param int $page     Page of the list, from 1.
	 * @param int $per_page Rows a page.
	 * @return array<int,array{kind:int,url:string,anchor:string,source_type:string,source_id:int,status:int,http:int}>
	 */
	public static function broken( int $page, int $per_page ): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$per_page = max( 1, min( 200, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT kind, url, anchor, source_type, source_id, status, http FROM %i WHERE scope = %d AND status >= 400 AND ( source_type <> \'post\' OR source_id IN ( SELECT ID FROM %i WHERE post_status = \'publish\' AND LENGTH(post_password) = 0 ) ) ORDER BY source_type ASC, source_id ASC, id ASC LIMIT %d OFFSET %d', self::table(), self::INTERNAL, $wpdb->posts, $per_page, $offset ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'kind'        => (int) $row['kind'],
				'url'         => (string) $row['url'],
				'anchor'      => (string) $row['anchor'],
				'source_type' => (string) $row['source_type'],
				'source_id'   => (int) $row['source_id'],
				'status'      => (int) $row['status'],
				'http'        => (int) $row['http'],
			);
		}
		return $out;
	}

	/**
	 * How many links of one page are broken, and how many it has.
	 *
	 * @param string $source_type post or term.
	 * @param int    $source_id   Object ID.
	 * @return array{0:int,1:int}|null Broken, links to this site; null when the page was never read.
	 */
	public static function of_page( string $source_type, int $source_id ): ?array {
		global $wpdb;
		if ( ! self::ready() || $source_id < 1 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, its name from the prefix.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, SUM(CASE WHEN scope = %d AND status >= 400 THEN 1 ELSE 0 END) AS broken FROM %i WHERE source_type = %s AND source_id = %d AND ( source_type <> \'post\' OR source_id IN ( SELECT ID FROM %i WHERE post_status = \'publish\' AND LENGTH(post_password) = 0 ) )', self::INTERNAL, self::table(), 'term' === $source_type ? 'term' : 'post', $source_id, $wpdb->posts ), ARRAY_A );
		if ( ! is_array( $row ) || (int) $row['n'] < 1 ) {
			return null;
		}
		return array( (int) $row['broken'], (int) $row['n'] );
	}

	/**
	 * A post was saved: it is read again, or forgotten when it is no
	 * longer published.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function on_save_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id < 1 || ! self::ready() || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		// An order, a menu entry, a media file: not a page that is read, and no query is spent on it.
		if ( ! in_array( (string) get_post_type( $post_id ), self::types()['post'], true ) ) {
			return;
		}
		self::index( 'post', $post_id );
	}

	/**
	 * A term was saved.
	 *
	 * @param mixed $term_id Term ID.
	 */
	public static function on_save_term( $term_id ): void {
		$term_id = (int) $term_id;
		if ( $term_id > 0 && self::ready() ) {
			self::index( 'term', $term_id );
		}
	}

	/**
	 * A page has just stopped being public: what it links to is forgotten
	 * in the same request (1.3.2).
	 *
	 * @param mixed $post Page; null when a setting hid many pages at once.
	 */
	public static function on_hidden( $post ): void {
		if ( $post instanceof \WP_Post && self::ready() && ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) ) {
			self::forget( 'post', (int) $post->ID );
		}
	}

	/**
	 * A post was deleted: its own links are forgotten, and those that
	 * led to it are looked up again.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function on_delete_post( $post_id ): void {
		self::forget( 'post', (int) $post_id );
		self::recheck_target( 'post', (int) $post_id );
	}

	/**
	 * A term was deleted.
	 *
	 * @param mixed $term_id Term ID.
	 */
	public static function on_delete_term( $term_id ): void {
		self::forget( 'term', (int) $term_id );
		self::recheck_target( 'term', (int) $term_id );
	}

	/**
	 * A post changed status. Leaving "published" (trash, draft, private)
	 * breaks the links that led to it; coming to it mends those written
	 * to its address.
	 *
	 * @param mixed $new_status Status after.
	 * @param mixed $old_status Status before.
	 * @param mixed $post       The post.
	 */
	public static function on_status( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status || ! $post instanceof \WP_Post || ! self::ready() ) {
			return;
		}
		if ( 'publish' !== $old_status && 'publish' !== $new_status ) {
			return;
		}
		if ( ! in_array( $post->post_type, self::types()['post'], true ) ) {
			return;
		}
		if ( 'publish' === $old_status ) {
			self::recheck_target( 'post', (int) $post->ID );
		} else {
			self::recheck_url( (string) get_permalink( $post ) );
		}
	}

	/**
	 * A published post was saved with another address (its slug or its
	 * parent changed): the links written to the old address are looked
	 * up again. WordPress redirects the old address of a post; it does
	 * not for a page.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $after   The post after the save.
	 * @param mixed $before  The post before the save.
	 */
	public static function on_post_updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || ! self::ready() ) {
			return;
		}
		if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status ) {
			return;
		}
		if ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent ) {
			return;
		}
		if ( in_array( $after->post_type, self::types()['post'], true ) ) {
			// The links that led to the old address, then the broken ones written to the new one.
			self::recheck_target( 'post', (int) $post_id );
			self::recheck_url( (string) get_permalink( $after ) );
		}
	}
}
