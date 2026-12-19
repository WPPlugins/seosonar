<?php
/**
 * What the SEO panel of an edit screen shows.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Works out, for one post or term, how search engines will show it and
 * how well it uses its keyphrase.
 *
 * Everything is computed here, on the server, with the same resolver that
 * prints the tags: the preview can never disagree with the page. The edit
 * screen sends the text being typed and only displays the answer.
 */
final class Panel {

	/**
	 * Below this many characters a title or a description is called short.
	 */
	const SHORT_TITLE       = 30;
	const SHORT_DESCRIPTION = 70;

	/**
	 * Most text read from one draft, in characters.
	 */
	const MAX_CONTENT = 200000;

	/**
	 * A keyphrase of more words than this is called long.
	 */
	const LONG_KEYPHRASE = 6;

	/**
	 * A text of this many words or more is expected to have subheadings.
	 */
	const LONG_TEXT = 300;

	/**
	 * The preview and the checks of one item.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @param array  $draft       What the edit screen holds, all optional:
	 *                            seo_title, seo_description, canonical,
	 *                            no_site_name ("1" when the switch is on),
	 *                            keyphrase; title, content, excerpt, slug of
	 *                            the item; featured_image; and, for a
	 *                            product, gallery, sku, gtin, mpn.
	 * @return array|null Null when the item does not exist.
	 */
	public static function snapshot( string $object_type, int $object_id, array $draft = array() ): ?array {
		$context = Context::for_object( $object_type, $object_id );
		if ( null === $context ) {
			return null;
		}

		$stored  = Meta_Store::get( $object_type, $object_id );
		$item    = $stored;
		$context = self::with_screen( $context, $draft );

		$typed = array();
		foreach ( array( 'seo_title' => 'title', 'seo_description' => 'description', 'canonical' => 'canonical' ) as $from => $to ) {
			if ( array_key_exists( $from, $draft ) ) {
				$typed[ $to ] = $draft[ $from ];
			}
		}
		if ( ! empty( $typed ) ) {
			$item = array_merge( $item, Meta_Store::sanitize( $typed ) );
		}
		// The switch "without the name of the site", as the screen holds it right now.
		if ( array_key_exists( 'no_site_name', $draft ) ) {
			$extra = isset( $item['extra'] ) && is_array( $item['extra'] ) ? $item['extra'] : array();
			unset( $extra[ Meta_Store::NO_SITE_NAME ] );
			if ( is_scalar( $draft['no_site_name'] ) && '1' === (string) $draft['no_site_name'] ) {
				$extra[ Meta_Store::NO_SITE_NAME ] = '1';
			}
			$item['extra'] = $extra;
		}

		$keyphrase = isset( $stored['extra']['keyphrase'] ) ? (string) $stored['extra']['keyphrase'] : '';
		if ( array_key_exists( 'keyphrase', $draft ) ) {
			$keyphrase = Settings::clean_text( $draft['keyphrase'], 120 );
		}
		$related = array();
		foreach ( Meta_Store::related_keys() as $key ) {
			$phrase = isset( $stored['extra'][ $key ] ) ? (string) $stored['extra'][ $key ] : '';
			if ( array_key_exists( $key, $draft ) ) {
				$phrase = Settings::clean_text( $draft[ $key ], 120 );
			}
			$related[ $key ] = $phrase;
		}

		$resolved = Resolver::resolve( $context, false, $item );
		$settings = Settings::all();

		// What is being typed for sharing replaces what is stored.
		$shared = isset( $stored['extra'] ) && is_array( $stored['extra'] ) ? $stored['extra'] : array();
		foreach ( array( 'social_title' => 300, 'social_description' => 500 ) as $key => $length ) {
			if ( array_key_exists( $key, $draft ) ) {
				$shared[ $key ] = Settings::clean_text( $draft[ $key ], $length );
			}
		}
		if ( array_key_exists( 'social_image', $draft ) ) {
			// Like the main image: only an image of the library the person at the screen may see.
			$own                    = self::image_id( $draft['social_image'] );
			$shared['social_image'] = $own > 0 ? (string) $own : '';
		}

		$title       = (string) $resolved['title']['value'];
		$description = (string) $resolved['description']['value'];
		$url         = (string) $resolved['canonical']['value'];
		if ( '' === $url ) {
			$url = self::address( $context );
		}

		$title_check = self::length_check( 'title', $title, (int) $settings['max_title_length'], self::SHORT_TITLE );
		$desc_check  = self::length_check( 'description', $description, (int) $settings['max_description_length'], self::SHORT_DESCRIPTION );

		$checks = '' !== $keyphrase ? self::keyphrase_checks( $keyphrase, $context, $title, $description ) : array();
		$checks = array_merge( $checks, array( $title_check, $desc_check ), self::content_checks( $context ) );

		/**
		 * Filters the checks of the SEO panel. A module adds its own, each
		 * an array with "id", "state" (good, warn or bad) and "text".
		 *
		 * @param array   $checks    Checks so far.
		 * @param Context $context   The item, with its unsaved text.
		 * @param string  $keyphrase Focus keyphrase, empty when none.
		 */
		$checks = self::placed( $checks, $context );
		$checks = self::clean_checks( apply_filters( 'seosonar_panel_checks', $checks, $context, $keyphrase ) );

		$snapshot = array(
			'title'       => array(
				'value'  => $title,
				'length' => mb_strlen( $title ),
				'limit'  => (int) $settings['max_title_length'],
				'state'  => $title_check['state'],
				'source' => (string) $resolved['title']['source'],
				'plain'  => ! empty( $resolved['title']['plain'] ),
			),
			'description' => array(
				'value'  => $description,
				'length' => mb_strlen( $description ),
				'limit'  => (int) $settings['max_description_length'],
				'state'  => $desc_check['state'],
				'source' => (string) $resolved['description']['source'],
			),
			'url'         => $url,
			'trail'       => self::trail( $url ),
			'site'        => array(
				'name' => Settings::site_name(),
				'icon' => function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 64 ) : '',
			),
			'image'       => self::image( $context ),
			'indexable'   => ! empty( $resolved['robots']['value']['index'] ),
			'details'     => array(),
			'keyphrase'   => $keyphrase,
			'related'     => self::related( $related, $keyphrase, $context, $description ),
			'checks'      => $checks,
			'score'       => self::score( $checks ),
		);

		/**
		 * Filters the readability checks of the SEO panel, each an array
		 * with "id", "state" (good, warn or bad) and "text".
		 *
		 * @param array   $checks  Checks so far.
		 * @param Context $context The item, with its unsaved text.
		 */
		$social             = Social::data( $context, $resolved, $shared );
		$snapshot['social'] = array(
			'enabled'     => ! empty( Social::settings()['enabled'] ),
			'title'       => $social['title'],
			'description' => $social['description'],
			'image'       => $social['image']['url'],
			'host'        => (string) wp_parse_url( $social['url'], PHP_URL_HOST ),
			'source'      => $social['source'],
		);

		$reading                 = self::clean_checks( apply_filters( 'seosonar_panel_readability', Readability::checks( $context ), $context ) );
		$snapshot['readability'] = array(
			'checks' => $reading,
			'score'  => self::score( $reading ),
		);

