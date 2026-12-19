<?php
/**
 * Template tokens.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces %token% placeholders with plain-text values.
 * Fixed tokens only: no template engine, nothing to sandbox.
 */
final class Tokens {

	/**
	 * Replaces every token of a template.
	 *
	 * @param string  $template Template, e.g. "%title% %sep% %category%".
	 * @param Context $context  Page being rendered.
	 */
	public static function replace( string $template, Context $context ): string {
		if ( false === strpos( $template, '%' ) ) {
			return $template;
		}
		return (string) preg_replace_callback(
			'/%([a-z][a-z0-9_]{1,40})%/',
			static function ( $matches ) use ( $context ) {
				return self::value( $matches[1], $context );
			},
			$template
		);
	}

	/** Marks, private to render(): the end of a value, a variable that gave nothing, a separator. */
	private const END   = "\x1D";
	private const EMPTY = "\x1E";
	private const SEP   = "\x1F";

	/**
	 * The plain text a template gives on a page, with the joins put right.
	 *
	 * A template is written for the full case: "%title% %sep% %category%. %excerpt%".
	 * When a variable gives nothing, or a value already ends its sentence, the
	 * signs written around it are left over: "Shirt | . Soft cotton" or
	 * "Hello world!. Welcome". Only the places where a variable stood are
	 * touched: a text typed by hand, with no variable in it, comes back as it is.
	 *
	 * - A separator with nothing on one of its sides goes.
	 * - A sign written right after a variable which gave nothing goes with it
	 *   when nothing stands before it, and is kept once otherwise.
	 * - A full stop, "!" or "?" written after a value that already ends with
	 *   one of them is not repeated.
	 *
	 * @param string  $template Template, e.g. "%title% %sep% %category%. %excerpt%".
	 * @param Context $context  Page being rendered.
	 */
	public static function render( string $template, Context $context ): string {
		if ( false === strpos( $template, '%' ) ) {
			return self::plain( $template );
		}
		$marks  = array( self::END, self::EMPTY, self::SEP );
		$marked = (string) preg_replace_callback(
			'/%([a-z][a-z0-9_]{1,40})%/',
			static function ( $matches ) use ( $context, $marks ) {
				if ( 'sep' === $matches[1] ) {
					return self::SEP;
				}
				$value = str_replace( $marks, '', self::value( $matches[1], $context ) );
				return '' === $value ? self::EMPTY : $value . self::END;
			},
			str_replace( $marks, '', $template )
		);
		$text = self::plain( $marked );
		if ( false === strpos( $text, self::END ) && false === strpos( $text, self::EMPTY ) && false === strpos( $text, self::SEP ) ) {
			return $text;
		}

		$sign      = '.,;:!?…';
		$separator = (string) Settings::get( 'separator', '|' );
		$out       = '';
		foreach ( explode( self::SEP, $text ) as $part ) {
			// A sign is a leftover only when it was written right after a variable that gave nothing, with no
			// space between them ("%category%."): ".NET" typed after a space is a word, and is left alone.
			$orphan = 1 === preg_match( '/^\s*' . self::EMPTY . '[' . $sign . ']/u', $part );
			// A sign, a variable that gave nothing, a sign: the first sign is enough.
			$part = (string) preg_replace( '/([' . $sign . '])\s*(?:' . self::END . ')?\s*' . self::EMPTY . '[' . $sign . ']+/u', '$1', $part );
			// No gap is left before the sign that followed a variable which gave nothing.
			$part = (string) preg_replace( '/\s*' . self::EMPTY . '(?=[' . $sign . '])/u', '', $part );
			$part = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( self::EMPTY, '', $part ) ) );
			if ( '' === str_replace( self::END, '', $part ) ) {
				continue;
			}
			if ( $orphan && 1 === preg_match( '/^[' . $sign . ']/u', $part ) ) {
				// What is left of this side starts with the sign of a variable that gave nothing: it goes on with the side before, without a separator.
				if ( '' === $out || 1 === preg_match( '/[' . $sign . '](?:' . self::END . ')?$/u', $out ) ) {
					$part = ltrim( (string) preg_replace( '/^[' . $sign . '\s]+/u', '', $part ) );
					if ( '' === str_replace( self::END, '', $part ) ) {
						continue;
					}
					$out .= ( '' === $out ? '' : ' ' ) . $part;
				} else {
					$out .= $part;
				}
				continue;
			}
			$out .= ( '' === $out ? '' : ' ' . $separator . ' ' ) . $part;
		}

		// A value that ends with spaces takes its sign without a gap, and one that ends its own sentence takes none.
		$out = (string) preg_replace( '/\s+' . self::END . '(?=[' . $sign . '])/u', self::END, $out );
		$out = (string) preg_replace( '/([.!?…])' . self::END . '[.!?…]+/u', '$1', $out );
		$out = str_replace( $marks, '', $out );

		return trim( (string) preg_replace( '/\s+/u', ' ', $out ) );
	}

	/**
	 * Tokens offered in the UI.
	 *
	 * @return array<string,string> Token => description.
	 */
	public static function available(): array {
		$tokens = array(
			'title'        => __( 'Title of the post, term, author or archive', 'seosonar' ),
			'excerpt'      => __( 'Excerpt or description, taken from the content when empty', 'seosonar' ),
			'sitename'     => __( 'Site name', 'seosonar' ),
			'tagline'      => __( 'Site tagline', 'seosonar' ),
			'sep'          => __( 'Title separator', 'seosonar' ),
			'category'     => __( 'First category of the post, or the term name', 'seosonar' ),
			'parent_title' => __( 'Title of the parent page or parent term', 'seosonar' ),
			'author'       => __( 'Author name', 'seosonar' ),
			'date'         => __( 'Publication date, or the period of a date archive', 'seosonar' ),
			'year'         => __( 'Current year', 'seosonar' ),
			'page'         => __( '"Page 2" on paginated pages, empty on the first', 'seosonar' ),
			'pagenumber'   => __( 'Page number on paginated pages', 'seosonar' ),
			'searchphrase' => __( 'Search phrase', 'seosonar' ),
		);

		/**
		 * Filters the tokens listed in the UI. Modules add theirs here and
		 * supply the value through the seosonar_token filter.
		 *
		 * @param array<string,string> $tokens Token => description.
		 */
		return (array) apply_filters( 'seosonar_tokens_list', $tokens );
	}

	/**
	 * Value of one token.
	 *
	 * @param string  $key     Token name without the percent signs.
	 * @param Context $context Page being rendered.
	 */
	public static function value( string $key, Context $context ): string {
		switch ( $key ) {
			case 'title':
				$value = self::title( $context );
				break;
			case 'excerpt':
				$value = self::excerpt( $context );
				break;
			case 'sitename':
				$value = Settings::site_name();
				break;
			case 'tagline':
				$value = wp_specialchars_decode( (string) get_option( 'blogdescription', '' ), ENT_QUOTES );
				break;
			case 'sep':
				$value = (string) Settings::get( 'separator', '|' );
				break;
			case 'category':
				$value = self::category( $context );
				break;
			case 'parent_title':
				$value = self::parent_title( $context );
				break;
			case 'author':
				$value = self::author( $context );
				break;
			case 'date':
				$value = self::date( $context );
				break;
			case 'year':
				$value = wp_date( 'Y' );
				break;
			case 'page':
				$number = $context->page_number();
				/* translators: %d: page number. */
				$value = $number > 1 ? sprintf( __( 'Page %d', 'seosonar' ), $number ) : '';
				break;
			case 'pagenumber':
				$number = $context->page_number();
				$value  = $number > 1 ? (string) $number : '';
				break;
			case 'searchphrase':
				$value = $context->search;
				break;
			default:
				$value = '';
		}

		/**
		 * Filters the value of a token. Unknown tokens arrive as an empty string.
		 *
		 * @param string  $value   Value.
		 * @param string  $key     Token name.
		 * @param Context $context Page being rendered.
		 */
		$value = apply_filters( 'seosonar_token', (string) $value, $key, $context );

		return self::plain( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * Plain text: no tags, entities decoded, single spaces.
	 *
	 * @param string $text Any text.
	 */
	public static function plain( string $text ): string {
		if ( '' === $text ) {
			return '';
		}
		// A heading followed by a paragraph must not end up glued together:
		// block-level tags become word boundaries before the tags are removed.
		if ( false !== strpos( $text, '<' ) ) {
			$text = (string) preg_replace( '#<(/?(?:p|div|h[1-6]|li|ul|ol|dl|dt|dd|br|hr|tr|td|th|table|section|article|header|footer|blockquote|figure|figcaption)\b[^>]*)>#i', ' <$1>', $text );
		}
		$text = wp_strip_all_tags( $text, true );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_check_invalid_utf8( $text ) ) );
	}

	/**
	 * %title%.
	 *
	 * @param Context $context Page being rendered.
	 */
	private static function title( Context $context ): string {
		$object = $context->object;

		if ( $object instanceof \WP_Post ) {
			return (string) $object->post_title;
		}
		if ( $object instanceof \WP_Term ) {
			return (string) $object->name;
		}
		if ( $object instanceof \WP_User ) {
			return (string) $object->display_name;
		}
		if ( $object instanceof \WP_Post_Type ) {
			return (string) $object->labels->name;
		}

		switch ( $context->kind ) {
			case 'search':
				return $context->search;
			case 'date':
				return self::date( $context );
			case '404':
				return __( 'Page not found', 'seosonar' );
			case 'front':
				// "mon-espace/panier" reads as "Panier".
				$parts = explode( '/', $context->path );
				$last  = rawurldecode( (string) end( $parts ) );
				$words = trim( (string) preg_replace( '/[-_]+/', ' ', $last ) );
				if ( '' === $words ) {
					return Settings::site_name();
				}
				return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $words, 0, 1 ) ) . mb_substr( $words, 1 ) : ucfirst( $words );
			default:
				return Settings::site_name();
		}
	}

	/**
	 * %excerpt%.
	 *
	 * @param Context $context Page being rendered.
	 */
	private static function excerpt( Context $context ): string {
		$object = $context->object;

		if ( $object instanceof \WP_Post ) {
			// Never leak protected content into a public tag.
			if ( '' !== (string) $object->post_password ) {
				return '';
			}
			$text = (string) $object->post_excerpt;
			if ( '' === trim( $text ) ) {
				// Raw content on purpose: running the_content filters would be
				// slow and could trigger side effects from other plugins.
				$text = strip_shortcodes( mb_substr( Content::html( $object ), 0, 6000 ) );
			}
			return mb_substr( self::plain( $text ), 0, 600 );
		}
		if ( $object instanceof \WP_Term ) {
			return mb_substr( self::plain( (string) $object->description ), 0, 600 );
		}
		if ( $object instanceof \WP_User ) {
			return mb_substr( self::plain( (string) get_user_meta( $object->ID, 'description', true ) ), 0, 600 );
		}
		if ( $object instanceof \WP_Post_Type ) {
			return mb_substr( self::plain( (string) $object->description ), 0, 600 );
		}
		if ( 'home' === $context->kind || 'posts_page' === $context->kind ) {
			return wp_specialchars_decode( (string) get_option( 'blogdescription', '' ), ENT_QUOTES );
		}
		return '';
	}

	/**
	 * %category%: first term of the post's main hierarchical taxonomy.
	 *
	 * @param Context $context Page being rendered.
	 */
	private static function category( Context $context ): string {
		$object = $context->object;

		if ( $object instanceof \WP_Term ) {
			return (string) $object->name;
		}
		if ( ! $object instanceof \WP_Post ) {
			return '';
		}

		foreach ( get_object_taxonomies( $object->post_type, 'objects' ) as $taxonomy ) {
			if ( empty( $taxonomy->hierarchical ) || empty( $taxonomy->public ) ) {
				continue;
			}
			$terms = get_the_terms( $object, $taxonomy->name );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				$first = reset( $terms );
				return (string) $first->name;
			}
		}
		return '';
	}

	/**
	 * %parent_title%.
	 *
	 * @param Context $context Page being rendered.
	 */
	private static function parent_title( Context $context ): string {
		$object = $context->object;

		if ( $object instanceof \WP_Post && $object->post_parent ) {
			$parent = get_post( (int) $object->post_parent );
			// The title of a parent that is not public (private, a draft, behind a password) is not put in the tags of its public child (1.3.6).
			return $parent instanceof \WP_Post && 'publish' === $parent->post_status && '' === (string) $parent->post_password ? (string) $parent->post_title : '';
		}
		if ( $object instanceof \WP_Term && $object->parent ) {
			$parent = get_term( (int) $object->parent, $object->taxonomy );
			return $parent instanceof \WP_Term ? (string) $parent->name : '';
		}
		return '';
	}

	/**
	 * %author%.
	 *
	 * @param Context $context Page being rendered.
	 */
	private static function author( Context $context ): string {
		$object = $context->object;

		if ( $object instanceof \WP_User ) {
			return (string) $object->display_name;
		}
		if ( $object instanceof \WP_Post && $object->post_author ) {
			return (string) get_the_author_meta( 'display_name', (int) $object->post_author );
		}
		return '';
	}

	/**
	 * %date%.
	 *
	 * @param Context $context Page being rendered.
	 */
	private static function date( Context $context ): string {
		if ( 'date' === $context->kind && $context->date['year'] > 0 ) {
			$year  = (int) $context->date['year'];
			$month = (int) $context->date['month'];
			$day   = (int) $context->date['day'];

			if ( $month < 1 ) {
				return (string) $year;
			}
			$timestamp = mktime( 12, 0, 0, $month, max( 1, $day ), $year );
			if ( false === $timestamp ) {
				return (string) $year;
			}
			return $day > 0 ? wp_date( (string) get_option( 'date_format', 'F j, Y' ), $timestamp ) : wp_date( 'F Y', $timestamp );
		}

		if ( $context->object instanceof \WP_Post ) {
			return (string) mysql2date( (string) get_option( 'date_format', 'F j, Y' ), $context->object->post_date );
		}
		return '';
	}
}
