<?php
/**
 * Internal links: their section in the SEO box.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Linking;

use SEOsonar\Admin\Item_Panel;
use SEOsonar\Meta_Store;

defined( 'ABSPATH' ) || exit;

/**
 * "Internal links", folded like "Social preview": the links of the text,
 * the pages that link here, and the pages worth linking to, each with a
 * button that copies its address.
 */
final class Box {

	const ACTION = 'seosonar_link_suggestions';

	/**
	 * The keyphrases and the text of an item, as saved.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @return array{0:string[],1:string,2:string} Phrases, title, text.
	 */
	private static function saved( string $object_type, int $object_id ): array {
		$extra   = Meta_Store::get( $object_type, $object_id )['extra'];
		$phrases = array();
		foreach ( array_merge( array( 'keyphrase' ), Meta_Store::related_keys() ) as $key ) {
			if ( isset( $extra[ $key ] ) && is_string( $extra[ $key ] ) ) {
				$phrases[] = $extra[ $key ];
			}
		}
		if ( 'term' === $object_type ) {
			$term = get_term( $object_id );
			return array( $phrases, $term instanceof \WP_Term ? (string) $term->name : '', $term instanceof \WP_Term ? (string) $term->description : '' );
		}
		$post = get_post( $object_id );
		return array( $phrases, $post instanceof \WP_Post ? (string) $post->post_title : '', $post instanceof \WP_Post ? \SEOsonar\Content::html( $post ) : '' );
	}

