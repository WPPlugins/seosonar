<?php
/**
 * Auto links: the rules the owner wrote.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Autolinks;

use SEOsonar\Meta_Store;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * A rule is a word or a few words, and the address of a page of this
 * site. Addresses outside the site are not taken: this is for the links
 * between the owner's own pages.
 */
final class Rules {

	const ID = 'autolinks';

	/**
	 * Most rules kept, the longest word or phrase, and the most links
	 * one text may get.
	 */
	const MAX_RULES  = 200;
	const MAX_PHRASE = 80;
	const MAX_LINKS  = 20;

	/**
	 * The longest address of a rule. The rules are read with every page:
	 * two hundred of them must stay a small thing to load.
	 */
	const MAX_URL = 500;

	/**
	 * Where the rules are kept: in the plugin's own storage, apart from the
	 * settings, which only hold small values.
	 */
	const OPTION = 'seosonar_autolinks';

	/**
	 * Rules cleaned from a form and not stored yet: they are written once
	 * the settings they came with are saved.
	 *
	 * @var array|null
	 */
	private static $pending = null;

	/**
	 * Where the screen is told how many lines of the last save were left out.
	 */
	const NOTICE = 'seosonar_autolinks_left_';

	/**
	 * The owner's choices.
	 *
	 * @return array{enabled:bool,max:int,rules:array<int,array{phrase:string,url:string}>}
	 */
	public static function settings(): array {
		$stored = Settings::module(
			self::ID,
			array(
				'enabled' => false,
				'max'     => 3,
			)
		);
		$kept   = Store::get( self::OPTION, array() );
		$rules  = array();
		foreach ( is_array( $kept ) ? $kept : array() as $rule ) {
			if ( is_array( $rule ) && isset( $rule['phrase'], $rule['url'] ) && is_string( $rule['phrase'] ) && is_string( $rule['url'] ) && '' !== $rule['phrase'] && '' !== $rule['url'] ) {
				$rules[] = array(
					'phrase' => $rule['phrase'],
					'url'    => $rule['url'],
				);
			}
		}
		return array(
			'enabled' => ! empty( $stored['enabled'] ),
			'max'     => max( 1, min( self::MAX_LINKS, (int) $stored['max'] ) ),
			'rules'   => array_slice( $rules, 0, self::MAX_RULES ),
		);
	}

	/**
	 * Whether links are added: the module is on and has a rule.
	 */
	public static function active(): bool {
		$settings = self::settings();
		return $settings['enabled'] && ! empty( $settings['rules'] );
	}

	/**
	 * The hosts an address may be on: those of WordPress, and the public
	 * one when the site is shown by a separate front.
	 *
	 * @return string[]
	 */
	public static function hosts(): array {
		$hosts  = Resolver::own_hosts();
		$public = wp_parse_url( Settings::public_origin(), PHP_URL_HOST );
		if ( is_string( $public ) && '' !== $public ) {
			$hosts[] = strtolower( $public );
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * A word or a few words, as plain text.
	 *
	 * @param mixed $raw What was typed.
	 */
	public static function clean_phrase( $raw ): string {
		$phrase = Settings::clean_text( $raw, self::MAX_PHRASE );
		// One sign alone would turn half a text into links.
		return mb_strlen( $phrase ) < 2 ? '' : $phrase;
	}

	/**
	 * The address of a page of this site, or an empty string. An address
	 * that starts with "/" is one of this site.
	 *
	 * @param mixed $raw What was typed.
	 */
	public static function clean_url( $raw ): string {
		$url = Meta_Store::sanitize_url( $raw );
		$url = strlen( $url ) > self::MAX_URL ? '' : $url;
		return '' === $url ? '' : self::canonical( $url );
	}

	/**
	 * An address of this site in the one form that is kept: on the
	 * address of WordPress, whatever was typed.
	 *
	 * On a site shown by a separate front, the same page has two
	 * addresses (WordPress's and the front's), and the owner types the
	 * one visitors see. Kept as typed, an address written without
	 * "https://" stayed on "http://", and one typed from its first "/"
	 * was shown back on the address of the admin (seen on 17/11/2026).
	 * So one form is kept, and shown() gives the one to show and to
	 * write in a page. With or without "www." is the same site.
	 *
	 * @param string $url A full address.
	 * @return string The address on WordPress's own host, or empty when it is not one of this site.
	 */
	public static function canonical( string $url ): string {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! is_array( $home ) || empty( $home['host'] ) ) {
			return '';
		}
		$bare = static function ( string $host ): string {
			return (string) preg_replace( '/^www\./', '', strtolower( $host ) );
		};
		if ( ! in_array( $bare( (string) $parts['host'] ), array_map( $bare, self::hosts() ), true ) ) {
			return '';
		}
		$out = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' );
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$out .= '?' . $parts['query'];
		}
		if ( isset( $parts['fragment'] ) && '' !== $parts['fragment'] ) {
			$out .= '#' . $parts['fragment'];
		}
		return $out;
	}

