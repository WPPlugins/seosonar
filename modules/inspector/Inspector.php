<?php
/**
 * The front SEO inspector: reads what the page holds and shows it in a
 * small panel, for a signed-in person who may edit the page.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Inspector;

use SEOsonar\Builder;
use SEOsonar\Context;
use SEOsonar\Head;
use SEOsonar\Panel;
use SEOsonar\Roles;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Prints nothing for a visitor who is not signed in, and
 * nothing at all until the setting is switched on.
 */
final class Inspector {

	/**
	 * Hooks the panel in the foot of the page, when it should be shown.
	 */
	public static function maybe_hook(): void {
		if ( ! self::should_show() ) {
			return;
		}
		add_action( 'wp_footer', array( __CLASS__, 'render' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Whether the panel is shown on this request: the setting is on, the
	 * page is a plain view (not a feed, not an embed, not the admin), the
	 * person is signed in, and they may edit this very page.
	 */
	public static function should_show(): bool {
		if ( is_admin() || is_feed() || is_embed() || is_preview() || ! Settings::get( 'inspector_enabled' ) ) {
			return false;
		}
		if ( ! is_user_logged_in() || ! Roles::box() ) {
			return false;
		}
		return self::may_edit( Head::context() );
	}

	/**
	 * Whether the signed-in person may edit the object the page is about.
	 * A page that is not a single post or term (the home listing, an
	 * archive, a search) is shown to anyone who may use the SEO box.
	 *
	 * @param Context $context The page.
	 */
	private static function may_edit( Context $context ): bool {
		if ( 'post' === $context->object_type && $context->object_id > 0 ) {
			return current_user_can( 'edit_post', $context->object_id );
		}
		if ( 'term' === $context->object_type && $context->object_id > 0 ) {
			$term = get_term( $context->object_id );
			if ( ! $term instanceof \WP_Term ) {
				return false;
			}
			$taxonomy = get_taxonomy( $term->taxonomy );
			return $taxonomy ? current_user_can( $taxonomy->cap->edit_terms ) : false;
		}
		return true;
	}

	/**
	 * Loads the panel's small style and script.
	 */
	public static function assets(): void {
		wp_enqueue_style( 'seosonar-inspector', SEOSONAR_URL . 'modules/inspector/inspector.css', array(), SEOSONAR_VERSION );
		wp_enqueue_script( 'seosonar-inspector', SEOSONAR_URL . 'modules/inspector/inspector.js', array(), SEOSONAR_VERSION, true );
	}

	/**
	 * The @type of every structured-data node the page carries, read
	 * from what the builder made, without printing the data again.
	 *
	 * @param array $jsonld The JSON-LD nodes.
	 * @return string[]
	 */
	private static function schema_types( array $jsonld ): array {
		$types = array();
		foreach ( $jsonld as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$type = isset( $node['@type'] ) ? $node['@type'] : '';
			foreach ( is_array( $type ) ? $type : array( $type ) as $one ) {
				if ( is_string( $one ) && '' !== $one && ! in_array( $one, $types, true ) ) {
					$types[] = $one;
				}
			}
			if ( ! empty( $node['@graph'] ) && is_array( $node['@graph'] ) ) {
				foreach ( self::schema_types( $node['@graph'] ) as $inner ) {
					if ( ! in_array( $inner, $types, true ) ) {
						$types[] = $inner;
					}
				}
			}
		}
		return $types;
	}

	/**
	 * The index rule of the page, in a word: whether search engines may
	 * index it and follow its links.
	 *
	 * @param array $meta The meta tags the builder made.
	 * @return array{index:bool,follow:bool,robots:string}
	 */
	private static function robots( array $meta ): array {
		$robots = '';
		foreach ( $meta as $tag ) {
			if ( is_array( $tag ) && isset( $tag['name'], $tag['content'] ) && 'robots' === $tag['name'] ) {
				$robots = (string) $tag['content'];
				break;
			}
		}
		$parts = array_map( 'trim', explode( ',', strtolower( $robots ) ) );
		return array(
			'index'  => ! in_array( 'noindex', $parts, true ),
			'follow' => ! in_array( 'nofollow', $parts, true ),
			'robots' => $robots,
		);
	}

	/**
	 * Prints the panel.
	 */
	public static function render(): void {
		$context    = Head::context();
		$containers = Builder::build( $context );
		$title      = '';
		$description = '';
		$canonical  = '';
		foreach ( $containers['meta'] as $tag ) {
			if ( is_array( $tag ) && isset( $tag['name'], $tag['content'] ) && 'description' === $tag['name'] && '' === $description ) {
				$description = (string) $tag['content'];
			}
		}
		$title = wp_get_document_title();
		foreach ( $containers['links'] as $tag ) {
			if ( is_array( $tag ) && isset( $tag['rel'], $tag['href'] ) && 'canonical' === $tag['rel'] && '' === $canonical ) {
				$canonical = (string) $tag['href'];
			}
		}
		$robots = self::robots( $containers['meta'] );
		$types  = self::schema_types( $containers['jsonld'] );

		$score = null;
		$edit  = '';
		if ( in_array( $context->object_type, array( 'post', 'term' ), true ) && $context->object_id > 0 ) {
			$snapshot = Panel::snapshot( $context->object_type, $context->object_id );
			if ( is_array( $snapshot ) && isset( $snapshot['score'] ) ) {
				$score = (int) $snapshot['score'];
			}
			$edit = 'post' === $context->object_type
				? (string) get_edit_post_link( $context->object_id, 'raw' )
				: (string) get_edit_term_link( $context->object_id );
		}

		$band = null === $score ? '' : ( $score >= 70 ? 'good' : ( $score >= 40 ? 'ok' : 'bad' ) );

		echo '<div id="seosonar-inspector" class="seosonar-inspector" data-nxi hidden>';
		echo '<div class="seosonar-inspector-head"><span class="seosonar-inspector-logo" aria-hidden="true"></span><strong>' . esc_html__( 'SEOsonar', 'seosonar' ) . '</strong>';
		if ( null !== $score ) {
			echo '<span class="seosonar-inspector-score is-' . esc_attr( $band ) . '">' . esc_html( number_format_i18n( $score ) ) . '<small>/100</small></span>';
		}
		echo '<button type="button" class="seosonar-inspector-close" data-nxi-close aria-label="' . esc_attr__( 'Close', 'seosonar' ) . '">&times;</button></div>';

		echo '<dl class="seosonar-inspector-list">';
		self::row( __( 'SEO title', 'seosonar' ), $title );
		self::row( __( 'Meta description', 'seosonar' ), '' !== $description ? $description : null );
		echo '<div><dt>' . esc_html__( 'Search engines', 'seosonar' ) . '</dt><dd>';
		echo '<span class="seosonar-inspector-flag is-' . ( $robots['index'] ? 'good' : 'bad' ) . '">' . esc_html( $robots['index'] ? __( 'Index', 'seosonar' ) : __( 'Noindex', 'seosonar' ) ) . '</span> ';
		echo '<span class="seosonar-inspector-flag is-' . ( $robots['follow'] ? 'good' : 'bad' ) . '">' . esc_html( $robots['follow'] ? __( 'Follow', 'seosonar' ) : __( 'Nofollow', 'seosonar' ) ) . '</span>';
		echo '</dd></div>';
		self::row( __( 'Canonical', 'seosonar' ), '' !== $canonical ? $canonical : null );
		echo '<div><dt>' . esc_html__( 'Structured data', 'seosonar' ) . '</dt><dd>';
		echo empty( $types ) ? '<span class="seosonar-inspector-none">' . esc_html__( 'None', 'seosonar' ) . '</span>' : esc_html( implode( ', ', $types ) );
		echo '</dd></div>';
		echo '</dl>';

		if ( '' !== $edit ) {
			echo '<p class="seosonar-inspector-actions"><a class="seosonar-inspector-edit" href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit the SEO of this page', 'seosonar' ) . '</a></p>';
		}
		echo '</div>';

		echo '<button type="button" id="seosonar-inspector-open" class="seosonar-inspector-open" data-nxi-open aria-controls="seosonar-inspector">';
		echo '<span class="seosonar-inspector-logo" aria-hidden="true"></span>' . esc_html__( 'SEO', 'seosonar' );
		if ( null !== $score ) {
			echo '<span class="seosonar-inspector-dot is-' . esc_attr( $band ) . '"></span>';
		}
		echo '</button>';
	}

	/**
	 * One row of the list: a label and a value, or "not set" in grey.
	 *
	 * @param string      $label The label.
	 * @param string|null $value The value, or null for "not set".
	 */
	private static function row( string $label, ?string $value ): void {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>';
		if ( null === $value || '' === trim( $value ) ) {
			echo '<span class="seosonar-inspector-none">' . esc_html__( 'Not set', 'seosonar' ) . '</span>';
		} else {
			echo '<span class="seosonar-inspector-value">' . esc_html( $value ) . '</span>';
			echo ' <span class="seosonar-inspector-count">' . esc_html( number_format_i18n( mb_strlen( $value ) ) ) . '</span>';
		}
		echo '</dd></div>';
	}
}
