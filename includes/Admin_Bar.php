<?php
/**
 * SEOsonar in the admin bar (1.0.15): the screens a person uses most, and,
 * on a page of the site, the way to its SEO box and to the tests of Google.
 * Only links: nothing is read from the request and nothing is written.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * The menu of the admin bar.
 */
final class Admin_Bar {

	const ID = 'seosonar';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_bar_menu', array( __CLASS__, 'menu' ), 90 );
	}

	/**
	 * The page being looked at on the site, when it is one a person edits:
	 * its address, the link to edit it, and whether this person may.
	 *
	 * @return array{url:string,edit:string}|null
	 */
	private static function page(): ?array {
		if ( is_admin() ) {
			return null;
		}
		if ( is_singular() ) {
			$id = (int) get_queried_object_id();
			if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
				return array(
					'url'  => (string) get_permalink( $id ),
					'edit' => (string) get_edit_post_link( $id, 'raw' ),
				);
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term && current_user_can( 'edit_term', $term->term_id ) ) {
				$link = get_term_link( $term );
				return array(
					'url'  => is_string( $link ) ? $link : '',
					'edit' => (string) get_edit_term_link( $term->term_id, $term->taxonomy ),
				);
			}
		}
		return null;
	}

	/**
	 * Adds the menu, for whoever may use the SEO box or the screens of SEOsonar.
	 *
	 * @param mixed $bar The admin bar.
	 */
	public static function menu( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar || ! is_user_logged_in() ) {
			return;
		}
		$settings = Roles::settings();
		$page     = Roles::box() ? self::page() : null;

		/**
		 * Filters whether SEOsonar shows its menu in the admin bar.
		 *
		 * @param bool $show Whether to show it: the setting of the site (Settings > Advanced, 1.0.21).
		 */
		if ( ! apply_filters( 'seosonar_admin_bar', (bool) Settings::get( 'admin_bar_enabled' ) ) || ( ! $settings && null === $page ) ) {
			return;
		}

		$screen = static function ( string $slug ): string {
			return admin_url( 'admin.php?page=' . $slug );
		};
		$bar->add_node(
			array(
				'id'    => self::ID,
				'title' => '<span class="ab-icon dashicons dashicons-chart-line" aria-hidden="true"></span><span class="ab-label">SEOsonar</span>',
				'href'  => $settings ? $screen( 'seosonar' ) : ( null !== $page && '' !== $page['edit'] ? $page['edit'] . '#seosonar' : false ),
			)
		);
		$add = static function ( string $id, string $title, string $href, bool $outside = false ) use ( $bar ): void {
			$bar->add_node(
				array(
					'parent' => self::ID,
					'id'     => self::ID . '-' . $id,
					'title'  => esc_html( $title ),
					'href'   => $href,
					'meta'   => $outside ? array(
						'target' => '_blank',
						'rel'    => 'noopener noreferrer',
					) : array(),
				)
			);
		};

		if ( null !== $page ) {
			if ( '' !== $page['edit'] ) {
				$add( 'this', __( 'SEO of this page', 'seosonar' ), $page['edit'] . '#seosonar' );
			}
			if ( '' !== $page['url'] ) {
				$add( 'speed', __( 'Test its speed (PageSpeed)', 'seosonar' ), 'https://pagespeed.web.dev/analysis?url=' . rawurlencode( $page['url'] ), true );
				$add( 'rich', __( 'Test its rich results (Google)', 'seosonar' ), 'https://search.google.com/test/rich-results?url=' . rawurlencode( $page['url'] ), true );
			}
		}
		if ( $settings ) {
			$add( 'dashboard', __( 'Dashboard', 'seosonar' ), $screen( 'seosonar' ) );
			$add( 'global', __( 'Global SEO', 'seosonar' ), $screen( 'seosonar-global' ) );
			if ( Roles::tools() ) {
				$add( 'bulk', __( 'Bulk editor', 'seosonar' ), $screen( 'seosonar-bulk-editor' ) );
				if ( class_exists( '\SEOsonar\Modules\Redirects\Rules' ) ) {
					$add( 'redirects', __( 'Redirections', 'seosonar' ), $screen( 'seosonar-redirects' ) );
				}
				$add( 'sitemaps', __( 'Sitemaps', 'seosonar' ), $screen( 'seosonar-sitemaps' ) );
			}
		}
	}
}
