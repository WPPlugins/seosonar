<?php
/**
 * Inheritance: the page itself, its category, its content type, the site.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves title, description, robots and canonical for a context.
 * Each value comes from the first level that defines it:
 * item, then content type, then global. For the title and the
 * description of a page that is sorted into categories, one more level
 * sits between the item and its type: the templates its category gives
 * to its own pages (see Item_Templates).
 */
final class Resolver {

	/**
	 * Resolves every value of a context.
	 *
	 * @param Context    $context     Page being rendered.
	 * @param bool       $ignore_item Skip the item level, to show what an item inherits.
	 * @param array|null $draft_item  Item values not saved yet, used in place of
	 *                                the stored ones: what the page would say if
	 *                                they were saved. Never memoised.
	 * @return array {
	 *     @type array $title       value, source, template; term when the source is "category".
	 *     @type array $description value, source, template; term when the source is "category".
	 *     @type array $robots      value (map), source.
	 *     @type array $canonical   value, source.
	 * }
	 */
	public static function resolve( Context $context, bool $ignore_item = false, ?array $draft_item = null ): array {
		// Memoised on the context itself: several hooks ask for the same page.
		$memo_key = $ignore_item ? 'inherited' : 'full';
		if ( null === $draft_item && isset( $context->memo[ $memo_key ] ) ) {
			return $context->memo[ $memo_key ];
		}

		$settings = Settings::all();
		$global   = $settings['global'];
		$type     = Settings::type_config( $context->type_key );
		$item     = Meta_Store::empty_row();
		if ( null !== $draft_item ) {
			$item = array_merge( $item, array_intersect_key( $draft_item, $item ) );
		} elseif ( ! $ignore_item && '' !== $context->object_type && $context->object_id > 0 ) {
			$item = Meta_Store::get( $context->object_type, $context->object_id );
		}

		// "Without the name of the site" is a choice made for the page, not a text of
		// its own: it also holds for what the page inherits, so it is read even when
		// the item level is left aside.
		$plain = Meta_Store::no_site_name( $item );
		if ( null === $draft_item && $ignore_item && '' !== $context->object_type && $context->object_id > 0 ) {
			$plain = Meta_Store::no_site_name( Meta_Store::get( $context->object_type, $context->object_id ) );
		}

		// What the categories of a single page give it. Nothing is read when no category has a template.
		$category = array(
			'title'            => '',
			'description'      => '',
			'title_term'       => 0,
			'description_term' => 0,
		);
		if ( 'post' === $context->object_type && $context->object_id > 0 && 0 === strpos( $context->type_key, 'post:' ) ) {
			$category = Item_Templates::for_post( $context->object_id, substr( $context->type_key, 5 ) );
		}

		$robots = self::robots( $global, $type, $item );

		$resolved = array(
			'title'       => self::title( $context, $settings, $global, $type, $item, $category, $plain ),
			'description' => self::description( $context, $settings, $global, $type, $item, $category ),
			'robots'      => $robots,
			'canonical'   => self::canonical( $context, $settings, $item, $robots['value'] ),
		);

		/**
		 * Filters the resolved values of a page.
		 *
		 * @param array   $resolved Resolved values.
		 * @param Context $context  Page being rendered.
		 */
		$resolved = (array) apply_filters( 'seosonar_resolved', $resolved, $context );

		if ( null === $draft_item ) {
			$context->memo[ $memo_key ] = $resolved;
		}
		return $resolved;
	}

	/**
	 * First non-empty value and the level it came from.
	 *
	 * @param string $item     Item value.
	 * @param string $type     Type value.
	 * @param string $global   Global value.
	 * @param string $category Value the category of the item gives it.
	 * @return array{0:string,1:string}
	 */
	private static function pick( string $item, string $type, string $global, string $category = '' ): array {
		if ( '' !== $item ) {
			return array( $item, 'item' );
		}
		if ( '' !== $category ) {
			return array( $category, 'category' );
		}
		if ( '' !== $type ) {
			return array( $type, 'type' );
		}
		return array( $global, 'global' );
	}

	/**
	 * Title.
	 *
	 * @param Context $context  Page being rendered.
	 * @param array   $settings All settings.
	 * @param array   $global   Global level.
	 * @param array   $type     Type level.
	 * @param array   $item     Item level.
	 * @param array   $category What the category of the item gives it.
	 * @param bool    $plain    Whether this page leaves the name of the site out of its title.
	 */
	private static function title( Context $context, array $settings, array $global, array $type, array $item, array $category, bool $plain = false ): array {
		list( $template, $source ) = self::pick( $item['title'], $type['title'], (string) $global['title'], (string) $category['title'] );

		// A title typed for the page itself is kept as typed; a template the page
		// inherits loses the name of the site it carries.
		$out = array(
			'value'    => self::title_value( $context, $settings, $type, $template, $plain, $plain && 'item' !== $source ),
			'source'   => $source,
			'template' => $template,
			'plain'    => $plain,
		);
		if ( 'category' === $source ) {
			$out['term'] = (int) $category['title_term'];
		}
		return $out;
	}

