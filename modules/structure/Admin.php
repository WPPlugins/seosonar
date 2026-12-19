<?php
/**
 * The "Site structure" screen, in the Tools.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Structure;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Two lists to work from: the pages no other page links to, and the key
 * pages of the site. Nothing is changed from this screen.
 */
final class Admin {

	const SLUG = 'seosonar-structure';

	/**
	 * Adds the screen to the Tools, after the broken links.
	 *
	 * @param mixed $pages Pages declared so far.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Site structure', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => false,
				'order'    => 63,
				'group'    => 'tools',
			);
		}
		return $pages;
	}

	/**
	 * How long ago, in words.
	 *
	 * @param int $days Days.
	 */
	private static function ago( int $days ): string {
		if ( $days < 1 ) {
			return __( 'today', 'seosonar' );
		}
		if ( $days < 61 ) {
			/* translators: %s: number of days. */
			return sprintf( _n( '%s day ago', '%s days ago', $days, 'seosonar' ), number_format_i18n( $days ) );
		}
		$months = (int) floor( $days / 30.44 );
		/* translators: %s: number of months. */
		return sprintf( _n( '%s month ago', '%s months ago', $months, 'seosonar' ), number_format_i18n( $months ) );
	}

	/**
	 * The screen.
	 */
	public static function render(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads which key page to show, changes nothing.
		$asked = isset( $_GET['workshop'] ) ? absint( wp_unslash( $_GET['workshop'] ) ) : 0;
		if ( $asked > 0 ) {
			$post    = get_post( $asked );
			$changed = $post instanceof \WP_Post ? strtotime( $post->post_modified_gmt . ' UTC' ) : false;
			if ( Workshop::render( $asked, self::ago( false === $changed ? 0 : max( 0, (int) floor( ( time() - $changed ) / DAY_IN_SECONDS ) ) ) ) ) {
				return;
			}
		}
		self::render_key_pages();
		self::render_orphans();
	}

