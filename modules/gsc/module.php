<?php
/**
 * Search Console: the clicks, the impressions and the positions of the
 * site in Google, read with the owner's own key and kept in a table.
 *
 * A visitor's page loads nothing of this module. Google is asked only
 * from the admin (a click on "Fetch now") or from the daily background
 * event, never while a page is served.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Gsc;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Google', 'Store', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_action( 'seosonar_gsc_daily', array( __NAMESPACE__ . '\\Store', 'cron_start' ) );
add_action( 'seosonar_gsc_run', array( __NAMESPACE__ . '\\Store', 'cron_run' ) );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Admin', 'sanitize' ), 10, 2 );
register_deactivation_hook( SEOSONAR_FILE, array( __NAMESPACE__ . '\\Store', 'unschedule' ) );

if ( is_admin() ) {
	add_action( 'admin_init', array( __NAMESPACE__ . '\\Store', 'schedule' ) );
	add_action( 'wp_ajax_seosonar_gsc_fetch', array( __NAMESPACE__ . '\\Admin', 'ajax' ) );
	add_action( 'admin_post_' . Admin::TEST, array( __NAMESPACE__ . '\\Admin', 'test' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
	add_action( 'seosonar_dashboard_side', array( __NAMESPACE__ . '\\Admin', 'dashboard_card' ) );
	add_action( 'seosonar_panel_after_preview', array( __NAMESPACE__ . '\\Admin', 'panel_block' ), 10, 2 );
	add_action( 'admin_enqueue_scripts', array( __NAMESPACE__ . '\\Admin', 'assets' ), 20 );
}
