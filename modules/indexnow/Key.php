<?php
/**
 * IndexNow: the key of this site, and the small text file that proves it.
 *
 * The key is not a secret. Search engines read it in a file on the site
 * itself: that file is what proves the addresses sent come from the owner.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Indexnow;

use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Makes, keeps, serves and checks the key.
 */
final class Key {

	const KEY   = 'seosonar_indexnow_key';
	const CHECK = 'seosonar_indexnow_check';

	/**
	 * The key of this site, made the first time it is needed.
	 */
	public static function get(): string {
		$key = Store::get( self::KEY, '' );
		if ( is_string( $key ) && self::valid( $key ) ) {
			return $key;
		}
		$key = bin2hex( random_bytes( 16 ) );
		// Of two requests that make one at once, the first one kept wins.
		if ( ! Store::add( self::KEY, $key ) ) {
			$kept = Store::get( self::KEY, '' );
			if ( is_string( $kept ) && self::valid( $kept ) ) {
				return $kept;
			}
			Store::set( self::KEY, $key, false );
		}
		return $key;
	}

	/**
	 * A key as this plugin makes them: 32 letters a-f and digits.
	 *
	 * @param string $key Key.
	 */
	public static function valid( string $key ): bool {
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $key );
	}

	/**
	 * Replaces the key. The file put on the site for the old one goes.
	 */
	public static function renew(): string {
		/**
		 * Fires when the key of the site is about to be replaced: what was made for the old one goes.
		 */
		do_action( 'seosonar_indexnow_key_renewing' );
		Store::delete( self::CHECK );
		$key = bin2hex( random_bytes( 16 ) );
		Store::set( self::KEY, $key, false );
		do_action( 'seosonar_front_files_changed' );
		return $key;
	}

	/**
	 * Where the public pages are: the address of a separate front when
	 * there is one, else the site itself. scheme://host[:port], no slash.
	 */
	public static function origin(): string {
		$origin = Settings::public_origin();
		if ( '' !== $origin ) {
			return untrailingslashit( $origin );
		}
		$home = (string) get_option( 'home' );
		$host = (string) wp_parse_url( $home, PHP_URL_HOST );
		$port = wp_parse_url( $home, PHP_URL_PORT );
		return ( 'http' === wp_parse_url( $home, PHP_URL_SCHEME ) ? 'http' : 'https' ) . '://' . strtolower( $host ) . ( $port ? ':' . (int) $port : '' );
	}

	/**
	 * The host search engines are told about.
	 */
	public static function host(): string {
		return strtolower( (string) wp_parse_url( self::origin(), PHP_URL_HOST ) );
	}

	/**
	 * True when the public pages are on a separate front, which must hand
	 * out the key file itself.
	 */
	public static function headless(): bool {
		return '' !== Settings::public_origin();
	}

	/**
	 * The key file, handed to a separate front with robots.txt and the
	 * others, so the front can serve it without a copy in its own folder.
	 *
	 * @param mixed $files Files of the front.
	 * @return mixed
	 */
	public static function front_files( $files ) {
		if ( ! is_array( $files ) || ! self::headless() || ! Ping::enabled() ) {
			return $files;
		}
		$key     = self::get();
		$files[] = array(
			'name'    => 'indexnow',
			'paths'   => array( '/' . $key . '.txt' ),
			'content' => $key,
		);
		return $files;
	}

	/**
	 * Path of WordPress's home on its host: "" or "/blog".
	 */
	private static function home_path(): string {
		$path = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );
		$path = trim( $path, '/' );
		return '' === $path ? '' : '/' . $path;
	}

	/**
	 * Where search engines read the key.
	 */
	public static function location(): string {
		$name = self::get() . '.txt';
		if ( self::headless() ) {
			return self::origin() . '/' . $name;
		}
		return self::origin() . self::home_path() . '/' . $name;
	}

	/**
	 * Hands out the key file, when it is asked for. Runs first thing on
	 * "init": nothing else of WordPress needs to answer this request.
	 */
	public static function serve(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		// Any other address leaves at once, without reading anything stored.
		if ( 1 !== preg_match( '#/[a-f0-9]{32}\.txt$#', $path ) || ! Ping::enabled() ) {
			return;
		}
		$key = Store::get( self::KEY, '' );
		if ( ! is_string( $key ) || ! self::valid( $key ) || self::home_path() . '/' . $key . '.txt' !== $path ) {
			return;
		}
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=UTF-8' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Robots-Tag: noindex', true );
			header( 'Cache-Control: public, max-age=3600' );
		}
		echo esc_html( $key );
		exit;
	}

	/**
	 * Reads the key file as a search engine would, and keeps the answer.
	 *
	 * @return array{ok:bool,at:int,note:string}
	 */
	public static function check(): array {
		$key    = self::get();
		// The safe request, and no redirection followed (1.3.6): the file is checked where it is announced, and an
		// answer that sends elsewhere is not gone after.
		$answer = wp_safe_remote_get(
			self::location(),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'SEOsonar/' . SEOSONAR_VERSION . '; ' . home_url( '/' ),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $answer ) ) {
			$note = sprintf(
				/* translators: %s: error message. */
				__( 'The file could not be read: %s', 'seosonar' ),
				$answer->get_error_message()
			);
			$ok = false;
		} else {
			$code = (int) wp_remote_retrieve_response_code( $answer );
			$body = trim( (string) wp_remote_retrieve_body( $answer ) );
			$ok   = 200 === $code && $key === $body;
			if ( $ok ) {
				$note = __( 'The key file is online and holds the right key.', 'seosonar' );
			} elseif ( 200 === $code ) {
				$note = __( 'The address answers, but not with the key. Something else is served there.', 'seosonar' );
			} elseif ( 404 === $code && self::headless() ) {
				// A separate front usually keeps its copy of the list of files
				// for a few minutes: right after IndexNow was switched on, the
				// file is not there yet, and nothing is wrong.
				$note = __( 'The front answers "not found". Right after IndexNow was switched on or the key renewed, the front may keep its old list of files for five minutes: check again then. If it still says so, the front does not serve the files of /wp-json/seosonar/v1/files: put a copy of the key file in its public folder.', 'seosonar' );
			} else {
				$note = sprintf(
					/* translators: %s: an HTTP status code, such as 404. */
					__( 'The address answers with the code %s instead of the key.', 'seosonar' ),
					number_format_i18n( $code )
				);
			}
		}
		$state = array(
			'ok'   => $ok,
			'at'   => time(),
			'note' => Settings::clean_text( $note, 400 ),
		);
		Store::set( self::CHECK, $state, false );
		return $state;
	}

	/**
	 * The last check of the key file, if any.
	 *
	 * @return array{ok:bool,at:int,note:string}|null
	 */
	public static function last_check(): ?array {
		$state = Store::get( self::CHECK, null );
		if ( ! is_array( $state ) || ! isset( $state['ok'], $state['at'] ) ) {
			return null;
		}
		return array(
			'ok'   => (bool) $state['ok'],
			'at'   => (int) $state['at'],
			'note' => isset( $state['note'] ) && is_string( $state['note'] ) ? $state['note'] : '',
		);
	}

	/**
	 * The public address of a page of this site, for the hosts sent.
	 *
	 * @param string $url Address.
	 */
	public static function on_host( string $url ): bool {
		return '' !== $url && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === self::host();
	}

	/**
	 * True when search engines can reach the public pages at all.
	 */
	public static function is_public(): bool {
		$host   = self::host();
		$public = '' !== $host && false !== strpos( $host, '.' ) && 1 !== preg_match( '/\.(local|localhost|test|invalid|example|internal|lan|home)$/', $host );
		if ( $public && false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
			$public = false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		/**
		 * Filters whether search engines can reach this site (for tests).
		 *
		 * @param bool   $public Whether they can.
		 * @param string $host   Host.
		 */
		return (bool) apply_filters( 'seosonar_indexnow_is_public', $public, $host );
	}

	/**
	 * A typed address as a public address of this site, or empty.
	 *
	 * @param string $line What was typed: a path or a whole address.
	 */
	public static function typed( string $line ): string {
		$line = trim( $line );
		if ( '' === $line || strlen( $line ) > 2000 || preg_match( '/[\s<>"]/', $line ) ) {
			return '';
		}
		if ( '/' === $line[0] && ( ! isset( $line[1] ) || '/' !== $line[1] ) ) {
			$line = self::origin() . ( self::headless() ? '' : self::home_path() ) . $line;
		}
		$url = esc_url_raw( $line, array( 'https', 'http' ) );
		if ( '' === $url || ! self::on_host( $url ) ) {
			return '';
		}
		return Resolver::public_url( $url, true );
	}
}
