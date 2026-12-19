<?php
/**
 * Headless module: switch, settings and loading.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the module's switch and settings, and loads the rest of the module
 * only when it is switched on.
 */
final class Setup {

	const ID = 'headless';

	/**
	 * Default settings. The module is off on a new site.
	 */
	const DEFAULTS = array(
		'enabled'          => false,
		'front_url'        => '',
		'rest_public'      => false,
		'front_paths'      => array(),
		'trailing_slash'   => 'keep',
		'slash_exceptions' => array(),
		'media_pages'      => false,
		// The route of the front that is told what changed. The secret
		// that signs the messages is kept apart, sealed (Front_Link).
		'refresh_url'      => '',
	);

	/**
	 * Settings stored as booleans.
	 */
	const BOOLEANS = array( 'enabled', 'rest_public', 'media_pages' );

	/**
	 * Settings stored as lists of paths.
	 */
	const LISTS = array( 'front_paths', 'slash_exceptions' );

	/**
	 * Where these settings lived before version 0.5.0, when they were part
	 * of the core: old key => key in this module.
	 */
	const LEGACY = array(
		'site_url_override'      => 'front_url',
		'rest_meta_public'       => 'rest_public',
		'media_pages'            => 'media_pages',
		'front_paths'            => 'front_paths',
		'front_trailing_slash'   => 'trailing_slash',
		'front_slash_exceptions' => 'slash_exceptions',
	);

	/**
	 * Whether the working classes of the module are loaded.
	 *
	 * @var bool
	 */
	private static $loaded = false;

	/**
	 * Registers the few hooks that exist even while the module is off,
	 * then loads the module when it is on.
	 */
	public static function init(): void {
		self::migrate();

		add_filter( 'seosonar_sanitize_modules', array( __CLASS__, 'sanitize' ), 10, 2 );
		add_filter( 'seosonar_public_origin', array( __CLASS__, 'origin' ), 10, 2 );
		add_filter( 'seosonar_dashboard_modules', array( __CLASS__, 'dashboard_module' ) );

		// Switched on a moment ago: start working within the same request.
		add_action( 'seosonar_settings_updated', array( __CLASS__, 'boot' ), 5, 0 );

		self::boot();
	}

	/**
	 * Loads the working classes, once, when the module is switched on.
	 */
	public static function boot(): void {
		if ( self::$loaded || ! self::enabled() ) {
			return;
		}
		self::$loaded = true;

		require_once __DIR__ . '/Urls.php';
		require_once __DIR__ . '/Front_Pages.php';
		require_once __DIR__ . '/Meta_Route.php';
		require_once __DIR__ . '/Front_Link.php';
		require_once __DIR__ . '/Next_Kit.php';
		require_once __DIR__ . '/Admin.php';

		Urls::init();
		Front_Pages::init();
		Meta_Route::init();
		Front_Link::init();

		if ( is_admin() ) {
			Admin::init();
			Next_Kit::init();
		}
	}

	/**
	 * Current settings of the module.
	 */
	public static function settings(): array {
		$settings = Settings::module( self::ID, self::DEFAULTS );
		foreach ( self::LISTS as $list ) {
			if ( ! is_array( $settings[ $list ] ) ) {
				$settings[ $list ] = array();
			}
		}
		return $settings;
	}

	/**
	 * Whether the owner switched the module on.
	 */
	public static function enabled(): bool {
		return ! empty( self::settings()['enabled'] );
	}

	/**
	 * Public address of the site: the front's, when the module is on and
	 * the owner gave one. Reads the settings it is handed, so an address
	 * being saved counts within the request that saves it.
	 *
	 * @param mixed $origin  Address given by an earlier filter.
	 * @param mixed $modules Settings of every module.
	 * @return mixed
	 */
	public static function origin( $origin, $modules = null ) {
		$own = is_array( $modules ) && isset( $modules[ self::ID ] ) && is_array( $modules[ self::ID ] ) ? $modules[ self::ID ] : array();
		if ( empty( $own['enabled'] ) || empty( $own['front_url'] ) || ! is_string( $own['front_url'] ) ) {
			return $origin;
		}
		return $own['front_url'];
	}

