<?php
/**
 * IndexNow: its screen under "Integrations", and "Send to search
 * engines" in the lists of posts.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Indexnow;

use SEOsonar\Admin\Help;
use SEOsonar\Admin\Settings_Page;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Screen, saving, the owner's buttons and the post lists.
 */
final class Admin {

	const SLUG   = 'seosonar-indexnow';
	const ACTION = 'seosonar_indexnow';
	const HAND   = 'seosonar_indexnow_hand';
	const ONE    = 'seosonar_indexnow_one';
	const BULK   = 'seosonar_indexnow';
	const SAID   = 'seosonar_indexnow_said_';

	/**
	 * What the owner's buttons may ask.
	 */
	const DOS = array( 'check', 'renew', 'download', 'flush', 'clear' );

	/**
	 * True when this save switched the module on.
	 *
	 * @var bool
	 */
	private static $just_on = false;

	/**
	 * Adds the screen, under "Integrations".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'IndexNow', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => false,
				'order'    => 85,
				'group'    => 'integrations',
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
		$modules['indexnow'] = array(
			'name'  => __( 'IndexNow', 'seosonar' ),
			'text'  => __( 'Bing, Yandex and other search engines told a minute after a page is published, changed or removed', 'seosonar' ),
			'state' => Ping::enabled() ? 'active' : 'inactive',
		);
		return $modules;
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
		if ( ! is_array( $raw ) || ! isset( $raw[ Ping::ID ] ) || ! is_array( $raw[ Ping::ID ] ) ) {
			return $modules;
		}
		$input   = $raw[ Ping::ID ];
		$current = Ping::settings();
		$was_on  = $current['enabled'];
		if ( array_key_exists( 'enabled', $input ) ) {
			$current['enabled'] = wp_validate_boolean( $input['enabled'] );
		}
		if ( ! empty( $input['types_shown'] ) ) {
			$posted = isset( $input['types'] ) && is_array( $input['types'] ) ? array_filter( $input['types'], 'is_string' ) : array();
			$skip   = array();
			foreach ( array_keys( Ping::types() ) as $key ) {
				if ( ! in_array( $key, $posted, true ) ) {
					$skip[] = $key;
				}
			}
			$current['skip'] = $skip;
		}
		self::$just_on = ! $was_on && $current['enabled'];
		if ( $was_on !== $current['enabled'] ) {
			do_action( 'seosonar_front_files_changed' ); // The key file appears or goes.
		}
		if ( $was_on && ! $current['enabled'] ) {
			// Switched off: nothing waiting is sent any more.
			Ping::unschedule();
			Store::delete( Ping::QUEUE );
		}
		if ( $current['enabled'] ) {
			Key::get(); // Made now, so it is in place before the first page is sent.
		}
		$modules[ Ping::ID ] = $current;
		return $modules;
	}

	/**
	 * Once switched on and saved: the key file is checked as a search
	 * engine would read it. When the server hands out .txt files without
	 * asking WordPress, the file is put in the folder of the site, so the
	 * first page sent is not refused.
	 */
	public static function switched_on(): void {
		if ( ! self::$just_on || ! Ping::enabled() ) {
			return;
		}
		self::$just_on = false;
		if ( Key::headless() || '' !== Ping::blocked() ) {
			return;
		}
		$state = Key::check();
		if ( $state['ok'] ) {
			return;
		}
		/**
		 * Lets an add-on answer when the key file is not found at its address on this server.
		 *
		 * @param array|null $said  Null: nothing was done. Else array{ok:bool,text:string}, said to the owner.
		 * @param array      $state The check, as Key::check() returns it.
		 */
		$said = apply_filters( 'seosonar_indexnow_missing', null, $state );
		if ( is_array( $said ) && isset( $said['ok'], $said['text'] ) && is_string( $said['text'] ) ) {
			self::say( (bool) $said['ok'], $said['text'] );
			return;
		}
		self::say( false, $state['note'] . ' ' . __( 'Search engines will refuse the pages sent until the key file can be read. See "Key of this site" below.', 'seosonar' ) );
	}

