<?php
/**
 * The plugin's icon.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The icon as vector shapes written in the code: about one kilobyte, sharp
 * at any size, and no image file to load.
 */
final class Brand {

	/**
	 * The three colours of the logo (0.49.0): the gauge in the dark blue of
	 * the name, the magnifier in orange, the rising arrow in green.
	 */
	const NAVY   = '#233c6b';
	const ORANGE = '#f9aa33';
	const GREEN  = '#75b443';

	/**
	 * The three parts of the drawing: the gauge, the magnifier at its
	 * centre, the rising arrow. Together they are the one-colour icon.
	 */
	const ARC   = 'M71.8 32.7L64.3 25L63 26.5A32.6 32.6 0 0 0 23.3 77.5L15.1 85.8A44.1 44.1 0 1 1 78.6 24.4zM75 69.4A32.6 32.6 0 0 0 76.7 43.2L84.8 33.1A44.1 44.1 0 0 1 83.5 77.9z';
	const GLASS = 'M76.2 79.2A3.7 3.7 0 0 1 71 84.4L56.4 69.9A18.6 18.6 0 1 1 54 37.5L49.1 43.5A11.2 11.2 0 1 0 56.7 50.6L61.8 44.4A18.6 18.6 0 0 1 61.6 64.6z';
	const ARROW = 'M71.9 36.6L82.6 23.4L78.1 19.6L94 14.4L91.7 31L86.7 26.8L72.3 44.6L64.7 36.8L48.2 57A2.7 2.7 0 0 1 44 53.7L64.4 28.8z';

	/**
	 * The drawing in one piece, for the one-colour version.
	 */
	const PATH = self::ARROW . self::ARC . self::GLASS;

	/**
	 * One-colour version for the admin menu: the same drawing. Filled shapes
	 * only, one fill on the root: WordPress tints menu icons by rewriting
	 * fill attributes.
	 */
	const MENU = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96" width="20" height="20" fill="black"><path d="' . self::PATH . '"/></svg>';

	/**
	 * The colour version as SVG markup: the gauge, the magnifier and the
	 * arrow, each in its colour. Nothing in it comes from a request.
	 *
	 * @param string $attributes Attributes of the root, written in the code.
	 */
	private static function colour( string $attributes ): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"' . $attributes . '>'
			. '<path fill="' . self::NAVY . '" d="' . self::ARC . '"/>'
			. '<path fill="' . self::ORANGE . '" d="' . self::GLASS . '"/>'
			. '<path fill="' . self::GREEN . '" d="' . self::ARROW . '"/>'
			. '</svg>';
	}

	/**
	 * The colour icon as inline SVG markup.
	 *
	 * @param int $size Size in pixels.
	 */
	public static function logo( int $size = 30 ): string {
		$size = max( 16, min( 512, $size ) );
		return self::colour( sprintf( ' width="%1$d" height="%1$d" aria-hidden="true" focusable="false"', $size ) );
	}

	/**
	 * The colour icon as a data URI, for a CSS background (the title of the
	 * box on the edit screen, the head of the product tabs).
	 */
	public static function data_uri(): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- an SVG inside a CSS background.
		return 'data:image/svg+xml;base64,' . base64_encode( self::colour( '' ) );
	}

	/**
	 * The menu icon as a data URI.
	 */
	public static function menu_icon(): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the format WordPress asks for SVG menu icons.
		return 'data:image/svg+xml;base64,' . base64_encode( self::MENU );
	}
}
