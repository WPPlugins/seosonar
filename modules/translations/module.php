<?php
/**
 * Translation support (0.89.0): hreflang alternate links for pages that
 * Polylang or WPML has translated. Off unless one of them is active, and
 * reads only the current page.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Translations;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Translations' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_action( 'init', array( __NAMESPACE__ . '\\Translations', 'register' ) );
