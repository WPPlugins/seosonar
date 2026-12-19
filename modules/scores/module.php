<?php
/**
 * Scores: the SEO and Readability score of every page, kept so they can
 * be counted, listed and sorted.
 *
 * A visitor's page loads nothing of this module. Its classes are loaded
 * when a list of content, the dashboard, a scan or a save needs them.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Scores;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Store', 'Scanner', 'Lists', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

// A page that changes is scored again, or goes back to "not scored".
add_action( 'save_post', array( __NAMESPACE__ . '\\Store', 'on_save_post' ), 99, 1 );
// A page saved in the editor of a page builder: that editor saves the text, then SEOsonar's panel is saved by a request of its own.
add_action(
	'seosonar_item_saved',
	static function ( $object_type, $object_id ) {
		if ( 'post' === $object_type ) {
			Store::on_save_post( (int) $object_id );
		}
	},
	10,
	2
);
add_action( 'edited_term', array( __NAMESPACE__ . '\\Store', 'on_save_term' ), 99, 1 );
add_action( 'created_term', array( __NAMESPACE__ . '\\Store', 'on_save_term' ), 99, 1 );
add_action( 'deleted_post', array( __NAMESPACE__ . '\\Store', 'on_delete_post' ), 10, 1 );
add_action( 'delete_term', array( __NAMESPACE__ . '\\Store', 'on_delete_term' ), 10, 1 );

if ( is_admin() ) {
	add_action( 'admin_init', array( __NAMESPACE__ . '\\Store', 'install' ) );
	add_action( 'wp_ajax_seosonar_scan', array( __NAMESPACE__ . '\\Scanner', 'ajax' ) );
	add_action( 'seosonar_dashboard_cards', array( __NAMESPACE__ . '\\Admin', 'card' ) );
	add_action( 'admin_enqueue_scripts', array( __NAMESPACE__ . '\\Admin', 'assets' ), 20 );

	// The columns of the lists: on the list screens, and when a row is saved from "Quick Edit".
	add_action( 'load-edit.php', array( __NAMESPACE__ . '\\Lists', 'init' ) );
	add_action( 'load-edit-tags.php', array( __NAMESPACE__ . '\\Lists', 'init' ) );
	add_action( 'wp_ajax_inline-save', array( __NAMESPACE__ . '\\Lists', 'init' ), 0 );
	add_action( 'wp_ajax_inline-save-tax', array( __NAMESPACE__ . '\\Lists', 'init' ), 0 );
}