	/**
	 * The title a template gives on a page: tokens replaced, page number
	 * and site name added, cut to length. One place, so a title written by
	 * a module for a part of a page follows the same rules as every other.
	 *
	 * @param Context $context  Page being rendered.
	 * @param string  $template Title template.
	 */
	public static function title_for( Context $context, string $template ): string {
		return self::title_value( $context, Settings::all(), Settings::type_config( $context->type_key ), $template, self::plain_title( $context ) );
	}

	/**
	 * Whether the page of a context leaves the name of the site out of its
	 * title: the choice its owner made in the SEO box of that page.
	 *
	 * @param Context $context Page being rendered.
	 */
	public static function plain_title( Context $context ): bool {
		if ( '' === $context->object_type || $context->object_id < 1 ) {
			return false;
		}
		return Meta_Store::no_site_name( Meta_Store::get( $context->object_type, $context->object_id ) );
	}

	/**
	 * The description a template gives on a page, cut to length.
	 *
	 * @param Context $context  Page being rendered.
	 * @param string  $template Description template.
	 */
	public static function description_for( Context $context, string $template ): string {
		return self::description_value( $context, Settings::all(), $template );
	}

	/**
	 * Builds a description from its template: variables filled in, the joins
	 * put right, cut to length.
	 *
	 * @param Context $context  Page being rendered.
	 * @param array   $settings All settings.
	 * @param string  $template Description template.
	 */
	private static function description_value( Context $context, array $settings, string $template ): string {
		$value = Tokens::render( $template, $context );
		if ( ! empty( $settings['truncate_description'] ) ) {
			$value = self::truncate( $value, (int) $settings['max_description_length'] );
		}
		return $value;
	}

	/**
	 * Builds a title from its template.
	 *
	 * @param Context $context  Page being rendered.
	 * @param array   $settings All settings.
	 * @param array   $type     Type level.
	 * @param string  $template Title template.
	 * @param bool    $plain    Leave the name of the site out: it is not added.
	 * @param bool    $strip    Also take away the name of the site the template itself carries.
	 */
	private static function title_value( Context $context, array $settings, array $type, string $template, bool $plain = false, bool $strip = false ): string {
		$separator = (string) $settings['separator'];
		if ( $strip && false !== strpos( $template, '%sitename%' ) ) {
			// The separator left alone beside it is taken away by tidy().
			$template = str_replace( '%sitename%', '', $template );
		}
		$part = self::tidy( Tokens::render( $template, $context ), $separator );

		// Paginated pages need distinct titles.
		$number = $context->page_number();
		if ( $number > 1 && false === strpos( $template, '%page%' ) && false === strpos( $template, '%pagenumber%' ) ) {
			/* translators: %d: page number. */
			$part = self::tidy( $part . ' ' . $separator . ' ' . sprintf( __( 'Page %d', 'seosonar' ), $number ), $separator );
		}

		$position  = '' !== $type['site_name_position'] ? $type['site_name_position'] : (string) $settings['site_name_position'];
		$site_name = Settings::site_name();

		if ( '' === $part ) {
			$part     = $site_name;
			$position = 'none';
		}
		// A template that already carries the site name does not get it twice,
		// and a page that asked to go without it does not get it at all.
		if ( $plain || '' === $site_name || false !== strpos( $template, '%sitename%' ) ) {
			$position = 'none';
		}

		$max = (int) $settings['max_title_length'];
		if ( ! empty( $settings['truncate_title'] ) ) {
			$room = 'none' === $position ? $max : $max - mb_strlen( $site_name ) - mb_strlen( $separator ) - 2;
			$part = self::truncate( $part, max( 20, $room ) );
		}

		if ( 'before' === $position ) {
			$value = $site_name . ' ' . $separator . ' ' . $part;
		} elseif ( 'after' === $position ) {
			$value = $part . ' ' . $separator . ' ' . $site_name;
		} else {
			$value = $part;
		}

		return $value;
	}

	/**
	 * Description.
	 *
	 * @param Context $context  Page being rendered.
	 * @param array   $settings All settings.
	 * @param array   $global   Global level.
	 * @param array   $type     Type level.
	 * @param array   $item     Item level.
	 * @param array   $category What the category of the item gives it.
	 */
	private static function description( Context $context, array $settings, array $global, array $type, array $item, array $category ): array {
		list( $template, $source ) = self::pick( $item['description'], $type['description'], (string) $global['description'], (string) $category['description'] );

		$value = self::description_value( $context, $settings, $template );

		$out = array(
			'value'    => $value,
			'source'   => $source,
			'template' => $template,
		);
		if ( 'category' === $source ) {
			$out['term'] = (int) $category['description_term'];
		}
		return $out;
	}

