<?php
/**
 * AI bots: the list, the owner's choices, the rules of robots.txt and
 * the refusal at the door.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Bots;

use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Two ways of saying no to a crawler.
 *
 * robots.txt: a group of rules names the bot and disallows the whole
 * site. It is a request: a crawler that keeps to the rules obeys it.
 *
 * At the door: a request whose browser name carries the name of a blocked
 * bot gets "403" and no page. Only the bots of the list below can be
 * refused that way, never a name typed by the owner: a name typed wrong
 * could shut the site to its visitors. robots.txt itself is always
 * handed out, so that a bot can read that it is not wanted.
 */
final class Bots {

	const ID = 'bots';

	/**
	 * Most names the owner may add, and the longest one.
	 */
	const MAX_EXTRA  = 30;
	const MAX_LENGTH = 40;

	/**
	 * Names never taken from the owner's box: the crawlers of the search
	 * engines. Blocking one takes the site out of that search engine, and
	 * that is not what this screen is for.
	 */
	const SEARCH_ENGINES = array( 'googlebot', 'bingbot', 'applebot', 'duckduckbot', 'yandexbot', 'yandex', 'baiduspider', 'slurp', 'msnbot', 'googlebot-image', 'adsbot-google', 'mediapartners-google', 'storebot-google', 'google-inspectiontool' );

	/**
	 * The AI bots this screen knows: the name each answers to in
	 * robots.txt, whose it is, what it reads pages for (to train models,
	 * or to answer a question and name its sources), and whether it also
	 * sends that name with its requests. "false": the name is only a
	 * switch read in robots.txt, as Google-Extended, so nothing can be
	 * refused at the door.
	 */
	const LIST = array(
		'gptbot'             => array( 'GPTBot', 'OpenAI', 'training', true ),
		'claudebot'          => array( 'ClaudeBot', 'Anthropic', 'training', true ),
		'google-extended'    => array( 'Google-Extended', 'Google', 'training', false ),
		'applebot-extended'  => array( 'Applebot-Extended', 'Apple', 'training', false ),
		'meta-externalagent' => array( 'meta-externalagent', 'Meta', 'training', true ),
		'amazonbot'          => array( 'Amazonbot', 'Amazon', 'training', true ),
		'bytespider'         => array( 'Bytespider', 'ByteDance', 'training', true ),
		'ccbot'              => array( 'CCBot', 'Common Crawl', 'training', true ),
		'oai-searchbot'      => array( 'OAI-SearchBot', 'OpenAI', 'answers', true ),
		'chatgpt-user'       => array( 'ChatGPT-User', 'OpenAI', 'answers', true ),
		'claude-searchbot'   => array( 'Claude-SearchBot', 'Anthropic', 'answers', true ),
		'claude-user'        => array( 'Claude-User', 'Anthropic', 'answers', true ),
		'perplexitybot'      => array( 'PerplexityBot', 'Perplexity', 'answers', true ),
		'perplexity-user'    => array( 'Perplexity-User', 'Perplexity', 'answers', true ),
	);

