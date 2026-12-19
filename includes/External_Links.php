<?php
/**
 * Links to other sites: open them in a new tab, mark them nofollow.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applied when a page is shown, never written into the content: switching an
 * option off gives every link back as it was written. Only links to another
 * site are touched; links to this site, to its public front and to the
 * domains set apart stay as they are.
 */
final class External_Links {

	/**
	 * Most domains kept apart.
	 */
	const MAX_EXCEPT = 200;

	/**
	 * Hosts of this site, worked out once per request.
	 *
	 * @var string[]|null
	 */
	private static $own = null;

	/**
	 * Registers the filters, when an option is on.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'hook' ) );
	}

	/**
	 * Hooks the content filters once the settings can be read.
	 */
	public static function hook(): void {
		$settings = self::settings();
		if ( ! $settings['new_tab'] && ! $settings['nofollow'] ) {
			return;
		}
		add_filter( 'the_content', array( __CLASS__, 'filter' ), 999 );
		add_filter( 'woocommerce_short_description', array( __CLASS__, 'filter' ), 999 );
	}

	/**
	 * Default settings.
	 *
	 * @return array{new_tab:bool,nofollow:bool,except:string[]}
	 */
	public static function defaults(): array {
		return array(
			'new_tab'  => false,
			'nofollow' => false,
			'except'   => array(),
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array{new_tab:bool,nofollow:bool,except:string[]}
	 */
	public static function settings(): array {
		$stored = Settings::get( 'external_links', array() );
		$stored = is_array( $stored ) ? array_merge( self::defaults(), array_intersect_key( $stored, self::defaults() ) ) : self::defaults();
		return array(
			'new_tab'  => ! empty( $stored['new_tab'] ),
			'nofollow' => ! empty( $stored['nofollow'] ),
			'except'   => is_array( $stored['except'] ) ? array_values( array_filter( $stored['except'], 'is_string' ) ) : array(),
		);
	}

	/**
	 * Cleans the settings sent by the form.
	 *
	 * @param mixed $raw Posted value.
	 * @return array{new_tab:bool,nofollow:bool,except:string[]}
	 */
	public static function sanitize( $raw ): array {
		$out = self::settings();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( array( 'new_tab', 'nofollow' ) as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$out[ $key ] = wp_validate_boolean( is_scalar( $raw[ $key ] ) ? $raw[ $key ] : false );
			}
		}
		if ( array_key_exists( 'except', $raw ) ) {
			$out['except'] = self::clean_hosts( $raw['except'] );
		}
		return $out;
	}

	/**
	 * Domains from a text, one per line (or commas), or from a list: a full
	 * address keeps its host only; "www." is dropped; anything that is not a
	 * host name is left out.
	 *
	 * @param mixed $raw Text or list.
	 * @return string[]
	 */
	public static function clean_hosts( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,]+/', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$item = strtolower( trim( $item ) );
			if ( '' === $item ) {
				continue;
			}
			if ( false !== strpos( $item, '/' ) ) {
				$host = wp_parse_url( false === strpos( $item, '//' ) ? 'http://' . $item : $item, PHP_URL_HOST );
				$item = is_string( $host ) ? $host : '';
			}
			$item = self::bare( $item );
			if ( 1 === preg_match( '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $item ) ) {
				$out[ $item ] = true;
			}
			if ( count( $out ) >= self::MAX_EXCEPT ) {
				break;
			}
		}
		return array_keys( $out );
	}

	/**
	 * A host without its "www.".
	 *
	 * @param string $host Host.
	 */
	private static function bare( string $host ): string {
		$host = rtrim( strtolower( $host ), '.' );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Hosts that belong to this site: WordPress itself and its public front.
	 *
	 * @return string[]
	 */
	private static function own_hosts(): array {
		if ( null === self::$own ) {
			$hosts = array();
			foreach ( array( home_url( '/' ), site_url( '/' ), Settings::public_origin() ) as $url ) {
				$host = is_string( $url ) && '' !== $url ? wp_parse_url( $url, PHP_URL_HOST ) : '';
				if ( is_string( $host ) && '' !== $host ) {
					$hosts[] = self::bare( $host );
				}
			}
			self::$own = array_values( array_unique( $hosts ) );
		}
		return self::$own;
	}

	/**
	 * Whether an address leads to another site that is not set apart.
	 *
	 * @param string   $href   Link address.
	 * @param string[] $except Domains set apart.
	 */
	public static function is_external( string $href, array $except ): bool {
		$href = trim( $href );
		if ( 0 === strpos( $href, '//' ) ) {
			$href = 'https:' . $href;
		}
		$scheme = wp_parse_url( $href, PHP_URL_SCHEME );
		$host   = wp_parse_url( $href, PHP_URL_HOST );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) || ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$host = self::bare( $host );
		foreach ( array_merge( self::own_hosts(), $except ) as $kept ) {
			if ( $host === $kept || substr( $host, -strlen( '.' . $kept ) ) === '.' . $kept ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Adds the attributes to the links of a piece of content.
	 *
	 * @param mixed $html Content.
	 * @return mixed
	 */
	public static function filter( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<a' ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		return self::apply( $html, self::settings() );
	}

	/**
	 * Adds the attributes, with the settings given.
	 *
	 * @param string $html     Content.
	 * @param array  $settings Settings (see settings()).
	 */
	public static function apply( string $html, array $settings ): string {
		if ( empty( $settings['new_tab'] ) && empty( $settings['nofollow'] ) ) {
			return $html;
		}
		$except    = isset( $settings['except'] ) && is_array( $settings['except'] ) ? $settings['except'] : array();
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'A' ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || ! self::is_external( $href, $except ) ) {
				continue;
			}
			$rel    = $processor->get_attribute( 'rel' );
			$tokens = is_string( $rel ) ? preg_split( '/\s+/', strtolower( trim( $rel ) ), -1, PREG_SPLIT_NO_EMPTY ) : array();
			$tokens = is_array( $tokens ) ? $tokens : array();
			if ( ! empty( $settings['new_tab'] ) && null === $processor->get_attribute( 'target' ) ) {
				$processor->set_attribute( 'target', '_blank' );
				$tokens[] = 'noopener';
			}
			// "sponsored" and "ugc" already tell search engines not to pass trust.
			if ( ! empty( $settings['nofollow'] ) && ! array_intersect( $tokens, array( 'nofollow', 'sponsored', 'ugc' ) ) ) {
				$tokens[] = 'nofollow';
			}
			$tokens = array_values( array_unique( $tokens ) );
			if ( array() !== $tokens ) {
				$processor->set_attribute( 'rel', implode( ' ', $tokens ) );
			}
		}
		return $processor->get_updated_html();
	}
}
