<?php
/**
 * The workshop of a key page (1.0.15): three steps to make the other pages
 * of the site lead to it. Only reads; every change is made in the editor of
 * the page it concerns.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Structure;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * The screen of the workshop.
 */
final class Workshop {

	/**
	 * Prints the workshop of a page.
	 *
	 * @param int    $id  Post ID.
	 * @param string $ago How long ago the page was changed, in words.
	 * @return bool False when the page is not a published key page: the plain screen is shown.
	 */
	public static function render( int $id, string $ago = '' ): bool {
		$shop = Finder::workshop( $id );
		if ( null === $shop ) {
			return false;
		}
		$edit = static function ( int $post_id ): string {
			return current_user_can( 'edit_post', $post_id ) ? (string) get_edit_post_link( $post_id, 'raw' ) : '';
		};
		$none   = __( '(no title)', 'seosonar' );
		$name   = '' !== $shop['title'] ? $shop['title'] : $none;
		$linked = max( count( $shop['linking'] ), (int) $shop['incoming'] );
		$enough = $linked >= Finder::ENOUGH_LINKS;

		echo '<p class="nx-workshop-back"><a href="' . esc_url( Settings_Page::url( Admin::SLUG ) ) . '">&larr; ' . esc_html__( 'All the key pages', 'seosonar' ) . '</a></p>';
		echo '<div class="nx-workshop" data-nx-workshop="' . esc_attr( (string) $shop['id'] ) . '">';

		/* translators: %s: title of a page. */
		Settings_Page::card_open( sprintf( __( 'Workshop: %s', 'seosonar' ), $name ), __( 'Three steps to make the other pages of your site lead to this one. A key page that many of your own pages link to is the one search engines show first.', 'seosonar' ), 'key-pages' );
		echo '<ol class="nx-workshop-steps">';

		// Step 1: the page itself.
		echo '<li class="nx-workshop-step' . ( $shop['stale'] || $shop['from_title'] ? '' : ' is-done' ) . '" data-nx-step="page"><h3>' . esc_html__( 'Check the key page itself', 'seosonar' ) . '</h3><p>';
		if ( $shop['from_title'] ) {
			/* translators: %s: title of a page. */
			echo esc_html( sprintf( __( 'It has no focus keyphrase yet, so its title is looked for: "%s". Give it a keyphrase in its SEO box: the search below then follows the words people really type.', 'seosonar' ), $shop['phrase'] ) );
		} else {
			/* translators: %s: a keyphrase. */
			echo esc_html( sprintf( __( 'Its focus keyphrase: "%s". These are the words looked for in your other pages.', 'seosonar' ), $shop['phrase'] ) );
		}
		echo '</p><p><span class="nx-badge ' . ( $shop['stale'] ? 'nx-badge-warn' : 'nx-badge-good' ) . '">' . esc_html( $shop['stale'] ? __( 'To update', 'seosonar' ) : __( 'Up to date', 'seosonar' ) ) . '</span> ' . esc_html( $ago ) . '</p><p class="nx-workshop-actions">';
		if ( '' !== $edit( $shop['id'] ) ) {
			echo '<a class="button button-secondary" href="' . esc_url( $edit( $shop['id'] ) ) . '">' . esc_html__( 'Edit the key page', 'seosonar' ) . '</a> ';
		}
		echo '<a href="' . esc_url( $shop['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View it', 'seosonar' ) . '</a></p></li>';

		// Step 2: the pages that speak of it without leading to it.
		echo '<li class="nx-workshop-step' . ( empty( $shop['missing'] ) ? ' is-done' : '' ) . '" data-nx-step="missing"><h3>' . esc_html__( 'Add a link from the pages that speak of it', 'seosonar' ) . '</h3>';
		if ( empty( $shop['missing'] ) ) {
			/* translators: %s: words looked for. */
			echo '<p>' . esc_html( sprintf( __( 'No published page holds "%s" without linking to this page. When you write about this subject elsewhere, link to it from there.', 'seosonar' ), $shop['phrase'] ) ) . '</p>';
		} else {
			/* translators: %s: words looked for. */
			echo '<p>' . esc_html( sprintf( __( 'These pages hold "%s" and do not link to the key page yet. Open each one, select these words in its text and make them a link to the key page.', 'seosonar' ), $shop['phrase'] ) ) . '</p>';
			echo '<div class="nx-workshop-address"><label for="nx-workshop-url">' . esc_html__( 'Address to link to', 'seosonar' ) . '</label> <input type="text" id="nx-workshop-url" class="regular-text code" readonly value="' . esc_attr( $shop['url'] ) . '" /></div>';
			echo '<div class="nx-table-wrap"><table class="nx-table nx-structure nx-workshop-missing"><thead><tr><th scope="col">' . esc_html__( 'Page', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Where it speaks of it', 'seosonar' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'seosonar' ) . '</span></th></tr></thead><tbody>';
			foreach ( $shop['missing'] as $line ) {
				echo '<tr data-nx-workshop-id="' . esc_attr( (string) $line['id'] ) . '"><td><strong>' . esc_html( '' !== $line['title'] ? $line['title'] : $none ) . '</strong><br /><span class="nx-muted">' . esc_html( $line['kind'] ) . '</span></td><td class="nx-workshop-snippet">' . esc_html( $line['snippet'] ) . '</td><td class="nx-structure-actions">';
				if ( '' !== $edit( $line['id'] ) ) {
					echo '<a class="button button-secondary" href="' . esc_url( $edit( $line['id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open to add the link', 'seosonar' ) . '</a>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
			if ( count( $shop['missing'] ) + count( $shop['linking'] ) >= Finder::MAX_MENTIONS ) {
				/* translators: %s: a number of pages. */
				echo '<p class="description nx-after-table">' . esc_html( sprintf( __( 'The %s pages changed last are shown. Come back when these are done: the next ones follow.', 'seosonar' ), number_format_i18n( Finder::MAX_MENTIONS ) ) ) . '</p>';
			}
		}
		echo '</li>';

		// Step 3: where it stands.
		echo '<li class="nx-workshop-step' . ( $enough ? ' is-done' : '' ) . '" data-nx-step="linked"><h3>' . esc_html__( 'See how many pages lead to it', 'seosonar' ) . '</h3><p>';
		echo '<span class="nx-badge ' . ( $enough ? 'nx-badge-good' : ( $linked > 0 ? 'nx-badge-warn' : 'nx-badge-bad' ) ) . '">';
		/* translators: %s: number of pages. */
		echo esc_html( sprintf( _n( '%s page links to it', '%s pages link to it', $linked, 'seosonar' ), number_format_i18n( $linked ) ) ) . '</span> ';
		if ( $enough ) {
			echo esc_html__( 'It is well supported. Keep linking to it from what you publish next.', 'seosonar' );
		} else {
			/* translators: %s: a number of pages. */
			echo esc_html( sprintf( __( 'Aim for %s or more, then load this screen again to see the count move.', 'seosonar' ), number_format_i18n( Finder::ENOUGH_LINKS ) ) );
		}
		echo '</p>';
		if ( ! empty( $shop['linking'] ) ) {
			echo '<ul class="nx-workshop-linking">';
			foreach ( array_slice( $shop['linking'], 0, 12 ) as $line ) {
				echo '<li>' . esc_html( '' !== $line['title'] ? $line['title'] : $none ) . ' <span class="nx-muted">' . esc_html( $line['kind'] ) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</li></ol>';
		Settings_Page::card_close();
		echo '</div>';
		return true;
	}
}
