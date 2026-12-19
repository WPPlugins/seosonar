<?php
/**
 * PageSpeed: how fast Google finds a page, on a phone and on a computer,
 * measured by Google's own PageSpeed Insights.
 *
 * A visitor's page loads nothing of this module. A test is asked only
 * from the admin (a click on "Test this page") or, when the owner asks
 * for it, from a weekly background event; never while a page is served.
 * It goes straight to Google, with the owner's own key when one is saved,
 * and to no one else.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Pagespeed;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Insights', 'Results', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_action( 'seosonar_pagespeed_weekly', array( __NAMESPACE__ . '\\Results', 'cron_start' ) );
add_action( 'seosonar_pagespeed_run', array( __NAMESPACE__ . '\\Results', 'cron_run' ) );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Admin', 'sanitize' ), 10, 2 );
register_deactivation_hook( SEOSONAR_FILE, array( __NAMESPACE__ . '\\Results', 'unschedule' ) );

if ( is_admin() ) {
	add_action( 'admin_init', array( __NAMESPACE__ . '\\Results', 'schedule' ) );
	add_action( 'wp_ajax_' . Admin::ACTION, array( __NAMESPACE__ . '\\Admin', 'ajax' ) );
	add_action( 'admin_post_' . Admin::ONE, array( __NAMESPACE__ . '\\Admin', 'one' ) );
	add_action( 'admin_post_' . Admin::KEYTEST, array( __NAMESPACE__ . '\\Admin', 'test_key' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
	add_action( 'seosonar_panel_after_preview', array( __NAMESPACE__ . '\\Admin', 'panel_block' ), 20, 2 );
	add_action( 'admin_enqueue_scripts', array( __NAMESPACE__ . '\\Admin', 'assets' ), 20 );
}