	/**
	 * Robots map, each flag taken from the most specific level that sets it.
	 *
	 * "source" tells where the index decision came from: default, global,
	 * builtin (the plugin's own default for the type), type, item, environment.
	 *
	 * @param array $global Global level.
	 * @param array $type   Type level.
	 * @param array $item   Item level.
	 */
	private static function robots( array $global, array $type, array $item ): array {
		$map = array(
			'index'        => true,
			'follow'       => true,
			'noarchive'    => false,
			'nosnippet'    => false,
			'noimageindex' => false,
		);
		$source = 'default';

		$levels = array(
			'global'  => isset( $global['robots'] ) && is_array( $global['robots'] ) ? $global['robots'] : array(),
			'builtin' => $type['robots_builtin'],
			'type'    => $type['robots_stored'],
			'item'    => isset( $item['robots'] ) && is_array( $item['robots'] ) ? $item['robots'] : array(),
		);

		foreach ( $levels as $level => $partial ) {
			foreach ( $partial as $flag => $value ) {
				if ( ! array_key_exists( $flag, $map ) ) {
					continue;
				}
				$map[ $flag ] = (bool) $value;
				if ( 'index' === $flag ) {
					$source = $level;
				}
			}
		}

		if ( Settings::is_forced_noindex() ) {
			$map['index']  = false;
			$map['follow'] = false;
			$source        = 'environment';
		}

		return array(
			'value'  => $map,
			'source' => $source,
		);
	}

	/**
	 * Canonical URL.
	 *
	 * @param Context $context  Page being rendered.
	 * @param array   $settings All settings.
	 * @param array   $item     Item level.
	 * @param array   $robots   Resolved robots map.
	 */
	private static function canonical( Context $context, array $settings, array $item, array $robots ): array {
		$source = 'auto';

		if ( '' !== $item['canonical'] ) {
			$url    = $item['canonical'];
			$source = 'item';
		} else {
			$url = self::auto_canonical( $context );
			if ( '' !== $url ) {
				foreach ( (array) $settings['allowed_url_params'] as $param ) {
					if ( isset( $context->request_params[ $param ] ) && '' !== $context->request_params[ $param ] ) {
						$url = add_query_arg( $param, rawurlencode( (string) $context->request_params[ $param ] ), $url );
					}
				}
			}
		}

		if ( '' !== $url ) {
			if ( ! empty( $settings['lowercase_canonical'] ) ) {
				$url = self::lowercase_path( $url );
			}
			// An address typed by hand is kept as typed; a built one follows
			// the rules of the site visitors see.
			$url = self::public_url( $url, 'item' === $source );
		}

		// A noindex page normally carries no canonical: the two signals conflict.
		if ( ! $robots['index'] && empty( $settings['always_include_canonical'] ) ) {
			$url = '';
		}

		/**
		 * Filters the canonical URL.
		 *
		 * @param string  $url     Canonical URL, empty for none.
		 * @param Context $context Page being rendered.
		 */
		$url = (string) apply_filters( 'seosonar_canonical', $url, $context );

		return array(
			'value'  => $url,
			'source' => $source,
		);
	}

	/**
	 * Canonical built from WordPress's own permalinks, never from the request
	 * URL, so stray query parameters cannot end up in it.
	 *
	 * @param Context $context Page being rendered.
	 */
	private static function auto_canonical( Context $context ): string {
		$object = $context->object;
		$url    = '';
		$paged  = (int) $context->paged;

		switch ( $context->kind ) {
			case 'home':
				$url   = home_url( '/' );
				$paged = $context->page_number();
				break;
			case 'posts_page':
				$url = $object instanceof \WP_Post ? (string) get_permalink( $object ) : home_url( '/' );
				break;
			case 'singular':
				if ( $object instanceof \WP_Post ) {
					$url = (string) get_permalink( $object );
					return self::paged_url( $url, (int) $context->page, true );
				}
				break;
			case 'term':
				if ( $object instanceof \WP_Term ) {
					$link = get_term_link( $object );
					$url  = is_wp_error( $link ) ? '' : (string) $link;
				}
				break;
			case 'author':
				if ( $object instanceof \WP_User ) {
					$url = (string) get_author_posts_url( $object->ID );
				}
				break;
			case 'archive':
				if ( $object instanceof \WP_Post_Type ) {
					$url = (string) get_post_type_archive_link( $object->name );
				}
				break;
			case 'date':
				$year  = (int) $context->date['year'];
				$month = (int) $context->date['month'];
				$day   = (int) $context->date['day'];
				if ( $year > 0 && $month > 0 && $day > 0 ) {
					$url = (string) get_day_link( $year, $month, $day );
				} elseif ( $year > 0 && $month > 0 ) {
					$url = (string) get_month_link( $year, $month );
				} elseif ( $year > 0 ) {
					$url = (string) get_year_link( $year );
				}
				break;
			case 'search':
				$url = '' !== $context->search ? (string) get_search_link( $context->search ) : '';
				break;
			case 'front':
				return '' === $context->path ? '' : user_trailingslashit( home_url( '/' . $context->path ), 'page' );
		}

		return '' === $url ? '' : self::paged_url( $url, $paged, false );
	}

