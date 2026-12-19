<?php
/**
 * Password lock (1.0.0): a password on the SEOsonar settings, on top of the
 * WordPress roles. It covers the settings screens, never the SEO box on a post.
 * The password and the secret answer are only ever kept hashed.
 *
 * Switched off until the owner sets a password and switches it on.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Lock;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Lock', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_filter( 'seosonar_settings_locked', array( __NAMESPACE__ . '\\Lock', 'gate' ) );

if ( is_admin() ) {
	add_action( 'admin_init', array( __NAMESPACE__ . '\\Lock', 'shield' ), 0 );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_action( 'seosonar_render_lock', array( __NAMESPACE__ . '\\Admin', 'render_lock' ), 10, 1 );
	add_action( 'admin_post_' . Admin::UNLOCK, array( __NAMESPACE__ . '\\Admin', 'unlock' ) );
	add_action( 'admin_post_' . Admin::RECOVER, array( __NAMESPACE__ . '\\Admin', 'recover' ) );
	add_action( 'admin_post_' . Admin::SAVE, array( __NAMESPACE__ . '\\Admin', 'save' ) );
	add_action( 'admin_post_' . Admin::NOW, array( __NAMESPACE__ . '\\Admin', 'lock_now' ) );
	add_action( 'seosonar_header_actions', array( __NAMESPACE__ . '\\Admin', 'header_button' ) );
	add_action( 'wp_ajax_' . Admin::UNLOCK_AJAX, array( __NAMESPACE__ . '\\Admin', 'unlock_ajax' ) );
	add_action( 'wp_ajax_' . Admin::RECOVER_AJAX, array( __NAMESPACE__ . '\\Admin', 'recover_ajax' ) );
	add_filter( 'seosonar_lock_active', array( __NAMESPACE__ . '\\Lock', 'filter_active' ) );
	add_filter( 'seosonar_lock_password_ok', array( __NAMESPACE__ . '\\Lock', 'filter_password_ok' ), 10, 2 );
}
