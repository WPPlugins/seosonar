<?php
/**
 * Headless screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Front_Map;

defined( 'ABSPATH' ) || exit;

/**
 * The module's own screen in the plugin menu, shown while the module is
 * on. Saving goes through the core form handler (capability and nonce
 * checked there) and Setup::sanitize().
 */
final class Admin {

	const SLUG = 'seosonar-headless';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_admin_pages', array( __CLASS__, 'pages' ) );
	}

	/**
	 * Adds the screen to the menu.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( ! is_array( $pages ) || ! Setup::enabled() ) {
			return $pages;
		}
		$pages[ self::SLUG ] = array(
			'title'    => __( 'Headless', 'seosonar' ),
			'callback' => array( __CLASS__, 'page' ),
			'form'     => true,
			'order'    => 80,
			'group'    => 'settings',
			// What this screen covers, end to end: tags, files, redirections, pages not found, instant refresh and the kit.
			'badge'    => __( 'Complete headless', 'seosonar' ),
		);
		return $pages;
	}

	/**
	 * Field name of a module setting.
	 *
	 * @param string $key Setting key.
	 */
	private static function name( string $key ): string {
		return 'seosonar[modules][' . Setup::ID . '][' . $key . ']';
	}

	/**
	 * A list of paths as the owner types it: one per line, between slashes.
	 *
	 * @param array $paths Stored paths.
	 */
	private static function lines( array $paths ): string {
		$lines = array();
		foreach ( $paths as $path ) {
			if ( is_string( $path ) && '' !== $path ) {
				$lines[] = '/' . $path . '/';
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Prints the screen.
	 */
	public static function page(): void {
		$settings = Setup::settings();

		Settings_Page::card_open( __( 'Public address', 'seosonar' ), __( 'For a site whose public pages are rendered by another application (Next.js, Nuxt and others), with WordPress behind as the back office.', 'seosonar' ), 'headless' );
		Settings_Page::field_open( __( 'Front Site URL', 'seosonar' ), 'nx-hl-front' );
		?>
		<input type="url" class="regular-text code" id="nx-hl-front" name="<?php echo esc_attr( self::name( 'front_url' ) ); ?>" value="<?php echo esc_attr( (string) $settings['front_url'] ); ?>" placeholder="https://www.example.com" />
		<?php
		Settings_Page::field_close( __( 'The address visitors see, when it differs from the WordPress address. Canonical URLs, structured data and sitemaps are written on it.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'REST route', 'seosonar' ), __( 'Where your front reads the title, tags and structured data of a page, to print them itself.', 'seosonar' ), 'rest-route' );
		?>
		<dl class="nx-facts">
			<dt><?php esc_html_e( 'Route', 'seosonar' ); ?></dt>
			<dd><code><?php echo esc_html( Meta_Route::url() . '?uri=/' ); ?></code></dd>
		</dl>
		<?php
		Settings_Page::switch_row( self::name( 'rest_public' ), ! empty( $settings['rest_public'] ), __( 'Public REST Route', 'seosonar' ), __( 'Lets anyone read the tags of public pages through the route, and what the redirections say of one address. Switch on when your front calls it without logging in; when off, only logged-in editors can. The answer is always built as an anonymous visitor sees the page. The list of all the redirected addresses is given to a front linked below, which signs its request; while no front is linked, it is given to anyone, without where each address leads.', 'seosonar' ) );
		if ( '' !== Front_Link::secret() && false !== \SEOsonar\Store::get_temp( Front_Link::UNSIGNED ) ) {
			echo '<div class="notice notice-warning inline nx-hl-unsigned"><p><strong>' . esc_html__( 'The list of redirections was asked for without a signature, and refused.', 'seosonar' ) . '</strong> ' . esc_html__( 'If that was your front: since 1.4.0 a linked front signs this request. Replace lib/seosonar.ts on your front with the one of the kit below, and deploy the front. Until then, the redirections of SEOsonar are not applied on the front. Anyone else who asks gets the same refusal, and this note leaves by itself a day after the last one.', 'seosonar' ) . '</p></div>';
		}
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Addresses', 'seosonar' ), '', 'front-addresses' );
		Settings_Page::field_open( __( 'Trailing Slash', 'seosonar' ), 'nx-hl-slash' );
		?>
		<select id="nx-hl-slash" name="<?php echo esc_attr( self::name( 'trailing_slash' ) ); ?>">
			<option value="keep" <?php selected( $settings['trailing_slash'], 'keep' ); ?>><?php esc_html_e( 'As WordPress writes addresses', 'seosonar' ); ?></option>
			<option value="remove" <?php selected( $settings['trailing_slash'], 'remove' ); ?>><?php esc_html_e( 'Removed: /product/name instead of /product/name/', 'seosonar' ); ?></option>
		</select>
		<?php
		Settings_Page::field_close( __( 'Choose "Removed" when your front redirects addresses that end with a slash. Applied to canonical URLs, breadcrumbs, product data and sitemaps, so none of them points to a redirect.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Paths That Keep Their Slash', 'seosonar' ), 'nx-hl-slash-keep' );
		?>
		<textarea class="regular-text code" rows="3" id="nx-hl-slash-keep" name="<?php echo esc_attr( self::name( 'slash_exceptions' ) ); ?>" placeholder="/brand/"><?php echo esc_textarea( self::lines( $settings['slash_exceptions'] ) ); ?></textarea>
		<?php
		Settings_Page::field_close( __( 'One per line. Used only with "Removed": these paths, and everything under them, keep the slash.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Front-Only Addresses', 'seosonar' ), 'nx-hl-paths' );
		?>
		<textarea class="regular-text code" rows="4" id="nx-hl-paths" name="<?php echo esc_attr( self::name( 'front_paths' ) ); ?>" placeholder="/cart/"><?php echo esc_textarea( self::lines( $settings['front_paths'] ) ); ?></textarea>
		<?php
		Settings_Page::field_close( __( 'One per line. Pages that exist on your front but not in WordPress, such as a cart built by the front. They get their own answer (noindex by default, see "Front-only pages" in Content SEO) instead of whatever WordPress finds under that name.', 'seosonar' ) );

		Settings_Page::switch_row( self::name( 'media_pages' ), ! empty( $settings['media_pages'] ), __( 'Media Pages on the Front', 'seosonar' ), __( 'Switch on only when your front really shows a page for each media file. When off, an address never resolves to an image that merely shares its name.', 'seosonar' ) );
		Settings_Page::card_close();

		Front_Link::card( $settings );
		Next_Kit::card( $settings );
		self::front_pages();

		echo '<p class="nx-empty">' . esc_html__( 'This module is switched on and off from the Dashboard, in the list of modules. Switching it off keeps these settings.', 'seosonar' ) . '</p>';
	}

	/**
	 * The pages another plugin declares for the front: how many, in which
	 * languages, and the list, folded.
	 */
	private static function front_pages(): void {
		$pages = Front_Map::pages();
		Settings_Page::card_open( __( 'Pages of the front', 'seosonar' ), __( 'Pages your front builds without a post in WordPress, as the plugin that makes them declares them (filter "seosonar_front_pages"). They go in llms.txt, in the XML sitemap and, when that plugin tells of a change, to instant indexing.', 'seosonar' ), 'headless' );
		if ( empty( $pages ) ) {
			echo '<p class="nx-muted">' . esc_html__( 'No plugin declares pages for your front. WordPress posts, pages and products are listed as usual, at the public address above.', 'seosonar' ) . '</p>';
			Settings_Page::card_close();
			return;
		}
		$langs = array();
		foreach ( $pages as $page ) {
			$code           = '' !== $page['lang'] ? strtoupper( $page['lang'] ) : '—';
			$langs[ $code ] = ( $langs[ $code ] ?? 0 ) + 1;
		}
		$parts = array();
		foreach ( $langs as $code => $number ) {
			$parts[] = $code . ' ' . number_format_i18n( $number );
		}
		/* translators: 1: number of pages, 2: count per language, such as "EN 60, FR 64". */
		echo '<p>' . esc_html( sprintf( _n( '%1$s page declared (%2$s).', '%1$s pages declared (%2$s).', count( $pages ), 'seosonar' ), number_format_i18n( count( $pages ) ), implode( ', ', $parts ) ) ) . '</p>';
		echo '<details class="nx-fold"><summary>' . esc_html__( 'Show the list', 'seosonar' ) . '</summary>';
		echo '<table class="widefat striped nx-table"><thead><tr><th>' . esc_html__( 'Address', 'seosonar' ) . '</th><th>' . esc_html__( 'Title', 'seosonar' ) . '</th><th>' . esc_html__( 'Language', 'seosonar' ) . '</th><th>' . esc_html__( 'Changed', 'seosonar' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $pages, 0, 500 ) as $page ) {
			$path = (string) wp_parse_url( $page['url'], PHP_URL_PATH );
			echo '<tr><td><a href="' . esc_url( $page['url'] ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( '' !== $path ? $path : '/' ) . '</code></a></td><td>' . esc_html( $page['title'] ) . '</td><td>' . esc_html( strtoupper( $page['lang'] ) ) . '</td><td>' . esc_html( '' !== $page['modified'] ? mysql2date( get_option( 'date_format' ), get_date_from_gmt( $page['modified'] ) ) : '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( count( $pages ) > 500 ) {
			/* translators: %s: number of pages. */
			echo '<p class="nx-muted">' . esc_html( sprintf( __( 'The first 500 are shown, of %s.', 'seosonar' ), number_format_i18n( count( $pages ) ) ) ) . '</p>';
		}
		echo '</details>';
		Settings_Page::card_close();
	}
}
