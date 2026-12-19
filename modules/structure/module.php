<?php
/**
 * Site structure module (0.76.0): the pages no other page links to, and
 * the key pages of the site ("cornerstone") with a reminder when one has
 * not been updated for a long time.
 *
 * It reads what the scan of the links (Tools, Broken links) already
 * keeps: nothing is read on a public page, nothing is asked of another
 * site.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Structure;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Finder', 'Admin', 'Workshop' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

// A key page comes first among the pages worth linking to.
add_filter( 'seosonar_linking_key_pages', array( __NAMESPACE__ . '\\Finder', 'key_ids' ) );

if ( is_admin() ) {
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
}
