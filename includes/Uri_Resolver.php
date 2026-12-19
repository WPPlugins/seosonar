<?php
/**
 * URI to context: what a public address of the site stands for.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Finds what a public URI points to, the way WordPress itself would,
 * without touching the main query.
 *
 * The matching mirrors WP::parse_request() and url_to_postid(): rewrite
 * rules first, then public query variables. Nothing private is reachable:
 * only public query variables are read and only publicly viewable content
 * is returned.
 *
 * Used by the page preview of the dashboard, and by the Headless module
 * to answer its REST route.
 */
final class Uri_Resolver {

	/**
	 * Query variables never honoured from a URI.
	 */
	const BLOCKED_VARS = array(
		// "?author=1" would turn a user ID into a login slug: user enumeration.
		'author',
		'preview',
		'preview_id',
		'preview_nonce',
		'rest_route',
		'embed',
		'feed',
		'robots',
		'favicon',
		'sitemap',
		'sitemap-subtype',
		'sitemap-stylesheet',
		'sitemap-stylesheet-index',
		'error',
		'cpage',
		'tb',
		'withcomments',
		'withoutcomments',
		'order',
		'orderby',
		'exact',
		'sentence',
		'static',
		'pb',
		'calendar',
		'more',
	);

	/**
	 * An address as the resolver reads it. A module can say that a path
	 * stands for another address: a clean filter address stands for its
	 * category with parameters. Anything that is not a path of this site
	 * is refused, and the address is then read as it came.
	 *
	 * @param string $uri Normalised URI.
	 */
	public static function translated( string $uri ): string {
		/**
		 * Filters the address the resolver reads.
		 *
		 * @param string $uri URI starting with a slash.
		 */
		$read = apply_filters( 'seosonar_resolve_uri', $uri );
		return is_string( $read ) && false === strpos( $read, '\\' ) && 1 === preg_match( '#^/(?!/)[^\s<>"]{0,2000}$#', $read ) ? $read : $uri;
	}

	/**
	 * Resolves a normalised URI ("/path/?query").
	 *
	 * @param string $uri URI starting with a slash.
	 * @return array{status:int,context:Context}
	 */
	public static function resolve( string $uri ): array {
		global $wp, $wp_rewrite;

		$uri = self::translated( $uri );

		$parts       = wp_parse_url( $uri );
		$path        = is_array( $parts ) && isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$uri_query   = array();
		$not_found   = new Context();
		$not_found->set_404();

		if ( is_array( $parts ) && ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $uri_query );
		}

		if ( ! $wp instanceof \WP || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return array(
				'status'  => 404,
				'context' => $not_found,
			);
		}