	/**
	 * Sanitises the module's part of the settings.
	 *
	 * @param mixed $modules Stored settings of every module.
	 * @param mixed $raw     Raw module settings from the request.
	 * @return array
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( ! is_array( $raw ) || ! isset( $raw[ self::ID ] ) || ! is_array( $raw[ self::ID ] ) ) {
			return $modules;
		}

		$input   = $raw[ self::ID ];
		$current = self::settings();

		foreach ( self::BOOLEANS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = wp_validate_boolean( $input[ $key ] );
			}
		}

		if ( array_key_exists( 'front_url', $input ) ) {
			$current['front_url'] = Settings::sanitize_origin( $input['front_url'] );
		}

		if ( isset( $input['trailing_slash'] ) && in_array( $input['trailing_slash'], array( 'keep', 'remove' ), true ) ) {
			$current['trailing_slash'] = $input['trailing_slash'];
		}

		foreach ( self::LISTS as $list ) {
			if ( array_key_exists( $list, $input ) ) {
				$current[ $list ] = Settings::sanitize_paths( $input[ $list ] );
			}
		}

		// The link with the front is read here even on the save that switches the module on.
		require_once __DIR__ . '/Front_Link.php';
		$current = Front_Link::sanitize( $current, $input );

		$modules[ self::ID ] = $current;
		return $modules;
	}

	/**
	 * Lists the module on the dashboard, with its switch, after the
	 * modules that are always there.
	 *
	 * @param mixed $modules Modules.
	 * @return array
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$entry = array(
			self::ID => array(
				'name'   => __( 'Headless', 'seosonar' ),
				'text'   => __( 'For a front built apart from WordPress (Next.js, Nuxt…): public address, REST route, front-only pages', 'seosonar' ),
				'state'  => self::enabled() ? 'active' : 'inactive',
				'toggle' => self::ID,
			),
		);

		// Right before the first module that is only planned.
		$position = 0;
		foreach ( $modules as $module ) {
			if ( is_array( $module ) && isset( $module['state'] ) && 'planned' === $module['state'] ) {
				break;
			}
			++$position;
		}
		return array_slice( $modules, 0, $position, true ) + $entry + array_slice( $modules, $position, null, true );
	}

	/**
	 * Moves the headless settings saved by versions before 0.5.0, when they
	 * were core settings, into this module. A site that was using them
	 * keeps working as it did: the module comes switched on.
	 *
	 * Runs on every load until done; the check is one look into an option
	 * WordPress has already loaded.
	 */
	public static function migrate(): void {
		$stored = \SEOsonar\Store::get( Settings::OPTION, array() );
		if ( ! is_array( $stored ) || empty( array_intersect_key( $stored, self::LEGACY ) ) ) {
			return;
		}

		$modules = isset( $stored['modules'] ) && is_array( $stored['modules'] ) ? $stored['modules'] : array();

		if ( ! isset( $modules[ self::ID ] ) ) {
			$own = self::DEFAULTS;

			$own['front_url']        = Settings::sanitize_origin( isset( $stored['site_url_override'] ) ? $stored['site_url_override'] : '' );
			$own['rest_public']      = ! empty( $stored['rest_meta_public'] );
			$own['media_pages']      = ! empty( $stored['media_pages'] );
			$own['front_paths']      = Settings::sanitize_paths( isset( $stored['front_paths'] ) ? $stored['front_paths'] : array() );
			$own['slash_exceptions'] = Settings::sanitize_paths( isset( $stored['front_slash_exceptions'] ) ? $stored['front_slash_exceptions'] : array() );
			$own['trailing_slash']   = isset( $stored['front_trailing_slash'] ) && 'remove' === $stored['front_trailing_slash'] ? 'remove' : 'keep';

			$own['enabled'] = '' !== $own['front_url'] || $own['rest_public'] || ! empty( $own['front_paths'] ) || 'remove' === $own['trailing_slash'];

			$modules[ self::ID ] = $own;
		}

		$stored            = array_diff_key( $stored, self::LEGACY );
		$stored['modules'] = $modules;

		\SEOsonar\Store::set( Settings::OPTION, $stored, true );
		Settings::flush();
	}
}