	/**
	 * Keeps a message for the person who acted, shown on the next screen.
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
	 * Prints, once, the message kept for this person.
	 */
	private static function said(): void {
		$name = self::SAID . (int) get_current_user_id();
		$said = Store::get_temp( $name );
		if ( ! is_array( $said ) || ! isset( $said['text'] ) || ! is_string( $said['text'] ) ) {
			return;
		}
		Store::delete_temp( $name );
		echo '<div class="notice ' . ( ! empty( $said['ok'] ) ? 'notice-success' : 'notice-error' ) . ' is-dismissible" data-nx-report="' . esc_attr( Settings_Page::report_json( ! empty( $said['ok'] ), 'IndexNow', array( $said['text'] ) ) ) . '"><p>' . esc_html( $said['text'] ) . '</p></div>';
	}

	/**
	 * The answer of a sending, in one sentence.
	 *
	 * @param array $result What Ping::send() returned.
	 */
	private static function result_text( array $result ): string {
		if ( 0 === $result['count'] ) {
			return (string) $result['note'];
		}
		$text = sprintf(
			/* translators: %s: number of pages. */
			_n( '%s page sent to IndexNow.', '%s pages sent to IndexNow.', (int) $result['count'], 'seosonar' ),
			number_format_i18n( (int) $result['count'] )
		) . ' ' . Ping::words( (int) $result['code'] );
		if ( '' !== $result['note'] ) {
			$text .= ' ' . $result['note'];
		}
		return $text;
	}

	/**
	 * The owner's buttons on the screen.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( ! in_array( $do, self::DOS, true ) ) {
			wp_die( esc_html__( 'This action is not known.', 'seosonar' ), 400 );
		}
		check_admin_referer( self::ACTION . '_' . $do );

		switch ( $do ) {
			case 'download':
				$key = Key::get();
				nocache_headers();
				header( 'Content-Type: text/plain; charset=UTF-8' );
				header( 'Content-Disposition: attachment; filename="' . $key . '.txt"' );
				header( 'X-Content-Type-Options: nosniff' );
				echo esc_html( $key );
				exit;
			case 'check':
				$state = Key::check();
				self::say( $state['ok'], $state['note'] );
				break;
			case 'renew':
				Key::renew();
				Key::get();
				self::say( true, self::headless_hint( __( 'A new key was made.', 'seosonar' ) ) );
				break;
			case 'flush':
				$queue = Ping::queue();
				if ( '' !== Ping::blocked() ) {
					self::say( false, Ping::blocked() );
				} elseif ( empty( $queue ) ) {
					self::say( true, __( 'No page is waiting.', 'seosonar' ) );
				} else {
					Store::delete( Ping::QUEUE );
					Store::delete( Ping::TRIES );
					wp_clear_scheduled_hook( Ping::EVENT );
					$result = Ping::send( $queue, 'auto' );
					if ( $result['again'] ) {
						Ping::queue_add( $queue );
					}
					self::say( $result['ok'], self::result_text( $result ) );
				}
				break;
			case 'clear':
				Ping::clear_history();
				self::say( true, __( 'The record was emptied.', 'seosonar' ) );
				break;
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/**
	 * On a site with a separate front, adds what the owner must do next.
	 *
	 * @param string $text Message.
	 */
	private static function headless_hint( string $text ): string {
		return Key::headless() ? $text . ' ' . __( 'Put the new key file on your front: the old one no longer counts.', 'seosonar' ) : $text;
	}

