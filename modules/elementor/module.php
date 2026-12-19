<?php
/**
 * Elementor: SEOsonar's panel inside the editor of Elementor.
 *
 * A page built with Elementor is not edited on the edit screen of
 * WordPress, where SEOsonar's box stands: it is edited in Elementor's
 * own editor. The same panel is shown there, opened by a button of
 * Elementor's top bar; it reads the page as the editor shows it, saved
 * or not, and it is saved when the page is.
 *
 * Nothing of this module runs unless Elementor opens its editor.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Editor.php';

if ( is_admin() ) {
	add_action( 'elementor/editor/after_enqueue_scripts', array( __NAMESPACE__ . '\\Editor', 'assets' ) );
	add_action( 'elementor/editor/footer', array( __NAMESPACE__ . '\\Editor', 'footer' ) );
	add_action( 'wp_ajax_' . Editor::SAVE, array( __NAMESPACE__ . '\\Editor', 'save' ) );
}