		/**
		 * Filters what the SEO panel shows for an item. A module adds lines
		 * to "details" (label and value), shown under the description the
		 * way search engines show a price or a rating.
		 *
		 * @param array   $snapshot Preview and checks.
		 * @param Context $context  The item, with its unsaved text.
		 */
		$filtered = apply_filters( 'seosonar_panel_snapshot', $snapshot, $context );
		return is_array( $filtered ) ? $filtered : $snapshot;
	}

	/**
	 * An item as its edit screen holds it right now: its saved state with
	 * the title, text, excerpt and address being typed over it.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @param array  $draft       Unsaved text: title, content, excerpt, slug.
	 * @return Context|null Null when the item does not exist.
	 */
	public static function draft_context( string $object_type, int $object_id, array $draft = array() ): ?Context {
		$context = Context::for_object( $object_type, $object_id );
		if ( null === $context ) {
			return null;
		}
		return self::with_screen( $context, $draft );
	}

	/**
	 * A context carrying what the edit screen holds and has not saved
	 * yet: the text of the item, its main image, and for a product its
	 * gallery and its codes. Everything is cut and cleaned here; an image
	 * only counts when it is one of the media library.
	 *
	 * @param Context $context The item as it is stored.
	 * @param array   $draft   What the screen sent.
	 */
	private static function with_screen( Context $context, array $draft ): Context {
		$text = array();
		foreach ( array( 'title', 'excerpt', 'slug' ) as $key ) {
			if ( isset( $draft[ $key ] ) && is_scalar( $draft[ $key ] ) ) {
				$text[ $key ] = mb_substr( wp_check_invalid_utf8( (string) $draft[ $key ] ), 0, 'excerpt' === $key ? 5000 : 400 );
			}
		}
		// A page that was never saved has the title WordPress gave its draft ("Auto Draft"), which its author never
		// typed and never sees: until the screen says otherwise, it has no title.
		if ( ! isset( $text['title'] ) && $context->object instanceof \WP_Post && 'auto-draft' === $context->object->post_status ) {
			$text['title'] = '';
		}
		if ( isset( $draft['content'] ) && is_scalar( $draft['content'] ) ) {
			$text['content'] = mb_substr( wp_check_invalid_utf8( (string) $draft['content'] ), 0, self::MAX_CONTENT );
		}
		if ( ! empty( $text ) ) {
			$context = $context->with_draft( $text );
		}

		$unsaved = array();
		if ( isset( $draft['featured_image'] ) && is_scalar( $draft['featured_image'] ) ) {
			$unsaved['featured_image'] = self::image_id( $draft['featured_image'] );
		}
		if ( isset( $draft['gallery'] ) && is_scalar( $draft['gallery'] ) ) {
			$ids = array();
			foreach ( array_slice( explode( ',', mb_substr( (string) $draft['gallery'], 0, 1000 ) ), 0, 60 ) as $raw ) {
				$id = self::image_id( $raw );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
			$unsaved['gallery'] = array_values( $ids );
		}
		foreach ( array( 'sku', 'gtin', 'mpn' ) as $key ) {
			if ( isset( $draft[ $key ] ) && is_scalar( $draft[ $key ] ) ) {
				$unsaved[ $key ] = Settings::clean_text( $draft[ $key ], 200 );
			}
		}
		return empty( $unsaved ) ? $context : $context->with_unsaved( $unsaved );
	}

	/**
	 * The ID of an image of the media library, or 0: for "none", for
	 * anything that is no number, for a post that is not an image, and
	 * for an image the person at the screen may not see (one attached to
	 * a private page of someone else). A number typed into a request must
	 * not tell where such an image is kept.
	 *
	 * @param mixed $raw Value sent by the screen.
	 */
	private static function image_id( $raw ): int {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( 1 !== preg_match( '/^[0-9]{1,12}$/', $raw ) ) {
			return 0;
		}
		$id = (int) $raw;
		if ( $id < 1 || ! function_exists( 'wp_attachment_is_image' ) || ! wp_attachment_is_image( $id ) ) {
			return 0;
		}
		// The score is worked out as a visitor sees the page: the rights that
		// count here are those of the person at the screen, who picked it.
		$person = Visitor::person();
		return $person > 0 && user_can( $person, 'read_post', $id ) ? $id : 0;
	}

	/**
	 * Public address of an item when the resolver gave no canonical.
	 *
	 * @param Context $context The item.
	 */
	private static function address( Context $context ): string {
		$link = '';
		if ( $context->object instanceof \WP_Post ) {
			$link = get_permalink( $context->object );
		} elseif ( $context->object instanceof \WP_Term ) {
			$link = get_term_link( $context->object );
		}
		return is_string( $link ) ? Resolver::public_url( $link ) : '';
	}

	/**
	 * An address the way search results write it: host › folder › page.
	 *
	 * @param string $url Address.
	 * @return string[]
	 */
	private static function trail( string $url ): array {
		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return array();
		}
		$trail = array( (string) $parts['host'] );
		$path  = isset( $parts['path'] ) ? trim( (string) $parts['path'], '/' ) : '';
		if ( '' !== $path ) {
			foreach ( array_slice( explode( '/', $path ), 0, 6 ) as $segment ) {
				$trail[] = rawurldecode( $segment );
			}
		}
		return $trail;
	}

	/**
	 * Small image shown beside the result, when the item has one.
	 *
	 * @param Context $context The item.
	 */
	private static function image( Context $context ): string {
		if ( ! $context->object instanceof \WP_Post || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return '';
		}
		$image = $context->main_image_id();
		$url   = $image > 0 ? wp_get_attachment_image_url( $image, 'thumbnail' ) : '';
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Is a title or a description of a good length?
	 *
	 * @param string $what  title or description.
	 * @param string $value Resolved text.
	 * @param int    $limit Longest wanted, in characters.
	 * @param int    $short Below this, short.
	 * @return array{id:string,state:string,text:string}
	 */
	private static function length_check( string $what, string $value, int $limit, int $short ): array {
		$length = mb_strlen( $value );
		$title  = 'title' === $what;

		if ( 0 === $length ) {
			return array(
				'id'    => $what . '_length',
				'state' => 'bad',
				'why'   => 'empty',
				'text'  => $title
					? __( 'No title.', 'seosonar' )
					: __( 'No description: search engines will pick a passage of the page themselves.', 'seosonar' ),
			);
		}
		if ( $length > $limit ) {
			return array(
				'id'    => $what . '_length',
				'state' => 'bad',
				'why'   => 'long',
				'text'  => sprintf(
					$title
						/* translators: 1: number of characters, 2: limit. */
						? __( 'The title is %1$s characters long, over the limit of %2$s: search engines will cut it.', 'seosonar' )
						/* translators: 1: number of characters, 2: limit. */
						: __( 'The description is %1$s characters long, over the limit of %2$s: search engines will cut it.', 'seosonar' ),
					number_format_i18n( $length ),
					number_format_i18n( $limit )
				),
			);
		}
		if ( $length < $short ) {
			return array(
				'id'    => $what . '_length',
				'state' => 'warn',
				'text'  => sprintf(
					$title
						/* translators: %s: number of characters. */
						? __( 'The title is short (%s characters): there is room to say more.', 'seosonar' )
						/* translators: %s: number of characters. */
						: __( 'The description is short (%s characters): there is room to say more.', 'seosonar' ),
					number_format_i18n( $length )
				),
			);
		}
		return array(
			'id'    => $what . '_length',
			'state' => 'good',
			'text'  => sprintf(
				$title
					/* translators: %s: number of characters. */
					? __( 'The title has a good length (%s characters).', 'seosonar' )
					/* translators: %s: number of characters. */
					: __( 'The description has a good length (%s characters).', 'seosonar' ),
				number_format_i18n( $length )
			),
		);
	}

	/**
	 * Is there enough text on the page?
	 *
	 * @param Context $context The item.
	 * @return array{id:string,state:string,text:string}
	 */
	private static function text_check( Context $context ): array {
		$words = self::words( self::body( $context ) );

		/**
		 * Filters how many words make a page long enough. Short by nature,
		 * a product or a category needs fewer than an article.
		 *
		 * @param int     $minimum Words wanted.
		 * @param Context $context The item.
		 */
		$minimum = (int) apply_filters( 'seosonar_panel_min_words', $context->object instanceof \WP_Term ? 50 : 300, $context );
		$minimum = max( 10, min( 5000, $minimum ) );

		if ( $words >= $minimum ) {
			$state = 'good';
			/* translators: %s: number of words. */
			$text = __( 'The text is long enough (%s words).', 'seosonar' );
		} elseif ( $words >= (int) ceil( $minimum / 3 ) ) {
			$state = 'warn';
			/* translators: 1: number of words, 2: number of words wanted. */
			$text = __( 'The text is a little short (%1$s words): aim for %2$s or more.', 'seosonar' );
		} else {
			$state = 'bad';
			/* translators: 1: number of words, 2: number of words wanted. */
			$text = __( 'The text is very short (%1$s words): aim for %2$s or more.', 'seosonar' );
		}

		$check = array(
			'id'    => 'text_length',
			'state' => $state,
			'text'  => sprintf( $text, number_format_i18n( $words ), number_format_i18n( $minimum ) ),
		);
		// The text of a page is its content and its excerpt. When the content itself has no word, the field it is typed in says so.
		$object = $context->object;
		if ( 'good' !== $state && $object instanceof \WP_Post && 0 === self::words( self::without_code( strip_shortcodes( mb_substr( Content::html( $object ), 0, self::MAX_CONTENT ) ) ) ) ) {
			$check['why'] = 'empty';
		}
		return $check;
	}

	/**
	 * Checks that need no keyphrase: the text, its headings, its images.
	 *
	 * @param Context $context The item.
	 * @return array<int,array{id:string,state:string,text:string}>
	 */
	private static function content_checks( Context $context ): array {
		$object = $context->object;
		$checks = array( self::text_check( $context ) );

		$name = '';
		if ( $object instanceof \WP_Post ) {
			$name = (string) $object->post_title;
		} elseif ( $object instanceof \WP_Term ) {
			$name = (string) $object->name;
		}
		$named    = '' !== trim( Tokens::plain( $name ) );
		$checks[] = array(
			'id'    => 'title_present',
			'state' => $named ? 'good' : 'bad',
			// One word names a thing, it does not describe it: said under the field of the title.
			'why'   => $named && count( (array) preg_split( '/\s+/u', trim( Tokens::plain( $name ) ), -1, PREG_SPLIT_NO_EMPTY ) ) < 2 ? 'short' : '',
			'text'  => $named
				? __( 'The page has a title.', 'seosonar' )
				: __( 'The page has no title.', 'seosonar' ),
		);

		$h1       = self::outline( self::markup( $context ) )['h1'];
		$checks[] = array(
			'id'    => 'single_h1',
			'state' => $h1 ? 'warn' : 'good',
			'text'  => $h1
				? __( 'The text contains an H1 heading. The page title already is the H1: use H2 for the sections.', 'seosonar' )
				: __( 'The text has no H1 heading: the page title is the only one.', 'seosonar' ),
		);

		if ( ! $object instanceof \WP_Post ) {
			return $checks;
		}

		$alts  = self::images( $context );
		$count = count( $alts );

		/**
		 * Filters how many images a page should have at least.
		 *
		 * @param int     $minimum Images wanted.
		 * @param Context $context The item.
		 */
		$minimum = max( 1, min( 20, (int) apply_filters( 'seosonar_panel_min_images', 1, $context ) ) );

		if ( 0 === $count ) {
			$checks[] = array(
				'id'    => 'images_count',
				'state' => $minimum > 1 ? 'bad' : 'warn',
				'why'   => 'none',
				'text'  => __( 'The page has no image.', 'seosonar' ),
			);
			return $checks;
		}
		if ( $count < $minimum ) {
			$checks[] = array(
				'id'    => 'images_count',
				'state' => 'warn',
				'text'  => sprintf(
					/* translators: 1: number of images, 2: number of images wanted. */
					_n( 'The page has %1$s image: aim for %2$s or more.', 'The page has %1$s images: aim for %2$s or more.', $count, 'seosonar' ),
					number_format_i18n( $count ),
					number_format_i18n( $minimum )
				),
			);
		} else {
			$checks[] = array(
				'id'    => 'images_count',
				'state' => 'good',
				/* translators: %s: number of images. */
				'text'  => sprintf( _n( 'The page has %s image.', 'The page has %s images.', $count, 'seosonar' ), number_format_i18n( $count ) ),
			);
		}

		$missing  = count( array_filter( $alts, static function ( $alt ) {
			return '' === trim( (string) $alt );
		} ) );
		$checks[] = array(
			'id'    => 'images_alt',
			'state' => 0 === $missing ? 'good' : 'warn',
			'text'  => 0 === $missing
				? __( 'Every image has an alternative text.', 'seosonar' )
				/* translators: %s: number of images. */
				: sprintf( _n( '%s image has no alternative text.', '%s images have no alternative text.', $missing, 'seosonar' ), number_format_i18n( $missing ) ),
		);

		return $checks;
	}

	/**
	 * The fields of an edit screen a check can be shown under (1.5.0): three
	 * of the SEO box, five of WordPress itself (its text since 1.5.1).
	 */
	const PLACES = array( 'seo_title', 'seo_description', 'keyphrase', 'wp_title', 'wp_slug', 'wp_content', 'wp_image', 'wp_excerpt' );

	/**
	 * The field each check is about. A check about what is inside the text
	 * (its headings, its links) has no field: it stays in the list of
	 * checks.
	 */
	const PLACE_OF = array(
		'title_length'          => 'seo_title',
		'keyphrase_title'       => 'seo_title',
		'description_length'    => 'seo_description',
		'keyphrase_description' => 'seo_description',
		'keyphrase_length'      => 'keyphrase',
		'keyphrase_unique'      => 'keyphrase',
		'title_present'         => 'wp_title',
		'keyphrase_slug'        => 'wp_slug',
		'text_length'           => 'wp_content',
		'images_count'          => 'wp_image',
		'images_alt'            => 'wp_image',
		'keyphrase_image'       => 'wp_image',
	);

	/**
	 * Says where each check is shown on the edit screen, and how to put
	 * right the ones that are not good.
	 *
	 * The remark under a field says what is wrong in the words of the check;
	 * the tip under it says what to do. A check written by a module keeps
	 * the place and the tip its module gave it.
	 *
	 * @param array   $checks  Checks of the page.
	 * @param Context $context The item.
	 * @return array
	 */
	private static function placed( array $checks, Context $context ): array {
		/**
		 * Filters whether the checks are also shown under the field they
		 * are about, on the edit screen.
		 *
		 * @param bool    $show    True to show them there.
		 * @param Context $context The item.
		 */
		$show = (bool) apply_filters( 'seosonar_inline_hints', true, $context );

		// A field that is empty says so once: that its keyphrase is not in it goes without saying.
		$empty = array();
		foreach ( $checks as $check ) {
			if ( is_array( $check ) && isset( $check['id'], $check['why'] ) && 'empty' === $check['why'] ) {
				$empty[ (string) $check['id'] ] = true;
			}
		}
		$silent = array(
			'keyphrase_title'       => 'title_length',
			'keyphrase_description' => 'description_length',
		);

		foreach ( $checks as $index => $check ) {
			if ( ! is_array( $check ) || ! isset( $check['id'], $check['state'] ) ) {
				continue;
			}
			$id  = (string) $check['id'];
			$why = isset( $check['why'] ) ? (string) $check['why'] : '';
			unset( $checks[ $index ]['why'] );
			if ( ! $show ) {
				continue;
			}
			if ( isset( $silent[ $id ] ) && isset( $empty[ $silent[ $id ] ] ) && 'good' !== $check['state'] ) {
				continue;
			}
			if ( ! isset( $check['at'] ) ) {
				if ( isset( self::PLACE_OF[ $id ] ) ) {
					$checks[ $index ]['at'] = self::PLACE_OF[ $id ];
				} elseif ( 'keyphrase_intro' === $id && 'excerpt' === $why ) {
					// The introduction is the short description: it has a field of its own.
					$checks[ $index ]['at'] = 'wp_excerpt';
				}
			}
			if ( 'good' !== $check['state'] && ! isset( $check['tip'] ) ) {
				$tip = self::tip( $id, (string) $check['state'], $why );
				if ( '' !== $tip ) {
					$checks[ $index ]['tip'] = $tip;
				}
			}
			// Under its field a check may say more than in the list (1.5.1): the list says the page has a title, the
			// field of the title says that one word is not much of one; the list counts the words of the page, the
			// field of the text says that it is empty.
			if ( ! isset( $check['note'] ) ) {
				if ( 'title_present' === $id && 'short' === $why ) {
					$checks[ $index ]['note'] = array(
						'state' => 'warn',
						'text'  => __( 'The title is a single word.', 'seosonar' ),
						'tip'   => __( 'Add a few words that say what it is: its kind, its brand, its model.', 'seosonar' ),
					);
				} elseif ( 'text_length' === $id && 'empty' === $why ) {
					$checks[ $index ]['note'] = array(
						'state' => 'bad',
						'text'  => $context->object instanceof \WP_Post && 'product' === $context->object->post_type
							? __( 'The description is empty.', 'seosonar' )
							: __( 'The page has no text.', 'seosonar' ),
						'tip'   => __( 'Write what it is, who it is for and what makes it different.', 'seosonar' ),
					);
				}
			}
		}
		return $checks;
	}

	/**
	 * How to put a check right, in one short sentence.
	 *
	 * @param string $id    The check.
	 * @param string $state warn or bad.
	 * @param string $why   Which of its reasons, when the state does not say it.
	 * @return string Empty when the words of the check already say it.
	 */
	private static function tip( string $id, string $state, string $why ): string {
		switch ( $id ) {
			case 'title_length':
				if ( 'empty' === $why ) {
					return __( 'Write the title search engines will show.', 'seosonar' );
				}
				return 'long' === $why
					? __( 'Shorten it, the words that matter most first.', 'seosonar' )
					: __( 'Add a few words: what the page offers, a brand, a place.', 'seosonar' );
			case 'description_length':
				if ( 'empty' === $why ) {
					return __( 'Write one or two sentences that make a searcher want to click.', 'seosonar' );
				}
				return 'long' === $why
					? __( 'Shorten it, what matters most first.', 'seosonar' )
					: __( 'Add a sentence: a benefit, a price, a delivery time.', 'seosonar' );
			case 'keyphrase_title':
				return 'bad' === $state
					? __( 'Put the keyphrase in the SEO title, near its start.', 'seosonar' )
					: __( 'Write the words of the keyphrase side by side.', 'seosonar' );
			case 'keyphrase_description':
				return 'bad' === $state
					? __( 'Use the keyphrase once in the description, in a natural sentence.', 'seosonar' )
					: __( 'Write the words of the keyphrase side by side.', 'seosonar' );
			case 'keyphrase_length':
				return __( 'Keep the two to four words people really type.', 'seosonar' );
			case 'keyphrase_unique':
				return __( 'Give each page its own keyphrase, or bring the two pages together.', 'seosonar' );
			case 'title_present':
				return __( 'Give the page a title: it is its main heading.', 'seosonar' );
			case 'text_length':
				return __( 'Add what a visitor wants to know before deciding.', 'seosonar' );
			case 'images_count':
				return 'none' === $why
					? __( 'Add one: it also shows when the page is shared.', 'seosonar' )
					: __( 'Add images that show what the text says.', 'seosonar' );
			case 'images_alt':
				return __( 'Describe each image in a few words: this text is read aloud to people who cannot see it.', 'seosonar' );
			case 'keyphrase_image':
				return __( 'Put the keyphrase in the alternative text of an image that shows it.', 'seosonar' );
			case 'keyphrase_intro':
				return 'excerpt' === $why ? __( 'Use the keyphrase in the first sentence of the short description.', 'seosonar' ) : '';
		}
		return '';
	}

	/**
	 * What a field says when every check about it is good.
	 *
	 * @return array<string,string> Place => sentence.
	 */
	public static function place_texts(): array {
		return array(
			'seo_title'       => __( 'The SEO title is good.', 'seosonar' ),
			'seo_description' => __( 'The meta description is good.', 'seosonar' ),
			'keyphrase'       => __( 'The keyphrase is good.', 'seosonar' ),
			'wp_title'        => __( 'The title is good.', 'seosonar' ),
			'wp_slug'         => __( 'The address is good.', 'seosonar' ),
			'wp_content'      => __( 'The text is long enough.', 'seosonar' ),
			'wp_image'        => __( 'The images are good.', 'seosonar' ),
			'wp_excerpt'      => __( 'The short description is good.', 'seosonar' ),
		);
	}

	/**
	 * Keeps well-formed checks only, one per ID.
	 *
	 * @param mixed $checks Checks, possibly changed by a module.
	 * @return array<int,array{id:string,state:string,text:string,at?:string,tip?:string,note?:array{state:string,text:string,tip:string}}>
	 */
	private static function clean_checks( $checks ): array {
		$out = array();
		foreach ( is_array( $checks ) ? $checks : array() as $check ) {
			if ( ! is_array( $check ) || ! isset( $check['id'], $check['state'], $check['text'] ) || ! is_scalar( $check['text'] ) ) {
				continue;
			}
			$id = sanitize_key( (string) $check['id'] );
			if ( '' === $id || isset( $out[ $id ] ) || ! in_array( $check['state'], array( 'good', 'warn', 'bad' ), true ) ) {
				continue;
			}
			$out[ $id ] = array(
				'id'    => $id,
				'state' => (string) $check['state'],
				'text'  => Tokens::plain( (string) $check['text'] ),
			);
			// 1.5.0: where the remark is shown on the edit screen, and how to put it right.
			if ( isset( $check['at'] ) && is_string( $check['at'] ) && in_array( $check['at'], self::PLACES, true ) ) {
				$out[ $id ]['at'] = $check['at'];
			}
			if ( 'good' !== $check['state'] && isset( $check['tip'] ) && is_scalar( $check['tip'] ) && '' !== trim( (string) $check['tip'] ) ) {
				$out[ $id ]['tip'] = mb_substr( Tokens::plain( (string) $check['tip'] ), 0, 300 );
			}
			// 1.5.1: what the field says when it is not what the list says.
			if ( isset( $out[ $id ]['at'], $check['note'] ) && is_array( $check['note'] ) && isset( $check['note']['state'], $check['note']['text'] )
				&& is_string( $check['note']['state'] ) && in_array( $check['note']['state'], array( 'good', 'warn', 'bad' ), true ) && is_scalar( $check['note']['text'] ) ) {
				$out[ $id ]['note'] = array(
					'state' => $check['note']['state'],
					'text'  => mb_substr( Tokens::plain( (string) $check['note']['text'] ), 0, 300 ),
					'tip'   => isset( $check['note']['tip'] ) && is_scalar( $check['note']['tip'] ) ? mb_substr( Tokens::plain( (string) $check['note']['tip'] ), 0, 300 ) : '',
				);
			}
		}
		return array_slice( array_values( $out ), 0, 40 );
	}

	/**
	 * Where does the keyphrase appear?
	 *
	 * @param string  $keyphrase   Keyphrase.
	 * @param Context $context     The item.
	 * @param string  $title       Resolved title.
	 * @param string  $description Resolved description.
	 * @return array<int,array{id:string,state:string,text:string}>
	 */
	private static function keyphrase_checks( string $keyphrase, Context $context, string $title, string $description ): array {
		$checks = array();

		$found = self::find( $keyphrase, $title );
		$first = false;
		if ( 'phrase' === $found ) {
			$haystack = self::normalize( $title );
			$needle   = self::normalize( $keyphrase );
			// Whole words; a run of characters for scripts without spaces.
			$first = 0 === strpos( $haystack, $needle )
				|| ( 1 === preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}]/u', $needle ) && 0 === strpos( str_replace( ' ', '', $haystack ), str_replace( ' ', '', $needle ) ) );
		}
		if ( $first ) {
			$in_title = __( 'The keyphrase opens the SEO title.', 'seosonar' );
		} else {
			$in_title = __( 'The keyphrase is in the SEO title. Nearer the start would be even better.', 'seosonar' );
		}
		$checks[] = array(
			'id'    => 'keyphrase_title',
			'state' => 'phrase' === $found ? 'good' : ( 'words' === $found ? 'warn' : 'bad' ),
			'text'  => 'phrase' === $found
				? $in_title
				: ( 'words' === $found
					? __( 'The words of the keyphrase are in the SEO title, but not together.', 'seosonar' )
					: __( 'The keyphrase is not in the SEO title.', 'seosonar' ) ),
		);

		$found    = self::find( $keyphrase, $description );
		$checks[] = array(
			'id'    => 'keyphrase_description',
			'state' => 'phrase' === $found ? 'good' : ( 'words' === $found ? 'warn' : 'bad' ),
			'text'  => 'phrase' === $found
				? __( 'The keyphrase is in the meta description.', 'seosonar' )
				: ( 'words' === $found
					? __( 'The words of the keyphrase are in the meta description, but not together.', 'seosonar' )
					: __( 'The keyphrase is not in the meta description.', 'seosonar' ) ),
		);

		$slug = '';
		if ( $context->object instanceof \WP_Post ) {
			$slug = (string) $context->object->post_name;
		} elseif ( $context->object instanceof \WP_Term ) {
			$slug = (string) $context->object->slug;
		}
		$found    = self::find( $keyphrase, rawurldecode( $slug ) );
		$checks[] = array(
			'id'    => 'keyphrase_slug',
			'state' => 'none' === $found ? 'warn' : 'good',
			'text'  => 'none' === $found
				? __( 'The keyphrase is not in the address of the page. Only change the address of a page that is not published yet.', 'seosonar' )
				: __( 'The keyphrase is in the address of the page.', 'seosonar' ),
		);

		$intro = self::intro( $context );
		$found = self::find( $keyphrase, $intro['text'] );
		if ( 'excerpt' === $intro['source'] ) {
			// Said by its name: the reader looks for these words where they are.
			$text = 'none' === $found
				? __( 'The keyphrase is not in the short description, the first text a visitor reads on this page.', 'seosonar' )
				: __( 'The keyphrase is in the short description.', 'seosonar' );
		} else {
			$text = 'none' === $found
				? __( 'The keyphrase is not in the first paragraph.', 'seosonar' )
				: __( 'The keyphrase is in the first paragraph.', 'seosonar' );
		}
		$checks[] = array(
			'id'    => 'keyphrase_intro',
			'state' => 'none' === $found ? 'warn' : 'good',
			'text'  => $text,
			'why'   => $intro['source'],
		);

		if ( $context->object instanceof \WP_Post ) {
			$alts = self::images( $context );
			// Without an image, the check on the images already says so: one row for one lack.
			if ( ! empty( $alts ) ) {
				$found    = self::find( $keyphrase, implode( ' | ', $alts ) );
				$checks[] = array(
					'id'    => 'keyphrase_image',
					'state' => 'none' === $found ? 'warn' : 'good',
					'text'  => 'none' === $found
						? __( 'No image has the keyphrase in its alternative text.', 'seosonar' )
						: __( 'An image has the keyphrase in its alternative text.', 'seosonar' ),
				);
			}
		}

		// Its length.
		$words    = self::words( $keyphrase );
		$checks[] = array(
			'id'    => 'keyphrase_length',
			'state' => $words > self::LONG_KEYPHRASE ? 'warn' : 'good',
			'text'  => $words > self::LONG_KEYPHRASE
				/* translators: %s: number of words. */
				? sprintf( __( 'The keyphrase is long (%s words): a shorter one is easier to place in the text.', 'seosonar' ), number_format_i18n( $words ) )
				: __( 'The keyphrase has a good length.', 'seosonar' ),
		);

		// Another page aiming at the same words.
		$checks[] = self::unique_check( $keyphrase, $context );

		// Subheadings.
		$outline  = self::outline( self::markup( $context ) );
		$headings = $outline['headings'];
		if ( ! empty( $headings ) ) {
			$found    = self::find( $keyphrase, implode( ' | ', $headings ) );
			$checks[] = array(
				'id'    => 'keyphrase_subheadings',
				'state' => 'none' === $found ? 'warn' : 'good',
				'text'  => 'none' === $found
					? __( 'No subheading contains the keyphrase.', 'seosonar' )
					: __( 'A subheading contains the keyphrase.', 'seosonar' ),
			);
		} elseif ( self::words( self::body( $context ) ) >= self::LONG_TEXT ) {
			$checks[] = array(
				'id'    => 'keyphrase_subheadings',
				'state' => 'warn',
				'text'  => __( 'The text has no subheadings: add some, one of them with the keyphrase.', 'seosonar' ),
			);
		}

		// A link whose text is the keyphrase sends its weight elsewhere.
		$needle = trim( self::normalize( $keyphrase ) );
		$rivals = false;
		foreach ( $outline['anchors'] as $anchor ) {
			if ( '' !== $needle && trim( self::normalize( (string) $anchor ) ) === $needle ) {
				$rivals = true;
				break;
			}
		}
		$checks[] = array(
			'id'    => 'keyphrase_links',
			'state' => $rivals ? 'warn' : 'good',
			'text'  => $rivals
				? __( 'A link in the text uses the keyphrase as its text: it points search engines to another page for these words.', 'seosonar' )
				: __( 'No link in the text uses the keyphrase as its text.', 'seosonar' ),
		);

		return $checks;
	}

	/**
	 * The related keyphrases, each with its own short set of checks and
	 * its own state. They do not change the SEO score: the focus keyphrase
	 * leads, the others are told apart.
	 *
	 * @param array<string,string> $phrases     Key => related keyphrase, empty when none.
	 * @param string               $focus       Focus keyphrase.
	 * @param Context              $context     The item.
	 * @param string               $description Resolved description.
	 * @return array<int,array{key:string,phrase:string,state:string,checks:array}>
	 */
	private static function related( array $phrases, string $focus, Context $context, string $description ): array {
		$out = array();
		if ( empty( array_filter( $phrases ) ) ) {
			return $out;
		}
		$body     = self::body( $context );
		$words    = self::words( $body );
		$intro    = self::intro( $context );
		$headings = self::outline( self::markup( $context ) )['headings'];
		$seen     = '' !== trim( self::normalize( $focus ) ) ? array( self::normalize( $focus ) ) : array();

		foreach ( $phrases as $key => $phrase ) {
			if ( '' === $phrase ) {
				continue;
			}
			$checks = array();
			$needle = self::normalize( $phrase );

			if ( in_array( $needle, $seen, true ) ) {
				$checks[] = array(
					'id'    => 'related_twice',
					'state' => 'bad',
					'text'  => __( 'This keyphrase is already given above: give another one.', 'seosonar' ),
				);
				$out[] = array(
					'key'    => (string) $key,
					'phrase' => $phrase,
					'state'  => 'bad',
					'checks' => $checks,
				);
				continue;
			}
			$seen[] = $needle;

			// How often it is in the text.
			$count = self::count( $phrase, $body );
			if ( 0 === $count ) {
				$checks[] = array(
					'id'    => 'related_text',
					'state' => 'bad',
					'text'  => __( 'This keyphrase is not in the text.', 'seosonar' ),
				);
			} else {
				$share    = $words > 0 ? 100 * $count * max( 1, self::words( $phrase ) ) / $words : 0;
				$checks[] = array(
					'id'    => 'related_text',
					'state' => $share > 3 ? 'warn' : 'good',
					'text'  => $share > 3
						/* translators: %s: number of times. */
						? sprintf( _n( 'This keyphrase is in the text %s time, which is a lot for a text this short: write naturally.', 'This keyphrase is in the text %s times, which is a lot for a text this short: write naturally.', $count, 'seosonar' ), number_format_i18n( $count ) )
						/* translators: %s: number of times. */
						: sprintf( _n( 'This keyphrase is in the text %s time.', 'This keyphrase is in the text %s times.', $count, 'seosonar' ), number_format_i18n( $count ) ),
				);
			}

			// Where it is: as written is good; its words apart, or not there, can be improved.
			$place = static function ( string $id, string $text, string $there, string $apart, string $missing ) use ( $phrase ): array {
				$found = self::find( $phrase, $text );
				return array(
					'id'    => $id,
					'state' => 'phrase' === $found ? 'good' : 'warn',
					'text'  => 'phrase' === $found ? $there : ( 'words' === $found ? $apart : $missing ),
				);
			};
			$checks[] = 'excerpt' === $intro['source']
				? $place( 'related_intro', $intro['text'], __( 'This keyphrase is in the short description.', 'seosonar' ), __( 'The words of this keyphrase are in the short description, but not together.', 'seosonar' ), __( 'This keyphrase is not in the short description.', 'seosonar' ) )
				: $place( 'related_intro', $intro['text'], __( 'This keyphrase is in the first paragraph.', 'seosonar' ), __( 'The words of this keyphrase are in the first paragraph, but not together.', 'seosonar' ), __( 'This keyphrase is not in the first paragraph.', 'seosonar' ) );
			$checks[] = $place( 'related_description', $description, __( 'This keyphrase is in the meta description.', 'seosonar' ), __( 'The words of this keyphrase are in the meta description, but not together.', 'seosonar' ), __( 'This keyphrase is not in the meta description.', 'seosonar' ) );
			if ( ! empty( $headings ) ) {
				$checks[] = $place( 'related_subheadings', implode( ' | ', $headings ), __( 'A subheading contains this keyphrase.', 'seosonar' ), __( 'The words of this keyphrase are in a subheading, but not together.', 'seosonar' ), __( 'No subheading contains this keyphrase.', 'seosonar' ) );
			}

			if ( self::words( $phrase ) > self::LONG_KEYPHRASE ) {
				$checks[] = array(
					'id'    => 'related_length',
					/* translators: %s: number of words. */
					'text'  => sprintf( __( 'This keyphrase is long (%s words): a shorter one is easier to place in the text.', 'seosonar' ), number_format_i18n( self::words( $phrase ) ) ),
					'state' => 'warn',
				);
			}

			$states = array_column( $checks, 'state' );
			$out[]  = array(
				'key'    => (string) $key,
				'phrase' => $phrase,
				'state'  => in_array( 'bad', $states, true ) ? 'bad' : ( in_array( 'warn', $states, true ) ? 'warn' : 'good' ),
				'checks' => $checks,
			);
		}
		return $out;
	}

	/**
	 * How many times a keyphrase is in a text, as written (case, accents
	 * and punctuation aside).
	 *
	 * @param string $keyphrase Keyphrase.
	 * @param string $text      Text.
	 */
	public static function count( string $keyphrase, string $text ): int {
		$needle = trim( self::normalize( $keyphrase ) );
		if ( '' === $needle ) {
			return 0;
		}
		$haystack = self::normalize( $text );
		if ( 1 === preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}]/u', $needle ) ) {
			return substr_count( str_replace( ' ', '', $haystack ), str_replace( ' ', '', $needle ) );
		}
		// Whole words only: each match is counted once, the space shared between two is given back.
		return substr_count( str_replace( ' ', '  ', $haystack ), ' ' . str_replace( ' ', '  ', $needle ) . ' ' );
	}

	/**
	 * Is this keyphrase already the keyphrase of another page?
	 *
	 * @param string  $keyphrase Keyphrase.
	 * @param Context $context   The item.
	 * @return array{id:string,state:string,text:string}
	 */
	private static function unique_check( string $keyphrase, Context $context ): array {
		$object = $context->object;
		$type   = $object instanceof \WP_Term ? 'term' : 'post';
		$id     = 0;
		if ( $object instanceof \WP_Post ) {
			$id = (int) $object->ID;
		} elseif ( $object instanceof \WP_Term ) {
			$id = (int) $object->term_id;
		}

		$others = Meta_Store::others_with_extra( 'keyphrase', $keyphrase, $type, $id, 5 );
		if ( empty( $others ) ) {
			return array(
				'id'    => 'keyphrase_unique',
				'state' => 'good',
				'text'  => __( 'No other page uses this keyphrase.', 'seosonar' ),
			);
		}

		$name = '';
		if ( 1 === count( $others ) ) {
			$name = self::public_name( $others[0]['object_type'], $others[0]['object_id'] );
		}
		if ( '' !== $name ) {
			/* translators: %s: title of the other page. */
			$text = sprintf( __( 'This is also the keyphrase of “%s”: two pages aiming at the same words compete with each other.', 'seosonar' ), $name );
		} elseif ( 1 === count( $others ) ) {
			$text = __( 'Another page already uses this keyphrase: two pages aiming at the same words compete with each other.', 'seosonar' );
		} else {
			$text = __( 'Several other pages already use this keyphrase: pages aiming at the same words compete with each other.', 'seosonar' );
		}
		return array(
			'id'    => 'keyphrase_unique',
			'state' => 'warn',
			'text'  => $text,
		);
	}

	/**
	 * Name of an item, only when anyone may read it: the panel never shows
	 * the title of a draft or of a private page to someone else.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	private static function public_name( string $object_type, int $object_id ): string {
		$name = '';
		if ( 'post' === $object_type ) {
			$post = get_post( $object_id );
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status && '' === (string) $post->post_password ) {
				$name = (string) $post->post_title;
			}
		} elseif ( 'term' === $object_type ) {
			$term = get_term( $object_id );
			if ( $term instanceof \WP_Term ) {
				$name = (string) $term->name;
			}
		}
		return mb_substr( Tokens::plain( $name ), 0, 80 );
	}

	/**
	 * Overall state of a list of checks, and how many pass.
	 *
	 * @param array $checks Checks.
	 * @return array{state:string,good:int,warn:int,bad:int,total:int}
	 */
	private static function score( array $checks ): array {
		$states = array_column( $checks, 'state' );
		$good   = count( array_keys( $states, 'good', true ) );
		$warn   = count( array_keys( $states, 'warn', true ) );
		$bad    = count( array_keys( $states, 'bad', true ) );

		if ( in_array( 'bad', $states, true ) ) {
			$state = 'bad';
		} elseif ( in_array( 'warn', $states, true ) ) {
			$state = 'warn';
		} else {
			$state = 'good';
		}
		return array(
			'state' => $state,
			'good'  => $good,
			'warn'  => $warn,
			'bad'   => $bad,
			'total' => count( $states ),
		);
	}

	/*
	 * Reading the text.
	 */

	/**
	 * Text compared without case, accents or punctuation, between spaces.
	 *
	 * @param string $text Text.
	 */
	public static function normalize( string $text ): string {
		$text = Tokens::plain( $text );
		$text = function_exists( 'remove_accents' ) ? remove_accents( $text ) : $text;
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
		$text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
		return ' ' . trim( $text ) . ' ';
	}

	/**
	 * Looks for a keyphrase in a text.
	 *
	 * @param string $keyphrase Keyphrase.
	 * @param string $text      Text.
	 * @return string "phrase" when it is there as written, "words" when all
	 *                its words are there apart, "none" otherwise.
	 */
	/**
	 * The stem of a word, for matching its plural and simple forms: the
	 * word in small letters without its accents, with a common ending of
	 * English or French taken off. Short words and words without a clear
	 * ending are left whole.
	 *
	 * @param string $word A word, already lower-case and without accents.
	 */
	private static function stem( string $word ): string {
		$length = strlen( $word );
		if ( $length < 5 ) {
			return $word;
		}
		foreach ( array( 'ements', 'ements', 'ies', 'ied', 'ing', 'ement', 'ally', 'edly', 'es', 'ed', 'er', 'ly', 's' ) as $end ) {
			$cut = strlen( $end );
			if ( $length - $cut >= 3 && substr( $word, -$cut ) === $end ) {
				$base = substr( $word, 0, $length - $cut );
				// "ies" / "ied" come from a "y": studies -> study.
				if ( 'ies' === $end || 'ied' === $end ) {
					$base .= 'y';
				}
				return $base;
			}
		}
		return $word;
	}

	/**
	 * Whether two words are forms of each other: the same word, one the
	 * other with a short ending added (cable, cables), or the same stem
	 * (activity, activities). Only for words of four letters or more, so
	 * a short word is never read inside a longer one.
	 *
	 * @param string $a First word, lower-case and without accents.
	 * @param string $b Second word, the same.
	 */
	public static function same_form( string $a, string $b ): bool {
		if ( $a === $b ) {
			return true;
		}
		if ( strlen( $a ) < 4 || strlen( $b ) < 4 ) {
			return false;
		}
		$short = strlen( $a ) <= strlen( $b ) ? $a : $b;
		$long  = strlen( $a ) <= strlen( $b ) ? $b : $a;
		// One is the other with up to three letters added at the end: cable / cables, breaker / breakers.
		if ( strlen( $long ) - strlen( $short ) <= 3 && 0 === strpos( $long, $short ) ) {
			return true;
		}
		// The same stem once a common ending is taken off.
		$sa = self::stem( $a );
		$sb = self::stem( $b );
		return strlen( $sa ) >= 3 && $sa === $sb;
	}

	/**
	 * The words of a text, each once, as a set.
	 *
	 * @param string $haystack A text already run through normalize().
	 * @return array<string,true>
	 */
	private static function word_set( string $haystack ): array {
		$set = array();
		foreach ( explode( ' ', trim( $haystack ) ) as $word ) {
			if ( '' !== $word ) {
				$set[ $word ] = true;
			}
		}
		return $set;
	}

	/**
	 * Whether a word, or one of its forms, is among a set of words.
	 *
	 * @param string              $word The word, lower-case, without accents.
	 * @param array<string,true>  $set  The words of the text.
	 */
	private static function word_in( string $word, array $set ): bool {
		if ( isset( $set[ $word ] ) ) {
			return true;
		}
		if ( strlen( $word ) < 4 ) {
			return false;
		}
		foreach ( $set as $other => $yes ) {
			if ( self::same_form( $word, (string) $other ) ) {
				return true;
			}
		}
		return false;
	}

	public static function find( string $keyphrase, string $text ): string {
		$needle   = self::normalize( $keyphrase );
		$haystack = self::normalize( $text );
		if ( '' === trim( $needle ) || '' === trim( $haystack ) ) {
			return 'none';
		}
		if ( false !== strpos( $haystack, $needle ) ) {
			return 'phrase';
		}
		// Languages written without spaces between words: the phrase is
		// looked for as a run of characters.
		if ( 1 === preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}]/u', $needle )
			&& false !== strpos( str_replace( ' ', '', $haystack ), str_replace( ' ', '', $needle ) ) ) {
			return 'phrase';
		}
		$words = explode( ' ', trim( $needle ) );
		$set   = self::word_set( $haystack );
		// The phrase, read with the forms of each word in turn: cable / cables, prise / prises.
		if ( self::phrase_in_forms( $words, $haystack ) ) {
			return 'phrase';
		}
		foreach ( $words as $word ) {
			if ( ! self::word_in( $word, $set ) ) {
				return 'none';
			}
		}
		return 'words';
	}

	/**
	 * Whether the words of a keyphrase stand together in a text, each by
	 * its own form: "best cables" holds the keyphrase "cable" when every
	 * word of a run matches a word of the keyphrase in order.
	 *
	 * @param string[] $words    The words of the keyphrase, in order.
	 * @param string   $haystack The text, run through normalize().
	 */
	private static function phrase_in_forms( array $words, string $haystack ): bool {
		$count = count( $words );
		if ( $count < 1 ) {
			return false;
		}
		$text = explode( ' ', trim( $haystack ) );
		$size = count( $text );
		for ( $start = 0; $start + $count <= $size; $start++ ) {
			$all = true;
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! self::same_form( $words[ $i ], $text[ $start + $i ] ) ) {
					$all = false;
					break;
				}
			}
			if ( $all ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The text of an item: its content, and its excerpt when it has one.
	 *
	 * @param Context $context The item.
	 */
	private static function body( Context $context ): string {
		$object = $context->object;
		if ( $object instanceof \WP_Post ) {
			return self::without_code( strip_shortcodes( (string) $object->post_excerpt . "\n\n" . mb_substr( Content::html( $object ), 0, self::MAX_CONTENT ) ) );
		}
		if ( $object instanceof \WP_Term ) {
			return self::without_code( mb_substr( (string) $object->description, 0, self::MAX_CONTENT ) );
		}
		return '';
	}

	/**
	 * A text without its script and style blocks, removed in one pass.
	 * WordPress strips them with a pattern that slows down badly on a text
	 * full of blocks never closed; after this there is nothing left for it
	 * to search.
	 *
	 * @param string $markup Text with its markup.
	 */
	public static function without_code( string $markup ): string {
		foreach ( array( 'script', 'style' ) as $tag ) {
			if ( false === stripos( $markup, '<' . $tag ) ) {
				continue;
			}
			$out    = '';
			$offset = 0;
			$length = strlen( $markup );
			$size   = strlen( $tag ) + 1;
			while ( $offset < $length ) {
				$start = stripos( $markup, '<' . $tag, $offset );
				if ( false === $start ) {
					break;
				}
				$next = $start + $size < $length ? $markup[ $start + $size ] : '>';
				if ( false === strpos( " \t\r\n>/", $next ) ) {
					// Another tag that only starts alike: kept as it is.
					$out   .= substr( $markup, $offset, $start + $size - $offset );
					$offset = $start + $size;
					continue;
				}
				$out  .= substr( $markup, $offset, $start - $offset ) . ' ';
				$end   = stripos( $markup, '</' . $tag, $start + $size );
				$close = false === $end ? false : strpos( $markup, '>', $end );
				// A block never closed takes the rest of the text with it, as in a browser.
				$offset = false === $close ? $length : $close + 1;
			}
			$markup = $out . substr( $markup, $offset );
		}
		return $markup;
	}

	/**
	 * The text of an item with its markup, to read headings and links.
	 *
	 * @param Context $context The item.
	 */
	private static function markup( Context $context ): string {
		$object = $context->object;
		if ( $object instanceof \WP_Post ) {
			return self::without_code( mb_substr( Content::html( $object ), 0, self::MAX_CONTENT ) );
		}
		if ( $object instanceof \WP_Term ) {
			return self::without_code( mb_substr( (string) $object->description, 0, self::MAX_CONTENT ) );
		}
		return '';
	}

	/**
	 * Headings and links of a text, read in one pass over its tags so that
	 * even a long, badly closed text costs no more than its length.
	 *
	 * @param string $markup Text with its markup.
	 * @return array{h1:bool,headings:string[],anchors:string[]} Whether an
	 *         H1 is there, the text of the H2 to H6, the text of the links.
	 */
	private static function outline( string $markup ): array {
		$out = array(
			'h1'       => false,
			'headings' => array(),
			'anchors'  => array(),
		);
		if ( '' === $markup || ! preg_match_all( '#<(/?)(a|h[1-6])(?=[\s>/])[^<>]*>#i', $markup, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}

		$open = array();
		foreach ( array_slice( $tags, 0, 3000 ) as $tag ) {
			$name  = strtolower( $tag[2][0] );
			$start = (int) $tag[0][1];
			if ( '/' !== $tag[1][0] ) {
				if ( 'h1' === $name ) {
					$out['h1'] = true;
				}
				$open[ $name ] = $start + strlen( $tag[0][0] );
				continue;
			}
			if ( ! isset( $open[ $name ] ) ) {
				continue;
			}
			$inner = substr( $markup, $open[ $name ], $start - $open[ $name ] );
			unset( $open[ $name ] );
			if ( 'a' === $name ) {
				if ( count( $out['anchors'] ) < 300 ) {
					$out['anchors'][] = $inner;
				}
			} elseif ( 'h1' !== $name && count( $out['headings'] ) < 200 ) {
				$out['headings'][] = $inner;
			}
		}
		return $out;
	}

	/**
	 * The first text a visitor reads on the page, and where it comes from.
	 *
	 * On most pages it is the first paragraph of the content. On a page
	 * whose short description is shown above its content, a product, it
	 * is that short description. A heading is never a paragraph: a title
	 * of a few words above the text is passed over.
	 *
	 * @param Context $context The item.
	 * @return array{text:string,source:string} source: excerpt or content.
	 */
	private static function intro( Context $context ): array {
		$object = $context->object;
		$from   = 'content';
		if ( $object instanceof \WP_Term ) {
			$source = (string) $object->description;
		} elseif ( $object instanceof \WP_Post ) {
			$source = strip_shortcodes( Content::html( $object ) );

			/**
			 * Filters whether the short description (the excerpt) of a
			 * page is the first text its visitors read. True for a product
			 * of WooCommerce; false elsewhere, where a theme shows the
			 * excerpt in lists and not on the page itself.
			 *
			 * @param bool     $first  Whether the excerpt comes first.
			 * @param \WP_Post $object The page.
			 */
			$first = (bool) apply_filters( 'seosonar_excerpt_comes_first', 'product' === $object->post_type, $object );
			if ( $first && '' !== trim( Tokens::plain( (string) $object->post_excerpt ) ) ) {
				$source = (string) $object->post_excerpt;
				$from   = 'excerpt';
			}
		} else {
			return array(
				'text'   => '',
				'source' => 'content',
			);
		}

		$source = self::without_code( mb_substr( $source, 0, 20000 ) );
		// Headings out, with their text: what is left is what is read as paragraphs.
		// Read in one pass, so a long or badly closed text costs no more than its length;
		// a heading that is never closed ends where the next paragraph starts.
		$parts  = preg_split( '#(<h[1-6]\b[^<>]*>|</h[1-6]\s*>|<p\b[^<>]*>)#i', $source, -1, PREG_SPLIT_DELIM_CAPTURE );
		$source = '';
		$inside = false;
		foreach ( (array) $parts as $index => $part ) {
			if ( 1 === $index % 2 ) {
				$inside  = 'h' === strtolower( substr( (string) $part, 1, 1 ) );
				$source .= "\n\n";
			} elseif ( ! $inside ) {
				$source .= $part;
			}
		}

		foreach ( (array) preg_split( '#</p>|</div>|</li>|<br\s*/?>\s*<br\s*/?>|\R{2,}|<!--\s*/wp:[a-z/-]+\s*-->#i', $source ) as $block ) {
			$plain = Tokens::plain( (string) $block );
			if ( self::words( $plain ) >= 5 ) {
				return array(
					'text'   => $plain,
					'source' => $from,
				);
			}
		}
		// No block of five words: a very short text is read whole.
		return array(
			'text'   => Tokens::plain( $source ),
			'source' => $from,
		);
	}

	/**
	 * The images of a post, each given by its alternative text (empty when
	 * it has none): its main image, then the images in its content.
	 *
	 * @param Context $context The item, possibly with unsaved content.
	 * @return string[]
	 */
	private static function images( Context $context ): array {
		$post = $context->object;
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		$alts = array();

		$thumbnail = $context->main_image_id();
		if ( $thumbnail > 0 ) {
			$alts[] = (string) get_post_meta( $thumbnail, '_wp_attachment_image_alt', true );
		}

		if ( preg_match_all( '/<img\b[^<>]*>/i', mb_substr( Content::html( $post ), 0, self::MAX_CONTENT ), $tags ) ) {
			foreach ( array_slice( $tags[0], 0, 100 ) as $tag ) {
				$alts[] = preg_match( '/\balt\s*=\s*(["\'])(.*?)\1/is', $tag, $alt ) ? html_entity_decode( $alt[2], ENT_QUOTES, 'UTF-8' ) : '';
			}
		}

		/**
		 * Filters the images of a page, as a list of alternative texts. A
		 * module adds the images it shows itself, a product gallery for one.
		 *
		 * @param string[] $alts    One alternative text per image.
		 * @param Context  $context The item.
		 */
		$filtered = apply_filters( 'seosonar_panel_images', $alts, $context );
		if ( ! is_array( $filtered ) ) {
			return $alts;
		}
		$out = array();
		foreach ( array_slice( $filtered, 0, 200 ) as $alt ) {
			$out[] = is_scalar( $alt ) ? (string) $alt : '';
		}
		return $out;
	}

	/**
	 * Number of words of a text.
	 *
	 * @param string $text Text, with or without markup.
	 */
	public static function words( string $text ): int {
		$plain = trim( self::normalize( $text ) );
		return '' === $plain ? 0 : count( explode( ' ', $plain ) );
	}
}
