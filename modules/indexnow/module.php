<?php
/**
 * Instant indexing: tells search engines of IndexNow (Bing, Yandex,
 * Seznam, Naver and others) a minute after a page is published, changed,
 * moved or removed.
 *
 * Switched off until the owner switches it on. When on, a public page
 * only answers the key file at its own address; nothing else of the
 * module runs while a page is served.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Indexnow;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		if ( in_array( $name, array( 'Key', 'Ping', 'Admin' ), true ) ) {
			require_once __DIR__ . '/' . $name . '.php';
		}
	}
);

add_action( 'init', array( __NAMESPACE__ . '\\Key', 'serve' ), 1 );
add_action( Ping::EVENT, array( __NAMESPACE__ . '\\Ping', 'cron_send' ) );
add_filter( 'seosonar_sanitize_modules', array( __NAMESPACE__ . '\\Admin', 'sanitize' ), 10, 2 );
add_filter( 'seosonar_front_files', array( __NAMESPACE__ . '\\Key', 'front_files' ) );
add_action( 'seosonar_indexnow_notify', array( __NAMESPACE__ . '\\Ping', 'notify' ), 10, 1 );
register_deactivation_hook( SEOSONAR_FILE, array( __NAMESPACE__ . '\\Ping', 'unschedule' ) );

// Changes, wherever they are made: the editor, a list, the REST API,
// WooCommerce, a scheduled post going online.
add_action( 'wp_trash_post', array( __NAMESPACE__ . '\\Ping', 'before_post' ), 1, 1 );
add_action( 'pre_post_update', array( __NAMESPACE__ . '\\Ping', 'before_post' ), 1, 1 );
add_action( 'wp_after_insert_post', array( __NAMESPACE__ . '\\Ping', 'after_post' ), 20, 4 );
add_action( 'before_delete_post', array( __NAMESPACE__ . '\\Ping', 'deleting_post' ), 10, 2 );
add_action( 'edit_terms', array( __NAMESPACE__ . '\\Ping', 'before_term' ), 1, 2 );
add_action( 'saved_term', array( __NAMESPACE__ . '\\Ping', 'after_term' ), 20, 3 );
add_action( 'pre_delete_term', array( __NAMESPACE__ . '\\Ping', 'deleting_term' ), 10, 2 );

if ( is_admin() ) {
	add_action( 'seosonar_settings_updated', array( __NAMESPACE__ . '\\Admin', 'switched_on' ), 20, 0 );
	add_action( 'admin_post_' . Admin::ACTION, array( __NAMESPACE__ . '\\Admin', 'handle' ) );
	add_action( 'admin_post_' . Admin::HAND, array( __NAMESPACE__ . '\\Admin', 'hand' ) );
	add_action( 'admin_post_' . Admin::ONE, array( __NAMESPACE__ . '\\Admin', 'one' ) );
	add_filter( 'seosonar_admin_pages', array( __NAMESPACE__ . '\\Admin', 'pages' ) );
	add_filter( 'seosonar_dashboard_modules', array( __NAMESPACE__ . '\\Admin', 'dashboard_module' ) );
	add_action( 'current_screen', array( __NAMESPACE__ . '\\Admin', 'list_hooks' ) );
	add_action( 'admin_notices', array( __NAMESPACE__ . '\\Admin', 'list_notice' ) );
}
