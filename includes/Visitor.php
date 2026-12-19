<?php
/**
 * The anonymous visitor's point of view.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Tags describe the public page. Whatever is built to be shown to search
 * engines, or stored for everyone, is built as an anonymous visitor sees it:
 * never with the prices or the rights of whoever happens to be asking.
 */
final class Visitor {

	/**
	 * The person at the screen while run() works as a visitor; 0 outside.
	 *
	 * @var int
	 */
	private static $person = 0;

	/**
	 * The person really asking: the logged-in user, even while run() works
	 * as an anonymous visitor. For checks about who may see what the screen
	 * sends (an image picked in the editor), never for what the page shows.
	 */
	public static function person(): int {
		return self::$person > 0 ? self::$person : (int) get_current_user_id();
	}

	/**
	 * Runs a callback as an anonymous visitor, then gives the request back
	 * to its real user, even when the callback fails.
	 *
	 * Callers check permissions before calling this, so stepping down cannot
	 * open anything: it only removes what a logged-in user would see and a
	 * visitor would not.
	 *
	 * @param callable $callback Work to run.
	 * @return mixed What the callback returned.
	 */
	public static function run( callable $callback ) {
		$user_id = (int) get_current_user_id();
		if ( $user_id < 1 ) {
			return $callback();
		}

		$before       = self::$person;
		self::$person = $user_id;
		wp_set_current_user( 0 );
		try {
			return $callback();
		} finally {
			wp_set_current_user( $user_id );
			self::$person = $before;
		}
	}

	/**
	 * Runs a callback as on the public side of the site, then puts the
	 * admin screen back, even when the callback fails.
	 *
	 * Inside the admin, WordPress reads an address differently: a query
	 * is marked "admin" and the home page is never recognised, neither
	 * the list of posts nor the page chosen as front page. An address
	 * looked up from an admin screen must be read as a visitor's request
	 * is, or the answer describes a page that does not exist.
	 *
	 * Only what is_admin() answers changes, and only for the callback.
	 * No hook is fired and the screen object is the one WordPress makes
	 * for its own public side.
	 *
	 * @param callable $callback Work to run.
	 * @return mixed What the callback returned.
	 */
	public static function front( callable $callback ) {
		if ( ! is_admin() || ! class_exists( 'WP_Screen' ) ) {
			return $callback();
		}

		$had    = isset( $GLOBALS['current_screen'] );
		$screen = $had ? $GLOBALS['current_screen'] : null;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- given back in the finally block below.
		$GLOBALS['current_screen'] = \WP_Screen::get( 'front' );
		try {
			return $callback();
		} finally {
			if ( $had ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the screen that was there.
				$GLOBALS['current_screen'] = $screen;
			} else {
				unset( $GLOBALS['current_screen'] );
			}
		}
	}
}