	/**
	 * The same list, with what each bot does in words, for the screen.
	 *
	 * @return array<string,array{token:string,owner:string,group:string,agent:bool,what:string}>
	 */
	public static function known(): array {
		$what = array(
			'gptbot'             => __( 'Reads pages to train the models behind ChatGPT.', 'seosonar' ),
			'claudebot'          => __( 'Reads pages to train the Claude models.', 'seosonar' ),
			'google-extended'    => __( 'Tells Google not to use your pages to train Gemini. Google Search is not affected.', 'seosonar' ),
			'applebot-extended'  => __( 'Tells Apple not to use your pages to train its AI models. Siri and Spotlight are not affected.', 'seosonar' ),
			'meta-externalagent' => __( 'Reads pages to train the AI models of Meta.', 'seosonar' ),
			'amazonbot'          => __( 'Reads pages for Alexa and the AI models of Amazon.', 'seosonar' ),
			'bytespider'         => __( 'The crawler of the owner of TikTok, used for its AI models.', 'seosonar' ),
			'ccbot'              => __( 'Builds a public copy of the web that many AI models are trained on.', 'seosonar' ),
			'oai-searchbot'      => __( 'Finds pages for the search of ChatGPT, which links to them.', 'seosonar' ),
			'chatgpt-user'       => __( 'Opens a page when a person asks ChatGPT about it.', 'seosonar' ),
			'claude-searchbot'   => __( 'Finds pages for the search of Claude.', 'seosonar' ),
			'claude-user'        => __( 'Opens a page when a person asks Claude about it.', 'seosonar' ),
			'perplexitybot'      => __( 'Finds pages for the answers of Perplexity, which links to them.', 'seosonar' ),
			'perplexity-user'    => __( 'Opens a page when a person asks Perplexity about it.', 'seosonar' ),
		);
		$out  = array();
		foreach ( self::LIST as $id => $bot ) {
			$out[ $id ] = array(
				'token' => $bot[0],
				'owner' => $bot[1],
				'group' => $bot[2],
				'agent' => $bot[3],
				'what'  => $what[ $id ],
			);
		}
		return $out;
	}

	/**
	 * The owner's choices.
	 *
	 * @return array{block:string[],hard:bool,extra:string[]}
	 */
	public static function settings(): array {
		$stored = Settings::module(
			self::ID,
			array(
				'block' => array(),
				'hard'  => false,
				'extra' => array(),
			)
		);
		$block  = array();
		foreach ( is_array( $stored['block'] ) ? $stored['block'] : array() as $id ) {
			if ( is_string( $id ) && isset( self::LIST[ $id ] ) && ! in_array( $id, $block, true ) ) {
				$block[] = $id;
			}
		}
		return array(
			'block' => $block,
			'hard'  => ! empty( $stored['hard'] ),
			'extra' => self::clean_extra( $stored['extra'] ),
		);
	}

