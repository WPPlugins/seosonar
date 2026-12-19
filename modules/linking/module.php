<?php
/**
 * Internal links module: in the SEO box, the pages of the site worth
 * linking to, the links of the text and the pages that link here.
 *
 * Admin only: a public page loads nothing of it.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Linking;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Suggest', 'Box' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

if ( is_admin() ) {
	add_action( 'seosonar_panel_folds', array( __NAMESPACE__ . '\\Box', 'render' ), 5, 2 );
	add_action( 'wp_ajax_' . Box::ACTION, array( __NAMESPACE__ . '\\Box', 'ajax' ) );
	// With the SEO panel, wherever it is shown: an edit screen, or the editor of a page builder.
	add_action(
		'seosonar_panel_scripts',
		static function () {
			wp_enqueue_script( 'seosonar-linking', SEOSONAR_URL . 'modules/linking/linking.js', array( 'seosonar-admin' ), SEOSONAR_VERSION, true );
		}
	);
}
