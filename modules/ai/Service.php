<?php
/**
 * A small door the Pro tools use to ask the AI service, on the owner's
 * own key and chosen model.
 *
 * The AI writer loads its working classes only when it is switched on;
 * the Pro tools need to ask the service whenever a key is saved, with no
 * switch of their own. This loads what is needed, once, and asks.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\AI;

defined( 'ABSPATH' ) || exit;

/**
 * One place to ask the AI service with the current settings.
 */
final class Service {

	/**
	 * Loads the request classes once, whether or not the writer is on.
	 */
	private static function load(): void {
		if ( ! class_exists( __NAMESPACE__ . '\\Providers', false ) ) {
			require_once __DIR__ . '/Providers.php';
		}
		if ( ! class_exists( __NAMESPACE__ . '\\Generator', false ) ) {
			require_once __DIR__ . '/Generator.php';
		}
	}

	/**
	 * Whether a key is saved for the chosen service.
	 */
	public static function has_key(): bool {
		return Setup::has_key( (string) Setup::settings()['provider'] );
	}

	/**
	 * The name of the chosen service, for a message.
	 */
	public static function provider(): string {
		return (string) Setup::settings()['provider'];
	}

	/**
	 * Asks the service and returns its answer.
	 *
	 * @param string $prompt     What is asked.
	 * @param int    $max_tokens Most tokens the answer may use.
	 * @return array{ok:bool,text:string,input:int,output:int,error:string}
	 */
	public static function ask( string $prompt, int $max_tokens = 1200 ): array {
		self::load();
		$settings = Setup::settings();
		$provider = (string) $settings['provider'];
		return Providers::ask( $provider, Generator::model( $settings ), Setup::key( $provider ), $prompt, $max_tokens, current_user_can( 'manage_options' ) );
	}
}
