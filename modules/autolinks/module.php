<?php
/**
 * Auto links: a word of the texts becomes a link to the page the owner
 * chose for it.
 *
 * Off until the owner switches it on and writes a rule. The links are
 * added when a text is shown: what is stored in the editor is never
 * changed, so switching the module off takes every link away at once.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Autolinks;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Rules', 'Linker', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Rules', 'sanitize' ), 10, 2 );
add_action( 'seosonar_settings_updated', array( __NAMESPACE__ . '\\Rules', 'store' ), 5, 0 );
// After blocks (9), paragraphs (10) and shortcodes (11) have made the text what the visitor reads.
add_filter( 'the_content', array( __NAMESPACE__ . '\\Linker', 'content' ), 20 );
add_filter( 'woocommerce_short_description', array( __NAMESPACE__ . '\\Linker', 'content' ), 20 );
add_filter( 'term_description', array( __NAMESPACE__ . '\\Linker', 'term' ), 20, 2 );

if ( is_admin() ) {
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
}
