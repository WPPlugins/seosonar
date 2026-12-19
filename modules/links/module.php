<?php
/**
 * Broken link checker: the links and the images of every page, kept in
 * a table, and those that lead nowhere listed on one screen.
 *
 * A visitor's page loads nothing of this module. A page is read again
 * when it is saved; a scan reads the whole site, a few pages at a time.
 * Links to this site are looked up by WordPress itself, without a
 * request per link. Links to other sites are counted, not checked.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Links;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Store', 'Scanner', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

// A page that changes is read again; one that goes away is forgotten.
add_action( 'save_post', array( __NAMESPACE__ . '\\Store', 'on_save_post' ), 99, 1 );
add_action( 'edited_term', array( __NAMESPACE__ . '\\Store', 'on_save_term' ), 99, 1 );
add_action( 'created_term', array( __NAMESPACE__ . '\\Store', 'on_save_term' ), 99, 1 );
add_action( 'deleted_post', array( __NAMESPACE__ . '\\Store', 'on_delete_post' ), 10, 1 );
add_action( 'delete_term', array( __NAMESPACE__ . '\\Store', 'on_delete_term' ), 10, 1 );

// A page that goes offline, comes back or changes address: the links that lead to it are looked up again at once.
add_action( 'transition_post_status', array( __NAMESPACE__ . '\\Store', 'on_status' ), 99, 3 );
add_action( 'post_updated', array( __NAMESPACE__ . '\\Store', 'on_post_updated' ), 99, 3 );
add_action( 'seosonar_page_hidden', array( __NAMESPACE__ . '\\Store', 'on_hidden' ), 10, 1 );

// In the background: the weekly scan, its next steps, and the confirmation of links just found broken.
add_action( 'seosonar_links_weekly', array( __NAMESPACE__ . '\\Scanner', 'cron_start' ) );
add_action( 'seosonar_links_run', array( __NAMESPACE__ . '\\Scanner', 'cron_run' ) );
add_action( 'seosonar_links_confirm_soon', array( __NAMESPACE__ . '\\Scanner', 'cron_confirm' ) );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Scanner', 'sanitize' ), 10, 2 );
register_deactivation_hook( SEOSONAR_FILE, array( __NAMESPACE__ . '\\Scanner', 'unschedule' ) );

if ( is_admin() ) {
	add_action( 'admin_init', array( __NAMESPACE__ . '\\Store', 'install' ) );
	add_action( 'admin_init', array( __NAMESPACE__ . '\\Scanner', 'schedule' ) );
	add_action( 'wp_ajax_seosonar_links_scan', array( __NAMESPACE__ . '\\Scanner', 'ajax' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
	add_filter( 'seosonar_panel_checks', array( __NAMESPACE__ . '\\Admin', 'panel_check' ), 20, 2 );
	add_action( 'admin_enqueue_scripts', array( __NAMESPACE__ . '\\Admin', 'assets' ), 20 );
}