	/**
	 * The addresses typed by the owner, sent at once.
	 */
	public static function hand(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::HAND );
		$blocked = Ping::blocked();
		if ( '' !== $blocked ) {
			self::say( false, $blocked );
			wp_safe_redirect( Settings_Page::url( self::SLUG ) );
			exit;
		}
		// Addresses, one per line: tags are removed as the text is read (1.11.8); each line is then checked by Key::typed().
		$text  = isset( $_POST['urls'] ) && is_string( $_POST['urls'] ) ? wp_strip_all_tags( wp_unslash( $_POST['urls'] ) ) : '';
		$lines = preg_split( '/[\r\n]+/', $text );
		$urls  = array();
		$left  = 0;
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$url = Key::typed( $line );
			if ( '' === $url || ! Key::on_host( $url ) ) {
				++$left;
			} elseif ( ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
		}
		$said = array();
		if ( count( $urls ) > Ping::MAX_HAND ) {
			/* translators: %s: number of addresses. */
			$said[] = sprintf( __( 'Only the first %s addresses were sent.', 'seosonar' ), number_format_i18n( Ping::MAX_HAND ) );
			$urls   = array_slice( $urls, 0, Ping::MAX_HAND );
		}
		if ( $left > 0 ) {
			/* translators: %s: number of lines. */
			$said[] = sprintf( _n( '%s line was left out: it is not an address of this site.', '%s lines were left out: they are not addresses of this site.', $left, 'seosonar' ), number_format_i18n( $left ) );
		}
		if ( empty( $urls ) ) {
			self::say( false, trim( __( 'Nothing was sent.', 'seosonar' ) . ' ' . implode( ' ', $said ) ) );
		} else {
			$result = Ping::send( $urls, 'hand' );
			self::say( $result['ok'], trim( self::result_text( $result ) . ' ' . implode( ' ', $said ) ) );
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/*
	 * Lists of posts.
	 */

	/**
	 * Post types whose list shows the action.
	 *
	 * @param string $post_type Post type.
	 */
	private static function list_type( string $post_type ): bool {
		return '' === Ping::blocked() && isset( Ping::types()[ 'post:' . $post_type ] ) && ! in_array( 'post:' . $post_type, Ping::settings()['skip'], true );
	}

	/**
	 * Adds the action to the lists of posts, at the time they are shown.
	 *
	 * @param mixed $screen Current screen.
	 */
	public static function list_hooks( $screen ): void {
		if ( ! $screen instanceof \WP_Screen || 'edit' !== $screen->base || ! is_string( $screen->post_type ) || '' === $screen->post_type || ! self::list_type( $screen->post_type ) ) {
			return;
		}
		add_filter( 'bulk_actions-edit-' . $screen->post_type, array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . $screen->post_type, array( __CLASS__, 'bulk' ), 10, 3 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action' ), 20, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_action' ), 20, 2 );
	}

	/**
	 * Adds "Send to search engines" to the bulk actions.
	 *
	 * @param mixed $actions Bulk actions.
	 * @return mixed
	 */
	public static function bulk_actions( $actions ) {
		if ( is_array( $actions ) ) {
			$actions[ self::BULK ] = __( 'Send to search engines (IndexNow)', 'seosonar' );
		}
		return $actions;
	}

	/**
	 * Adds "Send to search engines" under a published post.
	 *
	 * @param mixed $actions Row actions.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public static function row_action( $actions, $post ) {
		if ( ! is_array( $actions ) || ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) || '' === Ping::post_url( $post ) ) {
			return $actions;
		}
		$link = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ONE,
					'id'     => (int) $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			self::ONE . '_' . (int) $post->ID
		);
		$actions['seosonar_indexnow'] = '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Send to search engines', 'seosonar' ) . '</a>';
		return $actions;
	}

	/**
	 * The addresses of the posts asked, among those this person may edit.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array{0:string[],1:int} Addresses, and how many posts were left out.
	 */
	private static function urls_of( array $ids ): array {
		$urls = array();
		$left = 0;
		foreach ( array_slice( array_unique( array_map( 'intval', $ids ) ), 0, 1000 ) as $id ) {
			$post = $id > 0 ? get_post( $id ) : null;
			$url  = $post instanceof \WP_Post && current_user_can( 'edit_post', $id ) ? Ping::post_url( $post ) : '';
			if ( '' === $url ) {
				++$left;
			} else {
				$urls[] = $url;
			}
		}
		return array( $urls, $left );
	}

	/**
	 * Sends the posts asked and keeps the answer for the next screen.
	 *
	 * @param int[]  $ids Post IDs.
	 * @param string $via list.
	 */
	private static function send_posts( array $ids, string $via ): void {
		$blocked = Ping::blocked();
		if ( '' !== $blocked ) {
			self::say( false, $blocked );
			return;
		}
		list( $urls, $left ) = self::urls_of( $ids );
		$skipped             = $left > 0
			/* translators: %s: number of items. */
			? ' ' . sprintf( _n( '%s item was left out: it is not published, or search engines are kept away from it.', '%s items were left out: they are not published, or search engines are kept away from them.', $left, 'seosonar' ), number_format_i18n( $left ) )
			: '';
		if ( empty( $urls ) ) {
			self::say( false, trim( __( 'Nothing was sent.', 'seosonar' ) . $skipped ) );
			return;
		}
		$result = Ping::send( $urls, $via );
		self::say( $result['ok'], self::result_text( $result ) . $skipped );
	}

