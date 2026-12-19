<?php
/**
 * Bootstrap.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the core engine and loads optional modules.
 */
final class Plugin {

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Starts the plugin. Hooked on plugins_loaded.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Installer::maybe_upgrade();
		// Multisite: a switch to another blog reads another site's table, so this
		// request's in-memory view of the storage is dropped on every switch.
		if ( is_multisite() ) {
			add_action( 'switch_blog', array( Store::class, 'on_switch_blog' ) );
		}
		Meta_Store::hooks();
		Item_Templates::hooks();
		Head::init();
		Social::init();
		Identity::init();
		Rest::init();
		Visibility::init();
		Hidden_Count::init();
		Sitemaps::init();
		Front_Map::init();
		External_Links::init();
		Roles::init();
		Wpbakery_Seo::init();
		Admin_Bar::init();

		if ( is_admin() ) {
			Admin\Settings_Page::init();
			Admin\Item_Panel::init();
			Admin\Quick_Edit::init();
			Admin\Spreadsheet_Page::init();
			Admin\Bulk_Editor::init();
			Admin\Setup_Page::init();
			Admin\Home_Box::init();
		}

		// First thing on init: every text shown from then on is in the site's language.
		add_action( 'init', array( __CLASS__, 'load_textdomain' ), 0 );

		self::load_modules();

		/**
		 * Fires once the core engine is ready. Modules hook here.
		 */
		do_action( 'seosonar_loaded' );
	}

	/**
	 * Loads translations shipped with the plugin.
	 */
	public static function load_textdomain(): void {
		// The file of the language in use, when the plugin ships one. Any other language comes from the language
		// packs of WordPress.org, which WordPress loads by itself.
		$file = SEOSONAR_DIR . 'languages/seosonar-' . determine_locale() . '.mo';
		if ( is_readable( $file ) ) {
			load_textdomain( 'seosonar', $file );
		}
	}

	/**
	 * Loads every module found in modules/<name>/module.php.
	 *
	 * A module is a self-contained folder. The free edition is built by
	 * leaving folders out, so the core never references a module directly.
	 */
	private static function load_modules(): void {
		$files = glob( SEOSONAR_DIR . 'modules/*/module.php' );
		if ( empty( $files ) ) {
			return;
		}
		foreach ( $files as $file ) {
			require_once $file;
		}
	}
}
