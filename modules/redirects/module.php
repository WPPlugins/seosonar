<?php
/**
 * Redirections module: sends old addresses to their new one, writes the
 * redirection itself when an address changes, and lists the addresses
 * nothing answers.
 *
 * On the public side it reads nothing while no redirection is switched
 * on, and one indexed row when there are some.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Rules', 'Front', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

// For visitors: the redirection before WordPress looks for the page, "gone" and the note of a missing address after.
add_action( 'init', array( __NAMESPACE__ . '\\Front', 'maybe_redirect' ), 1 );
add_action( 'template_redirect', array( __NAMESPACE__ . '\\Front', 'on_gone' ), 0 );
add_action( 'template_redirect', array( __NAMESPACE__ . '\\Front', 'on_missing' ), 99 );
add_action( 'rest_api_init', array( __NAMESPACE__ . '\\Front', 'rest_register' ) );

// An address that changes gets its redirection; a page taken offline is listed.
add_action( 'post_updated', array( __NAMESPACE__ . '\\Rules', 'on_post_updated' ), 20, 3 );
add_action( 'transition_post_status', array( __NAMESPACE__ . '\\Rules', 'on_status' ), 20, 3 );
add_action( 'edit_terms', array( __NAMESPACE__ . '\\Rules', 'before_term' ), 10, 2 );
add_action( 'edited_term', array( __NAMESPACE__ . '\\Rules', 'after_term' ), 20, 3 );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Rules', 'sanitize' ), 10, 2 );

if ( is_admin() ) {
	add_action( 'admin_init', array( __NAMESPACE__ . '\\Rules', 'install' ) );
	add_action( 'admin_post_' . Admin::ACTION, array( __NAMESPACE__ . '\\Admin', 'handle' ) );
	add_action( 'admin_post_' . Admin::EXPORT, array( __NAMESPACE__ . '\\Admin', 'export' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
}