	/**
	 * The key pages of the site.
	 */
	private static function render_key_pages(): void {
		$pages = Finder::key_pages();
		$days  = Finder::stale_days();
		Settings_Page::card_open(
			__( 'Key pages of your site', 'seosonar' ),
			__( 'The few pages you most want found: your best guides, your main categories of content. Mark one with the tick "Key page of the site" in its SEO box, under Advanced. A key page is put first among the pages SEOsonar suggests linking to, and is listed here with what it needs.', 'seosonar' ),
			'key-pages'
		);
		if ( empty( $pages ) ) {
			echo '<p class="nx-muted nx-structure-none">' . esc_html__( 'No key page yet. Open a page you want found, tick "Key page of the site" in its SEO box and save.', 'seosonar' ) . '</p>';
			Settings_Page::card_close();
			return;
		}
		echo '<div class="nx-table-wrap"><table class="nx-table nx-structure nx-structure-key"><thead><tr><th scope="col">' . esc_html__( 'Page', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Kind', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Last change', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Pages that link to it', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'To do', 'seosonar' ) . '</th></tr></thead><tbody>';
		foreach ( $pages as $page ) {
			$todo = array();
			if ( $page['stale'] ) {
				$todo[] = '<span class="nx-badge nx-badge-warn">' . esc_html__( 'To update', 'seosonar' ) . '</span>';
			}
			if ( 0 === $page['incoming'] ) {
				$todo[] = '<span class="nx-badge nx-badge-bad">' . esc_html__( 'No page links to it', 'seosonar' ) . '</span>';
			}
			if ( empty( $todo ) ) {
				$todo[] = '<span class="nx-badge nx-badge-good">' . esc_html__( 'Nothing', 'seosonar' ) . '</span>';
			}
			$edit = get_edit_post_link( $page['id'], 'raw' );
			$name = '' !== trim( $page['title'] ) ? $page['title'] : __( '(no title)', 'seosonar' );
			echo '<tr data-nx-structure-id="' . esc_attr( (string) $page['id'] ) . '"><td>';
			echo $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
			echo '<br /><a class="nx-workshop-open" href="' . esc_url( Settings_Page::url( self::SLUG, array( 'workshop' => (string) $page['id'] ) ) ) . '">' . esc_html__( 'Open its workshop', 'seosonar' ) . '</a>';
			echo '</td><td>' . esc_html( $page['kind'] ) . '</td><td>' . esc_html( self::ago( $page['days'] ) ) . '</td><td class="nx-num">' . ( null === $page['incoming'] ? '<span class="nx-muted">—</span>' : esc_html( number_format_i18n( $page['incoming'] ) ) ) . '</td><td>' . wp_kses( implode( ' ', $todo ), \SEOsonar\Kses::admin() ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="description nx-after-table">' . esc_html(
			sprintf(
				/* translators: %s: number of days. */
				_n( '"To update": not changed for %s day or more. Search engines and readers trust a key page that is kept up to date.', '"To update": not changed for %s days or more. Search engines and readers trust a key page that is kept up to date.', $days, 'seosonar' ),
				number_format_i18n( $days )
			)
		) . '</p>';
		Settings_Page::card_close();
	}

	/**
	 * The pages no other page links to.
	 */
	private static function render_orphans(): void {
		Settings_Page::card_open(
			__( 'Pages no other page links to', 'seosonar' ),
			__( 'A page that no text of your site links to is hard to find, for a visitor and for a search engine. Open a page that speaks of the same thing and add a link to it. A page in a menu, the home page, a page kept out of search engines or behind a password is not listed. The lists a theme makes by itself (the blog, a category) are not links in a text.', 'seosonar' ),
			'orphan-pages'
		);
		if ( ! Finder::scanned() ) {
			echo '<p class="nx-structure-none">' . esc_html__( 'The links of your site have not been read yet. Run the scan of the links once: this list is made from it, and follows every page you save afterwards.', 'seosonar' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( Settings_Page::url( \SEOsonar\Modules\Links\Admin::SLUG ) ) . '">' . esc_html__( 'Open "Broken links" to scan', 'seosonar' ) . '</a></p>';
			Settings_Page::card_close();
			return;
		}
		$kinds = Finder::kinds();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- which list is shown, nothing is changed.
		$kind = isset( $_GET['kind'] ) && is_string( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
		$page = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $kinds[ $kind ] ) ) {
			$kind = isset( $kinds['post'] ) ? 'post' : (string) key( $kinds );
		}
		if ( empty( $kinds ) ) {
			Settings_Page::card_close();
			return;
		}
		echo '<p class="nx-structure-kinds">';
		foreach ( $kinds as $type => $label ) {
			$count = Finder::count_orphans( $type );
			echo '<a class="nx-subtab' . ( $type === $kind ? ' is-current' : '' ) . '" href="' . esc_url( Settings_Page::url( self::SLUG, array( 'kind' => $type ) ) ) . '"' . ( $type === $kind ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . ' <span class="nx-structure-count">' . esc_html( number_format_i18n( $count ) ) . '</span></a> ';
		}
		echo '</p>';
		$total = Finder::count_orphans( $kind );
		$rows  = Finder::orphans( $kind, $page );
		if ( 0 === $total ) {
			echo '<p class="nx-structure-none"><span class="nx-badge nx-badge-good">' . esc_html__( 'None', 'seosonar' ) . '</span> ' . esc_html__( 'Every page of this kind is linked from another page, or reached by a menu.', 'seosonar' ) . '</p>';
			Settings_Page::card_close();
			return;
		}
		echo '<div class="nx-table-wrap"><table class="nx-table nx-structure nx-structure-orphans"><thead><tr><th scope="col">' . esc_html__( 'Page', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Last change', 'seosonar' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'seosonar' ) . '</span></th></tr></thead><tbody>';
		$now = time();
		foreach ( $rows as $row ) {
			$edit    = get_edit_post_link( $row['id'], 'raw' );
			$view    = get_permalink( $row['id'] );
			$name    = '' !== trim( $row['title'] ) ? $row['title'] : __( '(no title)', 'seosonar' );
			$changed = strtotime( $row['modified'] . ' UTC' );
			echo '<tr data-nx-structure-id="' . esc_attr( (string) $row['id'] ) . '"><td>';
			echo $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
			echo '</td><td>' . esc_html( self::ago( false === $changed ? 0 : max( 0, (int) floor( ( $now - $changed ) / DAY_IN_SECONDS ) ) ) ) . '</td><td class="nx-structure-actions">';
			if ( $view ) {
				echo '<a class="button" href="' . esc_url( $view ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'seosonar' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		$pages = (int) ceil( $total / Finder::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p class="nx-redirect-pages">';
			if ( $page > 1 ) {
				echo '<a class="button" href="' . esc_url( Settings_Page::url( self::SLUG, array( 'kind' => $kind, 'paged' => $page - 1 ) ) ) . '">' . esc_html__( 'Previous', 'seosonar' ) . '</a> ';
			}
			/* translators: 1: page number, 2: number of pages. */
			echo '<span>' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'seosonar' ), number_format_i18n( min( $page, $pages ) ), number_format_i18n( $pages ) ) ) . '</span>';
			if ( $page < $pages ) {
				echo ' <a class="button" href="' . esc_url( Settings_Page::url( self::SLUG, array( 'kind' => $kind, 'paged' => $page + 1 ) ) ) . '">' . esc_html__( 'Next', 'seosonar' ) . '</a>';
			}
			echo '</p>';
		}
		Settings_Page::card_close();
	}
}
