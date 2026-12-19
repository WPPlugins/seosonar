<?php
/**
 * Admin screens.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Health;
use SEOsonar\Roles;
use SEOsonar\Settings;
use SEOsonar\Sitemaps;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's menu, its shared page frame and its settings screens.
 * Everything is rendered on the server: the screens work without JavaScript.
 */
final class Settings_Page {

	const SLUG    = 'seosonar';
	const ACTION  = 'seosonar_save_settings';
	const AJAX    = 'seosonar_save_settings_ajax';
	const REFRESH = 'seosonar_refresh_health';
	const TOGGLE  = 'seosonar_toggle_module';

	/** @var string The screen whose form this request saved. */
	private static $saved_screen = '';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_head', array( __CLASS__, 'trim_menu' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'save_ajax' ) );
		add_action( 'admin_post_' . self::REFRESH, array( __CLASS__, 'refresh_health' ) );
		add_action( 'admin_post_' . self::TOGGLE, array( __CLASS__, 'toggle_module' ) );
		add_action( 'wp_ajax_' . self::TOGGLE . '_ajax', array( __CLASS__, 'toggle_module_ajax' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// After WordPress has decided whether this screen has its command palette.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'commands' ), 99 );
		Sitemaps_Page::init();
	}

	/**
	 * The screens, in menu order.
	 *
	 * @return array<string,array{title:string,callback:callable,form:bool}>
	 */
	public static function pages(): array {
		$pages = array(
			self::SLUG              => array(
				'title'    => __( 'Dashboard', 'seosonar' ),
				'callback' => array( Dashboard::class, 'render' ),
				'form'     => false,
				'order'    => 0,
				'group'    => 'dashboard',
			),
			self::SLUG . '-global'  => array(
				'title'    => __( 'Global SEO', 'seosonar' ),
				'callback' => array( __CLASS__, 'page_global' ),
				'form'     => true,
				'order'    => 10,
				'group'    => 'settings',
			),
			self::SLUG . '-identity' => array(
				'title'    => __( 'Site identity', 'seosonar' ),
				'callback' => array( Identity_Page::class, 'render' ),
				'form'     => true,
				'order'    => 15,
				'group'    => 'settings',
			),
			Social_Page::SLUG       => array(
				'title'    => __( 'Social', 'seosonar' ),
				'callback' => array( Social_Page::class, 'render' ),
				'form'     => true,
				'order'    => 17,
				'group'    => 'settings',
			),
			self::SLUG . '-content' => array(
				'title'    => __( 'Content SEO', 'seosonar' ),
				'callback' => array( __CLASS__, 'page_content' ),
				'form'     => true,
				'order'    => 20,
				'group'    => 'settings',
			),
			Sitemaps_Page::SLUG     => array(
				'title'    => __( 'Sitemaps', 'seosonar' ),
				'callback' => array( Sitemaps_Page::class, 'render' ),
				'form'     => true,
				'order'    => 40,
				'group'    => 'tools',
			),
		);

		/**
		 * Filters the admin screens. Modules add theirs here. Each screen:
		 * title, callback, form (true when the screen holds settings fields
		 * to save) and, optionally: group, the big title of the menu the
		 * screen goes under (settings, integrations, tools, shop or licence;
		 * tools when none is given), and order, its place among the screens
		 * of that title, from 1 to 999 (70 when none is given). Field names
		 * of a module start with seosonar[modules][<module id>].
		 *
		 * @param array $pages Slug => screen.
		 */
		$filtered = apply_filters( 'seosonar_admin_pages', $pages );
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $slug => $page ) {
				$valid = is_string( $slug ) && 1 === preg_match( '/^seosonar(-[a-z0-9]+){0,3}$/', $slug )
					&& is_array( $page ) && ! empty( $page['title'] ) && is_string( $page['title'] )
					&& isset( $page['callback'] ) && is_callable( $page['callback'] );
				if ( $valid && ! isset( $pages[ $slug ] ) ) {
					$pages[ $slug ] = array(
						'title'    => $page['title'],
						'callback' => $page['callback'],
						'form'     => ! empty( $page['form'] ),
						'order'    => isset( $page['order'] ) && is_numeric( $page['order'] ) ? max( 1, min( 999, (int) $page['order'] ) ) : 70,
						// The dashboard stands alone; a screen that names no big title, or one that does not exist, goes with the tools.
						'group'    => isset( $page['group'] ) && is_string( $page['group'] ) && 'dashboard' !== $page['group'] && isset( self::groups()[ $page['group'] ] ) ? $page['group'] : 'tools',
						// A few words shown beside the title of the screen, as plain text.
						'badge'    => isset( $page['badge'] ) && is_string( $page['badge'] ) ? mb_substr( wp_strip_all_tags( $page['badge'], true ), 0, 40 ) : '',
						// A screen for administrators alone, whatever the roles were given.
						'admin'    => ! empty( $page['admin'] ),
					);
				}
			}
		}

		$pages[ self::SLUG . '-settings' ] = array(
			'title'    => __( 'Advanced', 'seosonar' ),
			'callback' => array( __CLASS__, 'page_settings' ),
			'form'     => true,
			'order'    => 90,
			'group'    => 'settings',
		);
		$pages[ Setup_Page::SLUG ]          = array(
			'title'    => __( 'Setup', 'seosonar' ),
			'callback' => array( Setup_Page::class, 'render' ),
			'form'     => false,
			'order'    => 99,
			'group'    => 'settings',
		);
		$pages[ Roles_Page::SLUG ]          = array(
			'title'    => __( 'Roles', 'seosonar' ),
			'callback' => array( Roles_Page::class, 'render' ),
			'form'     => false,
			'order'    => 95,
			'group'    => 'settings',
		);

