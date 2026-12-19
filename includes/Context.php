<?php
/**
 * What is being rendered.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Describes one page: its kind, its content type and its object.
 * Built from a WP_Query (a real visit or a resolved URI) or from an object.
 */
final class Context {

	/**
	 * One of: home, posts_page, singular, term, author, archive, date, search, front, 404, other.
	 *
	 * @var string
	 */
	public $kind = 'other';

	/**
	 * Key of the type level, e.g. post:product, tax:product_cat, special:home.
	 *
	 * @var string
	 */
	public $type_key = 'special:other';

	/**
	 * Object type of the item level: post, term, user or empty.
	 *
	 * @var string
	 */
	public $object_type = '';

	/**
	 * Object ID of the item level.
	 *
	 * @var int
	 */
	public $object_id = 0;

	/**
	 * The object itself: WP_Post, WP_Term, WP_User or WP_Post_Type.
	 *
	 * @var object|null
	 */
	public $object = null;

	/**
	 * Archive page number.
	 *
	 * @var int
	 */
	public $paged = 1;

	/**
	 * Page number inside a paginated post.
	 *
	 * @var int
	 */
	public $page = 1;

	/**
	 * Search phrase.
	 *
	 * @var string
	 */
	public $search = '';

	/**
	 * Date archive parts: year, month, day (0 when absent).
	 *
	 * @var int[]
	 */
	public $date = array(
		'year'  => 0,
		'month' => 0,
		'day'   => 0,
	);

	/**
	 * Query parameters of the request, limited to the allowed list.
	 *
	 * @var array<string,string>
	 */
	public $request_params = array();

	/**
	 * Path of a front-only page (kind "front"), without slashes at the ends.
	 *
	 * @var string
	 */
	public $path = '';

	/**
	 * Names of every query parameter of the request (names only, cleaned).
	 * Modules read it to recognise filtered or sorted listings.
	 *
	 * @var string[]
	 */
	public $query_keys = array();

	/**
	 * A part of the object that a module recognised in the request, such
	 * as one colour of a product. Core only carries it: the module that
	 * set it is the one that reads it. Empty for the object itself.
	 *
	 * @var string
	 */
	public $variant = '';

	/**
	 * Resolved values, memoised by the resolver for the life of this object.
	 *
	 * @var array<string,array>
	 */
	public $memo = array();

