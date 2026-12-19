<?php
/**
 * Breadcrumbs: where the trail is shown.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Breadcrumbs;

use SEOsonar\Content;
use SEOsonar\Context;
use SEOsonar\Head;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The visible trail (a block, a shortcode, a function for themes,
 * WooCommerce's own breadcrumb), its data for search engines, and the
 * list a separate front asks for.
 */
final class Output {

	const STYLE     = 'seosonar-breadcrumbs';
	const BLOCK     = 'seosonar/breadcrumbs';
	const SHORTCODE = 'seosonar_breadcrumbs';

	/**
	 * The few rules that lay the trail on one line. The look (font,
	 * colours, size) is left to the theme.
	 */
	const CSS = '.seosonar-breadcrumbs__list{list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;align-items:baseline;gap:.25em .4em}.seosonar-breadcrumbs__item{display:inline-flex;align-items:baseline;gap:.4em;margin:0;padding:0}.seosonar-breadcrumbs__sep{opacity:.6}';

	/**
	 * Whether the rules were printed by hand on this page.
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * The kinds of page whose trail is told to search engines: real,
	 * lasting pages. A search or a missing page is not one.
	 */
	const SCHEMA_KINDS = array( 'singular', 'posts_page', 'term', 'archive', 'author', 'date' );

