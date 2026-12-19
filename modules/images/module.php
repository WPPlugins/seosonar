<?php
/**
 * Image SEO module: alternative text and titles for the images that
 * lack them, readable titles at upload, and the media library filled in
 * one go.
 *
 * On a public page it only adds an attribute to the images WordPress
 * prints: nothing is loaded in the browser, nothing is read elsewhere.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Images;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Alt', 'Library', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_filter( 'wp_content_img_tag', array( __NAMESPACE__ . '\\Alt', 'content_tag' ), 20, 3 );
add_filter( 'wp_get_attachment_image_attributes', array( __NAMESPACE__ . '\\Alt', 'image_attributes' ), 20, 2 );
add_action( 'add_attachment', array( __NAMESPACE__ . '\\Alt', 'uploaded' ) );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Admin', 'sanitize' ), 10, 2 );

if ( is_admin() ) {
	add_action( 'wp_ajax_' . Admin::ACTION, array( __NAMESPACE__ . '\\Admin', 'ajax' ) );
	add_action( 'admin_post_' . Admin::UNDO, array( __NAMESPACE__ . '\\Admin', 'undo' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
	add_action( 'admin_enqueue_scripts', array( __NAMESPACE__ . '\\Admin', 'assets' ), 20 );
}