		// Path relative to the home URL, as WP::parse_request() sees it.
		$request   = trim( $path, '/' );
		$home_path = trim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home_path && 0 === strpos( $request . '/', $home_path . '/' ) ) {
			$request = trim( substr( $request, strlen( $home_path ) ), '/' );
		}
		if ( $request === $wp_rewrite->index ) {
			$request = '';
		} elseif ( 0 === strpos( $request, $wp_rewrite->index . '/' ) ) {
			$request = trim( substr( $request, strlen( $wp_rewrite->index ) ), '/' );
		}

		/**
		 * Lets a module answer for an address WordPress does not have, such
		 * as a page that only exists on a headless front. Asked before
		 * WordPress gets a chance to match something else of that name.
		 *
		 * @param Context|null $context Null: let WordPress look.
		 * @param string       $request Path without slashes at the ends.
		 */
		$virtual = apply_filters( 'seosonar_resolve_path', null, $request );
		if ( $virtual instanceof Context ) {
			$virtual->query_keys = Context::clean_query_keys( array_keys( $uri_query ) );
			return array(
				'status'  => 200,
				'context' => $virtual,
			);
		}

		$perma_vars = array();
		$matched    = false;
		$rules      = $wp_rewrite->wp_rewrite_rules();

		if ( '' !== $request && is_array( $rules ) && ! empty( $rules ) ) {
			foreach ( $rules as $match => $rule_query ) {
				if ( ! preg_match( "#^$match#", $request, $matches ) && ! preg_match( "#^$match#", urldecode( $request ), $matches ) ) {
					continue;
				}

				// A verbose page rule only counts when the page exists.
				if ( $wp_rewrite->use_verbose_page_rules && preg_match( '/pagename=\$matches\[([0-9]+)\]/', $rule_query, $varmatch ) ) {
					$page = get_page_by_path( $matches[ $varmatch[1] ] );
					if ( ! $page ) {
						continue;
					}
					$status_object = get_post_status_object( $page->post_status );
					if ( ! $status_object || ( ! $status_object->public && ! $status_object->protected && ! $status_object->private && $status_object->exclude_from_search ) ) {
						continue;
					}
				}

				$rule_query = preg_replace( '!^.+\?!', '', $rule_query );
				$rule_query = addslashes( \WP_MatchesMapRegex::apply( (string) $rule_query, $matches ) );
				parse_str( $rule_query, $perma_vars );
				$matched = true;
				break;
			}
		}

		// A path that matches no rewrite rule is a 404. With plain permalinks
		// only the root path is valid and everything travels in the query.
		if ( '' !== $request && ! $matched ) {
			return array(
				'status'  => 404,
				'context' => $not_found,
			);
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, applied exactly as WP::parse_request() does.
		$public_vars = (array) apply_filters( 'query_vars', $wp->public_query_vars );

		$post_type_vars = array();
		foreach ( get_post_types( array(), 'objects' ) as $post_type => $object ) {
			if ( is_post_type_viewable( $object ) && $object->query_var ) {
				$post_type_vars[ $object->query_var ] = $post_type;
			}
		}

		$query_vars = array();
		foreach ( $public_vars as $var ) {
			if ( ! is_string( $var ) || in_array( $var, self::BLOCKED_VARS, true ) ) {
				continue;
			}
			if ( isset( $perma_vars[ $var ] ) ) {
				$value = $perma_vars[ $var ];
			} elseif ( isset( $uri_query[ $var ] ) ) {
				// WP_Query expects slashed input, as it gets from $_GET.
				$value = wp_slash( $uri_query[ $var ] );
			} else {
				continue;
			}
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$query_vars[ $var ] = (string) $value;

			if ( isset( $post_type_vars[ $var ] ) ) {
				$query_vars['post_type'] = $post_type_vars[ $var ];
				$query_vars['name']      = (string) $value;
			}
		}

		// Same guards as core: only publicly queryable types and taxonomies.
		if ( isset( $query_vars['post_type'] ) && ! in_array( $query_vars['post_type'], get_post_types( array( 'publicly_queryable' => true ) ), true ) ) {
			unset( $query_vars['post_type'] );
		}
		if ( isset( $query_vars['taxonomy'] ) ) {
			$taxonomy = get_taxonomy( $query_vars['taxonomy'] );
			if ( ! $taxonomy || ! $taxonomy->publicly_queryable ) {
				unset( $query_vars['taxonomy'], $query_vars['term'] );
			}
		}

		$query_vars = wp_resolve_numeric_slug_conflicts( $query_vars );

		$query = new \WP_Query();

		// Keep the lookup cheap: the answer only needs the queried object.
		$limit = static function ( $candidate ) use ( $query ) {
			if ( $candidate !== $query ) {
				return;
			}
			if ( (int) $candidate->get( 'paged' ) < 2 ) {
				$candidate->set( 'posts_per_page', 1 );
			}
			$candidate->set( 'no_found_rows', true );
			$candidate->set( 'ignore_sticky_posts', true );
			$candidate->set( 'update_post_meta_cache', false );
			$candidate->set( 'update_post_term_cache', false );
		};
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		add_action( 'pre_get_posts', $limit, PHP_INT_MAX );
		try {
			// Read as a visitor's request is: from an admin screen, WordPress
			// would not recognise the home page.
			Visitor::front(
				static function () use ( $query, $query_vars ) {
					$query->query( $query_vars );
				}
			);
		} finally {
			remove_action( 'pre_get_posts', $limit, PHP_INT_MAX );
		}

		$status = self::status( $query );
		if ( 200 !== $status ) {
			return array(
				'status'  => $status,
				'context' => $not_found,
			);
		}

		$context = Context::from_query( $query );
		if ( '404' === $context->kind ) {
			return array(
				'status'  => 404,
				'context' => $context,
			);
		}

		// WordPress answers a page address with a media file of the same name
		// when no page has it. Where media pages are not shown, that is no page.
		if ( $context->object instanceof \WP_Post && 'attachment' === $context->object->post_type && ! self::media_pages() ) {
			return array(
				'status'  => 404,
				'context' => $not_found,
			);
		}

		$context->query_keys = Context::clean_query_keys( array_keys( $uri_query ) );

		foreach ( (array) Settings::get( 'allowed_url_params', array() ) as $param ) {
			if ( isset( $uri_query[ $param ] ) && is_scalar( $uri_query[ $param ] ) ) {
				$context->request_params[ $param ] = Settings::clean_text( $uri_query[ $param ], 200 );
			}
		}
		$context->read_request( $uri_query );

		return array(
			'status'  => 200,
			'context' => $context,
		);
	}

	/**
	 * Whether a media file has a page of its own on this site. WordPress
	 * decides (Settings → Media since 6.4); a module may know better.
	 */
	private static function media_pages(): bool {
		$shown = (bool) (int) get_option( 'wp_attachment_pages_enabled', 1 );

		/**
		 * Filters whether media files have a page of their own on this site.
		 *
		 * @param bool $shown What WordPress itself is set to.
		 */
		return (bool) apply_filters( 'seosonar_media_pages', $shown );
	}

	/**
	 * 200 when the query points to something public, else 404.
	 * The check ignores who is asking, so answers are safe to cache.
	 *
	 * @param \WP_Query $query Resolved query.
	 */
	private static function status( \WP_Query $query ): int {
		if ( $query->is_singular() ) {
			$post = $query->get_queried_object();
			if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
				return 404;
			}
			return 200;
		}

		if ( $query->is_category() || $query->is_tag() || $query->is_tax() ) {
			$term = $query->get_queried_object();
			if ( ! $term instanceof \WP_Term || ! is_taxonomy_viewable( $term->taxonomy ) ) {
				return 404;
			}
		} elseif ( $query->is_author() ) {
			if ( ! $query->get_queried_object() instanceof \WP_User ) {
				return 404;
			}
		} elseif ( $query->is_date() && ! $query->have_posts() ) {
			return 404;
		}

		// A page number past the end is a 404, as on the real site.
		if ( (int) $query->get( 'paged' ) > 1 && ! $query->have_posts() ) {
			return 404;
		}

		return 200;
	}
}