	/**
	 * Handles the bulk action.
	 *
	 * @param mixed $redirect Where to go back.
	 * @param mixed $action   Bulk action.
	 * @param mixed $ids      Post IDs.
	 * @return mixed
	 */
	public static function bulk( $redirect, $action, $ids ) {
		if ( self::BULK !== $action || ! is_array( $ids ) ) {
			return $redirect;
		}
		self::send_posts( $ids, 'list' );
		return $redirect;
	}

	/**
	 * Handles the action under one post.
	 */
	public static function one(): void {
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		check_admin_referer( self::ONE . '_' . $id );
		if ( $id < 1 || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		self::send_posts( array( $id ), 'list' );
		$back = wp_get_referer();
		$post = get_post( $id );
		wp_safe_redirect( $back ? $back : admin_url( 'edit.php?post_type=' . ( $post instanceof \WP_Post ? $post->post_type : 'post' ) ) );
		exit;
	}

	/**
	 * On the lists of posts: the answer of the last sending.
	 */
	public static function list_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen instanceof \WP_Screen && 'edit' === $screen->base ) {
			self::said();
		}
	}

	/*
	 * The screen.
	 */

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
	 * How a line of the record was sent.
	 *
	 * @param string $via auto, hand or list.
	 */
	private static function via( string $via ): string {
		switch ( $via ) {
			case 'hand':
				return __( 'Typed on this screen', 'seosonar' );
			case 'list':
				return __( 'From a list of posts', 'seosonar' );
		}
		return __( 'Automatic', 'seosonar' );
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = Ping::settings();
		$name     = 'seosonar[modules][' . Ping::ID . ']';
		$blocked  = Ping::blocked();

		self::said();
		if ( $settings['enabled'] && '' !== $blocked ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $blocked ) . '</p></div>';
		}

		// The settings, in the form every screen posts.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nx-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Settings_Page::ACTION ) . '" />';
		echo '<input type="hidden" name="seosonar_page" value="' . esc_attr( self::SLUG ) . '" />';
		wp_nonce_field( Settings_Page::ACTION );

		Settings_Page::card_open( __( 'Tell search engines at once', 'seosonar' ), __( 'Search engines usually find a new or changed page days later. With IndexNow, the site tells them a minute after you publish, update or remove a page, so the right version shows sooner. One message reaches every search engine of IndexNow: Bing (and so Copilot, DuckDuckGo and Ecosia, which use Bing), Yandex, Seznam, Naver and others.', 'seosonar' ), 'indexnow' );
		Settings_Page::switch_row(
			$name . '[enabled]',
			$settings['enabled'],
			__( 'Instant indexing (IndexNow)', 'seosonar' ),
			__( 'Pages that search engines are allowed to index are sent when they are published, updated, moved or removed. Pages set to noindex, hidden by a password or pointing to another address are never sent.', 'seosonar' )
		);
		echo '<p class="nx-muted">' . esc_html__( 'Google does not use IndexNow: it finds your changes through your sitemap and Search Console.', 'seosonar' ) . '</p>';
		if ( $settings['enabled'] ) {
			// The proof that it works, right under the switch that turns it on.
			self::render_key();
		}
		Settings_Page::card_close();

		$types = Ping::types();
		if ( ! empty( $types ) ) {
			Settings_Page::card_open( __( 'What is sent', 'seosonar' ), __( 'The content types whose pages are sent. A type set to noindex in its settings is never sent, even when ticked.', 'seosonar' ), 'indexnow' );
			echo '<input type="hidden" name="' . esc_attr( $name . '[types_shown]' ) . '" value="1" />';
			echo '<fieldset class="nx-checks"><legend class="screen-reader-text">' . esc_html__( 'Content types sent', 'seosonar' ) . '</legend>';
			foreach ( $types as $key => $label ) {
				$on = ! in_array( $key, $settings['skip'], true );
				echo '<label class="nx-inline"><input type="checkbox" name="' . esc_attr( $name . '[types][]' ) . '" value="' . esc_attr( $key ) . '"' . checked( $on, true, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
			}
			echo '</fieldset>';
			Settings_Page::card_close();
		}
		echo '<div class="nx-savebar">';
		submit_button( __( 'Save changes', 'seosonar' ), 'primary', 'submit', false );
		echo '</div></form>';

		if ( ! $settings['enabled'] ) {
			return;
		}

		self::render_hand( $blocked );
		self::render_log();

		Settings_Page::card_open( __( 'What leaves this site', 'seosonar' ), __( 'To IndexNow only (api.indexnow.org), and only from this server: the addresses of the pages sent, the name of the site and its key. Nothing about your visitors or your customers is sent, and nothing goes to nuxwp.com.', 'seosonar' ), 'indexnow' );
		Settings_Page::card_close();
	}

	/**
	 * The key, its file, and the check.
	 */
	private static function render_key(): void {
		$key      = Key::get();
		$location = Key::location();
		$check    = Key::last_check();

		echo '<div class="nx-status-panel" role="group" aria-labelledby="nx-indexnow-status">';
		echo '<h3 id="nx-indexnow-status">' . esc_html__( 'Key of this site', 'seosonar' ) . '</h3>';
		echo '<p class="nx-muted">' . esc_html__( 'Search engines read this key in a small text file on the site: it proves the pages sent come from you. The key is not a secret.', 'seosonar' ) . wp_kses( Help::link( 'indexnow-key' ), \SEOsonar\Kses::admin() ) . '</p>';
		echo '<p><code class="nx-indexnow-key">' . esc_html( $key ) . '</code></p>';
		echo '<p>' . esc_html__( 'Key file:', 'seosonar' ) . ' <a href="' . esc_url( $location ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( $location ) . '</code><span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'seosonar' ) . '</span></a></p>';

		if ( Key::headless() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Your pages are shown by a separate front, so the front must hand out this file: from the same route it reads robots.txt from (/wp-json/seosonar/v1/files), or as a copy in its public folder (in Next.js: the "public" folder). Then check it.', 'seosonar' ) . '</p></div>';
		}
		if ( null !== $check ) {
			/* translators: 1: result of the check, 2: a length of time, such as "3 minutes". */
			echo '<p class="nx-gsc-state"><span class="nx-badge nx-badge-' . esc_attr( $check['ok'] ? 'good' : 'bad' ) . '">' . esc_html( $check['ok'] ? __( 'Key file found', 'seosonar' ) : __( 'Key file not found', 'seosonar' ) ) . '</span> ' . esc_html( sprintf( __( '%1$s Checked %2$s ago.', 'seosonar' ), $check['note'], human_time_diff( $check['at'], time() ) ) ) . '</p>';
		}
		echo '<p class="nx-actions">';
		echo '<a class="button" href="' . esc_url( self::link( 'check' ) ) . '">' . esc_html__( 'Check the key file', 'seosonar' ) . '</a> ';
		if ( Key::headless() ) {
			echo '<a class="button" href="' . esc_url( self::link( 'download' ) ) . '">' . esc_html__( 'Download the key file', 'seosonar' ) . '</a> ';
		} elseif ( null !== $check && ! $check['ok'] ) {
			/**
			 * Fires beside the button "Check the key file", while the file is not found.
			 *
			 * @param array $check The last check of the key file.
			 */
			do_action( 'seosonar_indexnow_buttons', $check );
			echo '<a class="button" href="' . esc_url( self::link( 'download' ) ) . '">' . esc_html__( 'Download the key file', 'seosonar' ) . '</a> ';
		}
		echo '<a class="button button-link-delete" href="' . esc_url( self::link( 'renew' ) ) . '">' . esc_html__( 'Make a new key', 'seosonar' ) . '</a>';
		echo '</p>';
		if ( ! Key::headless() ) {
			echo '<p class="description">' . esc_html__( 'WordPress hands out the file itself. If the check fails, your server may hand out .txt files without asking WordPress: then download the key file and put it in the folder of the site with your file manager.', 'seosonar' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Addresses sent by hand, and the waiting list.
	 *
	 * @param string $blocked Why nothing can be sent, or empty.
	 */
	private static function render_hand( string $blocked ): void {
		Settings_Page::card_open( __( 'Send pages now', 'seosonar' ), __( 'For a page changed outside WordPress, or one you want seen again. From a list of posts, the action "Send to search engines" does the same for the posts you tick.', 'seosonar' ), 'indexnow' );
		$queue = Ping::queue();
		if ( ! empty( $queue ) ) {
			$next = wp_next_scheduled( Ping::EVENT );
			/* translators: %s: number of pages. */
			echo '<p>' . esc_html( sprintf( _n( '%s page is waiting to be sent.', '%s pages are waiting to be sent.', count( $queue ), 'seosonar' ), number_format_i18n( count( $queue ) ) ) );
			if ( $next ) {
				/* translators: %s: a length of time, such as "1 minute". */
				echo ' ' . esc_html( $next > time() ? sprintf( __( 'Next sending in %s.', 'seosonar' ), human_time_diff( time(), $next ) ) : __( 'Next sending at the next visit of the site.', 'seosonar' ) );
			}
			echo ' <a class="button button-small" href="' . esc_url( self::link( 'flush' ) ) . '">' . esc_html__( 'Send them now', 'seosonar' ) . '</a></p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::HAND ) . '" />';
		wp_nonce_field( self::HAND );
		Settings_Page::field_open( __( 'Addresses', 'seosonar' ), 'nx-indexnow-urls' );
		echo '<textarea class="large-text code" id="nx-indexnow-urls" name="urls" rows="5" spellcheck="false" placeholder="' . esc_attr( '/shop/' ) . '"></textarea>';
		/* translators: %s: number of addresses. */
		Settings_Page::field_close( sprintf( __( 'One address per line, of this site only: /shop/ or the whole address. Up to %s at once.', 'seosonar' ), number_format_i18n( Ping::MAX_HAND ) ) );
		echo '<p>';
		submit_button( __( 'Send now', 'seosonar' ), 'primary', 'submit', false, '' !== $blocked ? array( 'disabled' => 'disabled' ) : array() );
		echo '</p></form>';
		Settings_Page::card_close();
	}

	/**
	 * The record of what was sent, the most recent first.
	 */
	private static function render_log(): void {
		$log = array_reverse( Ping::history() );
		Settings_Page::card_open( __( 'Last messages', 'seosonar' ), __( 'The last hundred messages sent, and what IndexNow answered. "Accepted" means the search engines have the addresses, and they still choose when to visit them.', 'seosonar' ), 'indexnow' );
		if ( empty( $log ) ) {
			echo '<p class="nx-muted">' . esc_html__( 'Nothing sent yet. Publish or update a page, and it shows here about a minute later.', 'seosonar' ) . '</p>';
			Settings_Page::card_close();
			return;
		}
		echo '<table class="widefat striped nx-indexnow-log"><thead><tr><th scope="col">' . esc_html__( 'When', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'How', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Pages', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Answer', 'seosonar' ) . '</th></tr></thead><tbody>';
		foreach ( $log as $entry ) {
			$good = in_array( $entry['code'], array( 200, 202 ), true );
			echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $entry['at'] ) ) . '</td>';
			echo '<td>' . esc_html( self::via( $entry['via'] ) ) . '</td><td>';
			if ( 1 === count( $entry['urls'] ) && 1 === $entry['count'] ) {
				echo '<code>' . esc_html( $entry['urls'][0] ) . '</code>';
			} else {
				/* translators: %s: number of pages. */
				echo '<details><summary>' . esc_html( sprintf( _n( '%s page', '%s pages', $entry['count'], 'seosonar' ), number_format_i18n( $entry['count'] ) ) ) . '</summary><ul>';
				foreach ( $entry['urls'] as $url ) {
					echo '<li><code>' . esc_html( $url ) . '</code></li>';
				}
				if ( $entry['count'] > count( $entry['urls'] ) ) {
					/* translators: %s: number of pages. */
					echo '<li class="nx-muted">' . esc_html( sprintf( __( 'and %s more', 'seosonar' ), number_format_i18n( $entry['count'] - count( $entry['urls'] ) ) ) ) . '</li>';
				}
				echo '</ul></details>';
			}
			echo '</td><td><span class="nx-badge nx-badge-' . esc_attr( $good ? 'good' : ( 429 === $entry['code'] || 0 === $entry['code'] || $entry['code'] >= 500 ? 'warn' : 'bad' ) ) . '">' . esc_html( $entry['code'] > 0 ? (string) $entry['code'] : '–' ) . '</span> ' . esc_html( Ping::words( $entry['code'] ) );
			if ( '' !== $entry['note'] ) {
				echo ' <span class="nx-muted">' . esc_html( $entry['note'] ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><a class="button button-link-delete" href="' . esc_url( self::link( 'clear' ) ) . '">' . esc_html__( 'Empty the record', 'seosonar' ) . '</a></p>';
		Settings_Page::card_close();
	}
}
