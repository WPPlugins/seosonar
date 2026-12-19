<?php
/**
 * Import module: brings over what Yoast SEO, Rank Math, All in One SEO,
 * SEOPress, The SEO Framework, Slim SEO, SmartCrawl, SiteSEO, SureRank, the SEO
 * panel of WPBakery Page Builder and the Redirection plugin saved on
 * this site.
 *
 * Loaded in the admin only: the public pages never see it.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Import;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Sources', 'Convert', 'Runner', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

if ( is_admin() ) {
	add_action( 'admin_post_' . Admin::ACTION, array( __NAMESPACE__ . '\\Admin', 'handle' ) );
	add_action( 'admin_post_' . Admin::CSV, array( __NAMESPACE__ . '\\Admin', 'download' ) );
	add_action( 'wp_ajax_' . Admin::ACTION, array( __NAMESPACE__ . '\\Admin', 'ajax' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_action( 'admin_enqueue_scripts', array( __NAMESPACE__ . '\\Admin', 'assets' ), 20 );
}