	/**
	 * Adds the page number to a URL.
	 *
	 * @param string $url      Base URL.
	 * @param int    $number   Page number.
	 * @param bool   $in_post  True for pages inside a post, false for archives.
	 */
	public static function paged_url( string $url, int $number, bool $in_post ): string {
		global $wp_rewrite;

		if ( $number < 2 || '' === $url ) {
			return $url;
		}
		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! $wp_rewrite->using_permalinks() || false !== strpos( $url, '?' ) ) {
			return add_query_arg( $in_post ? 'page' : 'paged', $number, $url );
		}
		if ( $in_post ) {
			return user_trailingslashit( trailingslashit( $url ) . $number, 'single_paged' );
		}
		return user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $number, 'paged' );
	}

	/**
	 * Lower-cases the host and path of a URL, leaving the query untouched.
	 *
	 * @param string $url URL.
	 */
	private static function lowercase_path( string $url ): string {
		$split = explode( '?', $url, 2 );
		$base  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $split[0], 'UTF-8' ) : strtolower( $split[0] );
		return isset( $split[1] ) ? $base . '?' . $split[1] : $base;
	}

	/**
	 * Hosts WordPress itself answers on.
	 *
	 * Reads the stored options as well as home_url(): some installs filter
	 * home_url() by the calling host.
	 *
	 * @return string[]
	 */
	public static function own_hosts(): array {
		$hosts = array();
		foreach ( array( get_option( 'home' ), get_option( 'siteurl' ), home_url(), site_url() ) as $candidate ) {
			$host = wp_parse_url( (string) $candidate, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[ strtolower( $host ) ] = true;
			}
		}
		return array_keys( $hosts );
	}

	/**
	 * One of this site's addresses as visitors and search engines see it.
	 *
	 * On an ordinary site that is the address WordPress wrote, unchanged.
	 * A module that knows the site is shown elsewhere (a headless front)
	 * rewrites it here, in one place, for canonical URLs, structured data
	 * and sitemaps alike.
	 *
	 * @param string $url   URL built by WordPress.
	 * @param bool   $typed True when the owner typed the address by hand: it
	 *                      may move to the public host, never be reshaped.
	 */
	public static function public_url( string $url, bool $typed = false ): string {
		if ( '' === $url ) {
			return '';
		}

		/**
		 * Filters a public address of this site.
		 *
		 * @param string $url   Address.
		 * @param bool   $typed Whether the owner typed it by hand.
		 */
		$filtered = apply_filters( 'seosonar_public_url', $url, $typed );
		return is_string( $filtered ) && '' !== $filtered ? $filtered : $url;
	}

	/**
	 * Removes separators left dangling by empty tokens and collapses spaces.
	 * Only separators surrounded by spaces count, so "abat-jour" survives
	 * a "-" separator.
	 *
	 * @param string $text      Text.
	 * @param string $separator Separator character.
	 */
	public static function tidy( string $text, string $separator ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' === $separator || '' === $text ) {
			return $text;
		}
		$kept = array();
		foreach ( explode( ' ', $text ) as $word ) {
			if ( $word === $separator && ( empty( $kept ) || end( $kept ) === $separator ) ) {
				continue;
			}
			$kept[] = $word;
		}
		while ( ! empty( $kept ) && end( $kept ) === $separator ) {
			array_pop( $kept );
		}
		return implode( ' ', $kept );
	}

	/**
	 * Cuts a text on a word boundary and adds an ellipsis.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum length in characters.
	 */
	public static function truncate( string $text, int $max ): string {
		if ( $max < 1 || mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max - 1 );
		// Step back to the last full word, unless the cut already fell between two words.
		if ( ' ' !== mb_substr( $text, $max - 1, 1 ) ) {
			$space = strrpos( $cut, ' ' );
			// Spaces are single-byte, so a byte offset is a safe cut point.
			if ( false !== $space && $space > strlen( $cut ) * 0.6 ) {
				$cut = substr( $cut, 0, $space );
			}
		}
		return (string) preg_replace( '/[\s,;:.\-–—|]+$/u', '', $cut ) . '…';
	}
}
