<?php
/**
 * llms.txt: a Markdown map of the site for AI assistants, and, when the
 * owner wants it, llms-full.txt with the text of the main pages.
 *
 * Switched off until the owner switches it on. When on, a public page
 * only answers the two addresses; the files are made in the background.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Llms;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Build', 'Files', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_action( 'init', array( __NAMESPACE__ . '\\Build', 'serve' ), 1 );
add_action( Build::EVENT, array( __NAMESPACE__ . '\\Build', 'cron_build' ) );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Admin', 'sanitize' ), 10, 2 );
add_action( 'seosonar_settings_updated', array( __NAMESPACE__ . '\\Admin', 'after_save' ), 20, 0 );
add_filter( 'seosonar_front_files', array( __NAMESPACE__ . '\\Build', 'front_files' ) );
register_deactivation_hook( SEOSONAR_FILE, array( __NAMESPACE__ . '\\Build', 'unschedule' ) );

// What changes the list: pages, products, categories, their SEO fields, stock.
add_action( 'save_post', array( __NAMESPACE__ . '\\Build', 'on_post' ), 30, 2 );
add_action( 'deleted_post', array( __NAMESPACE__ . '\\Build', 'on_post' ), 30, 2 );
add_action( 'trashed_post', array( __NAMESPACE__ . '\\Build', 'soon' ), 30, 0 );
// A page that stops being public (unpublished, behind a password, kept out of search engines) leaves the file in the same request (1.3.1).
add_action( 'seosonar_page_hidden', array( __NAMESPACE__ . '\\Build', 'hidden' ), 10, 1 );
// The page shown as home page, or the page of the posts, is chosen again: the files are made again (1.3.6).
foreach ( array( 'update_option_page_on_front', 'update_option_show_on_front', 'update_option_page_for_posts' ) as $seosonar_llms_option ) {
	add_action( $seosonar_llms_option, array( __NAMESPACE__ . '\\Build', 'soon' ), 30, 0 );
}
foreach ( array( 'created_term', 'edited_term', 'delete_term', 'seosonar_meta_changed', 'seosonar_front_pages_changed', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status' ) as $seosonar_llms_hook ) {
	add_action( $seosonar_llms_hook, array( __NAMESPACE__ . '\\Build', 'soon' ), 30, 0 );
}
unset( $seosonar_llms_hook );

if ( is_admin() ) {
	add_action( 'admin_post_' . Admin::ACTION, array( __NAMESPACE__ . '\\Admin', 'handle' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
}
