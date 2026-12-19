<?php
/**
 * WPBakery Page Builder: SEOsonar's panel inside its front editor.
 *
 * WPBakery has two editors. Its backend editor stands on the edit screen
 * of WordPress, where SEOsonar's box already is. Its front editor is a
 * screen of its own, with the page in a frame and no box of WordPress:
 * the same panel is shown there, opened by a button of WPBakery's top
 * bar; it reads the page as the editor holds it, saved or not, and it is
 * saved when the page is.
 *
 * Nothing of this module runs unless WPBakery opens its front editor.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Wpbakery;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Editor.php';

if ( is_admin() ) {
	add_action( 'vc_frontend_editor_enqueue_js_css', array( __NAMESPACE__ . '\\Editor', 'assets' ) );
	// After WPBakery's own buttons (its SEO one is added at 11).
	add_filter( 'vc_nav_front_controls', array( __NAMESPACE__ . '\\Editor', 'button' ), 20 );
	add_action( 'vc_editor_footer', array( __NAMESPACE__ . '\\Editor', 'footer' ), 20 );
	add_action( 'wp_ajax_' . Editor::SAVE, array( __NAMESPACE__ . '\\Editor', 'save' ) );
}