	/**
	 * Registers the stylesheet, the shortcode and the block.
	 */
	public static function register(): void {
		wp_register_style( self::STYLE, false, array(), SEOSONAR_VERSION );
		wp_add_inline_style( self::STYLE, self::CSS );
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );

		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script( 'seosonar-breadcrumbs-block', SEOSONAR_URL . 'modules/breadcrumbs/block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor' ), SEOSONAR_VERSION, true );
		$sample = array(
			'home'      => Trail::home_name(),
			'separator' => Trail::separator(),
			'words'     => array( __( 'Category', 'seosonar' ), __( 'Page title', 'seosonar' ) ),
			'label'     => __( 'Breadcrumb', 'seosonar' ),
		);
		wp_add_inline_script( 'seosonar-breadcrumbs-block', 'window.seosonarBreadcrumbs = ' . wp_json_encode( $sample, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		register_block_type(
			self::BLOCK,
			array(
				'api_version'           => 3,
				'title'                 => __( 'SEOsonar Breadcrumbs', 'seosonar' ),
				'description'           => __( 'The way from the home page to this page.', 'seosonar' ),
				'category'              => 'theme',
				'icon'                  => 'arrow-right-alt2',
				'keywords'              => array( 'breadcrumb', 'seo', 'navigation' ),
				'supports'              => array(
					'html'       => false,
					'align'      => array( 'wide', 'full' ),
					'color'      => array(
						'text'       => true,
						'background' => true,
						'link'       => true,
					),
					'typography' => array(
						'fontSize'   => true,
						'lineHeight' => true,
					),
					'spacing'    => array(
						'margin'  => true,
						'padding' => true,
					),
				),
				'editor_script_handles' => array( 'seosonar-breadcrumbs-block' ),
				'style_handles'         => array( self::STYLE ),
				'render_callback'       => array( __CLASS__, 'block' ),
			)
		);
	}

	/**
	 * The trail of the page being shown.
	 *
	 * @return array<int,array{name:string,url:string}>
	 */
	public static function current(): array {
		return Trail::build( Head::context() );
	}

	/**
	 * The trail as HTML: a navigation landmark holding an ordered list,
	 * the page itself last and not a link.
	 *
	 * @param array  $trail Items.
	 * @param string $attrs Attributes of the wrapper, already escaped (a block gives its own).
	 */
	public static function html( array $trail, string $attrs = '' ): string {
		$settings = Trail::settings();
		$trail    = Trail::clean( $trail );
		// Without the page itself, the trail is the way to it.
		if ( ! $settings['current'] && count( $trail ) > 1 ) {
			array_pop( $trail );
			$last = -1;
		} else {
			$last = count( $trail ) - 1;
		}
		// The home page alone is not a trail.
		if ( count( $trail ) < ( $settings['current'] ? 2 : 1 ) ) {
			return '';
		}
		$separator = '<span class="seosonar-breadcrumbs__sep" aria-hidden="true">' . esc_html( Trail::separator() ) . '</span>';
		$items     = '';
		foreach ( $trail as $index => $item ) {
			$name = esc_html( $item['name'] );
			if ( $index === $last ) {
				$inner = '<span aria-current="page">' . $name . '</span>';
			} elseif ( '' !== $item['url'] ) {
				$inner = '<a href="' . esc_url( $item['url'] ) . '">' . $name . '</a>';
			} else {
				$inner = '<span>' . $name . '</span>';
			}
			$items .= '<li class="seosonar-breadcrumbs__item">' . ( $index > 0 ? $separator : '' ) . $inner . '</li>';
		}
		if ( '' === $attrs ) {
			$attrs = 'class="seosonar-breadcrumbs"';
		}
		return '<nav ' . $attrs . ' aria-label="' . esc_attr__( 'Breadcrumb', 'seosonar' ) . '"><ol class="seosonar-breadcrumbs__list">' . $items . '</ol></nav>';
	}

	/**
	 * The rules of the trail, for a trail shown outside a block: asked
	 * for in the head of the page when it is not sent yet, else written
	 * once right before the trail, so that it never shows as a bare list.
	 */
	private static function style(): string {
		if ( self::$printed || wp_style_is( self::STYLE, 'done' ) ) {
			return '';
		}
		if ( ! did_action( 'wp_head' ) && ! doing_action( 'wp_head' ) ) {
			wp_enqueue_style( self::STYLE );
			return '';
		}
		self::$printed = true;
		// Printed by WordPress itself since 1.4.1 (the tag was written here, in the code): the registered style is
		// asked for and printed at once, right before the trail, so that it never shows as a bare list.
		wp_enqueue_style( self::STYLE );
		ob_start();
		wp_print_styles( array( self::STYLE ) );
		return (string) ob_get_clean();
	}

	/**
	 * Prints the trail of the page being shown, for the function a theme calls (1.11.6).
	 *
	 * The two parts are printed apart, each by what is made for it: the few rules of style by WordPress itself
	 * (the registered style sheet, printed by wp_print_styles() when the head is already sent), the trail through
	 * wp_kses() with the short list of the tags a trail is made of.
	 */
	public static function output(): void {
		$html = self::html( self::current() );
		if ( '' === $html ) {
			return;
		}
		if ( ! self::$printed && ! wp_style_is( self::STYLE, 'done' ) ) {
			wp_enqueue_style( self::STYLE );
			if ( did_action( 'wp_head' ) || doing_action( 'wp_head' ) ) {
				self::$printed = true;
				wp_print_styles( array( self::STYLE ) );
			}
		}
		echo wp_kses( $html, \SEOsonar\Kses::trail() );
	}

	/**
	 * The trail of the page being shown, ready to print.
	 */
	public static function render(): string {
		$html = self::html( self::current() );
		return '' === $html ? '' : self::style() . $html;
	}

	/**
	 * The shortcode [seosonar_breadcrumbs].
	 *
	 * @return string
	 */
	public static function shortcode() {
		return is_feed() ? '' : self::render();
	}

	/**
	 * The block. WordPress loads its rules where the block is used.
	 *
	 * @return string
	 */
	public static function block() {
		if ( is_feed() ) {
			return '';
		}
		$attrs = function_exists( 'get_block_wrapper_attributes' ) ? (string) get_block_wrapper_attributes( array( 'class' => 'seosonar-breadcrumbs' ) ) : '';
		return self::html( self::current(), $attrs );
	}

	/**
	 * Asks for the rules in the head when the text of the page holds the
	 * shortcode, so they are there before the trail.
	 */
	public static function early_style(): void {
		$post = is_singular() ? get_queried_object() : null;
		// Read as a visitor's page is: a shortcode typed in a text block of a page builder is found too.
		if ( $post instanceof \WP_Post && false !== strpos( Content::html( $post ), '[' . self::SHORTCODE ) ) {
			wp_enqueue_style( self::STYLE );
		}
	}

	/**
	 * Tells search engines the trail (BreadcrumbList), on the pages
	 * whose trail is worked out here.
	 *
	 * @param mixed $containers Containers.
	 * @param mixed $context    Page.
	 * @return mixed
	 */
	public static function containers( $containers, $context ) {
		if ( ! is_array( $containers ) || ! $context instanceof Context || ! Trail::settings()['schema'] || ! in_array( $context->kind, self::SCHEMA_KINDS, true ) ) {
			return $containers;
		}
		// A module that gives the trail of its pages writes their data too, under its own switch.
		if ( ! Trail::own( $context ) ) {
			return $containers;
		}
		foreach ( isset( $containers['jsonld'] ) && is_array( $containers['jsonld'] ) ? $containers['jsonld'] : array() as $node ) {
			if ( is_array( $node ) && isset( $node['@type'] ) && 'BreadcrumbList' === $node['@type'] ) {
				return $containers;
			}
		}

		$items    = array();
		$position = 0;
		foreach ( Trail::build( $context ) as $item ) {
			if ( '' === $item['url'] ) {
				continue;
			}
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => ++$position,
				'name'     => $item['name'],
				'item'     => $item['url'],
			);
		}
		// A trail of one item says nothing.
		if ( count( $items ) < 2 ) {
			return $containers;
		}
		if ( ! isset( $containers['jsonld'] ) || ! is_array( $containers['jsonld'] ) ) {
			$containers['jsonld'] = array();
		}
		$containers['jsonld'][] = array(
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $items,
		);
		return $containers;
	}

	/**
	 * WooCommerce's own breadcrumb, with this trail in it: the same way
	 * as the one told to search engines, in the look the theme gave it.
	 *
	 * @param mixed $crumbs WooCommerce's list of [ name, address ].
	 * @return mixed
	 */
	public static function woocommerce( $crumbs ) {
		if ( ! is_array( $crumbs ) || ! Trail::settings()['woocommerce'] ) {
			return $crumbs;
		}
		$trail = self::current();
		if ( count( $trail ) < 2 ) {
			return $crumbs;
		}
		$out = array();
		foreach ( $trail as $item ) {
			$out[] = array( $item['name'], $item['url'] );
		}
		return $out;
	}

	/**
	 * The trail in the answer a separate front gets for a page.
	 *
	 * @param mixed $trail   Trail so far.
	 * @param mixed $context Page.
	 * @return mixed
	 */
	public static function for_front( $trail, $context ) {
		return $context instanceof Context ? Trail::build( $context ) : $trail;
	}

	/**
	 * Every post and every term can stand in a trail: each can have a
	 * shorter name for it.
	 *
	 * @param mixed $supported Answer so far.
	 * @param mixed $context   The item.
	 * @return mixed
	 */
	public static function title_supported( $supported, $context ) {
		return $context instanceof Context && ( $context->object instanceof \WP_Post || $context->object instanceof \WP_Term ) ? true : $supported;
	}
}
