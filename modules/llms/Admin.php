<?php
/**
 * llms.txt: its screen under "Tools".
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Llms;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Front_Map;
use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Screen, saving and the owner's buttons.
 */
final class Admin {

	const SLUG   = 'seosonar-llms';
	const ACTION = 'seosonar_llms';
	const SAID   = 'seosonar_llms_said_';
	const DOS    = array( 'build', 'check' );

	/**
	 * True when this save switched the module on.
	 *
	 * @var bool
	 */
	private static $just_on = false;

	/**
	 * True when this save changed the settings of this module.
	 *
	 * @var bool
	 */
	private static $saved = false;

	/**
	 * Adds the screen, under "Tools".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'llms.txt', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => false,
				'order'    => 55,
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
		$modules['llms'] = array(
			'name'  => __( 'llms.txt', 'seosonar' ),
			'text'  => __( 'A map of your site for AI assistants such as ChatGPT, Claude and Perplexity', 'seosonar' ),
			'state' => Build::settings()['enabled'] ? 'active' : 'inactive',
			// On or off at once, with what is listed by default: a switch on the dashboard (1.1.0).
			'toggle' => Build::ID,
		);
		return $modules;
	}

	/**
	 * Lines typed in a box, as addresses of this site.
	 *
	 * @param mixed $raw  Text of the box.
	 * @param int   $max  Most kept.
	 * @param int   $left Lines left out, counted.
	 * @return string[]
	 */
	private static function addresses( $raw, int $max, int &$left ): array {
		$lines = is_string( $raw ) ? preg_split( '/[\r\n]+/', $raw ) : array();
		$out   = array();
		foreach ( array_slice( is_array( $lines ) ? $lines : array(), 0, 500 ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$url = Build::address( $line );
			if ( '' === $url || strlen( $url ) > 300 ) {
				++$left;
			} elseif ( ! in_array( $url, $out, true ) ) {
				$out[] = $url;
			}
		}
		return array_slice( $out, 0, $max );
	}

	/**
	 * Cleans what the screen posts.
	 *
	 * @param mixed $modules Module settings, cleaned so far.
	 * @param mixed $raw     What was posted.
	 * @return mixed
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( ! is_array( $raw ) || ! isset( $raw[ Build::ID ] ) || ! is_array( $raw[ Build::ID ] ) ) {
			return $modules;
		}
		$input   = $raw[ Build::ID ];
		$current = Build::settings();
		$was_on  = $current['enabled'];
		$known   = array_keys( Build::types() );

		foreach ( array( 'enabled', 'shop', 'front', 'full' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = wp_validate_boolean( $input[ $key ] );
			}
		}
		if ( array_key_exists( 'summary', $input ) ) {
			$current['summary'] = Settings::clean_text( $input['summary'], 300 );
		}
		foreach ( array(
			'limit'      => Build::MAX_LIMIT,
			'full_limit' => Build::MAX_FULL,
		) as $key => $max ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = max( 1, min( $max, absint( $input[ $key ] ) ) );
			}
		}
		if ( ! empty( $input['types_shown'] ) ) {
			$posted               = isset( $input['types'] ) && is_array( $input['types'] ) ? array_filter( $input['types'], 'is_string' ) : array();
			$current['types']     = array_values( array_intersect( $known, $posted ) );
			$current['types_set'] = true;
		}
		if ( ! empty( $input['full_types_shown'] ) ) {
			$posted                = isset( $input['full_types'] ) && is_array( $input['full_types'] ) ? array_filter( $input['full_types'], 'is_string' ) : array();
			$current['full_types'] = array_values(
				array_filter(
					array_intersect( $known, $posted ),
					static function ( $key ) {
						return 0 === strpos( $key, 'post:' );
					}
				)
			);
		}
		$left = 0;
		if ( array_key_exists( 'main', $input ) ) {
			$current['main'] = self::addresses( $input['main'], Build::MAX_LIST, $left );
		}
		if ( array_key_exists( 'skip', $input ) ) {
			$current['skip'] = self::addresses( $input['skip'], Build::MAX_SKIP, $left );
		}
		// The addresses ticked on the screen (1.3.8): each was shown by its name, with what the tick means. Only an
		// address still in the list can be vouched for: taken out and typed again, it is asked again.
		$said = ! empty( $input['vouched_shown'] )
			? ( isset( $input['vouched'] ) && is_array( $input['vouched'] ) ? array_values( array_filter( $input['vouched'], 'is_string' ) ) : array() )
			: array_merge( $current['vouched'], array_filter( array_map( array( Build::class, 'address' ), $current['vouched'] ) ) );
		$current['vouched'] = array_values(
			array_filter(
				$current['main'],
				static function ( $line ) use ( $said ) {
					return in_array( $line, $said, true ) || in_array( Build::address( $line ), $said, true );
				}
			)
		);
		if ( array_key_exists( 'intro', $input ) ) {
			// Several lines: kept beside the settings, which hold one line each.
			Store::set( Build::INTRO, Build::clean_intro( $input['intro'] ), false );
		}
		if ( $left > 0 ) {
			self::say(
				false,
				sprintf(
					/* translators: %s: number of lines. */
					_n( '%s line was left out: it is not an address of this site.', '%s lines were left out: they are not addresses of this site.', $left, 'seosonar' ),
					number_format_i18n( $left )
				)
			);
		}
		self::$just_on = ! $was_on && $current['enabled'];
		self::$saved   = true;
		if ( $was_on && ! $current['enabled'] ) {
			Build::unschedule();
		}
		$modules[ Build::ID ] = $current;
		return $modules;
	}

	/**
	 * After a save: the files are made again at once when this screen was
	 * saved, a few minutes later when another setting changed. Switched on
	 * for the first time, the public address is checked, and the files are
	 * written in the folder of the site when the server hands out .txt
	 * files itself.
	 */
	public static function after_save(): void {
		if ( ! self::$saved ) {
			Build::soon();
			return;
		}
		self::$saved = false;
		// Each address of the main pages is tied to its page now, by someone who sees every page (1.3.7).
		Build::bind_main( Build::settings()['main'] );
		if ( ! Build::settings()['enabled'] ) {
			/** This action is documented in modules/llms/Build.php */
			do_action( 'seosonar_llms_changed' );
			do_action( 'seosonar_front_files_changed' ); // llms.txt is no longer served.
			return;
		}
		Build::rebuild();
		if ( ! self::$just_on ) {
			return;
		}
		self::$just_on = false;
		if ( '' !== Settings::public_origin() || '' !== Build::blocked() ) {
			return;
		}
		$state = Files::check();
		if ( $state['ok'] ) {
			return;
		}
		/**
		 * Lets an add-on answer when the address of llms.txt is not found on this server.
		 *
		 * @param array|null $said  Null: nothing was done. Else array{ok:bool,text:string}, said to the owner.
		 * @param array      $state The check, as Files::check() returns it.
		 */
		$said = apply_filters( 'seosonar_llms_missing', null, $state );
		if ( is_array( $said ) && isset( $said['ok'], $said['text'] ) && is_string( $said['text'] ) ) {
			self::say( (bool) $said['ok'], $said['text'] );
			return;
		}
		self::say( false, $state['note'] );
	}

	/**
	 * Keeps a message for the person who acted.
	 *
	 * @param bool   $ok   Good news or not.
	 * @param string $text Message.
	 */
	public static function say( bool $ok, string $text ): void {
		Store::set_temp(
			self::SAID . (int) get_current_user_id(),
			array(
				'ok'   => $ok,
				'text' => $text,
			),
			120
		);
	}

	/**
	 * The owner's buttons.
	 */
	public static function handle(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( ! in_array( $do, self::DOS, true ) ) {
			wp_die( esc_html__( 'This action is not known.', 'seosonar' ), 400 );
		}
		check_admin_referer( self::ACTION . '_' . $do );
		switch ( $do ) {
			case 'build':
				$state = Build::rebuild();
				/* translators: 1: number of links, 2: a duration in seconds. */
				self::say( true, sprintf( __( 'llms.txt was made again: %1$s links, in %2$s s.', 'seosonar' ), number_format_i18n( $state['lines'] ), number_format_i18n( $state['seconds'], 1 ) ) );
				break;
			case 'check':
				$state = Files::check();
				self::say( $state['ok'], $state['note'] );
				break;
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/**
	 * A link of the owner's buttons.
	 *
	 * @param string $do What to do.
	 */
	private static function link( string $do ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'do'     => $do,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $do
		);
	}

	/**
	 * A box of addresses.
	 *
	 * @param string   $name  Field name.
	 * @param string   $id    Field ID.
	 * @param string[] $lines Addresses.
	 * @param int      $rows  Height.
	 */
	private static function box( string $name, string $id, array $lines, int $rows ): void {
		echo '<textarea class="large-text code" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="' . (int) $rows . '" spellcheck="false" placeholder="' . esc_attr( '/shop/' ) . '">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
	}

	/**
	 * Under the list of main pages: the addresses left out of llms.txt, and
	 * why (1.3.8). An address WordPress knows no public page for is listed
	 * only when ticked here: the person says, address by address, that the
	 * front or another tool serves it.
	 *
	 * @param string $name Name of the fields of the module.
	 */
	private static function render_main_report( string $name ): void {
		$report = Build::main_report();
		$hidden = array_keys( $report, 'hidden', true );
		$asked  = array_keys( array_intersect( $report, array( 'unknown', 'vouched' ) ) );
		$cut    = array_keys( array_intersect( $report, array( 'trimmed', 'exact' ) ) );
		if ( array() === $hidden && array() === $asked && array() === $cut ) {
			return;
		}
		echo '<div class="nx-field nx-llms-main-report"><div class="nx-field-label"></div><div class="nx-field-control">';
		if ( array() !== $hidden ) {
			echo '<p class="description"><strong>' . esc_html__( 'Left out of llms.txt: the page at this address is not public, or is kept out of search engines.', 'seosonar' ) . '</strong></p><ul class="nx-llms-left">';
			foreach ( $hidden as $url ) {
				echo '<li><code>' . esc_html( $url ) . '</code></li>';
			}
			echo '</ul>';
		}
		if ( array() !== $asked || array() !== $cut ) {
			echo '<input type="hidden" name="' . esc_attr( $name . '[vouched_shown]' ) . '" value="1" />';
		}
		if ( array() !== $cut ) {
			// 1.3.9: an address typed with parameters is listed without them, unless that very address is ticked.
			echo '<fieldset class="nx-checks nx-llms-exact"><legend class="description"><strong>' . esc_html__( 'These addresses are listed in llms.txt without what follows the "?" or the "#": only the page itself was checked. Tick an address to list it exactly as typed.', 'seosonar' ) . '</strong></legend>';
			foreach ( $cut as $url ) {
				echo '<label class="nx-inline"><input type="checkbox" name="' . esc_attr( $name . '[vouched][]' ) . '" value="' . esc_attr( $url ) . '"' . checked( 'exact' === $report[ $url ], true, false ) . ' /> <code>' . esc_html( $url ) . '</code></label><br />';
			}
			echo '</fieldset>';
		}
		if ( array() !== $asked ) {
			echo '<fieldset class="nx-checks nx-llms-vouch"><legend class="description"><strong>' . esc_html__( 'WordPress knows no public page at these addresses, so they are left out of llms.txt. Tick an address only if your front or another tool really shows a public page there.', 'seosonar' ) . '</strong></legend>';
			foreach ( $asked as $url ) {
				echo '<label class="nx-inline"><input type="checkbox" name="' . esc_attr( $name . '[vouched][]' ) . '" value="' . esc_attr( $url ) . '"' . checked( 'vouched' === $report[ $url ], true, false ) . ' /> <code>' . esc_html( $url ) . '</code></label><br />';
			}
			echo '</fieldset>';
		}
		echo '</div></div>';
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			return;
		}
		$settings = Build::settings();
		$name     = 'seosonar[modules][' . Build::ID . ']';
		$types    = Build::types();
		$blocked  = Build::blocked();

		$said_key = self::SAID . (int) get_current_user_id();
		$said     = Store::get_temp( $said_key );
		if ( is_array( $said ) && isset( $said['text'] ) && is_string( $said['text'] ) ) {
			Store::delete_temp( $said_key );
			echo '<div class="notice ' . ( ! empty( $said['ok'] ) ? 'notice-success' : 'notice-error' ) . ' is-dismissible" data-nx-report="' . esc_attr( Settings_Page::report_json( ! empty( $said['ok'] ), __( 'llms.txt', 'seosonar' ), array( $said['text'] ) ) ) . '"><p>' . esc_html( $said['text'] ) . '</p></div>';
		}
		if ( $settings['enabled'] && '' !== $blocked ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $blocked ) . '</p></div>';
		}
		/**
		 * Fires under the notices of the llms.txt screen.
		 *
		 * @param array $settings Settings of llms.txt.
		 */
		do_action( 'seosonar_llms_notices', $settings );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nx-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Settings_Page::ACTION ) . '" />';
		echo '<input type="hidden" name="seosonar_page" value="' . esc_attr( self::SLUG ) . '" />';
		wp_nonce_field( Settings_Page::ACTION );

		Settings_Page::card_open( __( 'A map of your site for AI assistants', 'seosonar' ), __( 'ChatGPT, Claude, Perplexity, Gemini and other assistants read a short file, llms.txt, to learn what a site is and which pages count, before they quote it or send someone to it. SEOsonar writes it for you from your pages, their SEO descriptions and, in a shop, prices and stock, and keeps it up to date.', 'seosonar' ), 'llms' );
		Settings_Page::switch_row(
			$name . '[enabled]',
			$settings['enabled'],
			__( 'llms.txt', 'seosonar' ),
			__( 'Pages that search engines may index are listed. Pages set to noindex, hidden by a password or pointing to another address are left out.', 'seosonar' )
		);
		if ( $settings['enabled'] ) {
			// The proof that it works, right under the switch that turns it on.
			self::render_file( $blocked );
		}
		Settings_Page::field_open( __( 'Summary', 'seosonar' ), 'nx-llms-summary' );
		echo '<input type="text" class="large-text" id="nx-llms-summary" name="' . esc_attr( $name . '[summary]' ) . '" value="' . esc_attr( $settings['summary'] ) . '" maxlength="300" placeholder="' . esc_attr( (string) get_bloginfo( 'description' ) ) . '" />';
		Settings_Page::field_close( __( 'One sentence: what the site is, for whom. Empty: the tagline of the site.', 'seosonar' ) );
		Settings_Page::field_open( __( 'About the site', 'seosonar' ), 'nx-llms-intro' );
		echo '<textarea class="large-text" id="nx-llms-intro" name="' . esc_attr( $name . '[intro]' ) . '" rows="5" maxlength="3000">' . esc_textarea( Build::intro() ) . '</textarea>';
		Settings_Page::field_close( __( 'Optional. What an assistant should know: who you serve, where, delivery, how to order. Plain text or simple Markdown, no headings.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'What is listed', 'seosonar' ), __( 'The home page first, then the main pages you choose, then each content type ticked: pages in their order, posts and products the most recently changed first, categories the largest first. Tags go under "Optional", which an assistant short of room may skip.', 'seosonar' ), 'llms' );
		if ( '' !== Settings::public_origin() ) {
			$count = count( Front_Map::pages() );
			Settings_Page::switch_row(
				$name . '[front]',
				$settings['front'],
				__( 'Pages of the front', 'seosonar' ),
				$count > 0
					/* translators: %s: number of pages. */
					? sprintf( _n( '%s page declared by the plugin that builds your front, listed right after the main pages, one list per language.', '%s pages declared by the plugin that builds your front, listed right after the main pages, one list per language.', $count, 'seosonar' ), number_format_i18n( $count ) )
					: __( 'No plugin declares the pages of your front yet. When one does, they are listed right after the main pages, one list per language.', 'seosonar' )
			);
		}
		Settings_Page::field_open( __( 'Main pages', 'seosonar' ), 'nx-llms-main' );
		self::box( $name . '[main]', 'nx-llms-main', $settings['main'], 4 );
		/* translators: %s: number of addresses. */
		Settings_Page::field_close( sprintf( __( 'Listed right after the home page: your shop, contact page, delivery terms. One address per line, up to %s.', 'seosonar' ), number_format_i18n( Build::MAX_LIST ) ) );
		self::render_main_report( $name );
		echo '<input type="hidden" name="' . esc_attr( $name . '[types_shown]' ) . '" value="1" />';
		Settings_Page::field_open( __( 'Content types', 'seosonar' ) );
		echo '<fieldset class="nx-checks"><legend class="screen-reader-text">' . esc_html__( 'Content types', 'seosonar' ) . '</legend>';
		foreach ( $types as $key => $label ) {
			echo '<label class="nx-inline"><input type="checkbox" name="' . esc_attr( $name . '[types][]' ) . '" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, $settings['types'], true ), true, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		}
		echo '</fieldset>';
		Settings_Page::field_close();
		Settings_Page::field_open( __( 'Most per type', 'seosonar' ), 'nx-llms-limit' );
		echo '<input type="number" class="small-text" id="nx-llms-limit" name="' . esc_attr( $name . '[limit]' ) . '" value="' . esc_attr( (string) $settings['limit'] ) . '" min="1" max="' . esc_attr( (string) Build::MAX_LIMIT ) . '" />';
		/* translators: %s: largest number allowed. */
		Settings_Page::field_close( sprintf( __( 'A short list is read whole; a long one may be cut by the assistant. Up to %s.', 'seosonar' ), number_format_i18n( Build::MAX_LIMIT ) ) );
		if ( isset( $types['post:product'] ) ) {
			Settings_Page::switch_row( $name . '[shop]', $settings['shop'], __( 'Price and stock of products', 'seosonar' ), __( 'Each product says its price and whether it is in stock, as the shop shows them.', 'seosonar' ) );
		}
		Settings_Page::field_open( __( 'Leave out', 'seosonar' ), 'nx-llms-skip' );
		self::box( $name . '[skip]', 'nx-llms-skip', $settings['skip'], 3 );
		/* translators: %s: number of addresses. */
		Settings_Page::field_close( sprintf( __( 'Pages never listed, one address per line, up to %s.', 'seosonar' ), number_format_i18n( Build::MAX_SKIP ) ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Full text (llms-full.txt)', 'seosonar' ), __( 'A second file with the text of your main pages, so an assistant can read them without opening each one. Listed under "Optional" in llms.txt.', 'seosonar' ), 'llms' );
		Settings_Page::switch_row( $name . '[full]', $settings['full'], __( 'llms-full.txt', 'seosonar' ), __( 'The text as you wrote it, its blocks made, in Markdown. Menus, forms and scripts are left out.', 'seosonar' ) );
		echo '<input type="hidden" name="' . esc_attr( $name . '[full_types_shown]' ) . '" value="1" />';
		Settings_Page::field_open( __( 'Content types in full', 'seosonar' ) );
		echo '<fieldset class="nx-checks"><legend class="screen-reader-text">' . esc_html__( 'Content types in full', 'seosonar' ) . '</legend>';
		foreach ( $types as $key => $label ) {
			if ( 0 === strpos( $key, 'post:' ) ) {
				echo '<label class="nx-inline"><input type="checkbox" name="' . esc_attr( $name . '[full_types][]' ) . '" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, $settings['full_types'], true ), true, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
			}
		}
		echo '</fieldset>';
		Settings_Page::field_close();
		Settings_Page::field_open( __( 'Most pages in full', 'seosonar' ), 'nx-llms-full-limit' );
		echo '<input type="number" class="small-text" id="nx-llms-full-limit" name="' . esc_attr( $name . '[full_limit]' ) . '" value="' . esc_attr( (string) $settings['full_limit'] ) . '" min="1" max="' . esc_attr( (string) Build::MAX_FULL ) . '" />';
		Settings_Page::field_close( __( 'The file stops at 2 MB whatever this number.', 'seosonar' ) );
		Settings_Page::card_close();

		echo '<div class="nx-savebar">';
		submit_button( __( 'Save changes', 'seosonar' ), 'primary', 'submit', false );
		echo '</div></form>';
	}

	/**
	 * The file as it is served, and where.
	 *
	 * @param string $blocked Why it is not served, or empty.
	 */
	private static function render_file( string $blocked ): void {
		$state    = Build::state();
		$check    = Files::last_check();
		$url      = Build::url( 'llms.txt' );
		$headless = '' !== Settings::public_origin();

		echo '<div class="nx-status-panel" role="group" aria-labelledby="nx-llms-status">';
		echo '<h3 id="nx-llms-status">' . esc_html__( 'Your llms.txt', 'seosonar' ) . '</h3>';
		echo '<p class="nx-muted">' . esc_html__( 'Made again a few minutes after a page, a product or a setting changes. What you see here is what assistants read.', 'seosonar' ) . '</p>';
		echo '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( $url ) . '</code><span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'seosonar' ) . '</span></a>';
		if ( Build::settings()['full'] ) {
			echo ' · <a href="' . esc_url( Build::url( 'llms-full.txt' ) ) . '" target="_blank" rel="noopener noreferrer"><code>llms-full.txt</code><span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'seosonar' ) . '</span></a>';
		}
		echo '</p>';
		if ( null !== $state ) {
			echo '<p class="nx-muted">' . esc_html(
				sprintf(
					/* translators: 1: a length of time, such as "3 minutes", 2: number of links, 3: a size, such as "12 KB". */
					__( 'Made %1$s ago: %2$s links, %3$s.', 'seosonar' ),
					human_time_diff( $state['at'], time() ),
					number_format_i18n( $state['lines'] ),
					size_format( $state['bytes'] )
				)
			) . ( $state['full_bytes'] > 0 ? ' ' . esc_html(
				sprintf(
					/* translators: %s: a size, such as "1 MB". */
					__( 'llms-full.txt: %s.', 'seosonar' ),
					size_format( $state['full_bytes'] )
				)
			) : '' ) . '</p>';
		}
		if ( null !== $check && ! $headless ) {
			// A password or a refusal of the hosting is not a breakdown (1.4.0): it has its own word and its own colour.
			$badge = $check['ok'] ? array( 'good', __( 'Online', 'seosonar' ) ) : ( 'locked' === $check['kind'] ? array( 'warn', __( 'Protected by a password', 'seosonar' ) ) : ( 'refused' === $check['kind'] ? array( 'warn', __( 'Access refused', 'seosonar' ) ) : array( 'bad', __( 'Not reachable', 'seosonar' ) ) ) );
			/* translators: 1: result of the check, 2: a length of time, such as "3 minutes". */
			$said = sprintf( __( '%1$s Checked %2$s ago.', 'seosonar' ), $check['note'], human_time_diff( $check['at'], time() ) );
			echo '<p class="nx-gsc-state nx-llms-check" data-kind="' . esc_attr( $check['kind'] ) . '"><span class="nx-badge nx-badge-' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span> ' . esc_html( $said ) . '</p>';
			if ( $check['ok'] && ! $check['charset'] ) {
				$code = array( 'code' => array() );
				/* translators: %s: a line of server settings. */
				$nginx = sprintf( __( 'nginx: add the line %s to the settings of the site (in Plesk: Apache & nginx Settings, Additional nginx directives).', 'seosonar' ), '<code>charset utf-8;</code>' );
				/* translators: %s: a line of server settings. */
				$apache = sprintf( __( 'Apache: add the line %s to the .htaccess file of the site.', 'seosonar' ), '<code>AddDefaultCharset utf-8</code>' );
				echo '<div class="notice notice-warning inline nx-llms-charset"><p><strong>' . esc_html__( 'Your server does not say that llms.txt is written in UTF-8.', 'seosonar' ) . '</strong> ' . esc_html__( 'The file is right, but some browsers and tools then show accents and signs such as the euro wrongly. This is set on the server, not in WordPress:', 'seosonar' ) . '</p>';
				echo '<ul class="nx-llms-charset-how"><li>' . wp_kses( $nginx, $code ) . '</li><li>' . wp_kses( $apache, $code ) . '</li></ul>';
				echo '<p>' . esc_html__( 'Then use "Check the address".', 'seosonar' ) . '</p></div>';
			}
		}
		if ( $headless ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Your pages are shown by a separate front: it serves llms.txt from the same route it reads robots.txt from (/wp-json/seosonar/v1/files). Nothing else to set here.', 'seosonar' ) . '</p></div>';
		}
		echo '<p class="nx-actions">';
		echo '<a class="button" href="' . esc_url( self::link( 'build' ) ) . '">' . esc_html__( 'Make it again now', 'seosonar' ) . '</a> ';
		if ( ! $headless ) {
			echo '<a class="button" href="' . esc_url( self::link( 'check' ) ) . '">' . esc_html__( 'Check the address', 'seosonar' ) . '</a> ';
			/**
			 * Fires beside the button "Check the address".
			 *
			 * @param array|null $check The last check of the address.
			 */
			do_action( 'seosonar_llms_buttons', $check );
		}
		echo '</p>';
		/**
		 * Fires under the buttons of "Your llms.txt".
		 */
		do_action( 'seosonar_llms_note' );
		if ( ! $headless && null !== $check && 'missing' === $check['kind'] ) {
			echo '<p class="description">' . esc_html__( 'If the address stays "not found" while the list is made, your server answers for .txt addresses itself and never asks WordPress. Ask your host to pass /llms.txt on to WordPress, as it does for a page.', 'seosonar' ) . '</p>';
		}
		if ( '' === $blocked ) {
			$text  = Build::stored( 'llms.txt' );
			$lines = explode( "\n", $text );
			$shown = implode( "\n", array_slice( $lines, 0, 300 ) );
			$links = null !== $state ? (int) $state['lines'] : 0;
			echo '<details class="nx-fold">';
			/* translators: %s: number of links. */
			echo '<summary>' . esc_html( sprintf( _n( 'Show the list (%s link)', 'Show the list (%s links)', $links, 'seosonar' ), number_format_i18n( $links ) ) ) . '</summary>';
			echo '<pre class="nx-llms-preview" tabindex="0" aria-label="' . esc_attr__( 'Text of llms.txt', 'seosonar' ) . '">' . esc_html( $shown ) . ( count( $lines ) > 300 ? "\n…" : '' ) . '</pre>';
			echo '</details>';
		}
		echo '</div>';
	}
}
