<?php
/**
 * The "Search Console" screen, and what the SEO box says of a page.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Gsc;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Meta_Store;
use SEOsonar\Panel;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Integrations → Search Console: the connection, the figures of the
 * site, its pages and its searches; and, in the SEO box of a page, the
 * figures of that page and where its keyphrase stands.
 */
final class Admin {

	const SLUG    = 'seosonar-gsc';
	const ACTION  = 'seosonar_gsc_fetch';
	const REFUSED = 'seosonar_gsc_refused_';
	const SITES   = 'seosonar_gsc_sites';
	const TEST    = 'seosonar_gsc_test';
	const CHECK   = 'seosonar_gsc_check';

	/**
	 * Adds the screen, under "Integrations".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Search Console', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => true,
				'order'    => 70,
				'group'    => 'integrations',
			);
		}
		return $pages;
	}

	/**
	 * Lists this part on the dashboard, in place of the "planned" line.
	 *
	 * @param mixed $modules Modules listed so far.
	 * @return mixed
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$modules['console'] = array(
			'name'  => __( 'Search Console', 'seosonar' ),
			'text'  => __( 'Clicks, impressions and positions in Google, next to your content', 'seosonar' ),
			'state' => Store::connected() ? 'active' : 'inactive',
		);
		return $modules;
	}

	/**
	 * Loads the script of the fetch on this screen only: the one the
	 * dashboard uses for its scan.
	 *
	 * @param mixed $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( ! is_string( $hook ) || '_page_' . self::SLUG !== substr( $hook, -strlen( '_page_' . self::SLUG ) ) ) {
			return;
		}
		wp_enqueue_script( 'seosonar-scan', SEOSONAR_URL . 'modules/scores/scores.js', array(), SEOSONAR_VERSION, true );
	}

	/**
	 * Cleans what the screen posts. The key file is never kept with the
	 * settings: it goes, sealed, into an option of its own.
	 *
	 * @param mixed $modules Module settings, cleaned so far.
	 * @param mixed $raw     What was posted.
	 * @return mixed
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( ! is_array( $raw ) || ! isset( $raw[ Store::ID ] ) || ! is_array( $raw[ Store::ID ] ) ) {
			return $modules;
		}
		$input   = $raw[ Store::ID ];
		$current = Store::settings();
		$picked  = '';

		if ( ! empty( $input['forget_key'] ) && wp_validate_boolean( $input['forget_key'] ) ) {
			if ( ! Google::store_key( null ) ) {
				\SEOsonar\Settings::mark_failed(); // The key is still kept: the screen must not say otherwise.
			}
			\SEOsonar\Store::delete_temp( self::SITES );
			\SEOsonar\Store::delete( self::CHECK );
			$current['property'] = '';
		} elseif ( isset( $input['key_json'] ) && is_string( $input['key_json'] ) && '' !== trim( $input['key_json'] ) ) {
			\SEOsonar\Store::delete( self::CHECK ); // What the last test said was about another key.
			$key = Google::parse_key( $input['key_json'] );
			if ( is_wp_error( $key ) ) {
				// Told once, on the screen, to the person who pasted it.
				\SEOsonar\Store::set_temp( self::REFUSED . (int) get_current_user_id(), $key->get_error_message(), 120 );
			} elseif ( ! Google::store_key( $key ) ) {
				\SEOsonar\Store::set_temp( self::REFUSED . (int) get_current_user_id(), __( 'The key was not kept: this server cannot seal it (ask your host to switch on the sodium extension of PHP), or the database refused the change.', 'seosonar' ), 120 );
			} else {
				\SEOsonar\Store::delete_temp( self::SITES );
				// Saved in one go when it can be: the property of this very site, if the account reads it.
				$picked = self::own_property( self::sites() );
			}
		}

		if ( array_key_exists( 'property', $input ) && ( empty( $input['forget_key'] ) || ! wp_validate_boolean( $input['forget_key'] ) ) ) {
			$current['property'] = Google::clean_property( $input['property'] );
		}
		if ( '' === $current['property'] && '' !== $picked ) {
			$current['property'] = $picked;
		}
		if ( array_key_exists( 'auto', $input ) ) {
			$current['auto'] = wp_validate_boolean( $input['auto'] );
		}
		$modules[ Store::ID ] = $current;
		return $modules;
	}

	/**
	 * The property of this site among those an account reads.
	 *
	 * @param mixed $sites Properties, or an error.
	 * @return string Empty when the account reads none that is this site.
	 */
	private static function own_property( $sites ): string {
		if ( ! is_array( $sites ) ) {
			return '';
		}
		// The address visitors see: on a site shown by a separate front, Search Console knows the front, not WordPress.
		$home = (string) \SEOsonar\Resolver::public_url( home_url( '/' ) );
		$host = (string) wp_parse_url( $home, PHP_URL_HOST );
		$path = (string) wp_parse_url( $home, PHP_URL_PATH );
		if ( '' === $host ) {
			return '';
		}
		$port  = wp_parse_url( $home, PHP_URL_PORT );
		$port  = $port ? ':' . (int) $port : '';
		$bare  = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		$path  = trailingslashit( '' === $path ? '/' : $path );
		$tries = array( trailingslashit( $home ) );
		foreach ( array( 'https://', 'http://' ) as $scheme ) {
			foreach ( array_unique( array( $host, $bare, 'www.' . $bare ) ) as $name ) {
				$tries[] = $scheme . $name . $port . $path;
			}
		}
		$tries[] = 'sc-domain:' . $bare;
		foreach ( $tries as $try ) {
			if ( in_array( $try, $sites, true ) ) {
				return $try;
			}
		}
		return '';
	}

