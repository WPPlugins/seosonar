<?php
/**
 * Related pages and Sub-pages (0.80.0): two blocks (and two shortcodes)
 * that link a page to others of the site, to help readers and search
 * engines move between them.
 *
 * "Related pages" lists other published posts that share the most
 * categories and tags with this one. "Sub-pages" lists the child pages
 * of a page. Both read only published pages, and show nothing when there
 * is nothing to show.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Related;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Related' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_action( 'init', array( __NAMESPACE__ . '\\Related', 'register' ) );
