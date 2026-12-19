<?php
/**
 * Classic page head.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the tags in wp_head for ordinary themes.
 * Tags only: no script, no stylesheet, no font.
 */
final class Head {

	/**
	 * Context of the current request.
	 *
	 * @var Context|null
	 */
	private static $context = null;

	/**
	 * Registers the front-end hooks.
	 */
	public static function init(): void {
		if ( Settings::get( 'remove_generator' ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
		}

		if ( ! Settings::get( 'render_enabled' ) ) {
			return;
		}

		add_filter( 'pre_get_document_title', array( __CLASS__, 'title' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'render' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'headers' ), 20 );

		// Core only prints a canonical on single posts; ours covers every page.
		remove_action( 'wp_head', 'rel_canonical' );
	}

	/**
	 * Context of the main query, built once.
	 */
	public static function context(): Context {
		global $wp_query;

		if ( null === self::$context ) {
			$context = $wp_query instanceof \WP_Query ? Context::from_query( $wp_query ) : new Context();

			foreach ( (array) Settings::get( 'allowed_url_params', array() ) as $param ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: builds the canonical URL of a public page.
				if ( isset( $_GET[ $param ] ) && is_scalar( $_GET[ $param ] ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: builds the canonical URL of a public page; tags are removed as the value is read.
					$context->request_params[ $param ] = Settings::clean_text( wp_strip_all_tags( wp_unslash( $_GET[ $param ] ) ), 200 );
				}
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- parameter names only, read-only.
			$context->query_keys = Context::clean_query_keys( array_keys( $_GET ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: tells which part of a public page is asked for; cleaned in clean_query_args().
			$context->read_request( (array) wp_unslash( $_GET ) );

			self::$context = $context;
		}
		return self::$context;
	}

	/**
	 * Document title.
	 *
	 * @param string $title Title set by an earlier filter.
	 */
	public static function title( $title ) {
		if ( is_feed() || is_embed() ) {
			return $title;
		}
		$resolved = Resolver::resolve( self::context() );
		$value    = (string) $resolved['title']['value'];

		// Core prints this value as is, so it is escaped here.
		return '' !== $value ? esc_html( $value ) : $title;
	}

	/**
	 * Robots directives, merged into core's own robots tag so the page
	 * never carries two of them.
	 *
	 * @param array $robots Directives collected by core and other plugins.
	 */
	public static function robots( $robots ) {
		if ( ! is_array( $robots ) || is_embed() ) {
			return $robots;
		}

		$resolved = Resolver::resolve( self::context() );
		$map      = (array) $resolved['robots']['value'];
		$source   = (string) $resolved['robots']['source'];

		// Another component asked for noindex (a cart page, for instance).
		// Only an explicit choice at type or item level may lift it.
		$explicit = in_array( $source, array( 'type', 'item' ), true );
		if ( ! empty( $robots['noindex'] ) && ! ( $explicit && ! empty( $map['index'] ) ) ) {
			$map['index'] = false;
		}
		if ( ! empty( $robots['nofollow'] ) && ! $explicit ) {
			$map['follow'] = false;
		}

		unset( $robots['index'], $robots['noindex'], $robots['follow'], $robots['nofollow'] );

		$out = array(
			( ! empty( $map['index'] ) ? 'index' : 'noindex' )   => true,
			( ! empty( $map['follow'] ) ? 'follow' : 'nofollow' ) => true,
		);
		foreach ( array( 'noarchive', 'nosnippet', 'noimageindex' ) as $flag ) {
			if ( ! empty( $map[ $flag ] ) ) {
				$out[ $flag ] = true;
			}
		}
		if ( empty( $map['index'] ) || ! empty( $map['nosnippet'] ) || ! empty( $map['noimageindex'] ) ) {
			unset( $robots['max-image-preview'] );
		}

		return array_merge( $out, $robots );
	}

	/**
	 * Prints meta tags, link tags and JSON-LD.
	 */
	public static function render(): void {
		if ( is_embed() ) {
			return;
		}

		$containers = Builder::build( self::context() );

		foreach ( $containers['meta'] as $tag ) {
			if ( ! is_array( $tag ) || ! isset( $tag['content'] ) || '' === (string) $tag['content'] ) {
				continue;
			}
			// Robots travels through the wp_robots filter above.
			if ( isset( $tag['name'] ) && 'robots' === $tag['name'] ) {
				continue;
			}
			if ( isset( $tag['property'] ) ) {
				printf( '<meta property="%s" content="%s" />' . "\n", esc_attr( $tag['property'] ), esc_attr( $tag['content'] ) );
			} elseif ( isset( $tag['name'] ) ) {
				printf( '<meta name="%s" content="%s" />' . "\n", esc_attr( $tag['name'] ), esc_attr( $tag['content'] ) );
			}
		}

		foreach ( $containers['links'] as $tag ) {
			if ( ! is_array( $tag ) || empty( $tag['rel'] ) || empty( $tag['href'] ) ) {
				continue;
			}
			if ( ! empty( $tag['hreflang'] ) ) {
				printf( '<link rel="%s" href="%s" hreflang="%s" />' . "\n", esc_attr( $tag['rel'] ), esc_url( $tag['href'] ), esc_attr( $tag['hreflang'] ) );
			} else {
				printf( '<link rel="%s" href="%s" />' . "\n", esc_attr( $tag['rel'] ), esc_url( $tag['href'] ) );
			}
		}

		foreach ( $containers['jsonld'] as $node ) {
			if ( ! is_array( $node ) || empty( $node ) ) {
				continue;
			}
			// Encoded where it is printed (1.11.6), with every escape of wp_json_encode() kept (slashes, non-ASCII) and
			// four more added: <, >, &, ' and " inside a value are written as \u00XX, so no value can close the tag.
			if ( false !== wp_json_encode( $node ) ) {
				echo '<script type="application/ld+json">' . wp_json_encode( $node, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '</script>' . "\n";
			}
		}
	}

	/**
	 * Sends X-Robots-Tag when the page is restricted.
	 * Only restrictions are sent, so the header can never contradict a
	 * noindex decided elsewhere.
	 */
	public static function headers(): void {
		if ( ! Settings::get( 'headers_enabled' ) || headers_sent() || is_embed() ) {
			return;
		}

		$resolved = Resolver::resolve( self::context() );
		$map      = (array) $resolved['robots']['value'];

		$restricted = empty( $map['index'] ) || empty( $map['follow'] )
			|| ! empty( $map['noarchive'] ) || ! empty( $map['nosnippet'] ) || ! empty( $map['noimageindex'] );

		if ( $restricted ) {
			header( 'X-Robots-Tag: ' . Builder::robots_string( $map ), true );
		}
	}
}
