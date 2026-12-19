<?php
/**
 * The text of a post as a visitor reads it.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Most posts hold their text as it is shown. A page built with WPBakery
 * Page Builder holds codes instead: "[vc_custom_heading text=…]" for a
 * heading, "[vc_single_image image=12]" for an image, "[vc_btn link=…]"
 * for a button. Read as they stand, those codes are counted as words,
 * their headings, images and links are not seen, and where the codes
 * are known to WordPress (on a public page) the whole text is thrown
 * away with them: the page then gets no description at all.
 *
 * Measured with the real WPBakery 8.0 (17/11/2026), on a page of 78
 * words: 150 words counted, no heading and no image found, the link of
 * a button not checked, and no meta description on the public page.
 *
 * So the codes are written out here as the HTML they stand for, without
 * running them: nothing of the builder is loaded, the answer is the same
 * in the admin and on a public page, and a text with no such code comes
 * back untouched.
 */
final class Content {

	/**
	 * Longest text that is read: a page is never larger in practice.
	 */
	const MAX = 400000;

	/**
	 * Texts already written out during this request.
	 *
	 * @var array<string,string>
	 */
	private static $done = array();

	/**
	 * The text of a post, as HTML a visitor reads.
	 *
	 * @param mixed $post A post, or its text.
	 */
	public static function html( $post ): string {
		$text = $post instanceof \WP_Post ? (string) $post->post_content : ( is_string( $post ) ? $post : '' );
		if ( '' === $text ) {
			return '';
		}
		if ( false !== strpos( $text, '[vc_' ) ) {
			$key = md5( $text );
			if ( ! isset( self::$done[ $key ] ) ) {
				if ( count( self::$done ) > 50 ) {
					self::$done = array();
				}
				self::$done[ $key ] = self::wpbakery( $text );
			}
			$text = self::$done[ $key ];
		}

		/**
		 * Filters the text of a post as a visitor reads it. Another page
		 * builder that keeps its pages as codes writes them out here.
		 *
		 * @param string $text Text, as HTML.
		 * @param mixed  $post The post, or the text that was given.
		 */
		$filtered = apply_filters( 'seosonar_post_html', $text, $post );
		return is_string( $filtered ) ? $filtered : $text;
	}

	/**
	 * A value typed in a WPBakery field: quotes and brackets are kept
	 * there as signs of its own.
	 *
	 * @param mixed $value Attribute value.
	 */
	private static function plain( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return trim( str_replace( array( '`{`', '`}`', '``' ), array( '[', ']', '"' ), $value ) );
	}

	/**
	 * The address kept in a WPBakery link field: "url:…|title:…|target:…".
	 *
	 * @param mixed $value Attribute value.
	 */
	private static function link( $value ): string {
		foreach ( explode( '|', is_scalar( $value ) ? (string) $value : '' ) as $part ) {
			if ( 0 === strpos( $part, 'url:' ) ) {
				return esc_url( rawurldecode( substr( $part, 4 ) ), array( 'http', 'https', 'mailto', 'tel' ) );
			}
		}
		return '';
	}

	/**
	 * Images of the media library, as tags.
	 *
	 * @param mixed $ids One ID, or several with commas.
	 */
	private static function images( $ids ): string {
		$out = '';
		foreach ( array_slice( array_filter( array_map( 'absint', explode( ',', is_scalar( $ids ) ? (string) $ids : '' ) ) ), 0, 40 ) as $id ) {
			$src = wp_get_attachment_image_url( $id, 'full' );
			if ( is_string( $src ) && '' !== $src ) {
				$out .= '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) . '" class="wp-image-' . $id . '" />';
			}
		}
		return $out;
	}

