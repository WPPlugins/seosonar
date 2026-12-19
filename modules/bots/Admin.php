<?php
/**
 * AI bots: the screen, under Tools.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Bots;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Roles;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One switch per bot, in two groups that do not have the same cost for
 * the site: bots that read to train models bring no visitor, bots that
 * read to answer a question link to the page they read.
 */
final class Admin {

	const SLUG = 'seosonar-bots';

	/**
	 * Adds the screen.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'AI bots', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => true,
				'order'    => 56,
				'group'    => 'tools',
			);
		}
		return $pages;
	}

	/**
	 * Lists this part on the dashboard.
	 *
	 * @param mixed $modules Modules listed so far.
	 * @return mixed
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$modules['bots'] = array(
			'name'  => __( 'AI bot blocker', 'seosonar' ),
			'text'  => __( 'Choose which AI crawlers may read your content', 'seosonar' ),
			'state' => array() !== Bots::tokens() ? 'active' : 'inactive',
			'link'  => Settings_Page::url( self::SLUG ),
		);
		return $modules;
	}

	/**
	 * Whether a real robots.txt file stands in the folder of the site:
	 * the server then sends that file and WordPress never sees the request.
	 */
	public static function real_file(): bool {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$root = (string) get_home_path();
		return '' !== $root && @is_file( rtrim( $root, '/\\' ) . '/robots.txt' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a folder the server may not let PHP read.
	}

	/**
	 * Prints the switches of one group.
	 *
	 * @param string $group    training or answers.
	 * @param array  $settings The owner's choices.
	 */
	private static function switches( string $group, array $settings ): void {
		$name = 'seosonar[modules][' . Bots::ID . '][block]';
		foreach ( Bots::known() as $id => $bot ) {
			if ( $group !== $bot['group'] ) {
				continue;
			}
			Settings_Page::switch_row(
				$name . '[' . $id . ']',
				in_array( $id, $settings['block'], true ),
				/* translators: 1: name of a crawler, e.g. GPTBot, 2: the company it belongs to. */
				sprintf( __( '%1$s (%2$s)', 'seosonar' ), $bot['token'], $bot['owner'] ),
				$bot['what'],
				'',
				array( __( 'Blocked', 'seosonar' ), __( 'Not blocked', 'seosonar' ) )
			);
		}
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! Roles::settings() ) {
			return;
		}
		$settings = Bots::settings();
		$name     = 'seosonar[modules][' . Bots::ID . ']';
		$tokens   = Bots::tokens();

		if ( self::real_file() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A real robots.txt file stands in the folder of this site: your server sends that file, and the rules chosen here cannot be added to it. Remove or rename the file, or copy the rules shown at the bottom of this screen into it.', 'seosonar' ) . '</p></div>';
		}

		Settings_Page::card_open(
			__( 'Bots that read to train AI models', 'seosonar' ),
			__( 'They copy the text of your pages to train AI models, and send you no visitor in return. Blocking them changes nothing to your place in Google or Bing.', 'seosonar' ),
			'ai-bots'
		);
		self::switches( 'training', $settings );
		Settings_Page::card_close();

		Settings_Page::card_open(
			__( 'Bots that read to answer a question', 'seosonar' ),
			__( 'They open a page to answer someone, in ChatGPT, Claude or Perplexity, and link to it. Blocking them takes your pages out of those answers: do it only if that is what you want.', 'seosonar' ),
			'ai-bots'
		);
		self::switches( 'answers', $settings );
		Settings_Page::card_close();

		Settings_Page::card_open(
			__( 'Other bots', 'seosonar' ),
			__( 'A bot that is not in the lists above: type the name it answers to in robots.txt, one per line.', 'seosonar' ),
			'ai-bots'
		);
		Settings_Page::field_open( __( 'Names', 'seosonar' ), 'nx-bots-extra' );
		echo '<textarea id="nx-bots-extra" class="large-text code" rows="4" name="' . esc_attr( $name . '[extra]' ) . '" spellcheck="false">' . esc_textarea( implode( "\n", $settings['extra'] ) ) . '</textarea>';
		Settings_Page::field_close(
			sprintf(
				/* translators: %d: a number of names. */
				__( 'Letters, digits, dots and dashes; %d names at most. The crawlers of search engines (Googlebot, Bingbot…) are never taken here: blocking one would take your site out of that search engine.', 'seosonar' ),
				Bots::MAX_EXTRA
			)
		);
		Settings_Page::card_close();

		Settings_Page::card_open(
			__( 'How they are blocked', 'seosonar' ),
			__( 'SEOsonar adds a rule for each blocked bot to your robots.txt. That is a request: the bots of the large companies keep to it, a bot that ignores the rules does not.', 'seosonar' ),
			'ai-bots'
		);
		Settings_Page::switch_row(
			$name . '[hard]',
			$settings['hard'],
			__( 'Also refuse them at the door', 'seosonar' ),
			__( 'A blocked bot that still asks for a page gets "403 Forbidden" and no content. It works for the bots of the two lists that give their name with each request; Google-Extended, Applebot-Extended and the names you typed are only read in robots.txt. A page kept by a cache, or shown by a separate front, is sent before WordPress can refuse.', 'seosonar' )
		);

		$group = Bots::group();
		echo '<div class="nx-bots-rules">';
		if ( '' === $group ) {
			echo '<p class="description">' . esc_html__( 'No bot is blocked: nothing is added to robots.txt.', 'seosonar' ) . '</p>';
		} else {
			echo '<p class="nx-bots-rules-title">' . esc_html__( 'Added at the end of your robots.txt:', 'seosonar' ) . '</p>';
			echo '<pre class="nx-bots-pre">' . esc_html( $group ) . '</pre>';
			printf(
				'<p class="description">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a></p>',
				esc_html__( 'A bot your own robots.txt already names keeps the rules you wrote for it.', 'seosonar' ),
				esc_url( home_url( '/robots.txt' ) ),
				esc_html__( 'View robots.txt', 'seosonar' )
			);
		}
		if ( '' !== Settings::public_origin() && ! empty( $tokens ) ) {
			echo '<p class="description">' . esc_html__( 'This site is shown by a separate front: the front hands out the robots.txt it reads from SEOsonar, with these rules in it.', 'seosonar' ) . '</p>';
		}
		echo '</div>';
		Settings_Page::card_close();
	}
}
