<?php
/**
 * The setup: a first configuration in a few steps.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Context;
use SEOsonar\Identity;
use SEOsonar\Installer;
use SEOsonar\Item_Templates;
use SEOsonar\Meta_Store;
use SEOsonar\Resolver;
use SEOsonar\Roles;
use SEOsonar\Settings;
use SEOsonar\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A few questions, one screen each, saved as the person goes: the site, who is
 * behind it, what to tell search engines and AI assistants, the SEO plugin it
 * may come from, and how the description of each kind of page is written.
 * Each step only writes the settings it shows, through the
 * same checks as the settings screens. It is offered once after a first
 * install, can be put aside, and run again from the dashboard. Administrators
 * only.
 */
final class Setup_Page {

	const SLUG    = 'seosonar-setup';
	const OPTION  = 'seosonar_setup';
	const ACTION  = 'seosonar_setup';
	const DISMISS = 'seosonar_setup_dismiss';
	const PREVIEW = 'seosonar_setup_preview';
	const STEPS   = 6;

	/**
	 * Most kinds of page asked about, most taxonomies among them, and most categories listed for one kind.
	 */
	const MAX_TYPES = 8;
	const MAX_TAXES = 3;
	const MAX_TERMS = 12;

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
		add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'wp_ajax_' . self::PREVIEW, array( __CLASS__, 'preview' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_welcome' ) );
	}

