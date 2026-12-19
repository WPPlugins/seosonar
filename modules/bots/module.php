<?php
/**
 * AI bots: the owner chooses which AI crawlers may read the site.
 *
 * Off until a bot is blocked. A public page then costs one test of the
 * visitor's browser name, and only when "refuse at the door" is on;
 * otherwise nothing of the module runs while a page is served, apart
 * from robots.txt itself.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Bots;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Bots', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Bots', 'sanitize' ), 10, 2 );
// After the owner's own robots.txt (File editor, 9999): the rules are added to whatever text is sent.
add_filter( 'robots_txt', array( __NAMESPACE__ . '\\Bots', 'robots' ), 10000, 2 );
// A headless front asks for robots.txt over REST: it gets one as soon as a bot is blocked.
add_filter( 'seosonar_robots_wanted', array( __NAMESPACE__ . '\\Bots', 'wanted' ) );
add_action( 'init', array( __NAMESPACE__ . '\\Bots', 'gate' ), 0 );

if ( is_admin() ) {
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
}
