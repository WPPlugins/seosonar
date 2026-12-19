<?php
/**
 * Text files: storage, checks and serving.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Files;

use SEOsonar\Rest;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Four small text files search engines, ad networks and security
 * researchers look for at fixed addresses. Their text is typed on one
 * screen and kept in an option of its own, read only when one of those
 * addresses is asked for. No file is written on the server.
 *
 * Only these fixed addresses are answered: nothing of a request ever
 * chooses what is read or sent.
 */
final class Setup {

	const ID     = 'files';
	const OPTION = 'seosonar_files';
	const SLUG   = 'seosonar-files';

	/**
	 * Longest text kept for one file, in characters.
	 */
	const MAX = 60000;

	/**
	 * Where the owner's robots.txt takes the place of the one built so
	 * far: late, after the rules and the sitemap lines of every plugin.
	 */
	const ROBOTS_PRIORITY = 9999;

	/**
	 * The files, and where each is served, below the address of the site.
	 * The first address is the main one.
	 */
	const FILES = array(
		'robots'   => array( 'robots.txt' ),
		'ads'      => array( 'ads.txt' ),
		'humans'   => array( 'humans.txt' ),
		'security' => array( '.well-known/security.txt', 'security.txt' ),
	);

	/**
	 * Registers the hooks. The serving hook is only added when the
	 * request asks for one of the files.
	 */
	public static function init(): void {
		add_filter( 'seosonar_sanitize_modules', array( __CLASS__, 'sanitize' ), 10, 2 );
		add_filter( 'seosonar_typed_texts', array( __CLASS__, 'typed_texts' ) );
		add_filter( 'seosonar_dashboard_modules', array( __CLASS__, 'dashboard_module' ) );
		// WordPress answers robots.txt itself: its text is replaced there, after every other plugin has added to it, so that the file sent is the owner's text whatever order the plugins load in.
		add_filter( 'robots_txt', array( __CLASS__, 'robots' ), self::ROBOTS_PRIORITY, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );

		if ( is_admin() ) {
			add_filter( 'seosonar_admin_pages', array( __CLASS__, 'pages' ) );
		}
		if ( '' !== self::requested() ) {
			add_action( 'init', array( __CLASS__, 'serve' ), 0 );
		}
	}

	/*
	 * Storage.
	 */

	/**
	 * Every file as stored: switched on or not, and its text.
	 *
	 * @return array<string,array{enabled:bool,content:string}>
	 */
	public static function all(): array {
		$stored = \SEOsonar\Store::get( self::OPTION, array() );
		$out    = array();
		foreach ( array_keys( self::FILES ) as $name ) {
			$one          = is_array( $stored ) && isset( $stored[ $name ] ) && is_array( $stored[ $name ] ) ? $stored[ $name ] : array();
			$out[ $name ] = array(
				'enabled' => ! empty( $one['enabled'] ),
				'content' => isset( $one['content'] ) && is_string( $one['content'] ) ? $one['content'] : '',
			);
		}
		return $out;
	}

	/**
	 * Whether a file is served: switched on, with something in it.
	 *
	 * @param string $name File name, a key of FILES.
	 */
	public static function served( string $name ): bool {
		$all = self::all();
		return isset( $all[ $name ] ) && $all[ $name ]['enabled'] && '' !== trim( $all[ $name ]['content'] );
	}

	/**
	 * The text of a file as it is sent, or an empty string when the
	 * file is not served.
	 *
	 * @param string $name File name, a key of FILES.
	 */
	public static function body( string $name ): string {
		if ( ! self::served( $name ) ) {
			return '';
		}
		$content = self::all()[ $name ]['content'];

		/**
		 * Filters the text of a file just before it is sent.
		 *
		 * @param string $content Text typed by the owner.
		 * @param string $name    robots, ads, humans or security.
		 */
		$filtered = apply_filters( 'seosonar_file_content', $content, $name );
		$content  = is_string( $filtered ) ? self::clean( $filtered ) : $content;

		return '' === $content ? '' : $content . "\n";
	}