	/**
	 * Right after a first activation, sends the administrator once to the setup
	 * screen with its welcome. Bulk and network activations are left alone.
	 */
	public static function maybe_welcome(): void {
		// A background request is not a screen, and the setup is the administrator's:
		// the welcome waits for the next page an administrator opens.
		if ( wp_doing_ajax() || ! Roles::admin() || ! \SEOsonar\Store::get_temp( 'seosonar_welcome' ) ) {
			return;
		}
		\SEOsonar\Store::delete_temp( 'seosonar_welcome' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads WordPress's own marker of a bulk activation, changes nothing.
		if ( isset( $_GET['activate-multi'] ) ) {
			return;
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/**
	 * The welcome shown above the first step: a sonar scope, a tick, and a line
	 * that says what comes next. Fixed markup, nothing of the request in it.
	 */
	private static function welcome_hero(): void {
		echo '<div class="nx-welcome">';
		echo wp_kses( self::radar_svg(), \SEOsonar\Kses::admin() );
		echo '<span class="nx-welcome-check" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="#ffffff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M5 13l4 4L19 7"></path></svg></span>';
		echo '<h2 class="nx-welcome-title">' . esc_html__( 'SEOsonar is active', 'seosonar' ) . '</h2>';
		echo '<p class="nx-welcome-text">' . esc_html__( 'Your site is now easier for search engines to find. A few short steps finish the setup: it takes a couple of minutes.', 'seosonar' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The sonar scope of the welcome: rings, cross, a sweep and two echoes.
	 *
	 * @return string
	 */
	private static function radar_svg(): string {
		$rings = '';
		foreach ( array( 92, 66, 42, 20 ) as $radius ) {
			$rings .= '<circle cx="110" cy="110" r="' . (int) $radius . '" fill="none" stroke="#ffffff" stroke-opacity="0.14" stroke-width="1.3"></circle>';
		}
		return '<svg class="nx-welcome-radar" viewBox="0 0 220 220" width="220" height="220" aria-hidden="true" focusable="false">'
			. '<defs><linearGradient id="nxw-sweep" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#75b443" stop-opacity="0"></stop><stop offset="1" stop-color="#75b443" stop-opacity="0.42"></stop></linearGradient></defs>'
			. $rings
			. '<line x1="18" y1="110" x2="202" y2="110" stroke="#ffffff" stroke-opacity="0.10" stroke-width="1"></line>'
			. '<line x1="110" y1="18" x2="110" y2="202" stroke="#ffffff" stroke-opacity="0.10" stroke-width="1"></line>'
			. '<path d="M110 110 L110 18 A92 92 0 0 1 175 45 Z" fill="url(#nxw-sweep)"></path>'
			. '<line x1="110" y1="110" x2="175" y2="45" stroke="#75b443" stroke-opacity="0.6" stroke-width="2"></line>'
			. '<circle cx="150" cy="70" r="4" fill="#75b443"></circle>'
			. '<circle cx="86" cy="150" r="3.4" fill="#f9aa33"></circle>'
			. '</svg>';
	}

	/**
	 * Stored state.
	 *
	 * @return array{pending:bool,kind:string,headless:bool|null}
	 */
	public static function state(): array {
		$raw = Store::get( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'pending'  => ! empty( $raw['pending'] ),
			'kind'     => isset( $raw['kind'] ) && in_array( $raw['kind'], array_keys( self::kinds() ), true ) ? $raw['kind'] : '',
			// Null until the question was answered once; a setup of 0.41.0 that
			// chose "headless" as the kind of site counts as a yes.
			'headless' => isset( $raw['headless'] ) ? (bool) $raw['headless'] : ( isset( $raw['kind'] ) && 'headless' === $raw['kind'] ? true : null ),
		);
	}

	/**
	 * Keeps the state.
	 *
	 * @param array $state State.
	 */
	private static function keep( array $state ): void {
		Store::set( self::OPTION, array_merge( self::state(), $state ), false );
	}

	/**
	 * Kinds of site.
	 *
	 * @return array<string,string>
	 */
	public static function kinds(): array {
		return array(
			'shop'     => __( 'An online shop', 'seosonar' ),
			'business' => __( 'The site of a business or a service', 'seosonar' ),
			'blog'     => __( 'A blog, a magazine or a personal site', 'seosonar' ),
		);
	}

	/**
	 * The offer of the setup, after a first install, on the dashboard of
	 * WordPress, the plugins screen and the SEOsonar screens.
	 */
	public static function notice(): void {
		if ( ! self::state()['pending'] || ! Roles::admin() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'dashboard' !== $id && 'plugins' !== $id && false === strpos( $id, Settings_Page::SLUG ) ) {
			return;
		}
		if ( false !== strpos( $id, self::SLUG ) ) {
			return;
		}
		?>
		<div class="notice notice-info nx-setup-notice">
			<p><strong><?php esc_html_e( 'Set up SEOsonar in two minutes', 'seosonar' ); ?></strong> — <?php esc_html_e( 'a few questions about your site, and the main settings are done.', 'seosonar' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( Settings_Page::url( self::SLUG ) ); ?>"><?php esc_html_e( 'Start the setup', 'seosonar' ); ?></a>
				<a class="button-link" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ); ?>"><?php esc_html_e( 'Not now', 'seosonar' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Puts the offer aside. The setup stays on the dashboard of SEOsonar.
	 */
	public static function dismiss(): void {
		if ( ! Roles::admin() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::DISMISS );
		self::keep( array( 'pending' => false ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Saves a step, then goes to the next one.
	 */
	public static function save(): void {
		if ( ! Roles::admin() ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$step = isset( $_POST['step'] ) ? max( 1, min( self::STEPS, absint( wp_unslash( $_POST['step'] ) ) ) ) : 1;
		// Every setting of the wizard is plain text or a switch: tags are removed from each value as it is read
		// (1.11.8); Settings::update() then gives each field its own rule. The kind is checked against the list.
		$raw      = isset( $_POST['seosonar'] ) && is_array( $_POST['seosonar'] ) ? map_deep( wp_unslash( $_POST['seosonar'] ), 'wp_strip_all_tags' ) : array();
		$kind     = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$headless = isset( $_POST['headless'] ) ? sanitize_key( wp_unslash( $_POST['headless'] ) ) : '';
		$headless = in_array( $headless, array( '0', '1' ), true ) ? '1' === $headless : null;

		$update = array();
		if ( 1 === $step ) {
			foreach ( array( 'site_name', 'separator' ) as $key ) {
				if ( isset( $raw[ $key ] ) ) {
					$update[ $key ] = $raw[ $key ];
				}
			}
			if ( isset( self::kinds()[ $kind ] ) ) {
				self::keep( array( 'kind' => $kind ) );
			}
			if ( null !== $headless ) {
				self::keep( array( 'headless' => $headless ) );
				$front = isset( $raw['front_url'] ) && is_string( $raw['front_url'] ) ? trim( $raw['front_url'] ) : '';
				if ( $headless && '' !== $front ) {
					// Yes, with an address: the Headless module is switched on and
					// writes every public address on that front.
					$update['modules']['headless'] = array(
						'enabled'   => '1',
						'front_url' => $front,
					);
				} elseif ( ! $headless && Settings::module( 'headless', array( 'enabled' => false ) )['enabled'] ) {
					// No, while the module was on: switched off; its other
					// settings stay, for the day the answer changes again.
					$update['modules']['headless'] = array( 'enabled' => '0' );
				}
			}
		} elseif ( 2 === $step && isset( $raw['identity'] ) && is_array( $raw['identity'] ) ) {
			$update['identity'] = array_intersect_key( $raw['identity'], array_flip( array( 'enabled', 'type', 'name', 'logo', 'local', 'local_type' ) ) );
		} elseif ( 3 === $step ) {
			$update['sitemaps'] = array( 'enabled' => ! empty( $raw['sitemap'] ) ? '1' : '0' );
			$update['modules']  = array(
				'llms'     => array( 'enabled' => ! empty( $raw['llms'] ) ? '1' : '0' ),
				'indexnow' => array( 'enabled' => ! empty( $raw['indexnow'] ) ? '1' : '0' ),
			);
		} elseif ( 5 === $step ) {
			$update = self::read_templates( $raw );
			self::save_categories( isset( $raw['cat'] ) && is_array( $raw['cat'] ) ? $raw['cat'] : array() );
		}
		if ( array() !== $update ) {
			Settings::update( $update );
		}
		if ( self::STEPS - 1 <= $step ) {
			self::keep( array( 'pending' => false ) );
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG, array( 'step' => min( self::STEPS, $step + 1 ) ) ) );
		exit;
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! Roles::admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which step to show; nothing is changed.
		$step     = isset( $_GET['step'] ) ? max( 1, min( self::STEPS, absint( wp_unslash( $_GET['step'] ) ) ) ) : 1;
		$settings = Settings::all();
		$titles   = array(
			1 => __( 'Your site', 'seosonar' ),
			2 => __( 'Who is behind it', 'seosonar' ),
			3 => __( 'Search engines and AI assistants', 'seosonar' ),
			4 => __( 'Coming from another SEO plugin?', 'seosonar' ),
			5 => __( 'Descriptions of your pages', 'seosonar' ),
			6 => __( 'Done', 'seosonar' ),
		);
		if ( 1 === $step ) {
			self::welcome_hero();
		}
		echo '<ol class="nx-steps">';
		foreach ( $titles as $number => $title ) {
			printf( '<li class="%1$s">%2$s</li>', esc_attr( $number === $step ? 'is-current' : ( $number < $step ? 'is-done' : '' ) ), esc_html( $title ) );
		}
		echo '</ol>';

		/* translators: 1: step number, 2: number of steps, 3: title of the step. */
		Settings_Page::card_open( sprintf( __( 'Step %1$d of %2$d: %3$s', 'seosonar' ), $step, self::STEPS, $titles[ $step ] ), '', 'setup' );
		if ( self::STEPS === $step ) {
			self::step_done( $settings );
			Settings_Page::card_close();
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<input type="hidden" name="step" value="<?php echo esc_attr( (string) $step ); ?>" />
			<?php wp_nonce_field( self::ACTION ); ?>
			<?php call_user_func( array( __CLASS__, 'step_' . $step ), $settings ); ?>
			<p class="nx-setup-buttons">
				<?php if ( $step > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( Settings_Page::url( self::SLUG, array( 'step' => $step - 1 ) ) ); ?>"><?php esc_html_e( 'Back', 'seosonar' ); ?></a>
				<?php endif; ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save and continue', 'seosonar' ); ?></button>
			</p>
		</form>
		<?php
		Settings_Page::card_close();
	}

	/**
	 * Step 1: the kind of site, its name, the separator of the titles.
	 *
	 * @param array $settings Settings.
	 */
	public static function step_1( array $settings ): void {
		$state    = self::state();
		$kind     = $state['kind'];
		$module   = Settings::module( 'headless', array( 'enabled' => false ) );
		$headless = null === $state['headless'] ? ! empty( $module['enabled'] ) : $state['headless'];
		$front    = \SEOsonar\Settings::public_origin();
		Settings_Page::field_open( __( 'This Site Is', 'seosonar' ) );
		foreach ( self::kinds() as $key => $label ) {
			printf( '<label class="nx-block"><input type="radio" name="kind" value="%1$s" %2$s /> %3$s</label>', esc_attr( $key ), checked( $kind, $key, false ), esc_html( $label ) );
		}
		Settings_Page::field_close( __( 'It decides nothing on its own: it only tells the next steps what to suggest.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Shown by a Separate Front?', 'seosonar' ) );
		printf( '<label class="nx-block"><input type="radio" name="headless" value="0" %1$s data-nx-headless /> %2$s</label>', checked( $headless, false, false ), esc_html__( 'No: WordPress shows the pages itself (the usual case).', 'seosonar' ) );
		printf( '<label class="nx-block"><input type="radio" name="headless" value="1" %1$s data-nx-headless /> %2$s</label>', checked( $headless, true, false ), esc_html__( 'Yes: a separate front (Next.js, Nuxt, Astro…) shows the pages, WordPress only holds the content.', 'seosonar' ) );
		Settings_Page::field_close( __( 'Yes switches on the Headless module; No switches it off.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Address of the Front', 'seosonar' ), 'nx-setup-front', $headless ? 'nx-setup-headless' : 'nx-setup-headless is-hidden' );
		echo '<input type="url" class="regular-text code" id="nx-setup-front" name="seosonar[front_url]" value="' . esc_attr( $front ) . '" placeholder="https://www.example.com" />';
		Settings_Page::field_close( __( 'The address visitors see. Canonical URLs, structured data and sitemaps are then written on it.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Site Name', 'seosonar' ), 'nx-setup-name' );
		echo '<input type="text" class="regular-text" id="nx-setup-name" name="seosonar[site_name]" value="' . esc_attr( $settings['site_name'] ) . '" placeholder="' . esc_attr( Settings::site_name() ) . '" maxlength="100" />';
		Settings_Page::field_close( __( 'Added to the title of every page. Leave empty to use the WordPress site title.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Title Separator', 'seosonar' ), 'nx-setup-sep' );
		echo '<select id="nx-setup-sep" name="seosonar[separator]">';
		foreach ( Settings::SEPARATORS as $separator ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $separator ), selected( $settings['separator'], $separator, false ), esc_html( $separator ) );
		}
		echo '</select>';
		/* translators: %s: site name. */
		Settings_Page::field_close( sprintf( __( 'Between the title of the page and the site name, as in "Contact | %s".', 'seosonar' ), Settings::site_name() ) );
	}

	/**
	 * Step 2: who is behind the site.
	 *
	 * @param array $settings Settings.
	 */
	public static function step_2( array $settings ): void {
		$identity = Identity::settings();
		$image    = \SEOsonar\Social::image( (int) $identity['logo'] );
		Settings_Page::switch_row( 'seosonar[identity][enabled]', true, __( 'Tell Search Engines Who Is Behind the Site', 'seosonar' ), __( 'Google can then show the right name and logo for your site. Visitors see no change.', 'seosonar' ) );
		Settings_Page::field_open( __( 'The site belongs to', 'seosonar' ), 'nx-setup-type' );
		$kind = self::state()['kind'];
		$type = '' !== $identity['name'] ? $identity['type'] : ( 'blog' === $kind ? 'person' : 'organization' );
		echo '<select id="nx-setup-type" name="seosonar[identity][type]">';
		echo '<option value="organization"' . selected( $type, 'organization', false ) . '>' . esc_html__( 'An organisation', 'seosonar' ) . '</option>';
		echo '<option value="person"' . selected( $type, 'person', false ) . '>' . esc_html__( 'A person', 'seosonar' ) . '</option>';
		echo '</select>';
		Settings_Page::field_close();
		Settings_Page::field_open( __( 'Name', 'seosonar' ), 'nx-setup-org' );
		echo '<input type="text" class="regular-text" id="nx-setup-org" name="seosonar[identity][name]" value="' . esc_attr( '' !== $identity['name'] ? $identity['name'] : Settings::site_name() ) . '" maxlength="100" />';
		Settings_Page::field_close();
		Settings_Page::field_open( __( 'Logo or Photo', 'seosonar' ) );
		?>
		<div class="nxp-media" data-nxp-media>
			<img class="nx-social-default" src="<?php echo esc_url( $image['url'] ); ?>" alt="" data-nxp-media-preview<?php echo '' === $image['url'] ? ' hidden' : ''; ?> />
			<input type="hidden" name="seosonar[identity][logo]" value="<?php echo esc_attr( (int) $identity['logo'] > 0 ? (string) (int) $identity['logo'] : '' ); ?>" data-nxp-media-id />
			<button type="button" class="button" data-nxp-media-choose data-title="<?php esc_attr_e( 'Choose the logo or the photo', 'seosonar' ); ?>" data-button="<?php esc_attr_e( 'Use this image', 'seosonar' ); ?>"><?php esc_html_e( 'Choose an image', 'seosonar' ); ?></button>
			<button type="button" class="button-link nxp-media-remove" data-nxp-media-remove<?php echo (int) $identity['logo'] > 0 ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'seosonar' ); ?></button>
		</div>
		<?php
		Settings_Page::field_close( __( 'Address, phone and profiles can be added later in Site identity.', 'seosonar' ) );

		// A shop with a counter, an office, a restaurant (1.3.0): asked here, completed in Site identity.
		Settings_Page::switch_row( 'seosonar[identity][local]', ! empty( $identity['local'] ), __( 'Customers Come to Your Address', 'seosonar' ), __( 'A shop with a counter, an office, a restaurant: search engines can then show your opening hours and your place on a map. The address and the hours are filled in afterwards, in Site identity. Leave off for a site that only sells or publishes online.', 'seosonar' ) );
		Settings_Page::field_open( __( 'Kind of place', 'seosonar' ), 'nx-setup-local-type' );
		echo '<select id="nx-setup-local-type" name="seosonar[identity][local_type]">';
		foreach ( Identity_Page::local_types() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $identity['local_type'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		Settings_Page::field_close( __( 'Only used when the switch above is on.', 'seosonar' ) );
	}

	/**
	 * Step 3: sitemap, llms.txt, IndexNow.
	 *
	 * @param array $settings Settings.
	 */
	public static function step_3( array $settings ): void {
		if ( '0' === (string) get_option( 'blog_public' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'WordPress asks search engines not to index this site (Settings, Reading). Nothing set here changes that: untick that box when the site is ready.', 'seosonar' ) . '</p></div>';
		}
		$llms     = Settings::module( 'llms', array( 'enabled' => false ) );
		$indexnow = Settings::module( 'indexnow', array( 'enabled' => false ) );
		// On a first setup both are suggested; run again, the setup shows what is set.
		$first = self::state()['pending'];
		Settings_Page::switch_row( 'seosonar[sitemap]', ! empty( $settings['sitemaps']['enabled'] ), __( 'XML Sitemap', 'seosonar' ), __( 'The list of your pages that search engines read first. Recommended for every site.', 'seosonar' ) );
		Settings_Page::switch_row( 'seosonar[llms]', ! empty( $llms['enabled'] ) || $first, __( 'llms.txt', 'seosonar' ), __( 'A short map of your site for ChatGPT, Claude, Perplexity and other AI assistants, kept up to date.', 'seosonar' ) );
		Settings_Page::switch_row( 'seosonar[indexnow]', ! empty( $indexnow['enabled'] ) || $first, __( 'IndexNow', 'seosonar' ), __( 'Tells Bing, Yandex, Seznam and others a minute after you publish or change a page.', 'seosonar' ) );
	}

	/**
	 * Step 4: another SEO plugin.
	 *
	 * @param array $settings Settings.
	 */
	public static function step_4( array $settings ): void {
		$found = array();
		if ( class_exists( '\SEOsonar\Modules\Import\Sources' ) ) {
			foreach ( \SEOsonar\Modules\Import\Sources::all() as $key => $name ) {
				if ( array() !== \SEOsonar\Modules\Import\Sources::post_ids( $key, 0, 1 ) ) {
					$found[] = $name;
				}
			}
		}
		$active = Installer::detect_conflicts();
		if ( array() === $found && array() === $active ) {
			echo '<p>' . esc_html__( 'No other SEO plugin was found on this site: nothing to bring over.', 'seosonar' ) . '</p>';
			return;
		}
		if ( array() !== $found ) {
			/* translators: %s: names of SEO plugins. */
			echo '<p>' . esc_html( sprintf( __( 'Titles and descriptions of %s were found. The import brings them over, with their redirects, without deleting anything: you can run it now or later.', 'seosonar' ), implode( ', ', $found ) ) ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( Settings_Page::url( Settings_Page::SLUG . '-import' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the import', 'seosonar' ) . '</a></p>';
		}
		if ( array() !== $active ) {
			/* translators: %s: names of SEO plugins. */
			echo '<p>' . esc_html( sprintf( __( '%s is still active. SEOsonar keeps its tags off meanwhile, so pages never get two sets of tags. Once the import is done, deactivate it and switch on "SEO Tags in the Page Head" in Global SEO.', 'seosonar' ), implode( ', ', $active ) ) ) . '</p>';
		}
	}

	/**
	 * The kinds of page step 5 asks about: the types of page visitors
	 * open, then the taxonomies that sort them into categories. Tags and
	 * the special pages stay on the Content SEO screen.
	 *
	 * @return array<string,array{label:string,kind:string,name:string}>
	 */
	public static function template_types(): array {
		$posts = array();
		$taxes = array();
		foreach ( Settings::type_keys() as $type_key => $label ) {
			$name = (string) substr( $type_key, (int) strpos( $type_key, ':' ) + 1 );
			if ( 0 === strpos( $type_key, 'post:' ) && 'attachment' !== $name ) {
				$posts[ $type_key ] = array(
					'label' => (string) $label,
					'kind'  => 'post',
					'name'  => $name,
				);
			} elseif ( 0 === strpos( $type_key, 'tax:' ) && Item_Templates::supports( $name ) ) {
				$taxes[ $type_key ] = array(
					'label' => (string) $label,
					'kind'  => 'tax',
					'name'  => $name,
				);
			}
		}
		// A site with many kinds of page still gets its categories asked about: room is kept for them.
		$taxes = array_slice( $taxes, 0, self::MAX_TAXES, true );
		return array_slice( $posts, 0, self::MAX_TYPES - count( $taxes ), true ) + $taxes;
	}

	/**
	 * The ready-made descriptions offered for a kind of page. They are
	 * made of variables and punctuation only, so they read right in any
	 * language; words are for "My own".
	 *
	 * @param string $kind post or tax.
	 * @param string $name Post type or taxonomy.
	 * @return array<int,array{0:string,1:string}> Template, what it gives.
	 */
	public static function presets( string $kind, string $name ): array {
		$tokens = \SEOsonar\Tokens::available();
		if ( 'tax' === $kind ) {
			return array(
				array( '%excerpt%', __( 'Its own description', 'seosonar' ) ),
				array( '%title%. %excerpt%', __( 'Its name, then its description', 'seosonar' ) ),
			);
		}
		$presets = array(
			array( '%excerpt%', 'product' === $name ? __( 'Its short description, or the start of its text', 'seosonar' ) : __( 'Its excerpt, or the start of its text', 'seosonar' ) ),
			array( '%title%. %excerpt%', __( 'Its name, then the start of its text', 'seosonar' ) ),
		);
		if ( 'product' === $name && isset( $tokens['price'] ) ) {
			$presets[] = array( '%title% %sep% %price%. %excerpt%', __( 'Its name and its price, then the start of its text', 'seosonar' ) );
		}
		if ( array() !== Item_Templates::taxonomies( $name ) ) {
			$presets[] = array( '%title% %sep% %category%. %excerpt%', __( 'Its name and its category, then the start of its text', 'seosonar' ) );
		}
		return $presets;
	}

	/**
	 * The description template a kind of page has when its own field is
	 * left empty: the one built into the plugin for it, else the one of the site.
	 *
	 * @param string $type_key Type key.
	 */
	private static function inherited_description( string $type_key ): string {
		$builtin = Settings::type_defaults( $type_key );
		return ! empty( $builtin['description'] ) && is_string( $builtin['description'] ) ? $builtin['description'] : (string) Settings::all()['global']['description'];
	}

	/**
	 * A real page of a kind, to show a template on: the latest published
	 * page of a type, the fullest category of a taxonomy.
	 *
	 * @param string $kind post or tax.
	 * @param string $name Post type or taxonomy.
	 * @return array{0:string,1:int}|null Object type and ID.
	 */
	private static function sample( string $kind, string $name ): ?array {
		if ( 'tax' === $kind ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $name,
					'hide_empty' => false,
					'number'     => 1,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'fields'     => 'ids',
				)
			);
			return is_array( $terms ) && ! empty( $terms ) ? array( 'term', (int) $terms[0] ) : null;
		}
		$ids = get_posts(
			array(
				'post_type'              => $name,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return is_array( $ids ) && ! empty( $ids ) ? array( 'post', (int) $ids[0] ) : null;
	}

	/**
	 * What a description template gives on one page.
	 *
	 * @param array|null $sample   Object type and ID.
	 * @param string     $template Template.
	 */
	private static function described( ?array $sample, string $template ): string {
		$context = null !== $sample ? Context::for_object( $sample[0], $sample[1] ) : null;
		return null !== $context ? Resolver::description_for( $context, $template ) : '';
	}

	/**
	 * The top categories of a kind of page that can have their own
	 * description for their pages, the fullest first.
	 *
	 * @param string $post_type Post type.
	 * @return \WP_Term[]
	 */
	private static function categories( string $post_type ): array {
		$found = array();
		foreach ( Item_Templates::taxonomies( $post_type ) as $taxonomy ) {
			if ( ! Item_Templates::supports( $taxonomy ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'parent'     => 0,
					'number'     => self::MAX_TERMS,
					'orderby'    => 'count',
					'order'      => 'DESC',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term instanceof \WP_Term && count( $found ) < self::MAX_TERMS ) {
					$found[] = $term;
				}
			}
		}
		return $found;
	}

	/**
	 * Step 5, as saved: the description template chosen for each kind of page.
	 *
	 * @param array $raw What the step posted.
	 * @return array Settings to update.
	 */
	private static function read_templates( array $raw ): array {
		$chosen = isset( $raw['tpl'] ) && is_array( $raw['tpl'] ) ? $raw['tpl'] : array();
		$own    = isset( $raw['tpl_own'] ) && is_array( $raw['tpl_own'] ) ? $raw['tpl_own'] : array();
		$update = array();
		foreach ( self::template_types() as $type_key => $type ) {
			if ( ! isset( $chosen[ $type_key ] ) || ! is_string( $chosen[ $type_key ] ) ) {
				continue;
			}
			$choice  = $chosen[ $type_key ];
			$presets = self::presets( $type['kind'], $type['name'] );
			if ( 'own' === $choice ) {
				$template = isset( $own[ $type_key ] ) && is_string( $own[ $type_key ] ) ? Settings::clean_text( $own[ $type_key ], 500 ) : '';
			} elseif ( 1 === preg_match( '/^p([0-9])$/', $choice, $match ) && isset( $presets[ (int) $match[1] ] ) ) {
				$template = $presets[ (int) $match[1] ][0];
			} else {
				continue;
			}
			// What the kind of page gets anyway is not stored twice.
			$update['types'][ $type_key ] = array( 'description' => $template === self::inherited_description( $type_key ) ? '' : $template );
		}
		return $update;
	}

	/**
	 * Step 5, as saved: the description a category gives to its own pages.
	 * Only the categories the step listed are touched, and only that one value.
	 *
	 * @param array $posted Term ID => template.
	 */
	private static function save_categories( array $posted ): void {
		$allowed = array();
		foreach ( self::template_types() as $type ) {
			if ( 'post' === $type['kind'] ) {
				foreach ( self::categories( $type['name'] ) as $term ) {
					$allowed[ (int) $term->term_id ] = true;
				}
			}
		}
		foreach ( $posted as $term_id => $template ) {
			$term_id = (int) $term_id;
			if ( ! isset( $allowed[ $term_id ] ) || ! is_string( $template ) || ! current_user_can( 'edit_term', $term_id ) ) {
				continue;
			}
			$extra  = Meta_Store::get( 'term', $term_id )['extra'];
			$before = isset( $extra[ Item_Templates::DESCRIPTION ] ) ? (string) $extra[ Item_Templates::DESCRIPTION ] : '';
			$clean  = Settings::clean_text( $template, 500 );
			if ( $clean === $before ) {
				continue;
			}
			$extra[ Item_Templates::DESCRIPTION ] = $clean;
			Meta_Store::save( 'term', $term_id, array( 'extra' => $extra ) );
		}
	}

	/**
	 * Answers step 5 while a description is being typed: what it gives on
	 * the example page. Nothing is saved.
	 */
	public static function preview(): void {
		if ( ! Roles::admin() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::PREVIEW, 'nonce' );
		$template = isset( $_POST['template'] ) && is_string( $_POST['template'] ) ? Settings::clean_text( wp_strip_all_tags( wp_unslash( $_POST['template'] ) ), 500 ) : '';
		$type_key = isset( $_POST['type'] ) && is_string( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
		$term_id  = isset( $_POST['term'] ) ? absint( wp_unslash( $_POST['term'] ) ) : 0;
		$types    = self::template_types();
		$sample   = null;
		if ( $term_id > 0 ) {
			$term = get_term( $term_id );
			$post = $term instanceof \WP_Term && Item_Templates::supports( $term->taxonomy ) ? Item_Templates::sample( $term ) : 0;
			if ( $post > 0 ) {
				$sample = array( 'post', $post );
			}
		} elseif ( isset( $types[ $type_key ] ) ) {
			$sample = self::sample( $types[ $type_key ]['kind'], $types[ $type_key ]['name'] );
		}
		$text = '' !== $template ? self::described( $sample, $template ) : '';
		wp_send_json_success(
			array(
				'text'   => $text,
				'length' => mb_strlen( $text ),
			)
		);
	}

	/**
	 * Prints what a template gives on the example, or that it gives nothing.
	 *
	 * @param string $text   The description made.
	 * @param string $out    The field this line follows (data-nx-tpl-out), '' for a line that never changes.
	 * @param bool   $hidden Printed hidden, for the script to show.
	 */
	private static function preview_line( string $text, string $out = '', bool $hidden = false ): void {
		echo '<p class="nx-tpl-preview' . ( '' === $text ? ' is-empty' : '' ) . '"' . ( '' !== $out ? ' data-nx-tpl-out="' . esc_attr( $out ) . '"' : '' ) . ( $hidden ? ' hidden' : '' ) . ' data-nx-tpl-empty="' . esc_attr__( 'Nothing on this page: it has no text to take from.', 'seosonar' ) . '">' . esc_html( '' !== $text ? $text : __( 'Nothing on this page: it has no text to take from.', 'seosonar' ) ) . '</p>';
	}

	/**
	 * Step 5: how the description of each kind of page is written.
	 *
	 * @param array $settings Settings.
	 */
	public static function step_5( array $settings ): void {
		$global = (string) $settings['global']['description'];
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::PREVIEW,
			'nonce'  => wp_create_nonce( self::PREVIEW ),
		);
		echo '<p>' . esc_html__( 'Under the title of a page, search engines show a short description. Choose how it is written for each kind of page: every page that has no description of its own gets it. Each choice shows what it gives on a real page of your site.', 'seosonar' ) . '</p>';
		Settings_Page::tokens();
		echo '<div class="nx-tpl" data-nx-tpl="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		foreach ( self::template_types() as $type_key => $type ) {
			$stored  = isset( $settings['types'][ $type_key ]['description'] ) && is_string( $settings['types'][ $type_key ]['description'] ) ? $settings['types'][ $type_key ]['description'] : '';
			$now     = '' !== $stored ? $stored : self::inherited_description( $type_key );
			$presets = self::presets( $type['kind'], $type['name'] );
			$sample  = self::sample( $type['kind'], $type['name'] );
			$name    = 'seosonar[tpl][' . $type_key . ']';
			$id      = 'nx-tpl-' . sanitize_html_class( str_replace( ':', '-', $type_key ) );
			$picked  = 'own';
			foreach ( $presets as $number => $preset ) {
				if ( $preset[0] === $now ) {
					$picked = 'p' . $number;
					break;
				}
			}
			echo '<fieldset class="nx-tpl-type"><legend>' . esc_html( $type['label'] ) . '</legend>';
			if ( null !== $sample ) {
				$title = 'term' === $sample[0] ? (string) get_term_field( 'name', $sample[1] ) : get_the_title( $sample[1] );
				/* translators: %s: title of a page of the site. */
				echo '<p class="nx-muted nx-tpl-sample">' . esc_html( sprintf( __( 'Shown on: %s', 'seosonar' ), wp_strip_all_tags( is_string( $title ) ? $title : '' ) ) ) . '</p>';
			} else {
				echo '<p class="nx-muted nx-tpl-sample">' . esc_html__( 'No page of this kind is published yet, so there is no example to show.', 'seosonar' ) . '</p>';
			}
			// The kinds of page sorted into categories have two levels in this block: say which one each part is for.
			$terms = 'post' === $type['kind'] ? self::categories( $type['name'] ) : array();
			if ( ! empty( $terms ) ) {
				/* translators: %s: a kind of page, in the plural: Products, Posts. */
				echo '<p class="nx-tpl-scope">' . esc_html( sprintf( __( 'For all %s', 'seosonar' ), $type['label'] ) ) . '</p>';
			}
			foreach ( $presets as $number => $preset ) {
				echo '<label class="nx-tpl-choice"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( 'p' . $number ) . '" ' . checked( $picked, 'p' . $number, false ) . ' /> <span class="nx-tpl-what">' . esc_html( $preset[1] ) . '</span> <code>' . esc_html( $preset[0] ) . '</code></label>';
				if ( null !== $sample ) {
					self::preview_line( self::described( $sample, $preset[0] ) );
				}
			}
			$own = 'own' === $picked ? $now : '';
			echo '<label class="nx-tpl-choice" for="' . esc_attr( $id ) . '-radio"><input type="radio" id="' . esc_attr( $id ) . '-radio" name="' . esc_attr( $name ) . '" value="own" ' . checked( $picked, 'own', false ) . ' /> <span class="nx-tpl-what">' . esc_html__( 'My own', 'seosonar' ) . '</span></label>';
			echo '<input type="text" class="large-text code nx-tpl-own" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'seosonar[tpl_own][' . $type_key . ']' ) . '" value="' . esc_attr( $own ) . '" maxlength="500" placeholder="' . esc_attr( $global ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: a kind of page, such as Products. */ __( 'My own description for %s', 'seosonar' ), $type['label'] ) ) . '" data-nx-tpl-type="' . esc_attr( $type_key ) . '" data-nx-tpl-radio="' . esc_attr( $id ) . '-radio" />';
			if ( null !== $sample ) {
				self::preview_line( '' !== $own ? self::described( $sample, $own ) : '', $id, '' === $own );
			}

			// One step further for the kinds of page sorted into categories: a part of its own, set apart from "My own".
			if ( ! empty( $terms ) ) {
				$open = false;
				foreach ( $terms as $term ) {
					$open = $open || '' !== Item_Templates::of_term( (int) $term->term_id )['description'];
				}
				/* translators: %s: a kind of page, in the plural: Products, Posts. */
				echo '<details class="nx-tpl-cats"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html( sprintf( __( 'Only for the %s of one category (optional)', 'seosonar' ), $type['label'] ) ) . '</summary>';
				echo '<p class="description">' . esc_html__( 'What you write on a line replaces the choice above for the pages of that category only. Leave a line empty and its pages get the choice above. Sub-categories follow their parent. The other categories, and the title of their pages, are set on the screen of each category.', 'seosonar' ) . '</p>';
				foreach ( $terms as $term ) {
					$term_id = (int) $term->term_id;
					$value   = Item_Templates::of_term( $term_id )['description'];
					$field   = 'nx-tpl-cat-' . $term_id;
					$post    = Item_Templates::sample( $term );
					/* translators: 1: a kind of page, in the plural: Products, Posts. 2: name of a category. */
					echo '<div class="nx-tpl-cat"><label for="' . esc_attr( $field ) . '">' . esc_html( sprintf( __( '%1$s in "%2$s"', 'seosonar' ), $type['label'], $term->name ) ) . ' <span class="nx-muted">' . esc_html( number_format_i18n( (int) $term->count ) ) . '</span></label>';
					echo '<input type="text" class="large-text code" id="' . esc_attr( $field ) . '" name="' . esc_attr( 'seosonar[cat][' . $term_id . ']' ) . '" value="' . esc_attr( $value ) . '" maxlength="500" placeholder="' . esc_attr( $now ) . '" data-nx-tpl-term="' . esc_attr( (string) $term_id ) . '" />';
					if ( $post > 0 ) {
						self::preview_line( '' !== $value ? self::described( array( 'post', $post ), $value ) : '', $field, '' === $value );
					}
					echo '</div>';
				}
				echo '</details>';
			}
			echo '</fieldset>';
		}
		echo '</div>';
		echo '<p class="nx-muted">' . esc_html__( 'Tags, archives and the other kinds of page keep their templates in Content SEO, where the titles are set too.', 'seosonar' ) . '</p>';
	}

	/**
	 * The last step: what comes next.
	 *
	 * @param array $settings Settings.
	 */
	public static function step_done( array $settings ): void {
		echo '<p>' . esc_html__( 'The main settings are done. Every page now gets a title, a description and its structured data from the templates. Next, when you have a moment:', 'seosonar' ) . '</p>';
		$links = array();
		// What the answers given call for comes first.
		if ( ! empty( Identity::settings()['local'] ) && ! Identity::is_local() ) {
			$links[ Settings_Page::SLUG . '-identity' ] = __( 'Add your address and your opening hours', 'seosonar' );
		}
		if ( class_exists( '\SEOsonar\Modules\Gsc\Store' ) && ! \SEOsonar\Modules\Gsc\Store::connected() ) {
			$links[ \SEOsonar\Modules\Gsc\Admin::SLUG ] = __( 'Connect Google Search Console, to see your clicks and your positions', 'seosonar' );
		}
		$links += array(
			Settings_Page::SLUG . '-content' => __( 'Check the templates of each content type', 'seosonar' ),
			Spreadsheet_Page::SLUG           => __( 'Edit titles and descriptions in a spreadsheet', 'seosonar' ),
			Roles_Page::SLUG                 => __( 'Choose who may edit SEO', 'seosonar' ),
			Settings_Page::SLUG              => __( 'Go to the dashboard', 'seosonar' ),
		);
		echo '<ul class="nx-list">';
		foreach ( $links as $slug => $label ) {
			echo '<li><a href="' . esc_url( Settings_Page::url( $slug ) ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul>';
		if ( empty( $settings['render_enabled'] ) ) {
			echo '<p class="nx-muted">' . esc_html__( 'The SEO tags are still switched off (see Global SEO).', 'seosonar' ) . '</p>';
		}
	}
}
