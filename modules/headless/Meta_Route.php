<?php
/**
 * Headless module: the REST route a front reads its tags from.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

use SEOsonar\Builder;
use SEOsonar\Context;
use SEOsonar\Meta_Store;
use SEOsonar\Rest;
use SEOsonar\Settings;
use SEOsonar\Uri_Resolver;
use SEOsonar\Visitor;

defined( 'ABSPATH' ) || exit;

/**
 * GET seosonar/v1/meta?uri=/path/
 *
 * Title, meta tags, links and structured data of a public page, for a
 * front that prints them itself.
 */
final class Meta_Route {

	/**
	 * Registers the hook.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Registers the route.
	 */
	public static function register(): void {
		if ( ! Setup::enabled() ) {
			return;
		}
		register_rest_route(
			Rest::ROUTE_NAMESPACE,
			'/meta',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_meta' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
				'args'                => array(
					'uri' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Path of the public page, e.g. /product/sample/. A full URL on this site is accepted.',
					),
				),
			)
		);
	}

	/**
	 * Full address of the route.
	 */
	public static function url(): string {
		return rest_url( Rest::ROUTE_NAMESPACE . '/meta' );
	}

	/**
	 * The route is public only when the owner opened it; otherwise only
	 * logged-in editors can call it.
	 */
	public static function can_read(): bool {
		if ( ! Setup::enabled() ) {
			return false;
		}
		return ! empty( Setup::settings()['rest_public'] ) || current_user_can( 'edit_posts' );
	}

	/**
	 * GET /meta.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_meta( \WP_REST_Request $request ) {
		$uri = Rest::normalize_uri( $request['uri'] );
		if ( is_wp_error( $uri ) ) {
			return $uri;
		}

		$part      = self::part( Uri_Resolver::translated( $uri ) );
		$cache_key = self::cache_key( $uri, $part );
		$data      = wp_cache_get( $cache_key, Meta_Store::GROUP );

		if ( ! is_array( $data ) ) {
			// The tags describe the public page, and the answer is stored for
			// everyone: it is always built as an anonymous visitor sees it,
			// never with the prices or the rights of whoever is asking.
			$data = Visitor::run(
				static function () use ( $uri ) {
					$resolved   = Uri_Resolver::resolve( $uri );
					$context    = $resolved['context'];
					$containers = Builder::build( $context );

					return array(
						'uri'     => $uri,
						'status'  => (int) $resolved['status'],
						/**
						 * Filters what the answer says about the page. A module adds
						 * what a front needs to draw a part of a page, such as the
						 * filters of a filter page. The five keys below are kept.
						 *
						 * @param array   $data    kind, type, object_type, id, variant.
						 * @param Context $context Page.
						 */
						'context' => self::context_data( $context ),
						'title'   => $containers['title'],
						'meta'    => array_values( $containers['meta'] ),
						'links'   => array_values( $containers['links'] ),
						'jsonld'  => array_values( $containers['jsonld'] ),
						/**
						 * Filters the trail of the page, for a front that draws
						 * its own breadcrumbs: a list of [ name, url ], the home
						 * page first. Empty when no module works one out.
						 *
						 * @param array   $trail   Trail.
						 * @param Context $context Page.
						 */
						'breadcrumbs' => array_values( (array) apply_filters( 'seosonar_meta_breadcrumbs', array(), $context ) ),
					);
				}
			);

			// Only real pages are cached. Not-found paths and search phrases are
			// unbounded, and caching them would let anyone fill the cache.
			// An address that names a part nobody recognised is not cached
			// either: anyone can invent such names without end.
			$recognised = '' === $part || '' !== $data['context']['variant'];
			if ( 200 === $data['status'] && 'search' !== $data['context']['kind'] && $recognised ) {
				wp_cache_set( $cache_key, $data, Meta_Store::GROUP, HOUR_IN_SECONDS );
			}
		}

		$response = rest_ensure_response( $data );
		if ( ! empty( Setup::settings()['rest_public'] ) && ! is_user_logged_in() ) {
			$response->header( 'Cache-Control', 'public, max-age=300' );
		}
		return $response;
	}

	/**
	 * What the answer says about the page.
	 *
	 * @param Context $context Page.
	 */
	private static function context_data( Context $context ): array {
		$data = array(
			'kind'        => $context->kind,
			'type'        => $context->type_key,
			'object_type' => $context->object_type,
			'id'          => (int) $context->object_id,
			// The part of the object the address asked for, such as one
			// variation of a product. Empty for the whole.
			'variant'     => (string) $context->variant,
		);
		$more = apply_filters( 'seosonar_meta_context', $data, $context );
		return is_array( $more ) ? array_merge( $more, $data ) : $data;
	}

	/**
	 * The part of a page an address may be asking for, as a short word for
	 * the cache key. A module answers from the parameters alone, before
	 * the page is known, and only with values it knows to exist: the word
	 * is then one of a bounded set, whatever the address carries.
	 *
	 * @param string $uri Normalised URI.
	 */
	private static function part( string $uri ): string {
		$parts = wp_parse_url( $uri );
		$query = array();
		if ( is_array( $parts ) && ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
		}
		if ( empty( $query ) ) {
			return '';
		}

		/**
		 * Filters the part of a page an address asks for, for the cache.
		 *
		 * @param string               $part Empty: the whole page.
		 * @param array<string,string> $args Cleaned query parameters.
		 */
		$part = apply_filters( 'seosonar_cache_part', '', Context::clean_query_args( $query ) );
		return is_string( $part ) && '' !== $part ? substr( md5( $part ), 0, 16 ) : '';
	}

	/**
	 * Cache key of a URI. Query parameters that cannot change the answer are
	 * left out, so "?utm_source=x" variants share one entry.
	 *
	 * @param string $uri  Normalised URI.
	 * @param string $part Part of the page the address asks for, from part().
	 */
	private static function cache_key( string $uri, string $part = '' ): string {
		global $wp;

		$parts = wp_parse_url( $uri );
		$path  = is_array( $parts ) && isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$query = array();
		if ( is_array( $parts ) && ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
		}

		$relevant = (array) Settings::get( 'allowed_url_params', array() );
		if ( $wp instanceof \WP ) {
			$relevant = array_merge( $relevant, (array) $wp->public_query_vars );
		}
		$all_keys = Context::clean_query_keys( array_keys( $query ) );
		$query    = array_intersect_key( $query, array_flip( array_filter( $relevant, 'is_string' ) ) );
		ksort( $query );

		/**
		 * Lets a module vary the cache by something the parameters above do
		 * not capture, for example "this listing is filtered". Return a short
		 * fixed word, never raw request data, so the cache stays bounded.
		 *
		 * @param string   $salt     Extra cache salt.
		 * @param string[] $all_keys Names of every query parameter.
		 */
		$salt = (string) apply_filters( 'seosonar_cache_salt', '', $all_keys );
		$salt = substr( preg_replace( '/[^a-z0-9_,]/', '', $salt ), 0, 40 );

		return 'meta:' . md5( $path . '?' . wp_json_encode( $query ) . '#' . $salt . '#' . $part ) . ':' . Meta_Store::last_changed();
	}
}