	/**
	 * Text as it may be kept: valid, plain, with simple line ends, no
	 * hidden control characters, and not longer than MAX.
	 *
	 * @param mixed $raw Text typed.
	 */
	public static function clean( $raw ): string {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}
		$text = (string) wp_check_invalid_utf8( $raw );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

		// Control characters and the byte-order mark make crawlers misread a
		// file. Line ends and tabs stay. Plain replacements, on purpose: no
		// pattern that could fail on a long text and lose it.
		static $hidden = null;
		if ( null === $hidden ) {
			$hidden = array( "\xEF\xBB\xBF", "\x7F" );
			for ( $code = 0; $code < 32; $code++ ) {
				if ( 9 !== $code && 10 !== $code ) {
					$hidden[] = chr( $code );
				}
			}
			for ( $code = 0x80; $code <= 0x9F; $code++ ) {
				$hidden[] = "\xC2" . chr( $code );
			}
		}
		$text = str_replace( $hidden, '', $text );
		$text = mb_substr( $text, 0, self::MAX );

		$lines = explode( "\n", $text );
		foreach ( $lines as $index => $line ) {
			$lines[ $index ] = rtrim( $line, " \t" );
		}
		return trim( implode( "\n", $lines ), "\n" );
	}

	/**
	 * Names the texts of the files among the fields of the settings kept as typed (1.11.8): in a text file "<"
	 * and ">" are characters like the others, so these are not stripped of tags when the form is read.
	 *
	 * @param mixed $fields Fields named so far.
	 * @return array
	 */
	public static function typed_texts( $fields ) {
		$fields = is_array( $fields ) ? $fields : array();
		foreach ( array_keys( self::FILES ) as $name ) {
			$fields[] = array(
				'path' => array( 'modules', self::ID, $name, 'content' ),
				'max'  => 4 * self::MAX,
			);
		}
		return $fields;
	}

	/**
	 * Saves what the screen sent. The texts go to their own option, never
	 * into the settings loaded with every page.
	 *
	 * @param mixed $modules Stored settings of every module.
	 * @param mixed $raw     Raw module settings from the request.
	 * @return array
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		unset( $modules[ self::ID ] );
		if ( ! is_array( $raw ) || ! isset( $raw[ self::ID ] ) || ! is_array( $raw[ self::ID ] ) ) {
			return $modules;
		}

		$files   = self::all();
		$changed = false;
		foreach ( array_keys( self::FILES ) as $name ) {
			$input = isset( $raw[ self::ID ][ $name ] ) && is_array( $raw[ self::ID ][ $name ] ) ? $raw[ self::ID ][ $name ] : array();
			if ( array_key_exists( 'enabled', $input ) ) {
				$files[ $name ]['enabled'] = (bool) wp_validate_boolean( $input['enabled'] );
				$changed                   = true;
			}
			if ( array_key_exists( 'content', $input ) ) {
				$files[ $name ]['content'] = self::clean( $input['content'] );
				$changed                   = true;
			}
		}
		if ( ! $changed ) {
			return $modules;
		}
		self::changed();

		$empty = true;
		foreach ( $files as $file ) {
			if ( $file['enabled'] || '' !== $file['content'] ) {
				$empty = false;
			}
		}
		if ( $empty ) {
			\SEOsonar\Store::delete( self::OPTION );
		} elseif ( false === \SEOsonar\Store::get( self::OPTION, false ) ) {
			\SEOsonar\Store::add( self::OPTION, $files, '', false ); // Read only when a file is asked for.
		} else {
			\SEOsonar\Store::set( self::OPTION, $files, false );
		}
		return $modules;
	}

	/**
	 * Says that the list of files a separate front serves has changed: a
	 * text edited here, llms.txt made again, IndexNow switched on or off or
	 * its key renewed. A front that keeps a copy of the list drops it.
	 */
	public static function changed(): void {
		/**
		 * Fires when the files a separate front serves changed (0.41.1).
		 * The front should read /wp-json/seosonar/v1/files again.
		 */
		do_action( 'seosonar_front_files_changed' );
	}

	/*
	 * Serving.
	 */

	/**
	 * Folder of the site inside its domain: "/" for a site at the root.
	 */
	public static function base(): string {
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path = is_string( $path ) && '' !== $path ? $path : '/';
		return '/' === substr( $path, -1 ) ? $path : $path . '/';
	}

	/**
	 * Public address of a file.
	 *
	 * @param string $name File name, a key of FILES.
	 */
	public static function url( string $name ): string {
		return isset( self::FILES[ $name ] ) ? home_url( '/' . self::FILES[ $name ][0] ) : '';
	}

	/**
	 * The file the current request asks for, or an empty string.
	 * robots.txt is left out: WordPress answers it, and its text is
	 * replaced through the robots_txt filter.
	 */
	public static function requested(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		// The cheap test first: every other request stops here.
		if ( '' === $uri || false === strpos( $uri, '.txt' ) || strlen( $uri ) > 300 || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return '';
		}
		$mark = strpos( $uri, '?' );
		$path = false === $mark ? $uri : substr( $uri, 0, $mark );
		$base = self::base();

		foreach ( self::FILES as $name => $addresses ) {
			if ( 'robots' === $name ) {
				continue;
			}
			foreach ( $addresses as $address ) {
				if ( $base . $address === $path ) {
					return $name;
				}
			}
		}
		return '';
	}

	/**
	 * Sends the file asked for, when it is served. Otherwise WordPress
	 * answers as it always did.
	 */
	public static function serve(): void {
		$name = self::requested();
		$body = '' !== $name ? self::body( $name ) : '';
		if ( '' === $body || headers_sent() ) {
			return;
		}

		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: public, max-age=300' );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'HEAD' !== $method ) {
			\SEOsonar\Output::file( $body );
		}
		exit;
	}

	/**
	 * robots.txt: the owner's rules in place of WordPress's own. Sitemap
	 * lines WordPress or another plugin announced are kept.
	 *
	 * @param mixed $output robots.txt content.
	 * @param mixed $public Whether the site is public.
	 * @return mixed
	 */
	public static function robots( $output, $public = true ) {
		$body = is_string( $output ) ? self::body( 'robots' ) : '';
		if ( '' === $body ) {
			return $output;
		}
		if ( preg_match_all( '/^[ \t]*Sitemap:[ \t]*(\S+)[ \t]*$/mi', $output, $found ) ) {
			foreach ( array_unique( $found[1] ) as $sitemap ) {
				if ( false === stripos( $body, $sitemap ) ) {
					$body = rtrim( $body ) . "\n\nSitemap: " . $sitemap . "\n";
				}
			}
		}
		return $body;
	}

	/**
	 * Whether a robots.txt is handed to a front that asks for the files:
	 * when the owner wrote one, or when another part of the plugin has
	 * rules to put in it (the AI bot blocker).
	 */
	public static function robots_wanted(): bool {
		/**
		 * Filters whether a robots.txt is handed to the front.
		 *
		 * @param bool $wanted True when the owner serves a robots.txt of their own.
		 */
		return (bool) apply_filters( 'seosonar_robots_wanted', self::served( 'robots' ) );
	}

	/**
	 * The rules WordPress writes on its own, before any plugin adds to them.
	 */
	public static function default_robots(): string {
		$path = rtrim( (string) wp_parse_url( site_url(), PHP_URL_PATH ), '/' );
		return "User-agent: *\nDisallow: " . $path . "/wp-admin/\nAllow: " . $path . '/wp-admin/admin-ajax.php';
	}

	/**
	 * robots.txt as this site serves it without this module: the rules of
	 * WordPress and those other plugins add to them, a shop plugin for
	 * one. Offered as the start of the owner's text, so that switching
	 * the file on changes nothing by itself. Sitemap lines are left out:
	 * they are added again when the file is sent.
	 */
	public static function site_robots(): string {
		$core = self::default_robots();
		$mine = array( __CLASS__, 'robots' );
		$had  = false !== has_filter( 'robots_txt', $mine );
		if ( $had ) {
			remove_filter( 'robots_txt', $mine, self::ROBOTS_PRIORITY );
		}
		// A plugin that prints instead of returning must not write into the settings screen.
		ob_start();
		try {
			// The same call WordPress makes when it answers robots.txt.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter of robots.txt, applied as WordPress applies it.
			$text = apply_filters( 'robots_txt', $core . "\n", get_option( 'blog_public', '1' ) );
		} catch ( \Throwable $e ) {
			$text = $core;
		}
		ob_end_clean();
		if ( $had ) {
			add_filter( 'robots_txt', $mine, self::ROBOTS_PRIORITY, 2 );
		}

		$lines = array();
		foreach ( explode( "\n", self::clean( is_string( $text ) ? $text : $core ) ) as $line ) {
			if ( 0 === stripos( ltrim( $line ), 'sitemap:' ) ) {
				continue;
			}
			// One empty line at most between two groups of rules.
			if ( '' === trim( $line ) && ( empty( $lines ) || '' === trim( (string) end( $lines ) ) ) ) {
				continue;
			}
			$lines[] = $line;
		}
		$text = trim( implode( "\n", $lines ), "\n" );
		return '' === trim( $text ) ? $core : $text;
	}

	/**
	 * The rules another plugin adds to robots.txt and the owner's text
	 * does not have: they are no longer served once the file is on.
	 *
	 * @param string $content The owner's text.
	 * @return string[]
	 */
	public static function missing_rules( string $content ): array {
		if ( '' === trim( $content ) ) {
			return array();
		}
		$squash = static function ( string $line ): string {
			$mark = strpos( $line, '#' );
			$line = false === $mark ? $line : substr( $line, 0, $mark );
			return strtolower( str_replace( array( ' ', "\t" ), '', $line ) );
		};
		$have = array();
		foreach ( explode( "\n", $content ) as $line ) {
			$have[ $squash( $line ) ] = true;
		}
		$missing = array();
		foreach ( explode( "\n", self::site_robots() ) as $line ) {
			$key = $squash( $line );
			if ( '' === $key || isset( $have[ $key ] ) || 0 === strpos( $key, 'user-agent:' ) ) {
				continue;
			}
			$missing[ $key ] = trim( $line );
		}
		return array_values( $missing );
	}

	/*
	 * Headless fronts.
	 */

	/**
	 * A route for sites whose pages are served by another front: that
	 * front serves the files, and reads them here. The files are public
	 * by nature; a standard site has no such route.
	 */
	public static function routes(): void {
		if ( '' === Settings::public_origin() ) {
			return;
		}
		register_rest_route(
			Rest::ROUTE_NAMESPACE,
			'/files',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The files that are served, for the front.
	 *
	 * @return \WP_REST_Response|array
	 */
	public static function route() {
		$files = array();
		foreach ( self::FILES as $name => $addresses ) {
			$body = 'robots' === $name
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter of robots.txt, applied as WordPress applies it.
				? ( self::robots_wanted() ? (string) apply_filters( 'robots_txt', self::default_robots() . "\n", (bool) get_option( 'blog_public', '1' ) ) : '' )
				: self::body( $name );
			if ( '' !== $body ) {
				$files[] = array(
					'name'    => $name,
					'paths'   => array_map(
						static function ( $address ) {
							return '/' . $address;
						},
						$addresses
					),
					'content' => $body,
				);
			}
		}
		/**
		 * Filters the files a separate front serves. Each has a name, the
		 * paths it answers at and its text; anything else is left out.
		 *
		 * @param array $files Files.
		 */
		$more  = apply_filters( 'seosonar_front_files', $files );
		$files = array();
		foreach ( is_array( $more ) ? $more : array() as $file ) {
			if ( is_array( $file ) && isset( $file['name'], $file['paths'], $file['content'] ) && is_string( $file['name'] ) && is_array( $file['paths'] ) && is_string( $file['content'] ) && '' !== $file['content'] ) {
				$files[] = array(
					'name'    => sanitize_key( $file['name'] ),
					'paths'   => array_values( array_filter( $file['paths'], static function ( $path ) {
						return is_string( $path ) && 1 === preg_match( '#^/[a-z0-9._\-/]{1,100}$#', $path );
					} ) ),
					'content' => $file['content'],
				);
			}
		}
		return rest_ensure_response( array( 'files' => $files ) );
	}

	/*
	 * Checks: what is worth telling the owner about a text. Nothing here
	 * refuses a text; the owner decides.
	 */

	/**
	 * Remarks about the text of a file.
	 *
	 * @param string $name    File name, a key of FILES.
	 * @param string $content Its text.
	 * @return string[]
	 */
	public static function checks( string $name, string $content ): array {
		$lines = array();
		foreach ( explode( "\n", $content ) as $number => $line ) {
			$mark = strpos( $line, '#' );
			$line = trim( false === $mark ? $line : substr( $line, 0, $mark ) );
			if ( '' !== $line ) {
				$lines[ $number + 1 ] = $line;
			}
		}
		if ( empty( $lines ) ) {
			return array();
		}
		$notes = array();

		if ( 'robots' === $name ) {
			$known   = array( 'user-agent', 'disallow', 'allow', 'sitemap', 'crawl-delay', 'host', 'clean-param' );
			$agents  = array();
			$inrules = false;
			$orphan  = false;
			$blocked = false;
			$unknown = array();
			foreach ( $lines as $number => $line ) {
				if ( 1 !== preg_match( '/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $part ) || ! in_array( strtolower( $part[1] ), $known, true ) ) {
					$unknown[] = $number;
					continue;
				}
				$field = strtolower( $part[1] );
				$value = trim( $part[2] );
				if ( 'user-agent' === $field ) {
					if ( $inrules ) {
						$agents  = array();
						$inrules = false;
					}
					$agents[] = $value;
				} elseif ( 'disallow' === $field || 'allow' === $field ) {
					$inrules = true;
					if ( empty( $agents ) ) {
						$orphan = true;
					}
					if ( 'disallow' === $field && '/' === $value && in_array( '*', $agents, true ) ) {
						$blocked = true;
					}
				}
			}
			if ( $blocked ) {
				$notes[] = __( '"Disallow: /" under "User-agent: *" asks every search engine to stay out of the whole site.', 'seosonar' );
			}
			if ( $orphan ) {
				$notes[] = __( 'A rule stands before any "User-agent:" line and is ignored. Write "User-agent: *" above the rules meant for everyone.', 'seosonar' );
			}
			if ( ! empty( $unknown ) ) {
				/* translators: 1: number of lines, 2: number of the first such line. */
				$notes[] = sprintf( _n( '%1$s line is not a rule search engines know and is ignored (line %2$s).', '%1$s lines are not rules search engines know and are ignored (the first is line %2$s).', count( $unknown ), 'seosonar' ), number_format_i18n( count( $unknown ) ), number_format_i18n( $unknown[0] ) );
			}
		} elseif ( 'ads' === $name ) {
			$bad = array();
			foreach ( $lines as $number => $line ) {
				if ( 1 === preg_match( '/^(contact|subdomain|ownerdomain|managerdomain|inventorypartnerdomain)\s*=\s*\S/i', $line ) ) {
					continue;
				}
				$fields = array_map( 'trim', explode( ',', $line ) );
				$valid  = ( 3 === count( $fields ) || 4 === count( $fields ) )
					&& 1 === preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/i', $fields[0] )
					&& '' !== $fields[1]
					&& in_array( strtoupper( $fields[2] ), array( 'DIRECT', 'RESELLER' ), true );
				if ( ! $valid ) {
					$bad[] = $number;
				}
			}
			if ( ! empty( $bad ) ) {
				/* translators: 1: number of lines, 2: number of the first such line. */
				$notes[] = sprintf( _n( '%1$s line does not follow the ads.txt form "domain, account ID, DIRECT or RESELLER" (line %2$s).', '%1$s lines do not follow the ads.txt form "domain, account ID, DIRECT or RESELLER" (the first is line %2$s).', count( $bad ), 'seosonar' ), number_format_i18n( count( $bad ) ), number_format_i18n( $bad[0] ) );
			}
		} elseif ( 'security' === $name ) {
			$contacts = array();
			$expires  = null;
			foreach ( $lines as $line ) {
				if ( 1 === preg_match( '/^contact\s*:\s*(.*)$/i', $line, $part ) ) {
					$contacts[] = trim( $part[1] );
				} elseif ( 1 === preg_match( '/^expires\s*:\s*(.*)$/i', $line, $part ) ) {
					$expires = trim( $part[1] );
				}
			}
			if ( empty( $contacts ) ) {
				$notes[] = __( 'A "Contact:" line is required: the address or the page where a problem can be reported.', 'seosonar' );
			} else {
				foreach ( $contacts as $contact ) {
					if ( 1 !== preg_match( '#^(mailto:[^\s@]+@[^\s@]+|https://\S+|tel:\+?[0-9. ()-]+)$#i', $contact ) ) {
						$notes[] = __( 'A contact starts with "mailto:", "https://" or "tel:".', 'seosonar' );
						break;
					}
				}
			}
			if ( null === $expires ) {
				$notes[] = __( 'An "Expires:" line is required, with a date less than a year away.', 'seosonar' );
			} else {
				$time = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/i', $expires ) ? strtotime( $expires ) : false;
				if ( false === $time ) {
					$notes[] = __( 'The date of the "Expires:" line cannot be read. Write it like 2027-01-31T00:00:00Z.', 'seosonar' );
				} elseif ( $time < time() ) {
					$notes[] = __( 'The date of the "Expires:" line has passed: the file is no longer trusted. Set a new date.', 'seosonar' );
				} elseif ( $time > time() + 366 * DAY_IN_SECONDS ) {
					$notes[] = __( 'The date of the "Expires:" line is more than a year away. A date within a year is advised.', 'seosonar' );
				}
			}
		}
		return $notes;
	}

	/**
	 * Addresses of a file that a real file on the server already
	 * answers: the server sends that one and WordPress never sees the
	 * request.
	 *
	 * @param string $name File name, a key of FILES.
	 * @return string[]
	 */
	public static function real_files( string $name ): array {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$root  = (string) get_home_path();
		$found = array();
		foreach ( isset( self::FILES[ $name ] ) ? self::FILES[ $name ] : array() as $address ) {
			if ( '' !== $root && @is_file( rtrim( $root, '/\\' ) . '/' . $address ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a folder the server may not let PHP read.
				$found[] = $address;
			}
		}
		return $found;
	}

	/*
	 * Admin.
	 */

	/**
	 * Adds the screen to the menu.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'File editor', 'seosonar' ),
				'callback' => array( __CLASS__, 'page' ),
				'form'     => true,
				'order'    => 50,
				'group'    => 'tools',
			);
		}
		return $pages;
	}

	/**
	 * Prints the screen. Its class is only loaded here.
	 */
	public static function page(): void {
		require_once __DIR__ . '/Admin.php';
		Admin::render();
	}

	/**
	 * Lists this part on the dashboard.
	 *
	 * @param mixed $modules Modules listed so far.
	 * @return mixed
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$on = false;
		foreach ( array_keys( self::FILES ) as $name ) {
			$on = $on || self::served( $name );
		}
		$modules[ self::ID ] = array(
			'name'  => __( 'File editor', 'seosonar' ),
			'text'  => __( 'robots.txt, ads.txt, humans.txt and security.txt, typed on one screen', 'seosonar' ),
			'state' => $on ? 'active' : 'inactive',
		);
		return $modules;
	}
}
