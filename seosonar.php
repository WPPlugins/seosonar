<?php
/**
 * Plugin Name:       SEOsonar – Light SEO, XML Sitemaps, Schema and WooCommerce SEO
 * Description:       Light SEO for WordPress and WooCommerce: titles, descriptions, robots and canonical URLs with three-level inheritance, structured data, sitemaps, and an optional module for headless fronts.
 * Version:           1.11.10
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            NuxWP
 * Author URI:        https://nuxwp.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       seosonar
 * Domain Path:       /languages
 *
 * @package SEOsonar
 */

defined( 'ABSPATH' ) || exit;

define( 'SEOSONAR_VERSION', '1.11.10' );
define( 'SEOSONAR_FILE', __FILE__ );
define( 'SEOSONAR_DIR', plugin_dir_path( __FILE__ ) );
define( 'SEOSONAR_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoloader: SEOsonar\Foo\Bar => includes/Foo/Bar.php.
 * No Composer at runtime, by design.
 */
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'SEOsonar\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		if ( ! preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
			return;
		}
		$file = SEOSONAR_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'SEOsonar\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SEOsonar\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'SEOsonar\\Plugin', 'boot' ) );
