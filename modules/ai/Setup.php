<?php
/**
 * AI generator: settings, keys, switch.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\AI;

use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The part of the module that exists even while it is off: its settings,
 * its dashboard switch, and the safe keeping of the API keys.
 *
 * Keys never live with the other settings. They have an option of their
 * own, not loaded with every page, sealed with a secret of the site, and
 * no screen, script or REST route ever gets them back.
 */
final class Setup {

	const ID    = 'ai';
	const KEYS  = 'seosonar_ai_keys';
	const USAGE = 'seosonar_ai_usage';
	const VAULT = 'ai';

	/**
	 * Start of the name of the short note kept when a typed key was refused.
	 */
	const REFUSED = 'seosonar_ai_refused_';

	const PROVIDERS = array( 'claude', 'openai', 'gemini' );

	/**
	 * Default settings. The module is off on a new site.
	 */
	const DEFAULTS = array(
		'enabled'      => false,
		'provider'     => 'claude',
		'model_claude' => '',
		'model_openai' => '',
		'model_gemini' => '',
		'write_meta'   => true,
		'write_extra'  => false,
		// The title and the description a page is shared with on social networks (1.3.0).
		'write_social' => false,
	);

	const BOOLEANS = array( 'enabled', 'write_meta', 'write_extra', 'write_social' );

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
		add_filter( 'seosonar_sanitize_modules', array( __CLASS__, 'sanitize' ), 10, 2 );
		add_filter( 'seosonar_dashboard_modules', array( __CLASS__, 'dashboard_module' ) );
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

		require_once __DIR__ . '/Providers.php';
		require_once __DIR__ . '/Generator.php';
		require_once __DIR__ . '/Admin.php';

