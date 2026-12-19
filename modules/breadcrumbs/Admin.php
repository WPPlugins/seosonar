<?php
/**
 * Breadcrumbs: the screen, under Settings.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Breadcrumbs;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Context;
use SEOsonar\Roles;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * What the trail holds, where to show it, and its data for search
 * engines.
 */
final class Admin {

	const SLUG = 'seosonar-breadcrumbs';

	/**
	 * Adds the screen.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Breadcrumbs', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => true,
				'order'    => 37,
				'group'    => 'settings',
			);
		}
		return $pages;
	}

	/**
	 * Lists this part on the dashboard.
	 *
	 * @param mixed $modules Modules listed so far.
	 * @return mixed
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$modules[ Trail::ID ] = array(
			'name'  => __( 'Breadcrumbs', 'seosonar' ),
			'text'  => __( 'The way to each page, for visitors and for search engines', 'seosonar' ),
			'state' => 'active',
			'link'  => Settings_Page::url( self::SLUG ),
			'icon'  => 'arrow-right-alt2',
		);
		return $modules;
	}

	/**
	 * The trail of a real page of the site, as an example: the latest
	 * post that has a category, else the latest post, else a page.
	 *
	 * @return array<int,array{name:string,url:string}>
	 */
	private static function example(): array {
		$ids = get_posts(
			array(
				'post_type'        => array( 'post', 'page' ),
				'post_status'      => 'publish',
				'posts_per_page'   => 12,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'suppress_filters' => false,
				'no_found_rows'    => true,
			)
		);
		$best = array();
		foreach ( $ids as $id ) {
			$context = Context::for_object( 'post', (int) $id );
			$trail   = null !== $context ? Trail::build( $context ) : array();
			if ( count( $trail ) > count( $best ) ) {
				$best = $trail;
			}
		}
		return $best;
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! Roles::settings() ) {
			return;
		}
		$settings = Trail::settings();
		$name     = 'seosonar[modules][' . Trail::ID . ']';

		Settings_Page::card_open(
			__( 'The trail', 'seosonar' ),
			__( 'The way from your home page to the page a visitor is reading: Home, then the category or the parent page, then the page. SEOsonar works it out for every page. You choose here what it holds.', 'seosonar' ),
			'breadcrumbs'
		);
		$example = self::example();
		if ( count( $example ) > 1 ) {
			echo '<div class="nx-crumbs-example"><p class="nx-crumbs-example-title">' . esc_html__( 'On a page of your site, with the choices saved:', 'seosonar' ) . '</p><p class="nx-crumbs-example-trail">';
			$last = count( $example ) - ( $settings['current'] ? 1 : 2 );
			foreach ( $example as $index => $item ) {
				if ( $index > $last && ! $settings['current'] ) {
					break;
				}
				echo ( $index > 0 ? ' <span class="nx-crumbs-sep" aria-hidden="true">' . esc_html( Trail::separator() ) . '</span> ' : '' ) . ( $index === count( $example ) - 1 ? '<strong>' . esc_html( $item['name'] ) . '</strong>' : '<span>' . esc_html( $item['name'] ) . '</span>' );
			}
			echo '</p></div>';
		}