	/**
	 * Writes the codes of WPBakery Page Builder out as HTML.
	 *
	 * The text is cut once at every code of the builder, then read from
	 * start to end, one piece after the other: the time it takes grows
	 * with the length of the text and with nothing else, whatever codes
	 * are opened and never closed.
	 *
	 * @param string $text Text of the post.
	 */
	public static function wpbakery( string $text ): string {
		if ( strlen( $text ) > self::MAX ) {
			$text = mb_strcut( $text, 0, self::MAX, 'UTF-8' );
		}

		// A value of the builder never holds a bracket (it keeps them as signs of its own): a code ends at the first one.
		$parts = preg_split( '/(\[\/?vc_[a-z0-9_]+(?:\s[^\[\]]*+)?\])/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$out   = '';     // What is written out.
		$mode  = '';     // Inside which block the reading stands: "text", "html", "js", or none.
		$until = '';     // The code that closes that block.
		$held  = '';     // What that block holds so far.
		$after = '';     // What comes after it (the button of a call to action).
		$close = static function () use ( &$out, &$mode, &$until, &$held, &$after ): void {
			if ( 'text' === $mode ) {
				// Paragraphs are made of its lines, as on the page.
				$out .= "\n" . wpautop( trim( $held ) ) . $after . "\n";
			} elseif ( 'html' === $mode ) {
				// HTML typed in a block is kept in a form of its own. A person who may not publish any HTML could hide some in it: it is cleaned as the text of a post is.
				$html = base64_decode( trim( wp_strip_all_tags( $held ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the form WPBakery keeps typed HTML in; the result is only read, never run.
				$out .= false === $html ? '' : wp_kses_post( rawurldecode( $html ) );
			}
			$mode  = '';
			$until = '';
			$held  = '';
			$after = '';
		};
		$add   = static function ( string $piece ) use ( &$out, &$mode, &$held ): void {
			if ( '' === $mode ) {
				$out .= $piece;
			} elseif ( 'js' !== $mode ) {
				$held .= $piece;
			}
		};

		foreach ( $parts as $index => $part ) {
			if ( 0 === $index % 2 ) {
				$add( $part );
				continue;
			}
			if ( 1 !== preg_match( '/^\[(\/?)(vc_[a-z0-9_]+)(.*)\]$/is', $part, $m ) ) {
				continue;
			}
			$name = strtolower( $m[2] );
			if ( '/' === $m[1] ) {
				if ( '' !== $mode && $name === $until ) {
					$close();
				} elseif ( 'html' !== $mode ) {
					$add( "\n" );
				}
				continue;
			}
			if ( 'html' === $mode || 'js' === $mode ) {
				continue;
			}
			$atts = shortcode_parse_atts( trim( $m[3] ) );
			$atts = is_array( $atts ) ? $atts : array();
			$get  = static function ( string $key ) use ( $atts ): string {
				return isset( $atts[ $key ] ) ? self::plain( $atts[ $key ] ) : '';
			};

			switch ( $name ) {
				case 'vc_column_text':
				case 'vc_raw_html':
				case 'vc_raw_js':
				case 'vc_cta':
					if ( '' !== $mode ) {
						// A block opened inside a block of text: its own text is read with the rest.
						break;
					}
					$mode  = 'vc_raw_html' === $name ? 'html' : ( 'vc_raw_js' === $name ? 'js' : 'text' );
					$until = $name;
					if ( 'vc_cta' === $name ) {
						// A call to action: its two titles, its text, then its button, in the order of the page.
						foreach ( array( 'h2', 'h4' ) as $tag ) {
							$out .= '' !== $get( $tag ) ? "\n<{$tag}>" . esc_html( $get( $tag ) ) . "</{$tag}>" : '';
						}
						$href  = isset( $atts['btn_link'] ) ? self::link( $atts['btn_link'] ) : '';
						$after = '' !== $href ? "\n<p><a href=\"" . $href . '">' . esc_html( $get( 'btn_title' ) ) . '</a></p>' : '';
					}
					break;
				case 'vc_custom_heading':
					$tag   = 1 === preg_match( '/tag:(h[1-6]|p|div)/', $get( 'font_container' ), $found ) ? $found[1] : 'h2';
					$tag   = in_array( $tag, array( 'p', 'div' ), true ) ? 'p' : $tag;
					$title = esc_html( $get( 'text' ) );
					$href  = isset( $atts['link'] ) ? self::link( $atts['link'] ) : '';
					$add( '' === $title ? '' : "\n<{$tag}>" . ( '' !== $href ? '<a href="' . $href . '">' . $title . '</a>' : $title ) . "</{$tag}>\n" );
					break;
				case 'vc_single_image':
					$src = 'external_link' === $get( 'source' ) ? esc_url( $get( 'custom_src' ), array( 'http', 'https' ) ) : '';
					$add( "\n" . ( '' !== $src ? '<img src="' . $src . '" alt="" />' : self::images( isset( $atts['image'] ) ? $atts['image'] : '' ) ) . "\n" );
					break;
				case 'vc_gallery':
				case 'vc_images_carousel':
				case 'vc_media_grid':
				case 'vc_masonry_media_grid':
					$add( "\n" . self::images( isset( $atts['images'] ) ? $atts['images'] : ( isset( $atts['include'] ) ? $atts['include'] : '' ) ) . "\n" );
					break;
				case 'vc_btn':
				case 'vc_button':
				case 'vc_button2':
					$title = esc_html( $get( 'title' ) );
					$href  = isset( $atts['link'] ) ? self::link( $atts['link'] ) : ( isset( $atts['href'] ) ? esc_url( $get( 'href' ), array( 'http', 'https', 'mailto', 'tel' ) ) : '' );
					$add( '' === $title && '' === $href ? '' : "\n<p>" . ( '' !== $href ? '<a href="' . $href . '">' . $title . '</a>' : $title ) . "</p>\n" );
					break;
				case 'vc_toggle':
				case 'vc_tta_section':
				case 'vc_text_separator':
				case 'vc_tab':
				case 'vc_accordion_tab':
					$add( '' === $get( 'title' ) ? "\n" : "\n<h4>" . esc_html( $get( 'title' ) ) . "</h4>\n" );
					break;
				default:
					// A code that only lays the page out.
					$add( "\n" );
			}
		}
		// A block that was never closed: what it held is still text of the page.
		if ( '' !== $mode ) {
			$close();
		}
		return $out;
	}
}
