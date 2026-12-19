<?php
/**
 * Table of contents (0.87.0): a block and a shortcode that list the
 * headings of a page as jump links, and add the matching id anchors.
 *
 * Reads only the current page, loads nothing on a page without one, and
 * makes no outside call.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Toc;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Toc' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_action( 'init', array( __NAMESPACE__ . '\\Toc', 'register' ) );
