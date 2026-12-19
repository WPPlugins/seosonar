<?php
/**
 * Table of contents: a block and a shortcode that list links to the
 * headings of the current page, and the id anchors that make the links work.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Toc;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Headings are read from the current post; nothing is stored,
 * and nothing is loaded on a page that has no table of contents.
 */
final class Toc {

	const STYLE = 'seosonar-toc';
	const BLOCK = 'seosonar/toc';
	const SHORT = 'seosonar_toc';

	// Heading levels listed, and given anchors. h1 is the page title; h5/h6 are too deep for a map.
	const FROM = 2;
	const TO   = 4;

	const CSS = '.seosonar-toc{margin:1.5em 0;padding:1em 1.2em;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc}.seosonar-toc__title{margin:0 0 .5em;font-weight:700}.seosonar-toc__list{margin:0;padding-left:1.2em}.seosonar-toc__item{margin:.15em 0}.seosonar-toc__item.is-l1{margin-left:1em}.seosonar-toc__item.is-l2{margin-left:2em}.seosonar-toc__item.is-l3{margin-left:3em}';

	/**
	 * Registers the style, the shortcode, the block and the anchor filter.
	 */
	public static function register(): void {
		wp_register_style( self::STYLE, false, array(), SEOSONAR_VERSION );
		wp_add_inline_style( self::STYLE, self::CSS );
		add_shortcode( self::SHORT, array( __CLASS__, 'shortcode' ) );
		// After the blocks are turned into HTML, give the listed headings their anchors.
		add_filter( 'the_content', array( __CLASS__, 'anchors' ), 11 );

		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script( 'seosonar-toc-block', SEOSONAR_URL . 'modules/toc/block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ), SEOSONAR_VERSION, true );
		wp_add_inline_script(
			'seosonar-toc-block',
			'window.seosonarToc = ' . wp_json_encode(
				array(
					'title'  => __( 'Table of contents', 'seosonar' ),
					'sample' => array( __( 'First heading', 'seosonar' ), __( 'A sub-heading', 'seosonar' ), __( 'Second heading', 'seosonar' ) ),
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			),
			'before'
		);
		register_block_type(
			self::BLOCK,
			array(
				'api_version'           => 3,
				'category'              => 'theme',
				'icon'                  => 'list-view',
				'title'                 => __( 'SEOsonar Table of Contents', 'seosonar' ),
				'description'           => __( 'A list of links to the headings on this page, built automatically.', 'seosonar' ),
				'keywords'              => array( 'toc', 'table of contents', 'headings' ),
				'supports'              => array(
					'html'       => false,
					'align'      => array( 'wide' ),
					'color'      => array( 'text' => true, 'background' => true, 'link' => true ),
					'typography' => array( 'fontSize' => true, 'lineHeight' => true ),
					'spacing'    => array( 'margin' => true, 'padding' => true ),
				),
				'attributes'            => array(
					'title'    => array( 'type' => 'string', 'default' => '' ),
					'numbered' => array( 'type' => 'boolean', 'default' => false ),
				),
				'editor_script_handles' => array( 'seosonar-toc-block' ),
				'style_handles'         => array( self::STYLE ),
				'render_callback'       => array( __CLASS__, 'block' ),
			)
		);
	}

	/**
	 * A clean heading for the box, or the given fallback.
	 *
	 * @param mixed  $raw      Title as given.
	 * @param string $fallback Default heading.
	 */
	private static function title( $raw, string $fallback ): string {
		$title = is_scalar( $raw ) ? \SEOsonar\Settings::clean_text( (string) $raw, 120 ) : '';
		return '' !== $title ? $title : $fallback;
	}

	/**
	 * A unique id for a heading, from its text, kept stable in document order.
	 *
	 * @param string $text Heading text.
	 * @param array  $used Ids already taken.
	 */
	private static function slug( string $text, array &$used ): string {
		$base = sanitize_title( $text );
		if ( '' === $base ) {
			$base = 'section';
		}
		$id = $base;
		$n  = 1;
		while ( isset( $used[ $id ] ) ) {
			++$n;
			$id = $base . '-' . $n;
		}
		$used[ $id ] = true;
		return $id;
	}

	/**
	 * Reads the headings of a piece of HTML and gives each an id. Returns the
	 * list of headings found and the HTML with the ids in place. Both the block
	 * and the anchor filter read the same headings in the same order, so the
	 * links and the anchors always match.
	 *
	 * @param string $html The content.
	 * @return array{items:array<int,array{level:int,text:string,id:string}>,html:string}
	 */
	public static function scan( string $html ): array {
		$used  = array();
		$items = array();
		$out   = preg_replace_callback(
			'#<h([2-6])\b([^>]*)>(.*?)</h\1>#is',
			static function ( $m ) use ( &$used, &$items ) {
				$level = (int) $m[1];
				if ( $level < self::FROM || $level > self::TO ) {
					return $m[0];
				}
				$text = trim( html_entity_decode( wp_strip_all_tags( $m[3] ), ENT_QUOTES ) );
				if ( '' === $text ) {
					return $m[0];
				}
				if ( preg_match( "/\\sid=([\"'])(.*?)\\1/i", $m[2], $idm ) && '' !== $idm[2] ) {
					$id            = $idm[2];
					$used[ $id ]   = true;
					$attrs         = $m[2];
				} else {
					$id    = self::slug( $text, $used );
					$attrs = $m[2] . ' id="' . esc_attr( $id ) . '"';
				}
				$items[] = array(
					'level' => $level,
					'text'  => $text,
					'id'    => $id,
				);
				return '<h' . $level . $attrs . '>' . $m[3] . '</h' . $level . '>';
			},
			$html
		);
		return array(
			'items' => $items,
			'html'  => (string) $out,
		);
	}

	/**
	 * The list itself. Empty when there are fewer than two headings: a table
	 * of contents of one line helps no one.
	 *
	 * @param array  $items    Headings.
	 * @param string $title    Heading of the box.
	 * @param bool   $numbered Numbered list or plain.
	 * @param string $wrapper  Attributes of the wrapping element (already safe).
	 */
	public static function render( array $items, string $title, bool $numbered, string $wrapper ): string {
		if ( count( $items ) < 2 ) {
			return '';
		}
		$tag  = $numbered ? 'ol' : 'ul';
		$base = (int) $items[0]['level'];
		$rows = '';
		foreach ( $items as $item ) {
			$depth = max( 0, min( 3, (int) $item['level'] - $base ) );
			$rows .= '<li class="seosonar-toc__item is-l' . esc_attr( (string) $depth ) . '"><a href="#' . esc_attr( $item['id'] ) . '">' . esc_html( $item['text'] ) . '</a></li>';
		}
		$head = '' !== $title ? '<p class="seosonar-toc__title">' . esc_html( $title ) . '</p>' : '';
		return '<nav ' . $wrapper . ' aria-label="' . esc_attr__( 'Table of contents', 'seosonar' ) . '">' . $head . '<' . $tag . ' class="seosonar-toc__list">' . $rows . '</' . $tag . '></nav>';
	}

	/**
	 * The raw content of the current post, where the headings are read from.
	 */
	private static function current(): string {
		$post = get_post();
		// Placed outside the text (a template, a sidebar), the list is not hidden by the password form WordPress puts
		// in place of the text. Nothing of a page is listed to someone who may not read it (1.3.6): not behind a
		// password that was not given, not when the page is not published and the person has no right to see it.
		if ( ! $post instanceof \WP_Post || post_password_required( $post ) ) {
			return '';
		}
		if ( 'publish' !== $post->post_status && ! current_user_can( 'read_post', (int) $post->ID ) ) {
			return '';
		}
		return \SEOsonar\Content::html( $post );
	}

	/**
	 * The block.
	 *
	 * @param mixed $attributes Block attributes.
	 */
	public static function block( $attributes = array() ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$items      = self::scan( self::current() )['items'];
		$wrapper    = function_exists( 'get_block_wrapper_attributes' ) ? get_block_wrapper_attributes( array( 'class' => self::STYLE ) ) : 'class="' . esc_attr( self::STYLE ) . '"';
		return self::render( $items, self::title( $attributes['title'] ?? '', __( 'Table of contents', 'seosonar' ) ), ! empty( $attributes['numbered'] ), $wrapper );
	}

	/**
	 * The shortcode.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public static function shortcode( $atts = array() ): string {
		$atts     = shortcode_atts( array( 'title' => '', 'numbered' => '' ), is_array( $atts ) ? $atts : array(), self::SHORT );
		$items    = self::scan( self::current() )['items'];
		$numbered = in_array( strtolower( (string) $atts['numbered'] ), array( '1', 'true', 'yes', 'on' ), true );
		return self::render( $items, self::title( (string) $atts['title'], __( 'Table of contents', 'seosonar' ) ), $numbered, 'class="' . esc_attr( self::STYLE ) . '"' );
	}

	/**
	 * Gives the listed headings their id anchors, but only on a single page
	 * that holds a table of contents.
	 *
	 * @param mixed $content The content.
	 * @return mixed
	 */
	public static function anchors( $content ) {
		if ( ! is_string( $content ) || is_admin() || ! is_singular() || ! is_main_query() || ! in_the_loop() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post ) {
			return $content;
		}
		$raw = \SEOsonar\Content::html( $post );
		if ( ! has_shortcode( $raw, self::SHORT ) && ( ! function_exists( 'has_block' ) || ! has_block( self::BLOCK, $post ) ) ) {
			return $content;
		}
		return self::scan( $content )['html'];
	}
}
