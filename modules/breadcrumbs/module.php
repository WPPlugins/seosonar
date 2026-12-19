<?php
/**
 * Breadcrumbs: the way from the home page to a page, shown to visitors
 * and told to search engines.
 *
 * The trail is worked out for every kind of page: posts with their
 * category, pages with their parents, other content types with their
 * archive, categories, authors, dates. It is shown where the owner puts
 * it: a block, a shortcode, a function for themes, or WooCommerce's own
 * breadcrumb. Nothing appears on a page by itself.
 *
 * On a public page that shows no trail, the module costs one small list
 * for search engines; with that switch off, nothing.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Breadcrumbs;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Trail', 'Output', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

require_once __DIR__ . '/functions.php';

add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Trail', 'sanitize' ), 10, 2 );
add_action( 'init', array( __NAMESPACE__ . '\\Output', 'register' ) );
add_action( 'wp_enqueue_scripts', array( __NAMESPACE__ . '\\Output', 'early_style' ) );
// After the modules that write the data of their own pages (WooCommerce: 11) and after what the page itself is
// (Schema: 30): the trail closes the list, and what describes the page stays first.
add_filter( 'seosonar_containers', array( __NAMESPACE__ . '\\Output', 'containers' ), 40, 2 );
add_filter( 'seosonar_meta_breadcrumbs', array( __NAMESPACE__ . '\\Output', 'for_front' ), 10, 2 );
add_filter( 'woocommerce_get_breadcrumb', array( __NAMESPACE__ . '\\Output', 'woocommerce' ), 20 );
add_filter( 'seosonar_breadcrumb_title_supported', array( __NAMESPACE__ . '\\Output', 'title_supported' ), 5, 2 );

if ( is_admin() ) {
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
}
