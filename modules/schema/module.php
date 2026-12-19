<?php
/**
 * Schema module: structured data chosen page by page (article, FAQ,
 * event, how-to, recipe, local business and more), with a default per
 * content type.
 *
 * A public page reads one row of the plugin's table, and only when some
 * page has a choice of its own; nothing is loaded in the browser.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Schema;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Types', 'Data', 'Graph', 'Box', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_filter( 'seosonar_containers', array( __NAMESPACE__ . '\\Graph', 'containers' ), 30, 3 );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Admin', 'sanitize' ), 10, 2 );
add_action( 'deleted_post', array( __NAMESPACE__ . '\\Data', 'forget' ) );

if ( is_admin() ) {
	add_action( 'seosonar_panel_folds', array( __NAMESPACE__ . '\\Box', 'render' ), 10, 2 );
	add_action( 'save_post', array( __NAMESPACE__ . '\\Box', 'save' ), 20, 1 );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
	// With the SEO panel, wherever it is shown: an edit screen, or the editor of a page builder.
	add_action(
		'seosonar_panel_scripts',
		static function () {
			wp_enqueue_script( 'seosonar-schema', SEOSONAR_URL . 'modules/schema/schema.js', array(), SEOSONAR_VERSION, true );
		}
	);
	// The box saved from the editor of a page builder, which does not post the edit form of WordPress.
	add_action(
		'seosonar_box_saved',
		static function ( $object_type, $object_id ) {
			if ( 'post' === $object_type ) {
				Box::save( (int) $object_id );
			}
		},
		10,
		2
	);
}
