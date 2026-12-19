<?php
/**
 * Image SEO: the alternative text and the title of images.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Images;

use SEOsonar\Settings;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the text of an image from a format, adds it to the images of
 * the pages that lack one, and cleans the name of an image when it is
 * uploaded.
 *
 * Nothing is changed in the media library by the pages: an image with
 * its own alternative text keeps it, and the text added on a page is
 * worked out when the page is served.
 */
final class Alt {

	const ID = 'images';

	/**
	 * Settings of the module.
	 *
	 * @return array{alt:bool,alt_format:string,title:bool,title_format:string,upload_alt:bool,upload_title:bool}
	 */
	public static function settings(): array {
		$stored = Settings::module(
			self::ID,
			array(
				'alt'          => true,
				'alt_format'   => '%image_title%',
				'title'        => false,
				'title_format' => '%image_title%',
				'upload_alt'   => false,
				'upload_title' => true,
			)
		);
		return array(
			'alt'          => (bool) $stored['alt'],
			'alt_format'   => self::clean_format( $stored['alt_format'], '%image_title%' ),
			'title'        => (bool) $stored['title'],
			'title_format' => self::clean_format( $stored['title_format'], '%image_title%' ),
			'upload_alt'   => (bool) $stored['upload_alt'],
			'upload_title' => (bool) $stored['upload_title'],
		);
	}

	/**
	 * The variables a format may use.
	 *
	 * @return array<string,string> Variable => what it says.
	 */
	public static function variables(): array {
		return array(
			'%image_title%' => __( 'the title of the image in the media library', 'seosonar' ),
			'%filename%'    => __( 'the name of the file, made readable', 'seosonar' ),
			'%title%'       => __( 'the title of the page or product it is on', 'seosonar' ),
			'%sitename%'    => __( 'the name of the site', 'seosonar' ),
		);
	}

	/**
	 * A format as stored: plain text, 120 characters at most.
	 *
	 * @param mixed  $raw      Format.
	 * @param string $fallback Used when nothing is left.
	 */
	public static function clean_format( $raw, string $fallback ): string {
		$format = Settings::clean_text( is_scalar( $raw ) ? (string) $raw : '', 120 );
		return '' !== $format ? $format : $fallback;
	}