		Generator::init();
		if ( is_admin() ) {
			require_once __DIR__ . '/Writer.php';
			Admin::init();
			Writer::init();
		}
	}

	/**
	 * Current settings of the module.
	 */
	public static function settings(): array {
		$settings = Settings::module( self::ID, self::DEFAULTS );
		if ( ! in_array( $settings['provider'], self::PROVIDERS, true ) ) {
			$settings['provider'] = 'claude';
		}
		// The extra texts only come on top of the main ones.
		$settings['write_extra']  = ! empty( $settings['write_meta'] ) && ! empty( $settings['write_extra'] );
		$settings['write_social'] = ! empty( $settings['write_meta'] ) && ! empty( $settings['write_social'] );
		return $settings;
	}

	/**
	 * Whether the owner switched the module on.
	 */
	public static function enabled(): bool {
		return ! empty( self::settings()['enabled'] );
	}

	/**
	 * A model name as the services write them: letters, digits, dots,
	 * dashes, underscores and colons.
	 *
	 * @param mixed $raw Value typed.
	 */
	public static function clean_model( $raw ): string {
		$model = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,79}$/', $model ) ? $model : '';
	}

	/**
	 * Sanitises the module's part of the settings. A key typed in the
	 * form is put away in its own option and never kept with the rest.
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
		$current = Settings::module( self::ID, self::DEFAULTS );

		foreach ( self::BOOLEANS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = (bool) wp_validate_boolean( $input[ $key ] );
			}
		}
		if ( isset( $input['provider'] ) && in_array( $input['provider'], self::PROVIDERS, true ) ) {
			$current['provider'] = $input['provider'];
		}
		foreach ( self::PROVIDERS as $provider ) {
			if ( array_key_exists( 'model_' . $provider, $input ) ) {
				$current[ 'model_' . $provider ] = self::clean_model( $input[ 'model_' . $provider ] );
			}
			// A name typed in "Another model" takes the place of the one of the list; a name that cannot be one changes nothing.
			if ( isset( $input[ 'model_other_' . $provider ] ) && '' !== self::clean_model( $input[ 'model_other_' . $provider ] ) ) {
				$current[ 'model_' . $provider ] = self::clean_model( $input[ 'model_other_' . $provider ] );
			}
			if ( ! empty( $input[ 'forget_' . $provider ] ) && wp_validate_boolean( $input[ 'forget_' . $provider ] ) ) {
				if ( ! self::store_key( $provider, '' ) ) {
					\SEOsonar\Settings::mark_failed();
				}
			} elseif ( isset( $input[ 'key_' . $provider ] ) && is_string( $input[ 'key_' . $provider ] ) && '' !== trim( $input[ 'key_' . $provider ] ) ) {
				if ( ! self::store_key( $provider, $input[ 'key_' . $provider ] ) ) {
					// Told once, on the settings screen, to the person who typed it.
					\SEOsonar\Store::set_temp( self::REFUSED . (int) get_current_user_id(), $provider, 120 );
				}
			}
		}
		if ( empty( $current['write_meta'] ) ) {
			$current['write_extra']  = false;
			$current['write_social'] = false;
		}

		$modules[ self::ID ] = array_intersect_key( $current, self::DEFAULTS );
		return $modules;
	}

	/**
	 * Replaces the "planned" line of the dashboard with the module itself.
	 *
	 * @param mixed $modules Modules listed so far.
	 * @return mixed
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$modules[ self::ID ] = array(
			'name'   => __( 'AI generator', 'seosonar' ),
			'text'   => __( 'Titles and descriptions written with Claude, OpenAI or Gemini, on your own key', 'seosonar' ),
			'state'  => self::enabled() ? 'active' : 'inactive',
			'toggle' => self::ID,
		);
		return $modules;
	}

	/*
	 * Keys.
	 */

	/**
	 * Whether a key is kept for a service.
	 *
	 * @param string $provider Service.
	 */
	public static function has_key( string $provider ): bool {
		return '' !== self::key( $provider );
	}

	/**
	 * The key of a service, for the request to that service and nothing else.
	 *
	 * @param string $provider Service.
	 */
	public static function key( string $provider ): string {
		$keys = \SEOsonar\Store::get( self::KEYS, array() );
		if ( ! in_array( $provider, self::PROVIDERS, true ) || ! is_array( $keys ) || empty( $keys[ $provider ] ) || ! is_string( $keys[ $provider ] ) ) {
			return '';
		}
		return \SEOsonar\Vault::open( $keys[ $provider ], self::VAULT );
	}

	/**
	 * Keeps the key of a service, or forgets it when given empty.
	 *
	 * @param string $provider Service.
	 * @param string $key      Key as typed.
	 * @return bool False when the key does not look like one: nothing changes.
	 */
	public static function store_key( string $provider, string $key ): bool {
		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			return false;
		}
		$key  = trim( $key );
		$keys = \SEOsonar\Store::get( self::KEYS, array() );
		$keys = is_array( $keys ) ? array_filter( array_intersect_key( $keys, array_flip( self::PROVIDERS ) ), 'is_string' ) : array();

		if ( '' === $key ) {
			unset( $keys[ $provider ] );
		} elseif ( 1 !== preg_match( '/^[\x21-\x7E]{10,300}$/', $key ) ) {
			return false;
		} else {
			$sealed = \SEOsonar\Vault::seal( $key, self::VAULT );
			if ( '' === $sealed ) {
				return false; // Fail closed: never store a key we cannot encrypt.
			}
			$keys[ $provider ] = $sealed;
		}

		// False too when the database refused (1.3.2): a key is not said kept, or removed, when it is not.
		if ( empty( $keys ) ) {
			return \SEOsonar\Store::erase( self::KEYS );
		}
		if ( false === \SEOsonar\Store::get( self::KEYS, false ) ) {
			return \SEOsonar\Store::add( self::KEYS, $keys, '', false ); // Never loaded with every page.
		}
		return \SEOsonar\Store::set( self::KEYS, $keys, false );
	}

	/*
	 * Usage.
	 */

	/**
	 * Counts one request to a service.
	 *
	 * @param int $input  Tokens sent.
	 * @param int $output Tokens received.
	 */
	public static function count( int $input, int $output ): void {
		$usage = \SEOsonar\Store::get( self::USAGE, array() );
		$usage = is_array( $usage ) ? $usage : array();
		$month = gmdate( 'Y-m' );
		$now   = isset( $usage[ $month ] ) && is_array( $usage[ $month ] ) ? $usage[ $month ] : array();

		$usage[ $month ] = array(
			'requests' => ( isset( $now['requests'] ) ? (int) $now['requests'] : 0 ) + 1,
			'input'    => ( isset( $now['input'] ) ? (int) $now['input'] : 0 ) + max( 0, $input ),
			'output'   => ( isset( $now['output'] ) ? (int) $now['output'] : 0 ) + max( 0, $output ),
		);
		krsort( $usage );
		$usage = array_slice( $usage, 0, 12, true );

		if ( false === \SEOsonar\Store::get( self::USAGE, false ) ) {
			\SEOsonar\Store::add( self::USAGE, $usage, '', false );
		} else {
			\SEOsonar\Store::set( self::USAGE, $usage, false );
		}
	}

	/**
	 * What was used, month by month, the latest first.
	 *
	 * @return array<string,array{requests:int,input:int,output:int}>
	 */
	public static function usage(): array {
		$usage = \SEOsonar\Store::get( self::USAGE, array() );
		$out   = array();
		foreach ( is_array( $usage ) ? $usage : array() as $month => $row ) {
			if ( 1 === preg_match( '/^\d{4}-\d{2}$/', (string) $month ) && is_array( $row ) ) {
				$out[ (string) $month ] = array(
					'requests' => isset( $row['requests'] ) ? (int) $row['requests'] : 0,
					'input'    => isset( $row['input'] ) ? (int) $row['input'] : 0,
					'output'   => isset( $row['output'] ) ? (int) $row['output'] : 0,
				);
			}
		}
		krsort( $out );
		return $out;
	}
}