	/**
	 * Names typed by the owner, one per line: letters, digits, dot, dash
	 * and underscore. A search engine, a joker or a name of the list
	 * above is left out.
	 *
	 * @param mixed $raw A text, or a list of names.
	 * @return string[]
	 */
	public static function clean_extra( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\r\n,]+/', $raw );
		}
		$taken = array();
		foreach ( self::LIST as $bot ) {
			$taken[] = strtolower( $bot[0] );
		}
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? $raw : array() as $name ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			$name = trim( $name );
			$low  = strtolower( $name );
			if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._\-]{1,' . ( self::MAX_LENGTH - 1 ) . '}$/', $name ) || in_array( $low, self::SEARCH_ENGINES, true ) || in_array( $low, $taken, true ) || isset( $seen[ $low ] ) ) {
				continue;
			}
			$seen[ $low ] = true;
			$out[]        = $name;
			if ( count( $out ) >= self::MAX_EXTRA ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Cleans what the screen posts. Only what is posted changes.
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

		if ( isset( $input['block'] ) && is_array( $input['block'] ) ) {
			$block = $current['block'];
			foreach ( array_keys( self::LIST ) as $id ) {
				if ( ! array_key_exists( $id, $input['block'] ) ) {
					continue;
				}
				$block = array_values( array_diff( $block, array( $id ) ) );
				if ( wp_validate_boolean( $input['block'][ $id ] ) ) {
					$block[] = $id;
				}
			}
			// Kept in the order of the list, so that robots.txt does not move from one save to the next.
			$current['block'] = array_values( array_intersect( array_keys( self::LIST ), $block ) );
		}
		if ( array_key_exists( 'hard', $input ) ) {
			$current['hard'] = wp_validate_boolean( $input['hard'] );
		}
		if ( array_key_exists( 'extra', $input ) ) {
			$current['extra'] = self::clean_extra( $input['extra'] );
		}
		$modules[ self::ID ] = $current;
		return $modules;
	}

	/**
	 * The names blocked in robots.txt: the chosen bots of the list, then
	 * the names the owner added.
	 *
	 * @return string[]
	 */
	public static function tokens(): array {
		$settings = self::settings();
		$tokens   = array();
		foreach ( $settings['block'] as $id ) {
			$tokens[] = self::LIST[ $id ][0];
		}
		return array_merge( $tokens, $settings['extra'] );
	}

	/**
	 * Whether a robots.txt names a bot in a "User-agent" line of its own.
	 *
	 * @param string $text  robots.txt.
	 * @param string $token Name of the bot.
	 */
	public static function named( string $text, string $token ): bool {
		return 1 === preg_match( '/^[ \t]*User-agent[ \t]*:[ \t]*' . preg_quote( $token, '/' ) . '[ \t]*(?:#.*)?$/mi', $text );
	}

	/**
	 * The group of rules added to a robots.txt, or an empty string. A
	 * bot the text already names keeps the rules written for it there.
	 *
	 * @param string $text robots.txt before the group.
	 */
	public static function group( string $text = '' ): string {
		$lines = array();
		foreach ( self::tokens() as $token ) {
			if ( ! self::named( $text, $token ) ) {
				$lines[] = 'User-agent: ' . $token;
			}
		}
		if ( empty( $lines ) ) {
			return '';
		}
		return "# AI bots blocked with SEOsonar\n" . implode( "\n", $lines ) . "\nDisallow: /\n";
	}

	/**
	 * robots.txt: adds the group, after everything else.
	 *
	 * @param mixed $output robots.txt content.
	 * @param mixed $public Whether the site is public.
	 * @return mixed
	 */
	public static function robots( $output, $public = true ) {
		if ( ! is_string( $output ) ) {
			return $output;
		}
		$group = self::group( $output );
		return '' === $group ? $output : rtrim( $output ) . "\n\n" . $group;
	}

	/**
	 * A front that asks for the files gets a robots.txt as soon as a bot
	 * is blocked, even when the owner wrote no robots.txt of their own.
	 *
	 * @param mixed $wanted Whether a robots.txt is handed to the front.
	 * @return mixed
	 */
	public static function wanted( $wanted ) {
		return $wanted || array() !== self::tokens();
	}

	/**
	 * The blocked bot a browser name belongs to, or an empty string.
	 * Only the bots of the list that send their name are looked for.
	 *
	 * @param string $agent Browser name sent with the request.
	 */
	public static function match( string $agent ): string {
		if ( '' === $agent || strlen( $agent ) > 1000 ) {
			return '';
		}
		foreach ( self::settings()['block'] as $id ) {
			if ( self::LIST[ $id ][3] && 1 === preg_match( '/(?<![A-Za-z0-9])' . preg_quote( self::LIST[ $id ][0], '/' ) . '(?![A-Za-z0-9])/i', $agent ) ) {
				return $id;
			}
		}
		return '';
	}

	/**
	 * Refuses a blocked bot at the door, when the owner asked for it.
	 * Never in the admin, never for robots.txt, never for the tasks
	 * WordPress runs for itself.
	 */
	public static function gate(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || headers_sent() ) {
			return;
		}
		$settings = self::settings();
		if ( ! $settings['hard'] || empty( $settings['block'] ) ) {
			return;
		}
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === self::match( $agent ) ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$mark = strpos( $uri, '?' );
		$path = false === $mark ? $uri : substr( $uri, 0, $mark );
		if ( '/robots.txt' === substr( $path, -11 ) ) {
			return; // The bot reads there that it is not wanted.
		}

		// A page cache must never keep this answer and hand it to a visitor.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches read (WP Super Cache, W3 Total Cache, WP Rocket…); it only means something under that shared name.
			define( 'DONOTCACHEPAGE', true );
		}
		status_header( 403 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store, private' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Vary: User-Agent' );
		echo 'This site does not allow this crawler. See /robots.txt';
		exit;
	}
}
