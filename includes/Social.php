<?php
/**
 * How a page looks when it is shared.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Open Graph and X (Twitter) card tags, and the data of the social
 * preview shown on edit screens. Both come from one place, so the preview
 * always shows what the tags say.
 *
 * Each value falls back on the one search engines get: the social title
 * on the SEO title, the description on the meta description, the image on
 * the main image of the item, then on the default image of the site.
 */
final class Social {

	const CARDS = array( 'summary_large_image', 'summary' );

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_containers', array( __CLASS__, 'containers' ), 5, 3 );
	}

	/**
	 * Default settings.
	 */
	public static function defaults(): array {
		return array(
			'enabled'  => true,
			// What is printed while the tags are on (1.0.14): the Open Graph tags
			// (Facebook, LinkedIn, WhatsApp…), the X card, and the two lines Slack
			// and others show under a shared link. That last one starts off.
			'og'       => true,
			'x'        => true,
			'slack'    => false,
			'image'    => 0,
			'x_handle' => '',
			'card'     => 'summary_large_image',
		);
	}

	/**
	 * Current settings.
	 */
	public static function settings(): array {
		$stored = Settings::get( 'social', array() );
		return array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array() );
	}

	/**
	 * Cleans settings sent by the settings screen.
	 *
	 * @param array $current Stored settings.
	 * @param mixed $raw     Unslashed input. Missing keys keep their value.
	 */
	public static function sanitize( array $current, $raw ): array {
		$out = array_merge( self::defaults(), array_intersect_key( $current, self::defaults() ) );
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( array( 'enabled', 'og', 'x', 'slack' ) as $switch ) {
			if ( array_key_exists( $switch, $raw ) ) {
				$out[ $switch ] = is_scalar( $raw[ $switch ] ) && (bool) wp_validate_boolean( $raw[ $switch ] );
			}
		}
		if ( array_key_exists( 'image', $raw ) ) {
			$out['image'] = is_scalar( $raw['image'] ) ? absint( $raw['image'] ) : 0;
		}
		if ( array_key_exists( 'x_handle', $raw ) ) {
			$out['x_handle'] = self::clean_handle( $raw['x_handle'] );
		}
		if ( isset( $raw['card'] ) && in_array( $raw['card'], self::CARDS, true ) ) {
			$out['card'] = $raw['card'];
		}
		return $out;
	}

	/**
	 * An X account name as the tag wants it: @name, or empty.
	 *
	 * @param mixed $raw Value typed: a name, with or without @, or the address of the profile.
	 */
	public static function clean_handle( $raw ): string {
		$name = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		$name = (string) preg_replace( '#^https?://(www\.)?(twitter|x)\.com/#i', '', $name );
		$name = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $name );
		$name = substr( $name, 0, 15 );
		return '' === $name ? '' : '@' . $name;
	}

	/**
	 * What a page shows when it is shared.
	 *
	 * @param Context    $context  The page.
	 * @param array      $resolved Values resolved for search engines.
	 * @param array|null $extra    Extra values of the item; read from the
	 *                             store when null. The edit screen passes
	 *                             the ones being typed.
	 * @return array{title:string,description:string,url:string,type:string,site_name:string,locale:string,card:string,handle:string,image:array{url:string,width:int,height:int,alt:string},source:array{title:string,description:string,image:string}}
	 */
	public static function data( Context $context, array $resolved, ?array $extra = null ): array {
		$settings = self::settings();
		$object   = $context->object;

		if ( null === $extra ) {
			$extra = array();
			if ( $object instanceof \WP_Post ) {
				$extra = Meta_Store::get( 'post', (int) $object->ID )['extra'];
			} elseif ( $object instanceof \WP_Term ) {
				$extra = Meta_Store::get( 'term', (int) $object->term_id )['extra'];
			}
		}

		$title_own = isset( $extra['social_title'] ) && is_scalar( $extra['social_title'] ) ? trim( (string) $extra['social_title'] ) : '';
		$desc_own  = isset( $extra['social_description'] ) && is_scalar( $extra['social_description'] ) ? trim( (string) $extra['social_description'] ) : '';
		$image_own = isset( $extra['social_image'] ) && is_scalar( $extra['social_image'] ) ? absint( $extra['social_image'] ) : 0;

		$title       = '' !== $title_own ? Tokens::render( mb_substr( $title_own, 0, 300 ), $context ) : '';
		$description = '' !== $desc_own ? Tokens::render( mb_substr( $desc_own, 0, 500 ), $context ) : '';

		$source = array(
			'title'       => '' !== $title ? 'item' : 'seo',
			'description' => '' !== $description ? 'item' : 'seo',
			'image'       => 'none',
		);
		if ( '' === $title ) {
			$title = isset( $resolved['title']['value'] ) ? (string) $resolved['title']['value'] : '';
		}
		if ( '' === $description ) {
			$description = isset( $resolved['description']['value'] ) ? (string) $resolved['description']['value'] : '';
		}

		// A page behind a password is shared without its own images: they
		// would show what the password is there to keep for its readers.
		$locked = $object instanceof \WP_Post && '' !== (string) $object->post_password;

		// The image: the one chosen for sharing, the main image, the default of the site.
		$image = self::image( $locked ? 0 : $image_own );
		if ( '' !== $image['url'] ) {
			$source['image'] = 'item';
		} else {
			// On the edit screen, the main image is the one the screen holds, saved or not.
			$main = $locked ? 0 : $context->main_image_id();

			/**
			 * Filters the image a page falls back on when none was chosen
			 * for sharing. A module gives the image of what it manages, a
			 * shop category for one.
			 *
			 * @param int     $attachment_id Attachment ID, 0 for none.
			 * @param Context $context       The page.
			 */
			$main  = $locked ? 0 : absint( apply_filters( 'seosonar_social_image_id', $main, $context ) );
			$image = self::image( $main );
			if ( '' !== $image['url'] ) {
				$source['image'] = 'main';
			} else {
				$image = self::image( (int) $settings['image'] );
				if ( '' !== $image['url'] ) {
					$source['image'] = 'default';
				}
			}
		}

		$url = isset( $resolved['canonical']['value'] ) ? (string) $resolved['canonical']['value'] : '';
		if ( '' === $url ) {
			$link = '';
			if ( $object instanceof \WP_Post ) {
				$link = get_permalink( $object );
			} elseif ( $object instanceof \WP_Term ) {
				$link = get_term_link( $object );
			}
			$url = is_string( $link ) ? Resolver::public_url( $link ) : '';
		}

		$type = 'website';
		if ( 'singular' === $context->kind && $object instanceof \WP_Post && 'post' === $object->post_type ) {
			$type = 'article';
		}

		/**
		 * Filters the Open Graph type of a page: website, article, product.
		 *
		 * @param string  $type    Type.
		 * @param Context $context The page.
		 */
		$type = sanitize_key( (string) apply_filters( 'seosonar_social_type', $type, $context ) );

		return array(
			'title'       => $title,
			'description' => $description,
			'url'         => $url,
			'type'        => '' !== $type ? $type : 'website',
			'site_name'   => Settings::site_name(),
			'locale'      => function_exists( 'get_locale' ) ? (string) preg_replace( '/[^A-Za-z_]/', '', (string) get_locale() ) : '',
			'card'        => '' !== $image['url'] ? (string) $settings['card'] : 'summary',
			'handle'      => (string) $settings['x_handle'],
			'image'       => $image,
			'source'      => $source,
		);
	}

	/**
	 * An image of the media library, ready for the tags.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{url:string,width:int,height:int,alt:string} Empty URL when there is no such image.
	 */
	public static function image( int $attachment_id ): array {
		$none = array(
			'url'    => '',
			'width'  => 0,
			'height' => 0,
			'alt'    => '',
		);
		if ( $attachment_id < 1 || ! function_exists( 'wp_get_attachment_image_src' ) ) {
			return $none;
		}
		$found = wp_get_attachment_image_src( $attachment_id, 'full' );
		if ( ! is_array( $found ) || empty( $found[0] ) || ! is_string( $found[0] ) ) {
			return $none;
		}
		$url = esc_url_raw( $found[0], array( 'http', 'https' ) );
		if ( '' === $url ) {
			return $none;
		}
		return array(
			'url'    => $url,
			'width'  => isset( $found[1] ) ? absint( $found[1] ) : 0,
			'height' => isset( $found[2] ) ? absint( $found[2] ) : 0,
			'alt'    => Tokens::plain( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ),
		);
	}

	/**
	 * The two lines shown under a shared link (Slack reads them as "label"
	 * and "data"): for an article, who wrote it and how long it takes to read.
	 * A module gives its own for what it manages (a shop: price and stock).
	 * Nothing for a page behind a password.
	 *
	 * @param Context $context The page.
	 * @return array<int,array{0:string,1:string}> Two lines at most, each a label and its value.
	 */
	public static function labels( Context $context ): array {
		$object = $context->object;
		$lines  = array();
		if ( 'singular' === $context->kind && $object instanceof \WP_Post && '' === (string) $object->post_password ) {
			if ( 'post' === $object->post_type ) {
				// WordPress keeps the name with its signs written as entities ("&amp;"): a tag
				// holds plain text, which is escaped once, where it is printed.
				$author = function_exists( 'get_the_author_meta' ) ? html_entity_decode( (string) get_the_author_meta( 'display_name', (int) $object->post_author ), ENT_QUOTES, 'UTF-8' ) : '';
				if ( '' !== trim( $author ) ) {
					$lines[] = array( __( 'Written by', 'seosonar' ), $author );
				}
				$words = Panel::words( wp_strip_all_tags( Content::html( $object ), true ) );
				if ( $words > 0 ) {
					$minutes = max( 1, (int) round( $words / 200 ) );
					/* translators: %s: number of minutes. */
					$lines[] = array( __( 'Reading time', 'seosonar' ), sprintf( _n( '%s minute', '%s minutes', $minutes, 'seosonar' ), number_format_i18n( $minutes ) ) );
				}
			}

			/**
			 * Filters the two lines shown under a shared link, each a list of
			 * two: the label, its value. A module gives the lines of what it
			 * manages. Text only; two lines at most are kept.
			 *
			 * @param array   $lines   Lines.
			 * @param Context $context The page.
			 */
			$lines = apply_filters( 'seosonar_social_labels', $lines, $context );
		}

		$out = array();
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			if ( ! is_array( $line ) || 2 !== count( $line ) ) {
				continue;
			}
			list( $label, $value ) = array_values( $line );
			$label = Settings::clean_text( $label, 40 );
			$value = Settings::clean_text( $value, 100 );
			if ( '' !== $label && '' !== $value ) {
				$out[] = array( $label, $value );
			}
			if ( 2 === count( $out ) ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Adds the social tags to the containers of a page.
	 *
	 * @param mixed $containers Containers.
	 * @param mixed $context    Page being rendered.
	 * @param mixed $resolved   Resolved values.
	 * @return mixed
	 */
	public static function containers( $containers, $context, $resolved ) {
		if ( ! is_array( $containers ) || ! $context instanceof Context || ! is_array( $resolved ) || empty( self::settings()['enabled'] ) ) {
			return $containers;
		}
		$data = self::data( $context, $resolved );
		if ( '' === $data['title'] ) {
			return $containers;
		}

		$settings = self::settings();
		$tags     = array();
		$object   = $context->object;

		// The Open Graph tags: Facebook, LinkedIn, WhatsApp, Slack and most others.
		if ( ! empty( $settings['og'] ) ) {
			$tags = array(
				array( 'property', 'og:type', $data['type'] ),
				array( 'property', 'og:title', $data['title'] ),
				array( 'property', 'og:description', $data['description'] ),
				array( 'property', 'og:url', $data['url'] ),
				array( 'property', 'og:site_name', $data['site_name'] ),
				array( 'property', 'og:locale', $data['locale'] ),
			);
			if ( '' !== $data['image']['url'] ) {
				$tags[] = array( 'property', 'og:image', $data['image']['url'] );
				if ( $data['image']['width'] > 0 && $data['image']['height'] > 0 ) {
					$tags[] = array( 'property', 'og:image:width', (string) $data['image']['width'] );
					$tags[] = array( 'property', 'og:image:height', (string) $data['image']['height'] );
				}
				$tags[] = array( 'property', 'og:image:alt', $data['image']['alt'] );
			}
			if ( 'article' === $data['type'] && $object instanceof \WP_Post ) {
				foreach ( array( 'article:published_time' => 'post_date_gmt', 'article:modified_time' => 'post_modified_gmt' ) as $property => $field ) {
					$stamp = isset( $object->$field ) ? strtotime( (string) $object->$field . ' UTC' ) : false;
					if ( false !== $stamp && $stamp > 0 ) {
						$tags[] = array( 'property', $property, gmdate( 'c', $stamp ) );
					}
				}
			}
		}

		// The card of X.
		if ( ! empty( $settings['x'] ) ) {
			$tags[] = array( 'name', 'twitter:card', $data['card'] );
			$tags[] = array( 'name', 'twitter:title', $data['title'] );
			$tags[] = array( 'name', 'twitter:description', $data['description'] );
			if ( '' !== $data['image']['url'] ) {
				$tags[] = array( 'name', 'twitter:image', $data['image']['url'] );
				$tags[] = array( 'name', 'twitter:image:alt', $data['image']['alt'] );
			}
			$tags[] = array( 'name', 'twitter:site', $data['handle'] );
		}

		// The two lines Slack (and others) show under a shared link.
		if ( ! empty( $settings['slack'] ) ) {
			foreach ( self::labels( $context ) as $index => $line ) {
				$tags[] = array( 'name', 'twitter:label' . ( $index + 1 ), $line[0] );
				$tags[] = array( 'name', 'twitter:data' . ( $index + 1 ), $line[1] );
			}
		}

		/**
		 * Filters the social tags of a page, each a list of three: "name"
		 * or "property", the name of the tag, its content.
		 *
		 * @param array   $tags    Tags.
		 * @param Context $context The page.
		 * @param array   $data    What the page shows when shared.
		 */
		$tags = apply_filters( 'seosonar_social_tags', $tags, $context, $data );

		$meta = isset( $containers['meta'] ) && is_array( $containers['meta'] ) ? $containers['meta'] : array();
		foreach ( is_array( $tags ) ? array_slice( $tags, 0, 60 ) : array() as $tag ) {
			if ( ! is_array( $tag ) || 3 !== count( $tag ) ) {
				continue;
			}
			list( $kind, $name, $content ) = array_values( $tag );
			if ( ! in_array( $kind, array( 'name', 'property' ), true ) || ! is_string( $name ) || ! is_scalar( $content ) ) {
				continue;
			}
			$name    = (string) preg_replace( '/[^a-z0-9:_]/', '', strtolower( $name ) );
			$content = trim( (string) $content );
			if ( '' === $name || '' === $content ) {
				continue; // An empty tag says nothing: it is left out.
			}
			$meta[] = array(
				$kind     => $name,
				'content' => $content,
			);
		}
		$containers['meta'] = $meta;
		return $containers;
	}
}