		// The tabs follow their order; two screens of the same order keep
		// the place they were given in.
		$rank  = array();
		$index = 0;
		foreach ( $pages as $slug => $page ) {
			$rank[ $slug ] = array( (int) $page['order'], $index++ );
		}
		uksort(
			$pages,
			static function ( $a, $b ) use ( $rank ) {
				return $rank[ $a ] <=> $rank[ $b ];
			}
		);
		return $pages;
	}

	/**
	 * The big titles of the menu, in their order. Each holds one screen
	 * or several: the menu of WordPress and the tabs only show these.
	 *
	 * @return array<string,string>
	 */
	public static function groups(): array {
		return array(
			'dashboard'    => __( 'Dashboard', 'seosonar' ),
			'settings'     => __( 'Settings', 'seosonar' ),
			'integrations' => __( 'Integrations', 'seosonar' ),
			'tools'        => __( 'Tools', 'seosonar' ),
			'shop'         => 'WooCommerce',
			'licence'      => __( 'Licence', 'seosonar' ),
		);
	}

	/**
	 * The screens of each big title, in their order. A title without a
	 * screen is left out.
	 *
	 * @return array<string,string[]> Group => slugs.
	 */
	public static function grouped(): array {
		$out = array();
		foreach ( array_keys( self::groups() ) as $group ) {
			foreach ( self::pages() as $slug => $page ) {
				if ( $group === $page['group'] && self::may_open( $slug ) ) {
					$out[ $group ][] = $slug;
				}
			}
		}
		return $out;
	}

	/**
	 * Adds the menu. Every screen is registered under "SEOsonar", so
	 * WordPress knows where each one belongs: its title, its rights and
	 * the open state of the menu all come from there. Only the big titles
	 * stay listed: trim_menu() takes the other entries out before the
	 * menu is drawn. The addresses never change.
	 */
	public static function menu(): void {
		add_menu_page( 'SEOsonar', 'SEOsonar', Roles::SETTINGS, self::SLUG, array( __CLASS__, 'render' ), Brand::menu_icon(), 81 );

		$pages  = self::pages();
		$groups = self::groups();
		foreach ( self::grouped() as $group => $slugs ) {
			foreach ( $slugs as $index => $slug ) {
				add_submenu_page( self::SLUG, $pages[ $slug ]['title'] . ' ‹ SEOsonar', 0 === $index ? $groups[ $group ] : $pages[ $slug ]['title'], self::admin_only( $slug ) ? 'manage_options' : ( self::tools_only( $slug ) ? Roles::TOOLS : Roles::SETTINGS ), $slug, array( __CLASS__, 'render' ) );
			}
		}
	}

	/**
	 * Leaves only the big titles in the menu: the first screen of each.
	 * The other screens are reached through the tabs.
	 *
	 * This runs once WordPress has worked out which screen is shown and
	 * under which menu, and before the menu is drawn. Taking an entry out
	 * earlier, or registering it without a parent, makes WordPress lose
	 * the parent of the screen: the menu then stays folded on it.
	 */
	public static function trim_menu(): void {
		foreach ( self::grouped() as $slugs ) {
			foreach ( array_slice( $slugs, 1 ) as $slug ) {
				remove_submenu_page( self::SLUG, $slug );
			}
		}
	}

	/**
	 * The screen of the plugin being shown, or an empty string.
	 */
	private static function current_slug(): string {
		global $plugin_page;
		$slug = is_string( $plugin_page ) ? $plugin_page : '';
		return '' !== $slug && isset( self::pages()[ $slug ] ) ? $slug : '';
	}

	/**
	 * Marks, in the menu, the big title the screen being shown belongs to.
	 *
	 * @param mixed $submenu_file Sub-entry WordPress holds as current.
	 * @return mixed
	 */
	public static function submenu_file( $submenu_file ) {
		$slug = self::current_slug();
		if ( '' === $slug ) {
			return $submenu_file;
		}
		$grouped = self::grouped();
		$group   = self::pages()[ $slug ]['group'];
		return isset( $grouped[ $group ][0] ) ? $grouped[ $group ][0] : $submenu_file;
	}

	/**
	 * Loads the stylesheet and the script on the plugin's screens only.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( ! is_string( $hook ) || false === strpos( $hook, '_page_' . self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'seosonar-admin', SEOSONAR_URL . 'assets/admin.css', array(), SEOSONAR_VERSION );
		// The circle of the health score has its own style, shared with the box on the home screen of the admin.
		Gauge::style();
		wp_enqueue_script( 'seosonar-admin', SEOSONAR_URL . 'assets/admin.js', array(), SEOSONAR_VERSION, true );
		// The words the script of the screens says itself (1.1.0): no address, no key, nothing about the site.
		wp_localize_script(
			'seosonar-admin',
			'seosonarAdmin',
			array(
				'close'   => __( 'Close', 'seosonar' ),
				'more'    => __( 'More', 'seosonar' ),
				'less'    => __( 'Less', 'seosonar' ),
				'nothing' => __( 'Nothing found', 'seosonar' ),
				'saved'   => __( 'Settings saved', 'seosonar' ),
				'version' => SEOSONAR_VERSION,
			)
		);
		// The media library, to choose the default image pages are shared with, or the logo of the site.
		if ( ( false !== strpos( $hook, self::SLUG . '-global' ) || false !== strpos( $hook, self::SLUG . '-identity' ) || false !== strpos( $hook, self::SLUG . '-setup' ) || false !== strpos( $hook, Social_Page::SLUG ) ) && function_exists( 'wp_enqueue_media' ) && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
	}

	/**
	 * The screens of SEOsonar in the command palette of WordPress (1.1.0),
	 * on the admin screens where WordPress loads it: one command per screen
	 * the person may open. Nothing is loaded where the palette is not.
	 */
	public static function commands(): void {
		if ( ! Roles::settings() || ! wp_script_is( 'wp-core-commands', 'enqueued' ) || ! wp_script_is( 'wp-commands', 'registered' ) ) {
			return;
		}
		$screens = array();
		foreach ( self::pages() as $slug => $page ) {
			if ( is_string( $slug ) && self::may_open( $slug ) && isset( $page['title'] ) && is_string( $page['title'] ) ) {
				$screens[] = array(
					'id'    => sanitize_key( $slug ),
					'label' => 'SEOsonar: ' . wp_strip_all_tags( $page['title'] ),
					'url'   => self::url( $slug ),
				);
			}
		}
		if ( empty( $screens ) ) {
			return;
		}
		wp_enqueue_script( 'seosonar-commands', SEOSONAR_URL . 'assets/commands.js', array( 'wp-commands', 'wp-data' ), SEOSONAR_VERSION, true );
		wp_localize_script( 'seosonar-commands', 'seosonarCommands', array( 'screens' => $screens ) );
	}

	/**
	 * URL of a screen.
	 *
	 * @param string $slug Screen slug.
	 * @param array  $args Extra query arguments.
	 */
	public static function url( string $slug, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Screens that stay with administrators, whatever the role manager says:
	 * licence, integrations and their keys, import, headless, advanced, the
	 * role manager and the setup.
	 *
	 * @param string $slug Screen slug.
	 */
	public static function admin_only( string $slug ): bool {
		$pages = self::pages();
		if ( isset( $pages[ $slug ] ) && ( in_array( $pages[ $slug ]['group'], array( 'licence', 'integrations' ), true ) || ! empty( $pages[ $slug ]['admin'] ) ) ) {
			return true;
		}
		return in_array( $slug, array( self::SLUG . '-settings', self::SLUG . '-import', self::SLUG . '-headless', self::SLUG . '-roles', self::SLUG . '-setup' ), true );
	}

	/**
	 * The report of an operation, to put on the notice that says it (1.0.16):
	 * the script of the screens shows it in the corner, with its list of what
	 * happened. Without JavaScript the notice alone says it.
	 *
	 * @param bool     $ok    Whether the operation went well.
	 * @param string   $title What was done, in a few words.
	 * @param string[] $lines What happened, one line each.
	 * @param bool     $save  A plain save, said at the top like "Settings saved" (1.0.17), not an operation that ran.
	 * @return string The value of the data-nx-report attribute (JSON), NOT escaped: the caller prints it with esc_attr() (1.11.6). Empty when it could not be made.
	 */
	public static function report_json( bool $ok, string $title, array $lines = array(), bool $save = false ): string {
		$clean = array();
		foreach ( array_slice( $lines, 0, 30 ) as $line ) {
			$line = is_scalar( $line ) ? trim( wp_strip_all_tags( (string) $line, true ) ) : '';
			if ( '' !== $line ) {
				$clean[] = $line;
			}
		}
		$json = wp_json_encode(
			array(
				'ok'    => $ok,
				'title' => trim( wp_strip_all_tags( $title, true ) ),
				'lines' => $clean,
				'place' => $save ? 'top' : 'bottom',
			)
		);
		return false === $json ? '' : $json;
	}

	/**
	 * Whether the person at the screen may open a screen.
	 *
	 * @param string $slug Screen slug.
	 */
	public static function may_open( string $slug ): bool {
		if ( self::admin_only( $slug ) ) {
			return Roles::admin();
		}
		if ( self::tools_only( $slug ) ) {
			return Roles::tools();
		}
		return Roles::settings();
	}

	/**
	 * The risky tool screens: they can damage a site's SEO (robots.txt and the
	 * other files, redirects, sitemaps, the bulk editor), so they need the extra
	 * "risky tools" right on top of the settings right.
	 *
	 * @param string $slug Screen slug.
	 */
	public static function tools_only( string $slug ): bool {
		return in_array( $slug, array(
			self::SLUG . '-redirects',
			self::SLUG . '-files',
			self::SLUG . '-sitemaps',
			self::SLUG . '-bulk-editor',
			// The spreadsheet changes the SEO of many pages at once, as the bulk editor does: the same permission (1.3.1).
			self::SLUG . '-spreadsheet',
		), true );
	}

	/**
	 * Takes out of a form what belongs to administrators alone, when someone
	 * else sends it: the advanced settings and the settings of the modules
	 * whose screens are theirs. A forged form changes nothing there.
	 *
	 * @param array $raw Posted settings.
	 */
	public static function without_admin_fields( array $raw ): array {
		foreach ( array( 'always_include_canonical', 'lowercase_canonical', 'allowed_url_params', 'remove_generator', 'headers_enabled', 'inspector_enabled', 'admin_bar_enabled', 'delete_data_on_uninstall' ) as $key ) {
			unset( $raw[ $key ] );
		}
		if ( isset( $raw['modules'] ) && is_array( $raw['modules'] ) ) {
			foreach ( array( 'ai', 'gsc', 'pagespeed', 'indexnow', 'licence', 'license', 'headless', 'import' ) as $module ) {
				unset( $raw['modules'][ $module ] );
			}
		}
		return $raw;
	}

	/**
	 * What is said when the database refused a save.
	 */
	public static function not_saved(): string {
		return __( 'Not saved: the database refused the change. Nothing was changed. Try again in a moment.', 'seosonar' );
	}

	/**
	 * Handles the settings forms. Each screen posts its own fields only;
	 * Settings::update() keeps everything that was not posted.
	 */
	public static function save(): void {
		if ( ! Roles::settings() ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$slug = self::known_slug( isset( $_POST['seosonar_page'] ) ? sanitize_key( wp_unslash( $_POST['seosonar_page'] ) ) : '' );
		self::$saved_screen = $slug;
		if ( ! self::may_open( $slug ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'seosonar' ), 403 );
		}
		if ( apply_filters( 'seosonar_settings_locked', false ) ) {
			wp_die( esc_html__( 'SEOsonar is locked. Unlock it to change these settings.', 'seosonar' ), 403 );
		}
		// Every setting is plain text, a number, a switch or a list of them: tags are removed from each value as it is
		// read (1.11.8). The few that are the text of a file kept as typed are then read apart, validated (see
		// Input::file_text()). Settings::sanitize() gives each field its own rule before anything is written.
		$raw = isset( $_POST['seosonar'] ) && is_array( $_POST['seosonar'] ) ? map_deep( wp_unslash( $_POST['seosonar'] ), 'wp_strip_all_tags' ) : array();
		$raw = self::with_typed_texts( $raw, self::ACTION );
		Settings::failed();
		self::apply_settings( $slug, self::allowed_fields( $raw ) );

		wp_safe_redirect( self::url( $slug, Settings::failed() ? array( 'failed' => '1' ) : array( 'updated' => '1' ) ) );
		exit;
	}

	/**
	 * Saves the settings for the AJAX form, and answers with a short message for
	 * the toast and the address of the screen to draw again. The same checks and the same save path
	 * as the normal submit above.
	 */
	public static function save_ajax(): void {
		if ( ! Roles::settings() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change these settings.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::ACTION );
		$slug = self::known_slug( isset( $_POST['seosonar_page'] ) ? sanitize_key( wp_unslash( $_POST['seosonar_page'] ) ) : '' );
		self::$saved_screen = $slug;
		if ( ! self::may_open( $slug ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change these settings.', 'seosonar' ) ), 403 );
		}
		if ( apply_filters( 'seosonar_settings_locked', false ) ) {
			wp_send_json_error( array( 'message' => __( 'SEOsonar is locked. Unlock it to change these settings.', 'seosonar' ) ), 403 );
		}
		// Every setting is plain text, a number, a switch or a list of them: tags are removed from each value as it is
		// read (1.11.8). The few that are the text of a file kept as typed are then read apart, validated (see
		// Input::file_text()). Settings::sanitize() gives each field its own rule before anything is written.
		$raw = isset( $_POST['seosonar'] ) && is_array( $_POST['seosonar'] ) ? map_deep( wp_unslash( $_POST['seosonar'] ), 'wp_strip_all_tags' ) : array();
		$raw = self::with_typed_texts( $raw, self::ACTION );
		Settings::failed();
		self::apply_settings( $slug, self::allowed_fields( $raw ) );
		if ( Settings::failed() ) {
			wp_send_json_error( array( 'message' => self::not_saved() ) );
		}
		// The screen is then asked for again, as after the plain submit: only the
		// server knows what it now shows (a key refused, an account connected).
		wp_send_json_success(
			array(
				'message'  => __( 'Settings saved', 'seosonar' ),
				'redirect' => self::url( $slug, array( 'updated' => '1' ) ),
			)
		);
	}

	/**
	 * The screen whose form this request saved, as the save handler read it under its nonce; '' when none was.
	 *
	 * @return string
	 */
	public static function saved_screen(): string {
		return self::$saved_screen;
	}

	/**
	 * Puts back, at their place among the settings read from a form, the texts that are kept as typed: each is
	 * read apart by Input::file_text(), under the nonce of the form, validated and not stripped of tags.
	 *
	 * @param array  $raw          Settings read from the form, tags removed.
	 * @param string $nonce_action Nonce action of the form.
	 * @return array
	 */
	private static function with_typed_texts( array $raw, string $nonce_action ): array {
		foreach ( Settings::typed_texts() as $field ) {
			$text = \SEOsonar\Input::file_text( 'seosonar', $field['path'], $field['max'], $nonce_action );
			// A text that is not valid at that place (too long, not a text) is not saved in another form: the file stays as it was.
			$raw = null !== $text ? Settings::put( $raw, $field['path'], $text ) : Settings::drop( $raw, $field['path'] );
		}
		return $raw;
	}

	/**
	 * The screen a form names, when it is one of ours; the general screen otherwise.
	 *
	 * @param string $slug Name read from the form.
	 * @return string
	 */
	private static function known_slug( string $slug ): string {
		$pages = self::pages();
		return isset( $pages[ $slug ] ) ? $slug : self::SLUG . '-global';
	}

	/**
	 * The posted settings, with the fields only an admin may change removed when
	 * the person is not an admin.
	 *
	 * @return array
	 */
	private static function allowed_fields( array $raw ): array {
		if ( ! Roles::admin() ) {
			$raw = self::without_admin_fields( $raw );
		}
		// The settings of the risky tools are saved only by those who may use them, whatever screen the form names (1.3.0).
		if ( ! Roles::tools() ) {
			$raw = self::without_tools_fields( $raw );
		}
		return $raw;
	}

	/**
	 * Takes out of a form what belongs to the risky tools: the sitemaps,
	 * the text files (robots.txt and the others) and the redirections.
	 * The permission is checked on what is saved, not on the screen the form
	 * says it comes from: a form can be sent by hand with any name in it.
	 *
	 * @param array $raw Settings sent.
	 * @return array
	 */
	public static function without_tools_fields( array $raw ): array {
		unset( $raw['sitemaps'] );
		if ( isset( $raw['modules'] ) && is_array( $raw['modules'] ) ) {
			foreach ( array( 'files', 'redirects' ) as $module ) {
				unset( $raw['modules'][ $module ] );
			}
		}
		return $raw;
	}

	/**
	 * Saves the settings and does the work a given screen expects right after.
	 *
	 * @param string $slug The screen.
	 * @param array  $raw  The posted settings.
	 */
	private static function apply_settings( string $slug, array $raw ): void {
		Settings::update( $raw );
		// On the Sitemaps screen the owner expects to see the result at once.
		if ( Sitemaps_Page::SLUG === $slug ) {
			Sitemaps::rebuild();
		}
	}

	/**
	 * Switches a module on or off, from the dashboard.
	 *
	 * The module itself decides what "on" means: the request goes through
	 * Settings::update() like any other setting, where only the module that
	 * owns the name reads it. A name no module answers to changes nothing.
	 */
	public static function toggle_module(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::TOGGLE );
		if ( apply_filters( 'seosonar_settings_locked', false ) ) {
			wp_die( esc_html__( 'SEOsonar is locked. Unlock it to change these settings.', 'seosonar' ), 403 );
		}

		Settings::failed();
		self::switch_module( isset( $_POST['seosonar_module'] ) ? sanitize_key( wp_unslash( $_POST['seosonar_module'] ) ) : '', ! empty( $_POST['seosonar_enable'] ) );
		wp_safe_redirect( self::url( self::SLUG, Settings::failed() ? array( 'failed' => '1' ) : array( 'updated' => '1' ) ) );
		exit;
	}

	/**
	 * The same, asked by the script of the dashboard (1.1.0): the switch of
	 * a module turns without the page being loaded again. Same right, same
	 * nonce, same lock as the plain form.
	 */
	public static function toggle_module_ajax(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change these settings.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::TOGGLE );
		if ( apply_filters( 'seosonar_settings_locked', false ) ) {
			wp_send_json_error( array( 'message' => __( 'SEOsonar is locked. Unlock it to change these settings.', 'seosonar' ) ), 403 );
		}
		Settings::failed();
		$on = self::switch_module( isset( $_POST['seosonar_module'] ) ? sanitize_key( wp_unslash( $_POST['seosonar_module'] ) ) : '', ! empty( $_POST['seosonar_enable'] ) );
		if ( Settings::failed() ) {
			wp_send_json_error( array( 'message' => self::not_saved() ) );
		}
		wp_send_json_success( array( 'message' => $on ? __( 'Module switched on', 'seosonar' ) : __( 'Module switched off', 'seosonar' ) ) );
	}

	/**
	 * Switches the module named in the request on or off. The caller has
	 * checked the person, the nonce and the lock.
	 *
	 * @return bool Whether the module was asked on.
	 */
	private static function switch_module( string $module, bool $enable ): bool {
		if ( 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $module ) ) {
			Settings::update(
				array(
					'modules' => array(
						$module => array( 'enabled' => $enable ? '1' : '0' ),
					),
				)
			);
		}
		return $enable;
	}

	/**
	 * Recounts the dashboard figures.
	 */
	public static function refresh_health(): void {
		if ( ! Roles::settings() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::REFRESH );
		Health::flush();
		wp_safe_redirect( self::url( self::SLUG ) );
		exit;
	}

	/**
	 * Prints the screen asked for.
	 */
	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- picks which screen to show, nothing is changed.
		$slug = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::SLUG;
		// The screen asked in the background after a save (1.1.0), to be compared with the one shown: what it says once is left for the person.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a way to read the screen, nothing is changed; it only keeps messages from being forgotten.
		if ( isset( $_GET['nx_peek'] ) ) {
			\SEOsonar\Store::peek( true );
		}
		self::render_page( $slug );
	}

	/**
	 * Prints one screen inside the shared frame.
	 *
	 * @param string $slug Screen slug.
	 */
	public static function render_page( string $slug ): void {
		$pages = self::pages();
		if ( ! isset( $pages[ $slug ] ) ) {
			$slug = self::SLUG;
		}
		if ( ! self::may_open( $slug ) ) {
			return;
		}
		// When a password lock is on and not opened, show the lock screen instead.
		// Unless the screen may be shown to be read, with nothing to change (1.0.19):
		// the saves stay refused by the same lock, whatever the screen shows.
		$locked  = (bool) apply_filters( 'seosonar_settings_locked', false );
		$reading = $locked && true === apply_filters( 'seosonar_read_only_view', false, $slug );
		if ( $locked && ! $reading ) {
			do_action( 'seosonar_render_lock', $slug );
			return;
		}
		$page     = $pages[ $slug ];
		$settings = Settings::all();
		?>
		<div class="wrap nx-app<?php echo $reading ? ' nx-readonly' : ''; ?>">
			<header class="nx-top">
				<div class="nx-brand">
					<span class="nx-logo"><?php echo wp_kses( Brand::logo( 44 ), \SEOsonar\Kses::admin() ); ?></span>
					<span class="nx-name"><span class="nx-name-seo">SEO</span>sonar</span>
					<?php
					/**
					 * Fires beside the name of the plugin, at the top of its screens.
					 */
					do_action( 'seosonar_brand_badges' );
					?>
					<span class="nx-version"><?php echo esc_html( SEOSONAR_VERSION ); ?></span>
					<?php if ( Settings::is_forced_noindex() ) : ?>
						<span class="nx-badge nx-badge-warn" title="<?php esc_attr_e( 'Search engines are kept out of this site: every page is sent as noindex, nofollow.', 'seosonar' ); ?>"><?php echo esc_html( wp_get_environment_type() ); ?> · noindex</span>
					<?php endif; ?>
				</div>
				<?php // The search of the settings (1.1.0): the script fills it from the screens the person may open; without the script it is not shown. ?>
				<div class="nx-find" data-nx-find>
					<label class="screen-reader-text" for="nx-find-input"><?php esc_html_e( 'Search the settings', 'seosonar' ); ?></label>
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<input type="search" id="nx-find-input" class="nx-find-input" placeholder="<?php esc_attr_e( 'Search the settings', 'seosonar' ); ?>" autocomplete="off" spellcheck="false" role="combobox" aria-expanded="false" aria-controls="nx-find-list" aria-autocomplete="list" />
					<ul class="nx-find-list" id="nx-find-list" role="listbox" aria-label="<?php esc_attr_e( 'Settings found', 'seosonar' ); ?>" hidden></ul>
				</div>
				<?php do_action( 'seosonar_header_actions' ); ?>
				<?php
				$groups  = self::groups();
				$grouped = self::grouped();
				$inside  = isset( $grouped[ $page['group'] ] ) ? $grouped[ $page['group'] ] : array( $slug );
				?>
				<nav class="nx-tabs" aria-label="<?php esc_attr_e( 'SEOsonar sections', 'seosonar' ); ?>">
					<?php foreach ( $grouped as $group => $slugs ) : ?>
						<?php
						// A big title is a plain link to the first of its screens (1.3.1). The list that opened under it
						// (17/11/2026) said twice what the menu of the screens already says, beside the screen or in a
						// row above it, and hid the screen it opened over. The script still needs the names and the
						// addresses of the screens of every title, for the search of the settings: they are given to it as data.
						$screens = array();
						foreach ( $slugs as $menu_slug ) {
							$screens[] = array(
								't' => (string) $pages[ $menu_slug ]['title'],
								'u' => self::url( $menu_slug ),
								'c' => $menu_slug === $slug ? 1 : 0,
							);
						}
						?>
						<div class="nx-tab-item" data-nx-group="<?php echo esc_attr( $group ); ?>" data-nx-screens="<?php echo esc_attr( (string) wp_json_encode( count( $slugs ) > 1 ? $screens : array() ) ); ?>">
							<a class="nx-tab<?php echo $group === $page['group'] ? ' is-current' : ''; ?>" href="<?php echo esc_url( self::url( $slugs[0] ) ); ?>"<?php echo $slugs[0] === $slug ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $groups[ $group ] ); ?></a>
						</div>
					<?php endforeach; ?>
				</nav>
			</header>

			<?php
			// The screens of the big title, beside the screen on a wide window and in a row above it on a narrow one (1.1.0).
			// The tools hold wide tables: they keep the row until the window is very wide.
			$side = count( $inside ) > 1;
			?>
			<div class="nx-shell<?php echo $side ? ' has-side' : ''; ?><?php echo $side && 'tools' === $page['group'] ? ' is-wide' : ''; ?>">
			<?php if ( $side ) : ?>
				<?php /* translators: %s: a big title of the menu, such as "Settings". */ ?>
				<nav class="nx-subtabs" aria-label="<?php echo esc_attr( sprintf( __( 'Screens of "%s"', 'seosonar' ), $groups[ $page['group'] ] ) ); ?>">
					<span class="nx-subtabs-title" aria-hidden="true"><?php echo esc_html( $groups[ $page['group'] ] ); ?></span>
					<?php foreach ( $inside as $page_slug ) : ?>
						<a class="nx-subtab<?php echo $page_slug === $slug ? ' is-current' : ''; ?>" href="<?php echo esc_url( self::url( $page_slug ) ); ?>"<?php echo $page_slug === $slug ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $pages[ $page_slug ]['title'] ); ?></a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>
			<div class="nx-main">

			<h1 class="nx-title"><?php echo esc_html( $page['title'] ); ?><?php if ( ! empty( $page['badge'] ) ) : ?> <span class="nx-badge nx-badge-brand"><?php echo esc_html( $page['badge'] ); ?></span><?php endif; ?></h1>
			<hr class="wp-header-end" />

			<?php
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags only.
			$nx_failed  = isset( $_GET['failed'] );
			$nx_updated = isset( $_GET['updated'] );
			// phpcs:enable
			?>
			<?php if ( $nx_failed ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( self::not_saved() ); ?></p></div>
			<?php elseif ( $nx_updated ) : ?>
				<?php // Said once (1.0.18): the script of the screens says it at the top right and takes this notice away; without JavaScript the notice says it. ?>
				<div class="notice notice-success is-dismissible nx-saved-note"><p><?php esc_html_e( 'Settings saved.', 'seosonar' ); ?></p></div>
			<?php endif; ?>

			<?php $sitemap_error = Sitemaps::active() ? Sitemaps::last_error() : ''; ?>
			<?php if ( '' !== $sitemap_error ) : ?>
				<div class="notice notice-error"><p><strong><?php esc_html_e( 'Sitemaps:', 'seosonar' ); ?></strong> <?php echo esc_html( $sitemap_error ); ?></p></div>
			<?php endif; ?>

			<?php if ( $reading ) : ?>
				<?php
				/**
				 * Fires above a screen shown to be read: who shows it says why nothing can be changed.
				 *
				 * @param string $slug Screen slug.
				 */
				do_action( 'seosonar_read_only_notice', $slug );
				?>
				<?php // Every field and button of the screen is off, whatever form it sits in; no form of settings is printed, nor its nonce. ?>
				<fieldset class="nx-readonly-set" disabled="disabled">
					<div class="nx-form"><?php call_user_func( $page['callback'], $settings ); ?></div>
				</fieldset>
			<?php elseif ( $page['form'] ) : ?>
				<?php
				// The screen is printed aside first, to take its shape (1.1.0): everything it shows but the values of its fields.
				// After a save the script compares the shape of the screen it holds with the one the server now prints: the
				// same shape means only values moved, and the page need not be loaded again.
				ob_start();
				call_user_func( $page['callback'], $settings );
				$body = (string) ob_get_clean();
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nx-form" data-nx-shape="<?php echo esc_attr( self::shape( $body ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<input type="hidden" name="seosonar_page" value="<?php echo esc_attr( $slug ); ?>" />
					<?php wp_nonce_field( self::ACTION ); ?>
					<?php echo wp_kses( $body, \SEOsonar\Kses::admin() ); ?>
					<div class="nx-savebar"><?php submit_button( __( 'Save changes', 'seosonar' ), 'primary', 'submit', false ); ?></div>
				</form>
			<?php else : ?>
				<?php call_user_func( $page['callback'], $settings ); ?>
			<?php endif; ?>
			</div>
			</div>
		</div>
		<?php
	}

	/**
	 * The shape of a screen of settings: a print of everything it shows
	 * except the values of its fields (what is typed, ticked or chosen).
	 * Two prints that match differ by those values only.
	 *
	 * @param string $html What the screen printed.
	 * @return string
	 */
	public static function shape( string $html ): string {
		$html = (string) preg_replace( '#(<textarea\b[^>]*>).*?(</textarea>)#is', '$1$2', $html );
		$html = (string) preg_replace( '#\s(?:value|checked|selected)(?:=(?:"[^"]*"|\'[^\']*\'))?(?=[\s/>])#i', '', $html );
		return md5( (string) preg_replace( '/\s+/', ' ', $html ) );
	}

	/*
	 * Screens.
	 */

	/**
	 * Global SEO: output switch, title rules, global templates.
	 *
	 * @param array $settings All settings.
	 */
	public static function page_global( array $settings ): void {
		$global = $settings['global'];

		self::card_open( __( 'Output', 'seosonar' ), '', 'output' );
		self::switch_row( 'seosonar[render_enabled]', ! empty( $settings['render_enabled'] ), __( 'SEO Tags in the Page Head', 'seosonar' ), __( 'Prints the title, description, robots, canonical and structured data in your pages. Switch off while another SEO plugin is still active, or when a separate front prints the tags itself.', 'seosonar' ) );
		self::card_close();

		self::card_open( __( 'Titles', 'seosonar' ), '', 'titles' );
		self::field_open( __( 'Title Separator', 'seosonar' ), 'nx-separator' );
		?>
		<select id="nx-separator" name="seosonar[separator]">
			<?php foreach ( Settings::SEPARATORS as $separator ) : ?>
				<option value="<?php echo esc_attr( $separator ); ?>" <?php selected( $settings['separator'], $separator ); ?>><?php echo esc_html( $separator ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
		self::field_close();

		self::field_open( __( 'Site Name', 'seosonar' ), 'nx-site-name' );
		?>
		<input type="text" class="regular-text" id="nx-site-name" name="seosonar[site_name]" value="<?php echo esc_attr( $settings['site_name'] ); ?>" placeholder="<?php echo esc_attr( Settings::site_name() ); ?>" maxlength="100" />
		<select name="seosonar[site_name_position]" aria-label="<?php esc_attr_e( 'Site name position', 'seosonar' ); ?>">
			<option value="after" <?php selected( $settings['site_name_position'], 'after' ); ?>><?php esc_html_e( 'After the title', 'seosonar' ); ?></option>
			<option value="before" <?php selected( $settings['site_name_position'], 'before' ); ?>><?php esc_html_e( 'Before the title', 'seosonar' ); ?></option>
			<option value="none" <?php selected( $settings['site_name_position'], 'none' ); ?>><?php esc_html_e( 'Not added', 'seosonar' ); ?></option>
		</select>
		<?php
		self::field_close( __( 'Leave empty to use the WordPress site title.', 'seosonar' ) );

		self::field_open( __( 'Length Limits', 'seosonar' ) );
		?>
		<label><?php esc_html_e( 'Title', 'seosonar' ); ?>
			<input type="number" class="small-text" name="seosonar[max_title_length]" value="<?php echo esc_attr( (string) $settings['max_title_length'] ); ?>" min="30" max="120" />
		</label>
		&nbsp;
		<label><?php esc_html_e( 'Description', 'seosonar' ); ?>
			<input type="number" class="small-text" name="seosonar[max_description_length]" value="<?php echo esc_attr( (string) $settings['max_description_length'] ); ?>" min="50" max="320" />
		</label>
		<?php
		self::field_close( __( 'In characters.', 'seosonar' ) );

		self::switch_row( 'seosonar[truncate_title]', ! empty( $settings['truncate_title'] ), __( 'Shorten Long Titles', 'seosonar' ), __( 'Cuts a title that is over the limit, on a word boundary.', 'seosonar' ) );
		self::switch_row( 'seosonar[truncate_description]', ! empty( $settings['truncate_description'] ), __( 'Shorten Long Descriptions', 'seosonar' ), __( 'Cuts a description that is over the limit, on a word boundary.', 'seosonar' ) );
		self::card_close();

		self::card_open( __( 'Global templates', 'seosonar' ), __( 'Used by every page that has nothing more specific. Each value is taken from the first level that sets it: the item itself, then its content type, then these.', 'seosonar' ), 'templates' );
		self::tokens();

		self::field_open( __( 'Title Template', 'seosonar' ), 'nx-global-title' );
		?>
		<input type="text" class="large-text code" id="nx-global-title" name="seosonar[global][title]" value="<?php echo esc_attr( $global['title'] ); ?>" maxlength="300" />
		<?php
		self::field_close( __( 'The site name is added automatically, at the position chosen above.', 'seosonar' ) );

		self::field_open( __( 'Description Template', 'seosonar' ), 'nx-global-description' );
		?>
		<input type="text" class="large-text code" id="nx-global-description" name="seosonar[global][description]" value="<?php echo esc_attr( $global['description'] ); ?>" maxlength="500" />
		<?php
		self::field_close();

		self::field_open( __( 'Search Engines', 'seosonar' ) );
		self::tristate( 'seosonar[global][robots][index]', $global['robots'], 'index', __( 'Index', 'seosonar' ), __( 'Noindex', 'seosonar' ), __( 'Default (index)', 'seosonar' ) );
		self::tristate( 'seosonar[global][robots][follow]', $global['robots'], 'follow', __( 'Follow', 'seosonar' ), __( 'Nofollow', 'seosonar' ), __( 'Default (follow)', 'seosonar' ) );
		foreach ( array( 'noarchive', 'nosnippet', 'noimageindex' ) as $flag ) :
			?>
			<label class="nx-inline">
				<input type="hidden" name="seosonar[global][robots][<?php echo esc_attr( $flag ); ?>]" value="" />
				<input type="checkbox" name="seosonar[global][robots][<?php echo esc_attr( $flag ); ?>]" value="1" <?php checked( ! empty( $global['robots'][ $flag ] ) ); ?> />
				<code><?php echo esc_html( $flag ); ?></code>
			</label>
			<?php
		endforeach;
		self::field_close();
		self::card_close();

		$links = \SEOsonar\External_Links::settings();
		self::card_open( __( 'Links to other sites', 'seosonar' ), __( 'Applied when a page is shown: your content is never rewritten, and switching an option off gives every link back as it was. Links to this site and to the domains below stay as they are.', 'seosonar' ), 'external-links' );
		self::switch_row( 'seosonar[external_links][new_tab]', $links['new_tab'], __( 'Open in a New Tab', 'seosonar' ), __( 'Adds target="_blank" with rel="noopener" to links that have no target of their own.', 'seosonar' ) );
		self::switch_row( 'seosonar[external_links][nofollow]', $links['nofollow'], __( 'Add Nofollow', 'seosonar' ), __( 'Tells search engines not to pass trust to the linked site. Links already marked nofollow, sponsored or ugc are left as they are.', 'seosonar' ) );
		self::field_open( __( 'Domains Left As They Are', 'seosonar' ), 'nx-ext-except' );
		?>
		<textarea id="nx-ext-except" class="large-text code" rows="4" name="seosonar[external_links][except]" placeholder="example.com"><?php echo esc_textarea( implode( "\n", $links['except'] ) ); ?></textarea>
		<?php
		self::field_close( __( 'One domain per line. Its subdomains are included: example.com also covers shop.example.com.', 'seosonar' ) );
		self::card_close();
	}

	/**
	 * Content SEO: one row of templates per content type.
	 *
	 * @param array $settings All settings.
	 */
	public static function page_content( array $settings ): void {
		$global = $settings['global'];

		self::card_open( __( 'Templates by content type', 'seosonar' ), __( 'Leave a field empty to inherit the value shown in grey. A single item can still set its own title and description in its edit screen, and a category can give its own to its pages: open the category.', 'seosonar' ), 'content-templates' );
		self::tokens();
		?>
		<div class="nx-table-wrap">
			<table class="nx-table nx-types">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Content type', 'seosonar' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Title template', 'seosonar' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Description template', 'seosonar' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Search engines', 'seosonar' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( Settings::type_keys() as $type_key => $label ) :
						$stored  = isset( $settings['types'][ $type_key ] ) && is_array( $settings['types'][ $type_key ] ) ? $settings['types'][ $type_key ] : array();
						$builtin = Settings::type_defaults( $type_key );
						$name    = 'seosonar[types][' . $type_key . ']';

						$title_hint = ! empty( $builtin['title'] ) ? $builtin['title'] : $global['title'];
						$desc_hint  = ! empty( $builtin['description'] ) ? $builtin['description'] : $global['description'];

						$default_index = true;
						if ( isset( $global['robots']['index'] ) ) {
							$default_index = (bool) $global['robots']['index'];
						}
						if ( isset( $builtin['robots']['index'] ) ) {
							$default_index = (bool) $builtin['robots']['index'];
						}
						$default_label = $default_index ? __( 'Default (index)', 'seosonar' ) : __( 'Default (noindex)', 'seosonar' );
						?>
						<tr>
							<th scope="row">
								<?php echo esc_html( $label ); ?>
								<code><?php echo esc_html( $type_key ); ?></code>
							</th>
							<td><input type="text" class="large-text code" name="<?php echo esc_attr( $name . '[title]' ); ?>" value="<?php echo esc_attr( isset( $stored['title'] ) ? $stored['title'] : '' ); ?>" placeholder="<?php echo esc_attr( $title_hint ); ?>" maxlength="300" aria-label="<?php esc_attr_e( 'Title template', 'seosonar' ); ?>" /></td>
							<td><input type="text" class="large-text code" name="<?php echo esc_attr( $name . '[description]' ); ?>" value="<?php echo esc_attr( isset( $stored['description'] ) ? $stored['description'] : '' ); ?>" placeholder="<?php echo esc_attr( $desc_hint ); ?>" maxlength="500" aria-label="<?php esc_attr_e( 'Description template', 'seosonar' ); ?>" /></td>
							<td><?php self::tristate( $name . '[robots][index]', isset( $stored['robots'] ) && is_array( $stored['robots'] ) ? $stored['robots'] : array(), 'index', __( 'Index', 'seosonar' ), __( 'Noindex', 'seosonar' ), $default_label ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		self::card_close();
	}

	/**
	 * Settings: canonical URLs, technical.
	 *
	 * @param array $settings All settings.
	 */
	public static function page_settings( array $settings ): void {
		self::card_open( __( 'Canonical URLs', 'seosonar' ), '', 'canonical' );
		self::switch_row( 'seosonar[always_include_canonical]', ! empty( $settings['always_include_canonical'] ), __( 'Canonical on Noindex Pages', 'seosonar' ), __( 'Prints a canonical URL even when the page is kept out of search engines.', 'seosonar' ) );
		self::switch_row( 'seosonar[lowercase_canonical]', ! empty( $settings['lowercase_canonical'] ), __( 'Lowercase Canonical URLs', 'seosonar' ), __( 'Writes the host and path of canonical URLs in lower case.', 'seosonar' ) );
		self::field_open( __( 'Kept URL Parameters', 'seosonar' ), 'nx-params' );
		?>
		<input type="text" class="regular-text code" id="nx-params" name="seosonar[allowed_url_params]" value="<?php echo esc_attr( implode( ', ', (array) $settings['allowed_url_params'] ) ); ?>" />
		<?php
		self::field_close( __( 'Comma-separated. Canonical URLs drop every query parameter except these.', 'seosonar' ) );
		self::card_close();

		self::card_open( __( 'Technical', 'seosonar' ), '', 'technical' );
		self::switch_row( 'seosonar[inspector_enabled]', ! empty( $settings['inspector_enabled'] ), __( 'SEO Inspector on the Front', 'seosonar' ), __( 'Shows a small SEOsonar panel on your public pages, for signed-in people who may edit the page: the title, meta description, index rule, canonical address, structured data and SEO score of that page. A visitor who is not signed in never sees it.', 'seosonar' ) );
		self::switch_row( 'seosonar[admin_bar_enabled]', ! empty( $settings['admin_bar_enabled'] ), __( 'SEOsonar in the Admin Bar', 'seosonar' ), __( 'Adds the SEOsonar menu to the bar at the top of the screen: the screens used most and, on a page of the site, the way to its SEO box and to the tests of Google. Shown only to the people who may use SEOsonar.', 'seosonar' ) );
		self::switch_row( 'seosonar[headers_enabled]', ! empty( $settings['headers_enabled'] ), __( 'X-Robots-Tag Header', 'seosonar' ), __( 'Also sends the robots rule as an HTTP header on pages that are restricted.', 'seosonar' ) );
		self::switch_row( 'seosonar[remove_generator]', ! empty( $settings['remove_generator'] ), __( 'Remove Generator Tag', 'seosonar' ), __( 'Takes the WordPress generator tag out of the page head.', 'seosonar' ) );
		self::switch_row( 'seosonar[delete_data_on_uninstall]', ! empty( $settings['delete_data_on_uninstall'] ), __( 'Delete Data on Uninstall', 'seosonar' ), __( 'Settings, SEO fields and sitemap files are removed when the plugin is deleted.', 'seosonar' ) );
		self::card_close();
	}

	/*
	 * Building blocks, shared with the modules.
	 */

	/**
	 * Opens a card.
	 *
	 * @param string $title       Card title.
	 * @param string $description Optional text under the title.
	 * @param string $topic       Optional help topic: adds "Learn more" when
	 *                            the topic has a help page.
	 * @param array  $actions     Optional buttons at the top right, each with
	 *                            "label" and "url".
	 */
	public static function card_open( string $title, string $description = '', string $topic = '', array $actions = array() ): void {
		$more = Help::link( $topic );
		?>
		<section class="nx-card">
			<header class="nx-card-head">
				<div class="nx-card-title">
					<h2><?php echo esc_html( $title ); ?></h2>
					<?php if ( '' !== $description || '' !== $more ) : ?>
						<p><?php echo esc_html( $description ); ?><?php echo wp_kses( $more, \SEOsonar\Kses::admin() ); ?></p>
					<?php endif; ?>
				</div>
				<?php if ( ! empty( $actions ) ) : ?>
					<div class="nx-card-actions">
						<?php foreach ( $actions as $action ) : ?>
							<?php if ( is_array( $action ) && ! empty( $action['label'] ) && ! empty( $action['url'] ) ) : ?>
								<a class="button" href="<?php echo esc_url( (string) $action['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( (string) $action['label'] ); ?></a>
							<?php endif; ?>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</header>
			<div class="nx-card-body">
		<?php
	}

	/**
	 * Closes a card.
	 */
	public static function card_close(): void {
		echo '</div></section>';
	}

	/**
	 * Opens a labelled field row.
	 *
	 * @param string $label Field label.
	 * @param string $for   ID of the control, when there is a single one.
	 * @param string $class Extra classes of the row.
	 */
	public static function field_open( string $label, string $for = '', string $class = '' ): void {
		echo '<div class="nx-field' . ( '' !== $class ? ' ' . esc_attr( $class ) : '' ) . '"><div class="nx-field-label">';
		if ( '' !== $for ) {
			printf( '<label for="%s">%s</label>', esc_attr( $for ), esc_html( $label ) );
		} else {
			echo esc_html( $label );
		}
		echo '</div><div class="nx-field-control">';
	}

	/**
	 * Closes a field row.
	 *
	 * @param string $help  Optional help text.
	 * @param string $topic Optional help topic, for a "Learn more" link.
	 */
	public static function field_close( string $help = '', string $topic = '' ): void {
		$more = Help::link( $topic );
		if ( '' !== $help || '' !== $more ) {
			echo '<p class="description">' . esc_html( $help ) . wp_kses( $more, \SEOsonar\Kses::admin() ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * An on/off option: its name, what it does, then the switch.
	 * A hidden field makes "off" an explicit value, so a screen only ever
	 * changes the switches it shows.
	 *
	 * @param string $name    Full field name.
	 * @param bool   $checked Current state.
	 * @param string $label   Name of the option.
	 * @param string $help    Optional explanation.
	 * @param string $topic   Optional help topic, for a "Learn more" link.
	 * @param array  $states  Optional words shown beside the switch when it
	 *                        is on, then off. "Enabled" and "Disabled" otherwise.
	 */
	public static function switch_row( string $name, bool $checked, string $label, string $help = '', string $topic = '', array $states = array() ): void {
		$id   = 'nx-' . trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $name ) ), '-' );
		$more = Help::link( $topic );
		$hint = '' !== $help || '' !== $more;
		$on   = isset( $states[0] ) && is_string( $states[0] ) && '' !== $states[0] ? $states[0] : __( 'Enabled', 'seosonar' );
		$off  = isset( $states[1] ) && is_string( $states[1] ) && '' !== $states[1] ? $states[1] : __( 'Disabled', 'seosonar' );
		?>
		<div class="nx-option">
			<label class="nx-option-name" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<?php if ( $hint ) : ?>
				<p class="description" id="<?php echo esc_attr( $id . '-help' ); ?>"><?php echo esc_html( $help ); ?><?php echo wp_kses( $more, \SEOsonar\Kses::admin() ); ?></p>
			<?php endif; ?>
			<?php // A label, so a click anywhere on the switch reaches its checkbox. ?>
			<label class="nx-switch">
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $checked ); ?><?php echo $hint ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : ''; ?> />
				<span class="nx-switch-track" aria-hidden="true"></span>
				<span class="nx-switch-state is-on" aria-hidden="true"><?php echo esc_html( $on ); ?></span>
				<span class="nx-switch-state is-off" aria-hidden="true"><?php echo esc_html( $off ); ?></span>
			</label>
		</div>
		<?php
	}

	/**
	 * The list of tokens, folded.
	 */
	public static function tokens(): void {
		?>
		<details class="nx-tokens">
			<summary><?php esc_html_e( 'Available tokens', 'seosonar' ); ?></summary>
			<ul>
				<?php foreach ( Tokens::available() as $token => $description ) : ?>
					<li><code>%<?php echo esc_html( $token ); ?>%</code> <?php echo esc_html( $description ); ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php
	}

	/**
	 * A three-state select: inherit, on, off.
	 *
	 * @param string $name          Field name.
	 * @param array  $map           Stored robots map.
	 * @param string $flag          Flag name.
	 * @param string $on_label      Label of the "on" choice.
	 * @param string $off_label     Label of the "off" choice.
	 * @param string $default_label Label of the "inherit" choice.
	 */
	public static function tristate( string $name, array $map, string $flag, string $on_label, string $off_label, string $default_label ): void {
		$current = '';
		if ( isset( $map[ $flag ] ) ) {
			$current = $map[ $flag ] ? '1' : '0';
		}
		?>
		<select name="<?php echo esc_attr( $name ); ?>" class="nx-inline">
			<option value="" <?php selected( $current, '' ); ?>><?php echo esc_html( $default_label ); ?></option>
			<option value="1" <?php selected( $current, '1' ); ?>><?php echo esc_html( $on_label ); ?></option>
			<option value="0" <?php selected( $current, '0' ); ?>><?php echo esc_html( $off_label ); ?></option>
		</select>
		<?php
	}
}