	/**
	 * The name of a file as words: "disjoncteur-schneider-16a-300x300.jpg"
	 * gives "Disjoncteur schneider 16a". A name made only of a camera
	 * code or numbers says nothing and gives nothing.
	 *
	 * @param string $file Name or address of the file.
	 */
	public static function readable( string $file ): string {
		$name = (string) wp_basename( (string) strtok( $file, '?#' ) );
		$name = (string) preg_replace( '/\.[a-z0-9]{2,5}$/i', '', rawurldecode( $name ) );
		// What WordPress adds to a name: its sizes, its copies.
		$name = (string) preg_replace( '/(-\d{1,5}x\d{1,5}|-scaled|-rotated|-e\d{10,})+$/i', '', $name );
		$name = trim( (string) preg_replace( '/[\s_\-.+~<>"\'`]+/', ' ', $name ) );
		if ( '' === $name || 1 === preg_match( '/^(img|dsc|dscn|dcim|pxl|photo|image|screenshot|capture|whatsapp image)?[\s\d]*$/i', $name ) || 1 === preg_match( '/^[a-f0-9]{16,}$/i', str_replace( ' ', '', $name ) ) ) {
			return '';
		}
		$name = Settings::clean_text( $name, 120 );
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 ) : ucfirst( $name );
	}

	/**
	 * The title of an image, unless it is only its file name as uploaded.
	 *
	 * @param int $attachment_id Image.
	 */
	public static function image_title( int $attachment_id ): string {
		$post = $attachment_id > 0 ? get_post( $attachment_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$title = Settings::clean_text( Tokens::plain( (string) $post->post_title ), 120 );
		$file  = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$raw   = (string) preg_replace( '/\.[a-z0-9]{2,5}$/i', '', wp_basename( $file ) );
		// The title WordPress gives an image is its file name: made readable, it says the same.
		if ( '' === $title || $title === $raw || ( '' !== $raw && str_replace( array( '-', '_' ), ' ', $raw ) === $title ) ) {
			return self::readable( $file );
		}
		return $title;
	}

	/**
	 * A format with its variables replaced.
	 *
	 * @param string $format        Format.
	 * @param int    $attachment_id Image, 0 when not from the library.
	 * @param string $file          Address of the file.
	 * @param int    $page_id       Page or product it is on, 0 when not known.
	 * @return string Empty when nothing useful is left.
	 */
	public static function fill( string $format, int $attachment_id, string $file, int $page_id ): string {
		$values = array(
			'%image_title%' => $attachment_id > 0 ? self::image_title( $attachment_id ) : self::readable( $file ),
			'%filename%'    => self::readable( '' !== $file ? $file : (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) ),
			'%title%'       => $page_id > 0 ? Settings::clean_text( Tokens::plain( get_the_title( $page_id ) ), 120 ) : '',
			'%sitename%'    => Settings::site_name(),
		);
		// Only the name of the site left says nothing about the image: no text then.
		$saying = array_intersect_key( $values, array_flip( array( '%image_title%', '%filename%', '%title%' ) ) );
		$used   = array_filter(
			array_keys( $saying ),
			static function ( $variable ) use ( $format ) {
				return false !== strpos( $format, $variable );
			}
		);
		if ( ! empty( $used ) && '' === implode( '', array_intersect_key( $saying, array_flip( $used ) ) ) ) {
			return '';
		}
		$text = strtr( $format, $values );
		// A variable with nothing behind it leaves no stray separator.
		$text = trim( (string) preg_replace( array( '/\s+/u', '/^[\s\-|–—:,·]+|[\s\-|–—:,·]+$/u' ), array( ' ', '' ), $text ) );
		if ( '' === trim( (string) preg_replace( '/[\s\-|–—:,·]+/u', '', $text ) ) ) {
			return '';
		}
		return Settings::clean_text( $text, 125 );
	}

	/**
	 * The page an image is shown on, when one is being served.
	 */
	private static function page_id(): int {
		$id = get_the_ID();
		return is_int( $id ) && $id > 0 ? $id : (int) get_queried_object_id();
	}

	/**
	 * Images in the text of a page: adds what is missing.
	 *
	 * @param mixed $tag           The image tag.
	 * @param mixed $context       Where it is.
	 * @param mixed $attachment_id Image of the library, or 0.
	 * @return mixed
	 */
	public static function content_tag( $tag, $context = '', $attachment_id = 0 ) {
		if ( ! is_string( $tag ) || '' === $tag || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $tag;
		}
		$settings = self::settings();
		if ( ! $settings['alt'] && ! $settings['title'] ) {
			return $tag;
		}
		$html = new \WP_HTML_Tag_Processor( $tag );
		if ( ! $html->next_tag( 'img' ) ) {
			return $tag;
		}
		$file  = (string) ( $html->get_attribute( 'data-src' ) ?? $html->get_attribute( 'src' ) ?? '' );
		$id    = (int) $attachment_id;
		$page  = self::page_id();
		$dirty = false;
		if ( $settings['alt'] ) {
			$alt = $html->get_attribute( 'alt' );
			if ( null === $alt || ( is_string( $alt ) && '' === trim( $alt ) ) ) {
				$text = self::fill( $settings['alt_format'], $id, $file, $page );
				if ( '' !== $text ) {
					$html->set_attribute( 'alt', $text );
					$dirty = true;
				}
			}
		}
		if ( $settings['title'] ) {
			$title = $html->get_attribute( 'title' );
			if ( null === $title || ( is_string( $title ) && '' === trim( $title ) ) ) {
				$text = self::fill( $settings['title_format'], $id, $file, $page );
				if ( '' !== $text ) {
					$html->set_attribute( 'title', $text );
					$dirty = true;
				}
			}
		}
		return $dirty ? $html->get_updated_html() : $tag;
	}

	/**
	 * Images WordPress prints itself (the main image of a page, the
	 * pictures of a product): adds what is missing.
	 *
	 * @param mixed $attr       Attributes.
	 * @param mixed $attachment Image.
	 * @return mixed
	 */
	public static function image_attributes( $attr, $attachment = null ) {
		if ( ! is_array( $attr ) || ! $attachment instanceof \WP_Post || is_admin() ) {
			return $attr;
		}
		$settings = self::settings();
		$file     = isset( $attr['src'] ) && is_string( $attr['src'] ) ? $attr['src'] : '';
		if ( $settings['alt'] && ( ! isset( $attr['alt'] ) || '' === trim( (string) $attr['alt'] ) ) ) {
			$text = self::fill( $settings['alt_format'], (int) $attachment->ID, $file, self::page_id() );
			if ( '' !== $text ) {
				$attr['alt'] = $text;
			}
		}
		if ( $settings['title'] && ( ! isset( $attr['title'] ) || '' === trim( (string) $attr['title'] ) ) ) {
			$text = self::fill( $settings['title_format'], (int) $attachment->ID, $file, self::page_id() );
			if ( '' !== $text ) {
				$attr['title'] = $text;
			}
		}
		return $attr;
	}

	/**
	 * An image just uploaded: a readable title, and its alternative text
	 * when the owner asked for it.
	 *
	 * @param mixed $attachment_id Image.
	 */
	public static function uploaded( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id < 1 || ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}
		$settings = self::settings();
		$post     = get_post( $attachment_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( $settings['upload_title'] ) {
			$readable = self::readable( $file );
			$raw      = (string) preg_replace( '/\.[a-z0-9]{2,5}$/i', '', wp_basename( $file ) );
			// Only the title WordPress made from the file name is changed: one typed by a person stays.
			if ( '' !== $readable && in_array( (string) $post->post_title, array( $raw, str_replace( array( '-', '_' ), ' ', $raw ), '' ), true ) && $readable !== $post->post_title ) {
				wp_update_post(
					array(
						'ID'         => $attachment_id,
						'post_title' => $readable,
					)
				);
			}
		}
		if ( $settings['upload_alt'] && '' === trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) ) {
			$text = self::fill( $settings['alt_format'], $attachment_id, $file, (int) $post->post_parent );
			if ( '' !== $text ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', $text );
			}
		}
	}
}