	/**
	 * Answers the screen: starts a fetch when asked, then does one request.
	 */
	public static function ajax(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );

		Store::install();
		if ( ! Store::ready() ) {
			wp_send_json_error( array( 'message' => __( 'The table of figures could not be created.', 'seosonar' ) ), 500 );
		}
		if ( ! Store::connected() ) {
			wp_send_json_error( array( 'message' => __( 'Save a key file and choose a property first.', 'seosonar' ) ), 400 );
		}
		$state = Store::turn( ! empty( $_POST['start'] ) );

		// A fetch that failed is finished too: the screen reloads and says why.
		wp_send_json_success(
			array(
				'done'     => $state['done'],
				'total'    => $state['total'],
				'finished' => 'done' === $state['phase'],
			)
		);
	}

	/**
	 * A number and how it moved since the period before.
	 *
	 * @param int|float $now      Figure of the period.
	 * @param int|float $before   Figure of the period before.
	 * @param bool      $position True for a position: lower is better, and the change is told in places.
	 * @return string Escaped markup.
	 */
	private static function change( $now, $before, bool $position = false ): string {
		if ( $before <= 0 ) {
			return '';
		}
		if ( $position ) {
			$moved = round( (float) $before - (float) $now, 1 );
			if ( abs( $moved ) < 0.1 ) {
				return '';
			}
			/* translators: %s: number of places, such as "1.4". */
			$text = $moved > 0 ? sprintf( __( 'up %s', 'seosonar' ), number_format_i18n( $moved, 1 ) ) : sprintf( __( 'down %s', 'seosonar' ), number_format_i18n( abs( $moved ), 1 ) );
			return ' <span class="nx-gsc-change ' . ( $moved > 0 ? 'is-good' : 'is-bad' ) . '">' . esc_html( $text ) . '</span>';
		}
		$share = (int) round( 100 * ( (float) $now - (float) $before ) / (float) $before );
		if ( 0 === $share ) {
			return '';
		}
		return ' <span class="nx-gsc-change ' . ( $share > 0 ? 'is-good' : 'is-bad' ) . '">' . esc_html( ( $share > 0 ? '+' : '−' ) . number_format_i18n( abs( $share ) ) . ' %' ) . '</span>';
	}

	/**
	 * The clicks of each day, drawn as a curve (1.1.0). Drawn here, in SVG:
	 * no library, nothing fetched.
	 *
	 * @param array<string,array{0:int,1:int}> $days Day (Y-m-d) => clicks, impressions.
	 * @return string Escaped markup, empty with fewer than two days.
	 */
	public static function curve( array $days ): string {
		$count = count( $days );
		if ( $count < 2 ) {
			return '';
		}
		$clicks = array();
		foreach ( $days as $pair ) {
			$clicks[] = (int) $pair[0];
		}
		$high   = max( $clicks );
		$low    = min( $clicks );
		$width  = 560;
		$height = 150;
		$left   = 6;
		$top    = 12;
		$inner  = $height - $top - 26;
		$step   = ( $width - 2 * $left ) / ( $count - 1 );
		$points = array();
		foreach ( $clicks as $i => $value ) {
			$points[] = round( $left + $i * $step, 1 ) . ',' . round( $top + $inner - ( $high > 0 ? $inner * $value / $high : 0 ), 1 );
		}
		$dates = array_keys( $days );
		$first = date_i18n( 'j M', (int) strtotime( $dates[0] . ' 12:00:00' ) );
		$last  = date_i18n( 'j M', (int) strtotime( $dates[ $count - 1 ] . ' 12:00:00' ) );
		/* translators: 1: first day, 2: last day, 3: lowest number of clicks in a day, 4: highest. */
		$label = sprintf( __( 'Clicks per day, from %1$s to %2$s: between %3$s and %4$s a day.', 'seosonar' ), $first, $last, number_format_i18n( $low ), number_format_i18n( $high ) );
		$base  = $top + $inner;

		$out  = '<figure class="nx-gsc-curve"><svg viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . esc_attr( $label ) . '" preserveAspectRatio="none">';
		$out .= '<line class="nx-gsc-curve-base" x1="' . $left . '" y1="' . $base . '" x2="' . ( $width - $left ) . '" y2="' . $base . '" />';
		$out .= '<polygon class="nx-gsc-curve-area" points="' . esc_attr( $left . ',' . $base . ' ' . implode( ' ', $points ) . ' ' . ( $width - $left ) . ',' . $base ) . '" />';
		$out .= '<polyline class="nx-gsc-curve-line" points="' . esc_attr( implode( ' ', $points ) ) . '" />';
		$out .= '</svg><figcaption><span>' . esc_html( $first ) . '</span><span class="nx-gsc-curve-what">';
		/* translators: %s: a number of clicks. */
		$out .= esc_html( sprintf( __( 'Clicks per day (most: %s)', 'seosonar' ), number_format_i18n( $high ) ) );
		$out .= '</span><span>' . esc_html( $last ) . '</span></figcaption></figure>';
		return $out;
	}

	/**
	 * The card of the dashboard (1.1.0): the figures of the site in Google
	 * and the curve of its clicks, once a fetch has brought them.
	 */
	public static function dashboard_card(): void {
		if ( ! Store::connected() ) {
			return;
		}
		$totals = Store::totals();
		if ( null === $totals ) {
			return;
		}
		$slug    = Settings_Page::SLUG . '-gsc';
		$actions = Settings_Page::may_open( $slug ) ? array(
			array(
				'label' => __( 'All the figures', 'seosonar' ),
				'url'   => Settings_Page::url( $slug ),
			),
		) : array();
		Settings_Page::card_open( __( 'Your site in Google', 'seosonar' ), __( 'The last 28 days Google has completed, beside the 28 days before.', 'seosonar' ), 'gsc-figures', $actions );
		$tiles = array(
			array( __( 'Clicks', 'seosonar' ), number_format_i18n( $totals['clicks'] ), self::change( $totals['clicks'], $totals['prev_clicks'] ) ),
			array( __( 'Impressions', 'seosonar' ), number_format_i18n( $totals['impressions'] ), self::change( $totals['impressions'], $totals['prev_impressions'] ) ),
			array( __( 'Average position', 'seosonar' ), $totals['impressions'] > 0 ? number_format_i18n( $totals['position'], 1 ) : '—', self::change( $totals['position'], $totals['prev_position'], true ) ),
		);
		echo '<div class="nx-links-figures nx-gsc-dash">';
		foreach ( $tiles as $tile ) {
			echo '<div class="nx-links-figure"><span class="nx-links-number">' . esc_html( $tile[1] ) . wp_kses( $tile[2], \SEOsonar\Kses::admin() ) . '</span><span class="nx-links-label">' . esc_html( $tile[0] ) . '</span></div>';
		}
		echo '</div>';
		echo wp_kses( self::curve( Store::days() ), \SEOsonar\Kses::admin() );
		Settings_Page::card_close();
	}

	/**
	 * The properties the saved key can read, asked once in a while.
	 *
	 * @return string[]|\WP_Error
	 */
	private static function sites() {
		$cached = \SEOsonar\Store::get_temp( self::SITES );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$sites = Google::sites();
		if ( ! is_wp_error( $sites ) ) {
			\SEOsonar\Store::set_temp( self::SITES, $sites, 10 * MINUTE_IN_SECONDS );
		}
		return $sites;
	}

	/**
	 * "Test the connection": signs in afresh with the saved key file, asks
	 * Google which properties the account reads, and keeps the answer.
	 */
	public static function test(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::TEST );
		self::check();
		wp_safe_redirect( Settings_Page::url( self::SLUG ) . '#nx-gsc-check' );
		exit;
	}

	/**
	 * Runs the test and keeps what it found.
	 *
	 * @return array{ok:bool|null,at:int,note:string} ok is null when the key works but no property is chosen yet.
	 */
	public static function check(): array {
		// Nothing kept from before: the pass is asked for again, and so is the list of properties.
		\SEOsonar\Store::delete_temp( Google::TOKEN );
		\SEOsonar\Store::delete_temp( self::SITES );
		$sites    = Google::sites();
		$property = Store::settings()['property'];
		if ( is_wp_error( $sites ) ) {
			$ok   = false;
			$note = $sites->get_error_message();
		} else {
			\SEOsonar\Store::set_temp( self::SITES, $sites, 10 * MINUTE_IN_SECONDS );
			$count = count( $sites );
			if ( 0 === $count ) {
				$ok   = false;
				$note = __( 'Google accepted the key, but its account reads no property yet. In Search Console, open Settings, then Users and permissions, and add the account of the key as a user.', 'seosonar' );
			} elseif ( '' === $property ) {
				$ok = null;
				/* translators: %s: number of properties. */
				$note = sprintf( _n( 'Google accepted the key and its account reads %s property. Choose it below and save.', 'Google accepted the key and its account reads %s properties. Choose the one of this site below and save.', $count, 'seosonar' ), number_format_i18n( $count ) );
			} elseif ( in_array( $property, $sites, true ) ) {
				$ok = true;
				/* translators: 1: number of properties, 2: name of a property. */
				$note = sprintf( _n( 'Google accepted the key. Its account reads %1$s property: %2$s, the one chosen here.', 'Google accepted the key. Its account reads %1$s properties, among them %2$s, the one chosen here.', $count, 'seosonar' ), number_format_i18n( $count ), $property );
			} else {
				$ok = false;
				/* translators: %s: name of a property. */
				$note = sprintf( __( 'Google accepted the key, but its account does not read %s, the property chosen here. Add the account as a user of that property in Search Console, or choose another property below.', 'seosonar' ), $property );
			}
		}
		$state = array(
			'ok'   => $ok,
			'at'   => time(),
			'note' => \SEOsonar\Settings::clean_text( $note, 500 ),
		);
		\SEOsonar\Store::set( self::CHECK, $state, false );
		return $state;
	}

	/**
	 * The last test of the connection, if any.
	 *
	 * @return array{ok:bool|null,at:int,note:string}|null
	 */
	public static function last_check(): ?array {
		$state = \SEOsonar\Store::get( self::CHECK, false );
		if ( ! is_array( $state ) || ! isset( $state['at'] ) ) {
			return null;
		}
		return array(
			'ok'   => array_key_exists( 'ok', $state ) && is_bool( $state['ok'] ) ? $state['ok'] : null,
			'at'   => (int) $state['at'],
			'note' => isset( $state['note'] ) && is_string( $state['note'] ) ? $state['note'] : '',
		);
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		Store::install();
		$settings = Store::settings();
		$account  = Google::account();
		$name     = 'seosonar[modules][' . Store::ID . ']';

		$refused = \SEOsonar\Store::get_temp( self::REFUSED . (int) get_current_user_id() );
		if ( is_string( $refused ) && '' !== $refused ) {
			\SEOsonar\Store::delete_temp( self::REFUSED . (int) get_current_user_id() );
			echo '<div class="notice notice-error inline nx-refused"><p>' . esc_html( $refused ) . '</p></div>';
		}

		// The connection.
		Settings_Page::card_open( __( 'Connection to Google', 'seosonar' ), __( 'Search Console tells how often your pages are shown and clicked in Google, and at which position. The plugin reads those figures with a key of your own Google account: nothing goes through nuxwp.com, and the key can only read.', 'seosonar' ), 'gsc' );

		$sites = null;
		if ( '' !== $account ) {
			$sites = self::sites();
			if ( is_wp_error( $sites ) ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( $sites->get_error_message() ) . '</p></div>';
			} elseif ( '' !== $settings['property'] && in_array( $settings['property'], $sites, true ) ) {
				echo '<p class="nx-gsc-state is-good"><span class="nx-badge nx-badge-good">' . esc_html__( 'Connected', 'seosonar' ) . '</span> ' . esc_html( $settings['property'] ) . '</p>';
			} elseif ( empty( $sites ) ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The key works, but its account reads no property yet. In Search Console, open Settings, then Users and permissions, and add the account below as a user.', 'seosonar' ) . '</p></div>';
			}
		}

		if ( '' !== $account ) {
			// What the last test said, and the button that tests again.
			$check = self::last_check();
			echo '<div id="nx-gsc-check">';
			if ( null !== $check ) {
				$badge = true === $check['ok'] ? array( 'good', __( 'Connection tested', 'seosonar' ) ) : ( false === $check['ok'] ? array( 'bad', __( 'Connection failed', 'seosonar' ) ) : array( 'warn', __( 'Property to choose', 'seosonar' ) ) );
				/* translators: 1: what the test said, 2: a length of time, such as "3 minutes". */
				echo '<p class="nx-gsc-state"><span class="nx-badge nx-badge-' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span> ' . esc_html( sprintf( __( '%1$s Checked %2$s ago.', 'seosonar' ), $check['note'], human_time_diff( $check['at'], time() ) ) ) . '</p>';
			}
			echo '<p class="nx-actions"><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::TEST ), self::TEST ) ) . '" data-nx-wait="' . esc_attr__( 'Asking Google…', 'seosonar' ) . '">' . esc_html__( 'Test the connection', 'seosonar' ) . '</a> <span class="nx-muted">' . esc_html__( 'Signs in again with the saved key file and asks Google what its account can read.', 'seosonar' ) . '</span></p>';
			echo '</div>';
		}

		Settings_Page::field_open( __( 'Key file', 'seosonar' ), 'nx-gsc-key' );
		if ( '' !== $account ) {
			echo '<p class="nx-gsc-account">' . esc_html__( 'A key is saved, for the account:', 'seosonar' ) . ' <code>' . esc_html( $account ) . '</code></p>';
			echo '<label class="nx-inline"><input type="checkbox" name="' . esc_attr( $name . '[forget_key]' ) . '" value="1" /> ' . esc_html__( 'Forget this key', 'seosonar' ) . '</label>';
		}
		echo '<textarea class="large-text code nx-gsc-key" id="nx-gsc-key" name="' . esc_attr( $name . '[key_json]' ) . '" rows="4" autocomplete="off" spellcheck="false" placeholder="' . esc_attr( '{ "type": "service_account", … }' ) . '"></textarea>';
		Settings_Page::field_close( '' !== $account ? __( 'Paste another key file to replace the saved one. The saved key is never shown again.', 'seosonar' ) : __( 'Paste the whole content of the .json file Google gave you, then save. It is stored sealed and never shown again.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Property', 'seosonar' ), 'nx-gsc-property' );
		if ( is_array( $sites ) && ! empty( $sites ) ) {
			echo '<select id="nx-gsc-property" name="' . esc_attr( $name . '[property]' ) . '"><option value="">' . esc_html__( 'Choose a property', 'seosonar' ) . '</option>';
			foreach ( $sites as $site ) {
				echo '<option value="' . esc_attr( $site ) . '"' . selected( $settings['property'], $site, false ) . '>' . esc_html( $site ) . '</option>';
			}
			echo '</select>';
			Settings_Page::field_close( __( 'The properties the account of the key can read. Choose the one of this site, then save.', 'seosonar' ) );
		} else {
			echo '<input type="text" class="regular-text code" id="nx-gsc-property" name="' . esc_attr( $name . '[property]' ) . '" value="' . esc_attr( $settings['property'] ) . '" placeholder="https://example.com/" maxlength="300" />';
			Settings_Page::field_close( __( 'As Search Console names it: the address with https:// and its last slash, or sc-domain:example.com for a domain property. Once a key is saved, the list is offered here.', 'seosonar' ) );
		}

		echo '<details class="nx-gsc-steps"' . ( '' === $account ? ' open' : '' ) . '><summary>' . esc_html__( 'How to get the key file, step by step', 'seosonar' ) . '</summary><ol>';
		$steps = array(
			__( 'Open console.cloud.google.com with the Google account that owns your Search Console, and create a project (or pick one).', 'seosonar' ),
			__( 'In "APIs and services", open the library, look for "Google Search Console API" and switch it on.', 'seosonar' ),
			__( 'In "IAM and admin", open "Service accounts" and create one. Give it a name; it needs no role.', 'seosonar' ),
			__( 'Open that service account, go to its "Keys" tab, add a key of the JSON type. A file is downloaded: keep it private.', 'seosonar' ),
			__( 'In Search Console, open Settings, then "Users and permissions", and add a user: the e-mail address of the service account, with the "Restricted" permission. Reading is all the plugin needs.', 'seosonar' ),
			__( 'Open the downloaded file with a text editor, copy all of it, paste it above and save. The property of this site is chosen for you when the account reads it; if not, choose it and save again.', 'seosonar' ),
		);
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol></details>';
		Settings_Page::card_close();

		self::render_figures( $settings );

		Settings_Page::card_open( __( 'Kept up to date', 'seosonar' ), __( 'The figures are a copy kept on this site, so that reading them never waits for Google.', 'seosonar' ), 'gsc-figures' );
		Settings_Page::switch_row(
			$name . '[auto]',
			$settings['auto'],
			__( 'Daily fetch', 'seosonar' ),
			__( 'Asks Google once a day, in the background, for the last 28 days. Google completes its figures about three days late, so the last days are never in.', 'seosonar' )
		);
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'What is sent', 'seosonar' ), __( 'To Google only, and only from this server: the name of your property and the dates asked for, signed with your key. Nothing about your visitors or your customers, and nothing to nuxwp.com. The figures Google sends back stay in the database of this site.', 'seosonar' ), 'gsc-privacy' );
		Settings_Page::card_close();
	}

	/**
	 * The figures of the site, the fetch button and the two lists.
	 *
	 * @param array $settings Settings of the module.
	 */
	private static function render_figures( array $settings ): void {
		if ( ! Store::connected() ) {
			return;
		}
		$state  = Store::state();
		$totals = Store::totals();

		Settings_Page::card_open( __( 'Your site in Google', 'seosonar' ), __( 'The last 28 days Google has completed, beside the 28 days before.', 'seosonar' ), 'gsc-figures' );

		if ( '' !== $state['error'] ) {
			echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'The last fetch stopped.', 'seosonar' ) . '</strong> ' . esc_html( $state['error'] ) . '</p></div>';
		}

		if ( null !== $totals ) {
			$ctr   = $totals['impressions'] > 0 ? 100 * $totals['clicks'] / $totals['impressions'] : 0;
			$tiles = array(
				array( __( 'Clicks', 'seosonar' ), number_format_i18n( $totals['clicks'] ), self::change( $totals['clicks'], $totals['prev_clicks'] ) ),
				array( __( 'Impressions', 'seosonar' ), number_format_i18n( $totals['impressions'] ), self::change( $totals['impressions'], $totals['prev_impressions'] ) ),
				array( __( 'Click rate', 'seosonar' ), number_format_i18n( $ctr, 1 ) . ' %', '' ),
				array( __( 'Average position', 'seosonar' ), $totals['impressions'] > 0 ? number_format_i18n( $totals['position'], 1 ) : '—', self::change( $totals['position'], $totals['prev_position'], true ) ),
			);
			echo '<div class="nx-links-figures">';
			foreach ( $tiles as $tile ) {
				echo '<div class="nx-links-figure"><span class="nx-links-number">' . esc_html( $tile[1] ) . wp_kses( $tile[2], \SEOsonar\Kses::admin() ) . '</span><span class="nx-links-label">' . esc_html( $tile[0] ) . '</span></div>';
			}
			echo '</div>';
			echo wp_kses( self::curve( Store::days() ), \SEOsonar\Kses::admin() );
		} else {
			echo '<p class="nx-scores-intro">' . esc_html__( 'Nothing has been fetched yet. The first fetch takes a few seconds.', 'seosonar' ) . '</p>';
		}

		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::ACTION,
			'nonce'  => wp_create_nonce( self::ACTION ),
			'text'   => array(
				/* translators: 1: number of requests done so far, 2: number of requests. */
				'progress' => __( 'Request %1$s of %2$s', 'seosonar' ),
				'done'     => __( 'Done. Showing the results…', 'seosonar' ),
				'failed'   => __( 'The fetch stopped. Click the button to try again.', 'seosonar' ),
			),
		);
		echo '<div class="nx-scores-actions" data-nx-scan="' . esc_attr( (string) wp_json_encode( $config ) ) . '"><button type="button" class="button button-primary" data-nx-scan-mode="all">' . esc_html( null !== $totals ? __( 'Fetch again', 'seosonar' ) : __( 'Fetch now', 'seosonar' ) ) . '</button></div>';
		echo '<div class="nx-progress" data-nx-scan-progress hidden><div class="nx-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Fetching the figures', 'seosonar' ) . '"><span class="nx-progress-fill"></span></div><p class="nx-progress-text" aria-live="polite"></p></div>';

		if ( $state['finished_at'] > 0 && '' !== $state['end'] ) {
			$periods = Store::periods( $state['end'] );
			/* translators: 1: a length of time, such as "2 hours", 2: first day, 3: last day. */
			echo '<p class="description nx-scores-note">' . esc_html( sprintf( __( 'Last fetch %1$s ago. Period: %2$s to %3$s.', 'seosonar' ), human_time_diff( $state['finished_at'], time() ), date_i18n( get_option( 'date_format' ), (int) strtotime( $periods[0][0] ) ), date_i18n( get_option( 'date_format' ), (int) strtotime( $periods[0][1] ) ) ) ) . '</p>';
		}
		Settings_Page::card_close();

		if ( null === $totals ) {
			return;
		}
		$lists = array(
			array( Store::PAGE, __( 'Pages with the most clicks', 'seosonar' ), __( 'Page', 'seosonar' ) ),
			array( Store::QUERY, __( 'Searches with the most clicks', 'seosonar' ), __( 'Search', 'seosonar' ) ),
		);
		foreach ( $lists as $list ) {
			$rows = Store::top( $list[0], 15 );
			if ( empty( $rows ) ) {
				continue;
			}
			Settings_Page::card_open( $list[1] );
			echo '<div class="nx-table-wrap"><table class="nx-table nx-gsc"><thead><tr><th scope="col">' . esc_html( $list[2] ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Clicks', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Impressions', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Position', 'seosonar' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				if ( Store::PAGE === $list[0] ) {
					$path  = (string) wp_parse_url( $row['url'], PHP_URL_PATH );
					$label = '<a href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( '' !== $path ? $path : $row['url'] ) . '</a>';
				} else {
					$label = esc_html( $row['query'] );
				}
				echo '<tr><th scope="row" class="nx-gsc-name">' . wp_kses( $label, \SEOsonar\Kses::admin() ) . '</th><td class="nx-num">' . esc_html( number_format_i18n( $row['clicks'] ) ) . wp_kses( self::change( $row['clicks'], $row['prev_clicks'] ), \SEOsonar\Kses::admin() ) . '</td><td class="nx-num">' . esc_html( number_format_i18n( $row['impressions'] ) ) . '</td><td class="nx-num">' . esc_html( number_format_i18n( $row['position'], 1 ) ) . wp_kses( self::change( $row['position'], $row['prev_position'], true ), \SEOsonar\Kses::admin() ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			Settings_Page::card_close();
		}
	}

	/**
	 * In the SEO box of a page, under its search preview: what Google
	 * says of that page, and where its keyphrase stands.
	 *
	 * @param mixed $object_type post or term.
	 * @param mixed $object_id   Object ID.
	 */
	public static function panel_block( $object_type, $object_id ): void {
		if ( ! Store::connected() || ! is_string( $object_type ) ) {
			return;
		}
		$object_id = (int) $object_id;
		$found     = Store::of_url( Store::address( $object_type, $object_id ) );
		if ( null === $found ) {
			return;
		}
		echo '<div class="nxp-gsc"><span class="nxp-label">' . esc_html__( 'In Google, last 28 days', 'seosonar' ) . '</span>';
		if ( null === $found['page'] ) {
			echo '<p class="nxp-gsc-none">' . esc_html__( 'Google has not shown this page in its results in that time.', 'seosonar' ) . '</p></div>';
			return;
		}
		$page = $found['page'];
		printf(
			'<dl class="nxp-gsc-figures"><div><dt>%1$s</dt><dd>%2$s</dd></div><div><dt>%3$s</dt><dd>%4$s</dd></div><div><dt>%5$s</dt><dd>%6$s</dd></div></dl>',
			esc_html__( 'Clicks', 'seosonar' ),
			esc_html( number_format_i18n( $page['clicks'] ) ),
			esc_html__( 'Impressions', 'seosonar' ),
			esc_html( number_format_i18n( $page['impressions'] ) ),
			esc_html__( 'Position', 'seosonar' ),
			esc_html( number_format_i18n( $page['position'], 1 ) )
		);

		$stored    = Meta_Store::get( 'term' === $object_type ? 'term' : 'post', $object_id );
		$keyphrase = isset( $stored['extra']['keyphrase'] ) ? Settings::clean_text( (string) $stored['extra']['keyphrase'], 120 ) : '';
		if ( '' !== $keyphrase ) {
			$wanted = Panel::normalize( $keyphrase );
			$match  = null;
			foreach ( $found['queries'] as $query ) {
				if ( Panel::normalize( $query['query'] ) === $wanted ) {
					$match = $query;
					break;
				}
			}
			if ( null !== $match ) {
				/* translators: 1: focus keyphrase, 2: position in Google, 3: number of clicks. */
				echo '<p class="nxp-gsc-key is-found">' . esc_html( sprintf( __( 'For "%1$s": position %2$s, %3$s clicks.', 'seosonar' ), $keyphrase, number_format_i18n( $match['position'], 1 ), number_format_i18n( $match['clicks'] ) ) ) . '</p>';
			} else {
				/* translators: %s: focus keyphrase. */
				echo '<p class="nxp-gsc-key">' . esc_html( sprintf( __( 'For "%s": this page was not among its main results in that time.', 'seosonar' ), $keyphrase ) ) . '</p>';
			}
		}

		$shown = array_slice( $found['queries'], 0, 5 );
		if ( ! empty( $shown ) ) {
			echo '<ul class="nxp-gsc-queries">';
			foreach ( $shown as $query ) {
				/* translators: %s: position in Google. */
				echo '<li><span class="nxp-gsc-query">' . esc_html( $query['query'] ) . '</span><span class="nxp-gsc-pos">' . esc_html( sprintf( __( 'pos. %s', 'seosonar' ), number_format_i18n( $query['position'], 1 ) ) ) . '</span></li>';
			}
			echo '</ul>';
		}

		// Keyphrase ideas (0.77.0): the searches Google already shows this page for, that are
		// not yet the focus keyphrase or one of the related ones. A click puts one in the box.
		self::keyphrase_ideas( $found['queries'], 'term' === $object_type ? 'term' : 'post', $object_id );
		echo '</div>';
	}

	/**
	 * The searches Google already shows a page for, as ideas to add as
	 * keyphrases: the ones that are not the focus keyphrase, nor one of
	 * the related ones, nor a form of them. A click fills the box. These
	 * come from Google, so they are a sure starting point.
	 *
	 * @param array  $queries     The searches, from of_url().
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	private static function keyphrase_ideas( array $queries, string $object_type, int $object_id ): void {
		if ( empty( $queries ) ) {
			return;
		}
		$stored = Meta_Store::get( $object_type, $object_id );
		$used   = array();
		foreach ( array_merge( array( "keyphrase" ), array_values( Meta_Store::related_keys() ) ) as $key ) {
			$value = isset( $stored['extra'][ $key ] ) ? Settings::clean_text( (string) $stored['extra'][ $key ], 120 ) : '';
			if ( '' !== $value ) {
				$used[] = Panel::normalize( $value );
			}
		}
		$ideas = array();
		$seen  = array();
		foreach ( $queries as $query ) {
			$phrase = Settings::clean_text( isset( $query['query'] ) ? (string) $query['query'] : '', 120 );
			$norm   = Panel::normalize( $phrase );
			if ( '' === trim( $phrase ) || in_array( $norm, $used, true ) || in_array( $norm, $seen, true ) ) {
				continue;
			}
			$seen[]  = $norm;
			$ideas[] = $phrase;
			if ( count( $ideas ) >= 5 ) {
				break;
			}
		}
		if ( empty( $ideas ) ) {
			return;
		}
		echo '<div class="nxp-gsc-ideas" data-nxp-ideas><span class="nxp-label">' . esc_html__( 'Keyphrase ideas from Google', 'seosonar' ) . '</span>';
		echo '<p class="description">' . esc_html__( 'Searches Google already shows this page for. Click one to add it as a keyphrase.', 'seosonar' ) . '</p>';
		echo '<div class="nxp-gsc-idea-list">';
		foreach ( $ideas as $phrase ) {
			echo '<button type="button" class="button button-small nxp-gsc-idea" data-nxp-idea="' . esc_attr( $phrase ) . '">' . esc_html( $phrase ) . '</button>';
		}
		echo '</div></div>';
	}
}
