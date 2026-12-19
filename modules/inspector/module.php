<?php
/**
 * Front SEO inspector (0.78.0): a small panel on the public page, for a
 * signed-in person who may edit it, showing what SEOsonar put in the head
 * of that very page: its title, its meta description, whether search
 * engines may index it, its canonical address, the structured data it
 * carries, and its SEO score.
 *
 * It does nothing for a visitor who is not signed in, and nothing at all
 * until it is switched on (Settings, Advanced). It changes none of the
 * tags of the page: it only reads what the page already holds.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Inspector;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Inspector' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

if ( ! is_admin() ) {
	// On the front only, and only when a signed-in editor may see it.
	add_action( 'wp', array( __NAMESPACE__ . '\\Inspector', 'maybe_hook' ) );
}