	/**
	 * The address of a rule as visitors see it: the one shown on the
	 * screen and written in a page. A rule kept by an earlier version
	 * (on the front's host, maybe on "http://") is put right on the way.
	 *
	 * @param string $url Address of a rule.
	 */
	public static function shown( string $url ): string {
		$kept = self::canonical( $url );
		$kept = '' !== $kept ? $kept : $url;
		// The mark of a place in the page ("#prices") is kept: the move to the front's address is made without it, then it is put back.
		$mark = strpos( $kept, '#' );
		$tail = false === $mark ? '' : substr( $kept, $mark );
		return Resolver::public_url( false === $mark ? $kept : substr( $kept, 0, $mark ), true ) . $tail;
	}

	/**
	 * Cleans what the screen posts. Only what is posted changes. A line
	 * whose word is empty is a line taken away; a line whose address is
	 * not one of this site is left out, and the screen says how many.
	 *
	 * @param mixed $modules Module settings, cleaned so far.
	 * @param mixed $raw     What was posted.
	 * @return mixed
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

		if ( array_key_exists( 'enabled', $input ) ) {
			$current['enabled'] = wp_validate_boolean( $input['enabled'] );
		}
		if ( array_key_exists( 'max', $input ) && is_scalar( $input['max'] ) ) {
			$current['max'] = max( 1, min( self::MAX_LINKS, (int) $input['max'] ) );
		}
		if ( isset( $input['rules'] ) && is_array( $input['rules'] ) ) {
			$rules = array();
			$seen  = array();
			$left  = 0;
			foreach ( $input['rules'] as $line ) {
				if ( count( $rules ) >= self::MAX_RULES ) {
					break;
				}
				$typed  = is_array( $line ) && isset( $line['phrase'] ) && is_scalar( $line['phrase'] ) ? trim( (string) $line['phrase'] ) : '';
				$where  = is_array( $line ) && isset( $line['url'] ) && is_scalar( $line['url'] ) ? trim( (string) $line['url'] ) : '';
				if ( '' === $typed && '' === $where ) {
					continue; // An empty line: nothing was asked.
				}
				$phrase = self::clean_phrase( $typed );
				$url    = self::clean_url( $where );
				$key    = function_exists( 'mb_strtolower' ) ? mb_strtolower( $phrase, 'UTF-8' ) : strtolower( $phrase );
				if ( '' === $typed ) {
					continue; // The word was emptied: the line is taken away.
				}
				if ( '' === $phrase || '' === $url || isset( $seen[ $key ] ) ) {
					++$left;
					continue;
				}
				$seen[ $key ] = true;
				$rules[]      = array(
					'phrase' => $phrase,
					'url'    => $url,
				);
			}
			self::$pending = $rules;
			if ( $left > 0 && function_exists( 'get_current_user_id' ) ) {
				Store::set_temp( self::NOTICE . (int) get_current_user_id(), $left, 300 );
			}
		}
		$modules[ self::ID ] = array(
			'enabled' => $current['enabled'],
			'max'     => $current['max'],
		);
		return $modules;
	}

	/**
	 * Writes the rules of the form that was just saved. Runs after the
	 * settings are stored, so that rules only cleaned are never written.
	 */
	public static function store(): void {
		if ( null === self::$pending ) {
			return;
		}
		// Loaded with every page while there are rules: reading them costs no query of its own.
		Store::set( self::OPTION, array_slice( self::$pending, 0, self::MAX_RULES ), true );
		self::$pending = null;
	}
}