		Settings_Page::field_open( __( 'Name of the home page', 'seosonar' ), 'nx-crumbs-home' );
		printf( '<input type="text" id="nx-crumbs-home" class="regular-text" name="%1$s" value="%2$s" maxlength="%3$d" placeholder="%4$s" />', esc_attr( $name . '[home]' ), esc_attr( $settings['home'] ), (int) Trail::MAX_HOME, esc_attr__( 'Home', 'seosonar' ) );
		Settings_Page::field_close( __( 'The first word of every trail. Leave empty for "Home", in the language of the site.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Sign between two items', 'seosonar' ), 'nx-crumbs-separator' );
		echo '<select id="nx-crumbs-separator" name="' . esc_attr( $name . '[separator]' ) . '">';
		foreach ( Trail::SEPARATORS as $key => $sign ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $settings['separator'], $key, false ), esc_html( $sign ) );
		}
		echo '</select>';
		Settings_Page::field_close();

		Settings_Page::switch_row( $name . '[current]', $settings['current'], __( 'End with the page itself', 'seosonar' ), __( 'The name of the page a visitor is on closes the trail, without a link. Off: the trail stops at the step above it.', 'seosonar' ) );
		Settings_Page::switch_row( $name . '[blog]', $settings['blog'], __( 'Posts: pass through the page that lists them', 'seosonar' ), __( 'When your home page is a page of its own and another page lists your posts, that page stands between "Home" and the category of a post.', 'seosonar' ) );
		Settings_Page::switch_row( $name . '[archive]', $settings['archive'], __( 'Other content types: pass through their list', 'seosonar' ), __( 'A content type that has a page listing its items (an archive) shows that page before the item.', 'seosonar' ) );
		echo '<p class="description">' . esc_html__( 'A post in several categories follows the deepest one. Each post, page and category can have a shorter name for the trail: "Breadcrumb title", under Advanced in its SEOsonar box.', 'seosonar' ) . '</p>';
		Settings_Page::card_close();

		Settings_Page::card_open(
			__( 'Where it shows', 'seosonar' ),
			__( 'Nothing appears on your pages by itself: you put the trail where you want it, in one of these ways. Its look (font, size, colours) follows your theme.', 'seosonar' ),
			'breadcrumbs'
		);
		echo '<ul class="nx-list nx-crumbs-ways">';
		echo '<li><strong>' . esc_html__( 'A block', 'seosonar' ) . '</strong> ' . esc_html__( 'In the editor of your site or of a page, add the block "SEOsonar Breadcrumbs". In a block theme, put it once in the template of your pages and posts.', 'seosonar' ) . '</li>';
		echo '<li><strong>' . esc_html__( 'A shortcode', 'seosonar' ) . '</strong> ' . esc_html__( 'Anywhere shortcodes work:', 'seosonar' ) . ' <code>[' . esc_html( Output::SHORTCODE ) . ']</code></li>';
		echo '<li><strong>' . esc_html__( 'A line in your theme', 'seosonar' ) . '</strong> ' . esc_html__( 'For a developer, in a template file:', 'seosonar' ) . ' <code>&lt;?php if ( function_exists( \'seosonar_breadcrumbs\' ) ) { seosonar_breadcrumbs(); } ?&gt;</code></li>';
		echo '</ul>';
		if ( class_exists( 'WooCommerce' ) ) {
			Settings_Page::switch_row( $name . '[woocommerce]', $settings['woocommerce'], __( 'WooCommerce: use this trail in the breadcrumb of the shop', 'seosonar' ), __( 'WooCommerce already shows a breadcrumb on your shop pages. On: it shows the trail above, in the same place and the same look, so that visitors and search engines are told the same way.', 'seosonar' ), '', array( __( 'On', 'seosonar' ), __( 'Off', 'seosonar' ) ) );
		}
		if ( '' !== Settings::public_origin() ) {
			echo '<p class="description">' . esc_html__( 'This site is shown by a separate front: the trail of each page is in the answer the front reads from SEOsonar ("breadcrumbs"), for the front to draw it.', 'seosonar' ) . '</p>';
		}
		Settings_Page::card_close();

		Settings_Page::card_open(
			__( 'For search engines', 'seosonar' ),
			__( 'The same trail, written in the data of the page (BreadcrumbList). Google can then show the way to a page in its results in place of its address.', 'seosonar' ),
			'breadcrumbs'
		);
		Settings_Page::switch_row( $name . '[schema]', $settings['schema'], __( 'Tell search engines the trail of each page', 'seosonar' ), __( 'Posts, pages, categories, other content types, authors and dates. It works whether or not the trail is shown on the page.', 'seosonar' ) );
		if ( class_exists( 'WooCommerce' ) ) {
			echo '<p class="description">' . esc_html__( 'Products and shop categories have their own switch: Integrations, WooCommerce, "Breadcrumb Structured Data".', 'seosonar' ) . '</p>';
		}
		Settings_Page::card_close();
	}
}