	/**
	 * The line under the name of the section.
	 *
	 * @param array $found What Suggest::find() gave.
	 */
	private static function state( array $found ): string {
		$parts = array();
		/* translators: %s: number of suggestions. */
		$parts[] = sprintf( _n( '%s suggestion', '%s suggestions', count( $found['suggestions'] ), 'seosonar' ), number_format_i18n( count( $found['suggestions'] ) ) );
		/* translators: %s: number of links. */
		$parts[] = sprintf( _n( '%s link to the site in the text', '%s links to the site in the text', $found['links']['internal'], 'seosonar' ), number_format_i18n( $found['links']['internal'] ) );
		if ( null !== $found['incoming'] ) {
			/* translators: %s: number of pages. */
			$parts[] = sprintf( _n( '%s page links here', '%s pages link here', $found['incoming'], 'seosonar' ), number_format_i18n( $found['incoming'] ) );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * The body of the section: figures, then suggestions. Escaped markup.
	 *
	 * @param array $found What Suggest::find() gave.
	 */
	public static function body( array $found ): string {
		$html = '<div class="nxl-figures"><div><span class="nxl-number">' . esc_html( number_format_i18n( $found['links']['internal'] ) ) . '</span><span class="nxl-label">' . esc_html__( 'Links to the site in the text', 'seosonar' ) . '</span></div>';
		$html .= '<div><span class="nxl-number">' . esc_html( number_format_i18n( $found['links']['external'] ) ) . '</span><span class="nxl-label">' . esc_html__( 'Links to other sites', 'seosonar' ) . '</span></div>';
		if ( null === $found['incoming'] ) {
			$html .= '<div><span class="nxl-number">–</span><span class="nxl-label">' . esc_html__( 'Pages that link here: known after a scan of the links, under Tools, Broken links', 'seosonar' ) . '</span></div>';
		} else {
			$html .= '<div class="' . ( 0 === $found['incoming'] ? 'is-warn' : '' ) . '"><span class="nxl-number">' . esc_html( number_format_i18n( $found['incoming'] ) ) . '</span><span class="nxl-label">' . esc_html( 0 === $found['incoming'] ? __( 'Pages that link here: none, search engines find it hard', 'seosonar' ) : __( 'Pages that link here', 'seosonar' ) ) . '</span></div>';
		}
		$html .= '</div>';

		if ( empty( $found['phrases'] ) ) {
			return $html . '<p class="nxl-empty">' . esc_html__( 'Write a focus keyphrase, or a title, to get suggestions.', 'seosonar' ) . '</p>';
		}
		/* translators: %s: list of keyphrases. */
		$html .= '<p class="nxl-for">' . esc_html( $found['from_title'] ? __( 'Pages of the site that speak of the same thing as the title, best first:', 'seosonar' ) : sprintf( __( 'Pages of the site that speak of %s, best first:', 'seosonar' ), wp_sprintf_l( '%l', array_map( static function ( $phrase ) {
			return '“' . $phrase . '”';
		}, array_slice( $found['phrases'], 0, 3 ) ) ) ) ) . '</p>';
		if ( empty( $found['suggestions'] ) ) {
			return $html . '<p class="nxl-empty">' . esc_html__( 'No other page of the site speaks of it yet.', 'seosonar' ) . '</p>';
		}
		$html .= '<ul class="nxl-list">';
		foreach ( $found['suggestions'] as $item ) {
			$html .= '<li class="nxl-item' . ( $item['linked'] ? ' is-linked' : '' ) . '"><div class="nxl-main"><a class="nxl-title" href="' . esc_url( $item['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $item['title'] ) . '</a>';
			$html .= '<span class="nxl-meta">' . esc_html( trim( $item['label'] . ' · ' . $item['path'], ' ·' ) ) . '</span><span class="nxl-why">' . esc_html( $item['why'] ) . '</span></div>';
			$html .= $item['linked']
				? '<span class="nx-badge nx-badge-good">' . esc_html__( 'Already linked', 'seosonar' ) . '</span>'
				: '<button type="button" class="button button-small" data-nxl-copy="' . esc_attr( $item['url'] ) . '" data-nxl-done="' . esc_attr__( 'Copied', 'seosonar' ) . '">' . esc_html__( 'Copy the link', 'seosonar' ) . '</button>';
			$html .= '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Prints the section.
	 *
	 * @param mixed $object_type post or term.
	 * @param mixed $object_id   Object ID.
	 */
	public static function render( $object_type, $object_id ): void {
		if ( ! in_array( $object_type, array( 'post', 'term' ), true ) ) {
			return;
		}
		$object_id = (int) $object_id;
		list( $phrases, $title, $content ) = self::saved( (string) $object_type, $object_id );
		$found = Suggest::find( (string) $object_type, $object_id, $phrases, $title, $content );
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::ACTION,
			'type'   => $object_type,
			'id'     => $object_id,
			'failed' => __( 'The suggestions could not be updated.', 'seosonar' ),
		);
		echo '<details class="nxp-fold nxl-links" data-nxl="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		echo wp_kses( Item_Panel::fold_head( 'links', __( 'Internal links', 'seosonar' ), self::state( $found ) ), \SEOsonar\Kses::admin() );
		echo '<div class="nxp-fold-body"><p class="description">' . esc_html__( 'Links between your own pages help visitors go on, and help search engines find every page and know which matters most. Link to the pages below where the text speaks of them.', 'seosonar' ) . '</p>';
		echo '<div class="nxl-body" data-nxl-body aria-live="polite">' . wp_kses( self::body( $found ), \SEOsonar\Kses::admin() ) . '</div>';
		echo '<p class="nxl-refresh"><button type="button" class="button-link" data-nxl-refresh>' . esc_html__( 'Look again with what is typed now', 'seosonar' ) . '</button></p>';
		echo '</div></details>';
	}

	/**
	 * Answers the box with suggestions for what is typed now.
	 */
	public static function ajax(): void {
		check_ajax_referer( Item_Panel::NONCE_ACTION, 'nonce' );
		$object_type = isset( $_POST['object_type'] ) ? sanitize_key( wp_unslash( $_POST['object_type'] ) ) : '';
		$object_id   = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		if ( ! in_array( $object_type, array( 'post', 'term' ), true ) || $object_id < 1 ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'seosonar' ) ), 400 );
		}
		$allowed = ( 'post' === $object_type ? current_user_can( 'edit_post', $object_id ) : current_user_can( 'edit_term', $object_id ) ) && \SEOsonar\Roles::box();
		if ( ! $allowed ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		list( $phrases, $title, $content ) = self::saved( $object_type, $object_id );
		// What is typed on the screen, each field cleaned as it is read with the function of its type (1.11.8):
		// the keyphrases and the title are plain text, the body is HTML. Nothing of this is stored.
		$typed = array();
		$any   = false;
		foreach ( array_merge( array( 'keyphrase' ), Meta_Store::related_keys() ) as $key ) {
			if ( isset( $_POST['draft'][ $key ] ) && is_string( $_POST['draft'][ $key ] ) ) {
				$typed[] = wp_strip_all_tags( wp_unslash( $_POST['draft'][ $key ] ) );
				$any     = true;
			}
		}
		if ( $any ) {
			$phrases = $typed;
		}
		if ( isset( $_POST['draft']['title'] ) && is_string( $_POST['draft']['title'] ) ) {
			$title = wp_strip_all_tags( wp_unslash( $_POST['draft']['title'] ) );
		}
		if ( isset( $_POST['draft']['content'] ) && is_string( $_POST['draft']['content'] ) ) {
			$content = substr( wp_kses_post( wp_unslash( $_POST['draft']['content'] ) ), 0, 400000 );
		}
		$found = Suggest::find( $object_type, $object_id, $phrases, $title, $content );
		wp_send_json_success(
			array(
				'html'  => self::body( $found ),
				'state' => self::state( $found ),
			)
		);
	}
}