	/**
	 * Builds the context of a query.
	 *
	 * @param \WP_Query $query Main query or a resolved one.
	 */
	public static function from_query( \WP_Query $query ): self {
		$context        = new self();
		$context->paged = max( 1, (int) $query->get( 'paged' ) );
		$context->page  = max( 1, (int) $query->get( 'page' ) );

		if ( $query->is_404() ) {
			$context->set_404();
		} elseif ( $query->is_search() ) {
			$context->kind     = 'search';
			$context->type_key = 'special:search';
			$context->search   = wp_strip_all_tags( wp_unslash( (string) $query->get( 's' ) ) );
		} elseif ( $query->is_front_page() ) {
			$context->kind     = 'home';
			$context->type_key = 'special:home';
			if ( $query->is_page() ) {
				$post = $query->get_queried_object();
				if ( $post instanceof \WP_Post ) {
					$context->set_object( 'post', (int) $post->ID, $post );
				}
			}
		} elseif ( $query->is_home() ) {
			$context->kind     = 'posts_page';
			$context->type_key = 'special:home';
			$post              = get_post( (int) get_option( 'page_for_posts' ) );
			// WordPress goes on showing the list of posts at that address when the page itself is made private or put
			// back to draft. The page then lends nothing to the list (1.3.6): neither its SEO fields nor its own text.
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status && '' === (string) $post->post_password ) {
				$context->type_key = 'post:page';
				$context->set_object( 'post', (int) $post->ID, $post );
			}
		} elseif ( $query->is_singular() ) {
			$post = $query->get_queried_object();
			if ( $post instanceof \WP_Post ) {
				$context->kind     = 'singular';
				$context->type_key = 'post:' . $post->post_type;
				$context->set_object( 'post', (int) $post->ID, $post );
			} else {
				$context->set_404();
			}
		} elseif ( $query->is_category() || $query->is_tag() || $query->is_tax() ) {
			$term = $query->get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$context->kind     = 'term';
				$context->type_key = 'tax:' . $term->taxonomy;
				$context->set_object( 'term', (int) $term->term_id, $term );
			} else {
				$context->set_404();
			}
		} elseif ( $query->is_author() ) {
			$user = $query->get_queried_object();
			if ( $user instanceof \WP_User ) {
				$context->kind     = 'author';
				$context->type_key = 'special:author';
				$context->set_object( 'user', (int) $user->ID, $user );
			} else {
				$context->set_404();
			}
		} elseif ( $query->is_post_type_archive() ) {
			$post_type = $query->get( 'post_type' );
			if ( is_array( $post_type ) ) {
				$post_type = reset( $post_type );
			}
			$object = get_post_type_object( (string) $post_type );
			if ( $object ) {
				$context->kind     = 'archive';
				$context->type_key = 'archive:' . $object->name;
				$context->object   = $object;
			}
		} elseif ( $query->is_date() ) {
			$context->kind     = 'date';
			$context->type_key = 'special:date';
			$context->date     = array(
				'year'  => (int) $query->get( 'year' ),
				'month' => (int) $query->get( 'monthnum' ),
				'day'   => (int) $query->get( 'day' ),
			);
		}

		/**
		 * Filters a context. Modules use it to map special pages, such as a
		 * shop page, to their own type.
		 *
		 * @param Context        $context Context.
		 * @param \WP_Query|null $query   Query, or null when built from one object.
		 */
		$filtered = apply_filters( 'seosonar_context', $context, $query );
		return $filtered instanceof self ? $filtered : $context;
	}

	/**
	 * Builds the context of one post or term, outside any request.
	 * Used by the editor panel and the item REST route.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	public static function for_object( string $object_type, int $object_id ): ?self {
		$context = new self();

		if ( 'post' === $object_type ) {
			$post = get_post( $object_id );
			if ( ! $post instanceof \WP_Post ) {
				return null;
			}
			$context->kind     = 'singular';
			$context->type_key = 'post:' . $post->post_type;
			$context->set_object( 'post', (int) $post->ID, $post );

			if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
				$context->kind     = 'home';
				$context->type_key = 'special:home';
			}
			return self::filtered( $context );
		}

		if ( 'term' === $object_type ) {
			$term = get_term( $object_id );
			if ( ! $term instanceof \WP_Term ) {
				return null;
			}
			$context->kind     = 'term';
			$context->type_key = 'tax:' . $term->taxonomy;
			$context->set_object( 'term', (int) $term->term_id, $term );
			return self::filtered( $context );
		}

		return null;
	}

	/**
	 * Builds the context of a page that exists outside WordPress, such as
	 * a cart drawn by a headless front. Core never calls this by itself:
	 * a module answers with it for the addresses its owner listed.
	 *
	 * @param string $path Path as stored in the settings.
	 */
	public static function for_front_path( string $path ): self {
		$context           = new self();
		$context->kind     = 'front';
		$context->type_key = 'special:front';
		$context->path     = trim( $path, '/' );
		return self::filtered( $context );
	}

	/**
	 * Runs the context filter for a context built from one object.
	 *
	 * @param Context $context Context.
	 */
	private static function filtered( self $context ): self {
		/** This filter is documented in Context::from_query(). */
		$filtered = apply_filters( 'seosonar_context', $context, null );
		return $filtered instanceof self ? $filtered : $context;
	}

	/**
	 * Cleans a list of query parameter names.
	 *
	 * @param array $keys Raw names.
	 * @return string[]
	 */
	public static function clean_query_keys( array $keys ): array {
		$out = array();
		foreach ( array_slice( $keys, 0, 60 ) as $key ) {
			$key = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key );
			if ( '' !== $key && strlen( $key ) <= 60 ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Cleans the query parameters of a request: names and one-line values.
	 * Nothing here is trusted yet: a module that reads them compares each
	 * value with what it knows to exist.
	 *
	 * @param array $raw Unslashed parameters, as parsed from the address.
	 * @return array<string,string>
	 */
	public static function clean_query_args( array $raw ): array {
		$out = array();
		foreach ( array_slice( $raw, 0, 60, true ) as $key => $value ) {
			if ( ! is_string( $key ) || ! is_scalar( $value ) ) {
				continue;
			}
			// Names keep the percent sign: a name in another alphabet is
			// stored as percent-encoded octets.
			if ( '' === $key || strlen( $key ) > 200 || 1 === preg_match( '/[^A-Za-z0-9_\-%]/', $key ) ) {
				$key = wp_check_invalid_utf8( $key );
				if ( '' === $key || strlen( $key ) > 200 || 1 === preg_match( '/[\x00-\x20\x7f<>"\'&=#?]/', $key ) ) {
					continue;
				}
			}
			$out[ $key ] = Settings::clean_text( $value, 200 );
		}
		return $out;
	}

	/**
	 * Tells the modules which parameters the request carried, once the
	 * context is known and before anything is resolved from it. A module
	 * sets $variant here when the parameters point at a part of the object.
	 *
	 * @param array $raw Unslashed parameters, as parsed from the address.
	 */
	public function read_request( array $raw ): void {
		/**
		 * Fires once per page with its cleaned query parameters.
		 *
		 * @param Context              $context Page being rendered.
		 * @param array<string,string> $args    Parameter name => one-line value.
		 */
		do_action( 'seosonar_context_request', $this, self::clean_query_args( $raw ) );
		// Whatever was resolved before a module spoke no longer holds.
		$this->memo = array();
	}

	/**
	 * Turns this context into a 404.
	 */
	public function set_404(): void {
		$this->kind        = '404';
		$this->type_key    = 'special:404';
		$this->object_type = '';
		$this->object_id   = 0;
		$this->object      = null;
	}

	/**
	 * Sets the item-level object.
	 *
	 * @param string $object_type post, term or user.
	 * @param int    $object_id   Object ID.
	 * @param object $instance    The object.
	 */
	private function set_object( string $object_type, int $object_id, $instance ): void {
		$this->object_type = $object_type;
		$this->object_id   = $object_id;
		$this->object      = $instance;
	}

	/**
	 * What the edit screen holds and has not saved yet, beyond the text
	 * of the object: its main image, and what a module reads there (the
	 * gallery and the codes of a product). Empty everywhere else.
	 *
	 * @var array<string,mixed>
	 */
	private $unsaved = array();

	/**
	 * One value of the edit screen that is not saved yet, or null when
	 * the screen sent none: the saved one is then the one to read.
	 *
	 * @param string $key featured_image, gallery, sku, gtin or mpn.
	 * @return mixed
	 */
	public function unsaved( string $key ) {
		return array_key_exists( $key, $this->unsaved ) ? $this->unsaved[ $key ] : null;
	}

	/**
	 * The main image of a post: the one the edit screen holds when it
	 * sent one, the saved one otherwise. 0 for none.
	 */
	public function main_image_id(): int {
		if ( array_key_exists( 'featured_image', $this->unsaved ) ) {
			return (int) $this->unsaved['featured_image'];
		}
		if ( ! $this->object instanceof \WP_Post || ! function_exists( 'get_post_thumbnail_id' ) ) {
			return 0;
		}
		return (int) get_post_thumbnail_id( (int) $this->object->ID );
	}

	/**
	 * A copy of this context that carries values of the edit screen that
	 * are not saved yet. Nothing stored is touched.
	 *
	 * @param array<string,mixed> $values Values, already cleaned.
	 */
	public function with_unsaved( array $values ): self {
		$copy          = clone $this;
		$copy->memo    = array();
		$copy->unsaved = array_merge( $this->unsaved, $values );
		return $copy;
	}

	/**
	 * A copy of this context whose post or term carries text that is not
	 * saved yet, to show what the page would say once it is. The stored
	 * object is never touched.
	 *
	 * @param array $draft Any of: title, content, excerpt, slug.
	 */
	public function with_draft( array $draft ): self {
		$copy       = clone $this;
		$copy->memo = array();

		if ( $this->object instanceof \WP_Post ) {
			$map = array(
				'title'   => 'post_title',
				'content' => 'post_content',
				'excerpt' => 'post_excerpt',
				'slug'    => 'post_name',
			);
		} elseif ( $this->object instanceof \WP_Term ) {
			$map = array(
				'title'   => 'name',
				'excerpt' => 'description',
				'slug'    => 'slug',
			);
		} else {
			return $copy;
		}

		$object = clone $this->object;
		foreach ( $map as $key => $property ) {
			if ( isset( $draft[ $key ] ) && is_string( $draft[ $key ] ) ) {
				$object->$property = $draft[ $key ];
			}
		}
		$copy->object = $object;
		return $copy;
	}

	/**
	 * Highest page number of the request, archive or in-post.
	 */
	public function page_number(): int {
		return max( 1, (int) $this->paged, (int) $this->page );
	}
}
