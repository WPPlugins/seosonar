<?php
/**
 * PageSpeed: its screen under "Integrations" and its line in the SEO box.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Pagespeed;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Screen, saving and answers to the browser.
 */
final class Admin {

	const SLUG    = 'seosonar-pagespeed';
	const ACTION  = 'seosonar_pagespeed';
	const ONE     = 'seosonar_pagespeed_one';
	const KEYTEST = 'seosonar_pagespeed_keytest';
	const REFUSED = 'seosonar_pagespeed_refused_';

	/**
	 * Names of the measures: Google's own, kept as it writes them.
	 */
	const NAMES = array(
		'fcp' => 'First Contentful Paint',
		'lcp' => 'Largest Contentful Paint',
		'tbt' => 'Total Blocking Time',
		'cls' => 'Cumulative Layout Shift',
		'si'  => 'Speed Index',
		'inp' => 'Interaction to Next Paint',
	);

	/**
	 * Adds the screen, under "Integrations".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'PageSpeed', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => true,
				'order'    => 80,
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
		$modules['pagespeed'] = array(
			'name'  => __( 'PageSpeed', 'seosonar' ),
			'text'  => __( 'The speed of your pages on a phone and on a computer, measured by Google', 'seosonar' ),
			'state' => Insights::has_key() || ! empty( Results::all() ) ? 'active' : 'inactive',
		);
		return $modules;
	}

	/**
	 * Loads the progress script on this screen only.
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
	 * Cleans what the screen posts. The key is never kept with the
	 * settings: it goes, sealed, into a row of its own.
	 *
	 * @param mixed $modules Module settings, cleaned so far.
	 * @param mixed $raw     What was posted.
	 * @return mixed
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( ! is_array( $raw ) || ! isset( $raw[ Results::ID ] ) || ! is_array( $raw[ Results::ID ] ) ) {
			return $modules;
		}
		$input   = $raw[ Results::ID ];
		$current = Results::settings();
		$said    = array();

		// How the tests are run, when an add-on offers another way: its switch says it.
		if ( Insights::relay_on() && array_key_exists( 'own', $input ) ) {
			$current['source'] = wp_validate_boolean( $input['own'] ) ? 'own' : 'relay';
		}

		if ( ! empty( $input['forget_key'] ) && wp_validate_boolean( $input['forget_key'] ) ) {
			if ( ! Insights::store_key( null ) ) {
				\SEOsonar\Settings::mark_failed(); // The key is still kept: the screen must not say otherwise.
			}
			// No key left to use.
			$current['source'] = Insights::relay_on() ? 'relay' : 'own';
		} elseif ( isset( $input['key'] ) && is_string( $input['key'] ) && '' !== trim( $input['key'] ) ) {
			$key = Insights::clean_key( $input['key'] );
			if ( '' === $key ) {
				$said[] = __( 'This does not look like a Google API key, so it was not kept. Copy the key whole, with nothing before or after it.', 'seosonar' );
			} elseif ( ! Insights::store_key( $key ) ) {
				$said[] = __( 'The key was not kept: this server cannot seal it (ask your host to switch on the sodium extension of PHP), or the database refused the change.', 'seosonar' );
			} else {
				// A key was pasted to be used.
				$current['source'] = 'own';
			}
		}

		if ( array_key_exists( 'pages', $input ) ) {
			$lines   = is_string( $input['pages'] ) ? preg_split( '/[\r\n]+/', $input['pages'] ) : array();
			$pages   = array();
			$refused = 0;
			foreach ( array_slice( is_array( $lines ) ? $lines : array(), 0, 200 ) as $line ) {
				if ( '' === trim( $line ) ) {
					continue;
				}
				$path = Results::clean_path( $line );
				if ( '' === $path ) {
					++$refused;
				} elseif ( $path !== Results::home_path() && ! in_array( $path, $pages, true ) ) {
					$pages[] = $path;
				}
			}
			if ( $refused > 0 ) {
				/* translators: %s: number of lines. */
				$said[] = sprintf( _n( '%s line was left out: it is not an address of this site.', '%s lines were left out: they are not addresses of this site.', $refused, 'seosonar' ), number_format_i18n( $refused ) );
			}
			if ( count( $pages ) > Results::MAX_LIST ) {
				/* translators: %s: number of pages. */
				$said[] = sprintf( __( 'Only the first %s pages were kept.', 'seosonar' ), number_format_i18n( Results::MAX_LIST ) );
			}
			$current['pages'] = array_slice( $pages, 0, Results::MAX_LIST );
		}
		if ( array_key_exists( 'auto', $input ) ) {
			$current['auto'] = wp_validate_boolean( $input['auto'] );
		}
		if ( ! empty( $said ) ) {
			// Told once, on the screen, to the person who saved.
			\SEOsonar\Store::set_temp( self::REFUSED . (int) get_current_user_id(), implode( ' ', $said ), 120 );
		}
		$modules[ Results::ID ] = $current;
		return $modules;
	}

	/**
	 * Answers the screen: one test per request.
	 */
	public static function ajax(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );
		$state = Results::turn( ! empty( $_POST['start'] ) );
		wp_send_json_success(
			array(
				'done'     => $state['done'],
				'total'    => $state['total'],
				'finished' => 'done' === $state['phase'],
			)
		);
	}

	/**
	 * From the SEO box: makes the test of one page ready, then opens the
	 * screen, where it starts.
	 */
	public static function one(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::ONE );
		$type = isset( $_GET['type'] ) && 'term' === sanitize_key( wp_unslash( $_GET['type'] ) ) ? 'term' : 'post';
		$id   = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$path = $id > 0 ? Results::path_of( $type, $id ) : '';
		if ( '' !== $path ) {
			Results::start( array( $path ), 'ready' );
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/**
	 * "Test the key": one real test of the home page with the saved key,
	 * then back to the screen, where the answer is shown.
	 */
	public static function test_key(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::KEYTEST );
		$home = Results::url( Results::home_path() );
		if ( ! Insights::has_key() ) {
			\SEOsonar\Store::set_temp( self::REFUSED . (int) get_current_user_id(), __( 'Save a key first, then test it.', 'seosonar' ), 120 );
		} elseif ( ! Insights::is_public( $home ) ) {
			\SEOsonar\Store::set_temp( self::REFUSED . (int) get_current_user_id(), __( 'The key cannot be tested from here: this site is on a private address, and Google tests from its own servers.', 'seosonar' ), 120 );
		} else {
			if ( function_exists( 'set_time_limit' ) ) {
				// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- the test of Google answers in up to a minute, longer than the usual limit of a page; asked once, for this request only.
				set_time_limit( Insights::TIMEOUT * 2 + 20 ); // One request, a second one if Google refuses the short form.
			}
			Insights::check_key( $home );
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) . '#nx-ps-key-state' );
		exit;
	}

	/**
	 * The saved key: what the last test said of it, and the button that tests.
	 */
	private static function render_key_state(): void {
		$check = Insights::last_check();
		echo '<div id="nx-ps-key-state">';
		if ( null === $check ) {
			echo '<p class="nx-gsc-state is-good"><span class="nx-badge nx-badge-idle">' . esc_html__( 'A key is saved', 'seosonar' ) . '</span> ' . esc_html__( 'Not tested yet.', 'seosonar' ) . '</p>';
		} else {
			$badge = true === $check['ok'] ? array( 'good', __( 'Key accepted', 'seosonar' ) ) : ( false === $check['ok'] ? array( 'bad', __( 'Key refused', 'seosonar' ) ) : array( 'warn', __( 'Not checked', 'seosonar' ) ) );
			/* translators: 1: what the test said, 2: a length of time, such as "3 minutes". */
			echo '<p class="nx-gsc-state"><span class="nx-badge nx-badge-' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span> ' . esc_html( sprintf( __( '%1$s Checked %2$s ago.', 'seosonar' ), $check['note'], human_time_diff( $check['at'], time() ) ) ) . '</p>';
		}
		echo '<p class="nx-actions"><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::KEYTEST ), self::KEYTEST ) ) . '" data-nx-wait="' . esc_attr__( 'Asking Google: about 20 seconds…', 'seosonar' ) . '">' . esc_html__( 'Test the key', 'seosonar' ) . '</a> <span class="nx-muted">' . esc_html__( 'One real test of your home page, as a phone.', 'seosonar' ) . '</span></p>';
		echo '</div>';
	}

	/**
	 * Good, to improve or poor, by Google's own limits.
	 *
	 * @param int $score 0 to 100.
	 */
	private static function rate( int $score ): string {
		return $score >= 90 ? 'good' : ( $score >= 50 ? 'mid' : 'bad' );
	}

	/**
	 * A score in a circular gauge, the way PageSpeed Insights shows it,
	 * with how it moved since the test before. On the screen of the
	 * speed (1.11.5) the gauge is a large one: its ring fills up to the
	 * score, the number sits in the middle and a word says what it is
	 * worth. In the SEO box of a page it stays the small ring.
	 *
	 * @param string $label  Phone or computer.
	 * @param array  $entry  What is kept for that test.
	 * @param string $device 'phone' or 'computer' for the large gauge, empty for the small ring.
	 * @return string Escaped markup.
	 */
	private static function pill( string $label, array $entry, string $device = '' ): string {
		if ( '' !== $device ) {
			return self::gauge( $label, $entry, $device );
		}
		$svg = static function ( string $dash ) {
			return '<svg viewBox="0 0 36 36" aria-hidden="true"><circle class="nx-ps-ring-bg" cx="18" cy="18" r="15.9155" pathLength="100"></circle>'
				. ( '' === $dash ? '' : '<circle class="nx-ps-ring-fg" cx="18" cy="18" r="15.9155" pathLength="100" stroke-dasharray="' . esc_attr( $dash ) . '"></circle>' ) . '</svg>';
		};
		if ( ! isset( $entry['score'] ) ) {
			return '<span class="nx-ps-ring is-none">' . $svg( '' ) . '<b>' . esc_html( isset( $entry['error'] ) ? '!' : '–' ) . '</b><span class="nx-ps-ring-label">' . esc_html( $label ) . '</span></span>';
		}
		$score = (int) $entry['score'];
		$aria  = sprintf(
			/* translators: 1: Phone or Computer, 2: score out of 100. */
			__( '%1$s: %2$s out of 100', 'seosonar' ),
			$label,
			number_format_i18n( $score )
		);
		return '<span class="nx-ps-ring is-' . esc_attr( self::rate( $score ) ) . '" role="img" aria-label="' . esc_attr( $aria ) . '">'
			. $svg( $score . ' 100' )
			. '<b>' . esc_html( number_format_i18n( $score ) ) . '</b>'
			. '<span class="nx-ps-ring-label">' . esc_html( $label ) . self::moved( $entry ) . '</span></span>';
	}

	/**
	 * How a score moved since the test before: "+3" or "−7", nothing
	 * when it did not move or when there was no test before.
	 *
	 * @param array $entry What is kept for that test.
	 * @return string Escaped markup.
	 */
	private static function moved( array $entry ): string {
		if ( ! isset( $entry['score'], $entry['prev'] ) || (int) $entry['prev'] < 0 || (int) $entry['prev'] === (int) $entry['score'] ) {
			return '';
		}
		$delta = (int) $entry['score'] - (int) $entry['prev'];
		return ' <small class="' . ( $delta > 0 ? 'is-up' : 'is-down' ) . '">' . esc_html( ( $delta > 0 ? '+' : '−' ) . number_format_i18n( abs( $delta ) ) ) . '</small>';
	}

	/**
	 * The large gauge of the screen (1.11.5). Drawn by the style sheet
	 * alone, from the score written in "--nx-score": no script, no image.
	 *
	 * @param string $label  Phone or computer.
	 * @param array  $entry  What is kept for that test.
	 * @param string $device 'phone' or 'computer': the small drawing beside the label.
	 * @return string Escaped markup.
	 */
	private static function gauge( string $label, array $entry, string $device ): string {
		$icon = 'computer' === $device
			? '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3" y="4" width="18" height="12" rx="1.8"></rect><path d="M8 20h8M12 16v4"></path></svg>'
			: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="7" y="2.5" width="10" height="19" rx="2.2"></rect><path d="M11 18.5h2"></path></svg>';
		$has  = isset( $entry['score'] );
		if ( $has ) {
			$score = max( 0, min( 100, (int) $entry['score'] ) );
			$rate  = self::rate( $score );
			$shown = number_format_i18n( $score );
			$words = array(
				'good' => __( 'Good', 'seosonar' ),
				'mid'  => __( 'To improve', 'seosonar' ),
				'bad'  => __( 'Poor', 'seosonar' ),
			);
			$word  = 100 === $score ? __( 'Perfect score', 'seosonar' ) : $words[ $rate ];
			$aria  = sprintf(
				/* translators: 1: Phone or Computer, 2: score out of 100, 3: what the score is worth, such as "Good". */
				__( '%1$s: %2$s out of 100, %3$s', 'seosonar' ),
				$label,
				$shown,
				$word
			);
		} else {
			$score = 0;
			$rate  = 'none';
			$shown = isset( $entry['error'] ) ? '!' : '–';
			$word  = isset( $entry['error'] ) ? __( 'No score', 'seosonar' ) : __( 'Not tested yet', 'seosonar' );
			$aria  = $label . ': ' . $word;
		}
		return '<span class="nx-ps-ring nx-ps-gauge is-' . esc_attr( $rate ) . '" role="img" aria-label="' . esc_attr( $aria ) . '" style="--nx-score:' . esc_attr( (string) $score ) . '">'
			. '<span class="nx-ps-gauge-dial"><span class="nx-ps-gauge-knob"></span><span class="nx-ps-gauge-disc"><b>' . esc_html( $shown ) . '</b><i class="nx-ps-gauge-mark"></i></span></span>'
			. '<span class="nx-ps-ring-label">' . $icon . esc_html( $label ) . ( $has ? self::moved( $entry ) : '' ) . '</span>'
			. '<span class="nx-ps-gauge-word">' . esc_html( $word ) . '</span></span>';
	}

	/**
	 * A figure of real visitors, written as Google writes it.
	 *
	 * @param string $name  lcp, inp or cls.
	 * @param int    $value Milliseconds; hundredths for the layout shift.
	 */
	private static function field_value( string $name, int $value ): string {
		if ( 'cls' === $name ) {
			return number_format_i18n( $value / 100, 2 );
		}
		/* translators: %s: a time in seconds, or in milliseconds. */
		return 'lcp' === $name ? sprintf( __( '%s s', 'seosonar' ), number_format_i18n( $value / 1000, 1 ) ) : sprintf( __( '%s ms', 'seosonar' ), number_format_i18n( $value ) );
	}

	/**
	 * One test of one page: its measures, what real visitors get and
	 * what to improve first.
	 *
	 * @param string $title Phone or computer.
	 * @param array  $entry What is kept for that test.
	 */
	private static function render_test( string $title, array $entry ): void {
		echo '<div class="nx-ps-test"><h4>' . esc_html( $title ) . '</h4>';
		if ( isset( $entry['error'] ) && is_string( $entry['error'] ) ) {
			echo '<p class="nx-ps-error">' . esc_html( $entry['error'] ) . '</p>';
		}
		if ( ! isset( $entry['score'] ) ) {
			if ( ! isset( $entry['error'] ) ) {
				echo '<p class="nx-muted">' . esc_html__( 'Not tested yet.', 'seosonar' ) . '</p>';
			}
			echo '</div>';
			return;
		}
		$labels = array(
			'good' => __( 'Good', 'seosonar' ),
			'mid'  => __( 'To improve', 'seosonar' ),
			'bad'  => __( 'Poor', 'seosonar' ),
		);

		if ( ! empty( $entry['measures'] ) && is_array( $entry['measures'] ) ) {
			echo '<dl class="nx-ps-measures">';
			foreach ( $entry['measures'] as $name => $measure ) {
				if ( ! isset( self::NAMES[ $name ] ) || ! is_array( $measure ) ) {
					continue;
				}
				$rate = isset( $measure['score'] ) && (int) $measure['score'] >= 0 ? self::rate( (int) $measure['score'] ) : 'none';
				echo '<div class="is-' . esc_attr( $rate ) . '"><dt>' . esc_html( self::NAMES[ $name ] ) . '</dt><dd>' . esc_html( (string) ( $measure['value'] ?? '' ) ) . ( isset( $labels[ $rate ] ) ? ' <span class="screen-reader-text">' . esc_html( $labels[ $rate ] ) . '</span>' : '' ) . '</dd></div>';
			}
			echo '</dl>';
		}

		$field = isset( $entry['field']['metrics'] ) && is_array( $entry['field']['metrics'] ) ? $entry['field']['metrics'] : array();
		echo '<div class="nx-ps-field"><span class="nx-ps-sub">' . esc_html__( 'Real visitors, last 28 days', 'seosonar' ) . '</span>';
		if ( empty( $field ) ) {
			echo '<p class="nx-muted">' . esc_html__( 'Google does not have enough Chrome visitors on this page to give figures yet.', 'seosonar' ) . '</p>';
		} else {
			$passed = isset( $field['lcp'], $field['cls'] );
			echo '<ul>';
			foreach ( $field as $name => $metric ) {
				if ( ! isset( self::NAMES[ $name ] ) || ! is_array( $metric ) || ! isset( $labels[ $metric['rate'] ?? '' ] ) ) {
					continue;
				}
				$passed = $passed && 'good' === $metric['rate'];
				$r      = 'good' === $metric['rate'] ? 'good' : ( 'mid' === $metric['rate'] ? 'mid' : 'bad' );
				$dist   = isset( $metric['dist'] ) && is_array( $metric['dist'] ) && 3 === count( $metric['dist'] ) ? array_map( 'intval', array_values( $metric['dist'] ) ) : array();
				echo '<li class="is-' . esc_attr( $r ) . '"><span class="nx-ps-dot" aria-hidden="true"></span><span class="nx-ps-metric">' . esc_html( self::NAMES[ $name ] ) . '</span> <b>' . esc_html( self::field_value( (string) $name, (int) ( $metric['value'] ?? 0 ) ) ) . '</b> <span class="screen-reader-text">' . esc_html( $labels[ $metric['rate'] ] ) . '</span>';
				if ( $dist ) {
					echo '<span class="nx-ps-dist" aria-hidden="true"><i class="is-good" style="width:' . esc_attr( $dist[0] ) . '%"></i><i class="is-mid" style="width:' . esc_attr( $dist[1] ) . '%"></i><i class="is-bad" style="width:' . esc_attr( $dist[2] ) . '%"></i></span><span class="nx-ps-dist-nums" aria-hidden="true"><em class="is-good">' . esc_html( $dist[0] . '%' ) . '</em><em class="is-mid">' . esc_html( $dist[1] . '%' ) . '</em><em class="is-bad">' . esc_html( $dist[2] . '%' ) . '</em></span>';
				}
				echo '</li>';
			}
			echo '</ul><p class="nx-ps-vitals">' . esc_html( $passed ? __( 'Core Web Vitals: passed.', 'seosonar' ) : __( 'Core Web Vitals: not passed.', 'seosonar' ) ) . ( ! empty( $entry['field']['whole'] ) ? ' ' . esc_html__( 'Figures of the whole site: this page alone has too few visitors.', 'seosonar' ) : '' ) . '</p>';
		}
		echo '</div>';

		if ( ! empty( $entry['tips'] ) && is_array( $entry['tips'] ) ) {
			echo '<div class="nx-ps-tips"><span class="nx-ps-sub">' . esc_html__( 'To improve first', 'seosonar' ) . '</span><ol>';
			foreach ( array_slice( $entry['tips'], 0, 6 ) as $tip ) {
				if ( is_array( $tip ) && isset( $tip['title'] ) ) {
					echo '<li>' . esc_html( (string) $tip['title'] ) . ( ! empty( $tip['value'] ) ? ' <span class="nx-muted">' . esc_html( (string) $tip['value'] ) . '</span>' : '' ) . '</li>';
				}
			}
			echo '</ol></div>';
		} else {
			echo '<p class="nx-muted">' . esc_html__( 'Google found nothing important to improve.', 'seosonar' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = Results::settings();
		$name     = 'seosonar[modules][' . Results::ID . ']';
		$has_key  = Insights::has_key();
		$relay_on = Insights::relay_on();
		$relayed  = Insights::relayed();
		$state    = Results::state();
		$all      = Results::all();
		$listed   = Results::pages();
		$tested   = Results::run_pages();

		$refused = \SEOsonar\Store::get_temp( self::REFUSED . (int) get_current_user_id() );
		if ( is_string( $refused ) && '' !== $refused ) {
			\SEOsonar\Store::delete_temp( self::REFUSED . (int) get_current_user_id() );
			echo '<div class="notice notice-error inline nx-refused"><p>' . esc_html( $refused ) . '</p></div>';
		}
		if ( ! Insights::is_public( Results::url( '/' ) ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site is on a private address. Google runs the tests from its own servers, so it can only measure a site that is online.', 'seosonar' ) . '</p></div>';
		}

		// The results, and the button that tests.
		Settings_Page::card_open( __( 'Speed of your pages', 'seosonar' ), __( 'Google opens each page as a phone and as a computer would, and gives it a score out of 100: 90 and more is good, under 50 is poor. It also tells what real Chrome visitors got over the last 28 days, when it has enough of them.', 'seosonar' ), 'pagespeed' );
		$ready  = 'ready' === $state['phase'] && time() - $state['started_at'] <= 10 * MINUTE_IN_SECONDS;
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::ACTION,
			'nonce'  => wp_create_nonce( self::ACTION ),
			'auto'   => $ready,
			'text'   => array(
				/* translators: 1: number of tests done so far, 2: number of tests. */
				'progress' => __( 'Test %1$s of %2$s. Google takes about 20 seconds for each.', 'seosonar' ),
				'waiting'  => __( 'Google is testing the first page: about 20 seconds.', 'seosonar' ),
				'done'     => __( 'Done. Showing the results…', 'seosonar' ),
				'failed'   => __( 'The tests stopped. Click the button to go on.', 'seosonar' ),
			),
		);
		/* translators: %s: number of pages. */
		echo '<div class="nx-scores-actions" data-nx-scan="' . esc_attr( (string) wp_json_encode( $config ) ) . '"><button type="button" class="button button-primary" data-nx-scan-mode="all">' . esc_html( $ready ? __( 'Test this page', 'seosonar' ) : sprintf( _n( 'Test %s page now', 'Test %s pages now', count( $tested ), 'seosonar' ), number_format_i18n( count( $tested ) ) ) ) . '</button></div>';
		if ( $relayed ) {
			/**
			 * Fires under the test button, when an add-on runs the tests.
			 */
			do_action( 'seosonar_pagespeed_under_button' );
		}
		echo '<div class="nx-progress" data-nx-scan-progress hidden><div class="nx-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Testing', 'seosonar' ) . '"><span class="nx-progress-fill"></span></div><p class="nx-progress-text" aria-live="polite"></p></div>';

		// The listed pages first, then the others that were tested, the most recent first.
		$shown = $listed;
		foreach ( array_reverse( array_keys( $all ) ) as $path ) {
			if ( is_string( $path ) && ! in_array( $path, $shown, true ) ) {
				$shown[] = $path;
			}
		}
		$first = true;
		echo '<p class="nx-ps-legend"><span class="is-bad">0–49</span><span class="is-mid">50–89</span><span class="is-good">90–100</span></p>';
		echo '<div class="nx-ps-pages">';
		foreach ( $shown as $path ) {
			$page    = isset( $all[ $path ] ) && is_array( $all[ $path ] ) ? $all[ $path ] : array();
			$mobile  = isset( $page['mobile'] ) && is_array( $page['mobile'] ) ? $page['mobile'] : array();
			$desktop = isset( $page['desktop'] ) && is_array( $page['desktop'] ) ? $page['desktop'] : array();
			$at      = max( isset( $mobile['at'] ) ? (int) $mobile['at'] : 0, isset( $desktop['at'] ) ? (int) $desktop['at'] : 0 );
			$url     = Results::url( $path );
			echo '<details class="nx-ps-page"' . ( $first && $at > 0 ? ' open' : '' ) . '><summary><span class="nx-ps-path">' . esc_html( $path === Results::home_path() ? __( 'Home page', 'seosonar' ) : $path ) . '</span>';
			echo '<span class="nx-ps-gauges">' . wp_kses( self::pill( __( 'Phone', 'seosonar' ), $mobile, 'phone' ), \SEOsonar\Kses::admin() ) . wp_kses( self::pill( __( 'Computer', 'seosonar' ), $desktop, 'computer' ), \SEOsonar\Kses::admin() ) . '</span>';
			/* translators: %s: a length of time, such as "3 hours". */
			echo '<span class="nx-ps-when">' . esc_html( $at > 0 ? sprintf( __( '%s ago', 'seosonar' ), human_time_diff( $at, time() ) ) : __( 'Not tested yet', 'seosonar' ) ) . '</span></summary>';
			if ( $at > 0 ) {
				echo '<div class="nx-ps-body"><div class="nx-ps-tests">';
				self::render_test( __( 'Phone', 'seosonar' ), $mobile );
				self::render_test( __( 'Computer', 'seosonar' ), $desktop );
				echo '</div><p class="nx-ps-more"><code>' . esc_html( $url ) . '</code> <a href="' . esc_url( 'https://pagespeed.web.dev/analysis?url=' . rawurlencode( $url ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open the full report at Google', 'seosonar' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'seosonar' ) . '</span></a></p></div>';
			}
			echo '</details>';
			$first = false;
		}
		echo '</div>';
		Settings_Page::card_close();

		// The pages, and the weekly test.
		Settings_Page::card_open( __( 'Pages to test', 'seosonar' ), __( 'The home page is always tested. Add the pages that count: a product, a category, the cart. Any other page can be tested from its own SEO box.', 'seosonar' ), 'pagespeed' );
		Settings_Page::field_open( __( 'Other pages', 'seosonar' ), 'nx-ps-list' );
		echo '<textarea class="large-text code" id="nx-ps-list" name="' . esc_attr( $name . '[pages]' ) . '" rows="5" spellcheck="false" placeholder="' . esc_attr( '/shop/' ) . '">' . esc_textarea( implode( "\n", $settings['pages'] ) ) . '</textarea>';
		/* translators: %s: number of pages. */
		Settings_Page::field_close( sprintf( __( 'One address per line, of this site only: /shop/ or the whole address. Up to %s pages.', 'seosonar' ), number_format_i18n( Results::MAX_LIST ) ) );
		Settings_Page::switch_row(
			$name . '[auto]',
			$settings['auto'],
			__( 'Weekly test', 'seosonar' ),
			__( 'Tests these pages once a week, in the background, so that you see when a change slowed the site down.', 'seosonar' )
		);
		Settings_Page::card_close();

		// The owner's own Google key.
		$intro = __( 'Google runs the tests. They work without a key, on a small allowance Google shares between everyone; with your own key, free at Google, you have your own allowance. The tests go from this server to Google, and to no one else.', 'seosonar' );
		if ( $relay_on ) {
			/**
			 * Filters the words at the top of the "Google key" card, when an add-on offers another way to run the tests.
			 *
			 * @param string $intro Words of the card.
			 */
			$said  = apply_filters( 'seosonar_pagespeed_key_intro', $intro );
			$intro = is_string( $said ) && '' !== $said ? $said : $intro;
		}
		Settings_Page::card_open( __( 'Google key', 'seosonar' ), $intro, 'pagespeed-key' );
		if ( $relay_on ) {
			/**
			 * Fires at the top of the "Google key" card, when an add-on offers another way to run the tests.
			 *
			 * @param string $name    Name of the settings field of the module.
			 * @param bool   $relayed Whether that other way is the one in use.
			 */
			do_action( 'seosonar_pagespeed_key_switch', $name, $relayed );
		}
		Settings_Page::field_open( __( 'API key', 'seosonar' ), 'nx-ps-key' );
		if ( $has_key && $relayed ) {
			echo '<p class="nx-gsc-state"><span class="nx-badge nx-badge-idle">' . esc_html__( 'A key is saved', 'seosonar' ) . '</span> ' . esc_html__( 'It is not used: switch on "Use my own Google key" above, then save.', 'seosonar' ) . '</p>';
		} elseif ( $has_key ) {
			self::render_key_state();
		} elseif ( ! $relayed ) {
			echo '<p class="nx-gsc-state"><span class="nx-badge nx-badge-warn">' . esc_html__( 'No key yet', 'seosonar' ) . '</span> ' . esc_html__( 'Paste your key below and save. Until then the tests share a small allowance with everyone, and Google often answers "try later".', 'seosonar' ) . '</p>';
		}
		if ( $has_key ) {
			echo '<label class="nx-inline"><input type="checkbox" name="' . esc_attr( $name . '[forget_key]' ) . '" value="1" /> ' . esc_html__( 'Forget this key', 'seosonar' ) . '</label>';
		}
		echo '<input type="password" class="regular-text code" id="nx-ps-key" name="' . esc_attr( $name . '[key]' ) . '" value="" autocomplete="new-password" spellcheck="false" maxlength="200" />';
		Settings_Page::field_close( $has_key ? __( 'Paste another key to replace the saved one. The saved key is never shown again.', 'seosonar' ) : __( 'Only for your own key: paste it, then save. It is stored sealed, never shown again, and used from then on.', 'seosonar' ) );
		echo '<details class="nx-gsc-steps"' . ( $has_key || $relayed ? '' : ' open' ) . '><summary>' . esc_html__( 'How to get a free key, step by step', 'seosonar' ) . '</summary><ol>';
		foreach ( array(
			__( 'Open console.cloud.google.com with a Google account, and create a project (or pick one).', 'seosonar' ),
			__( 'In "APIs and services", open the library, look for "PageSpeed Insights API" and switch it on.', 'seosonar' ),
			__( 'Still in "APIs and services", open "Credentials", then "Create credentials" and choose "API key".', 'seosonar' ),
			__( 'Open the new key and, under "API restrictions", allow only "PageSpeed Insights API": the key is then of no use for anything else.', 'seosonar' ),
			__( 'Copy the key, paste it above and save.', 'seosonar' ),
		) as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol></details>';
		Settings_Page::card_close();

		$sent = __( 'To Google only, and only from this server: the address of the page to test, the language of your site, and your key when one is saved. Google then opens the page as any visitor would. Nothing about your visitors or your customers is sent, and nothing goes to nuxwp.com. The results stay in the database of this site.', 'seosonar' );
		if ( $relayed ) {
			/**
			 * Filters the words that say what is sent, when an add-on runs the tests.
			 *
			 * @param string $sent What is sent.
			 */
			$said = apply_filters( 'seosonar_pagespeed_sent', $sent );
			$sent = is_string( $said ) && '' !== $said ? $said : $sent;
		}
		Settings_Page::card_open( __( 'What is sent', 'seosonar' ), $sent, 'pagespeed' );
		Settings_Page::card_close();
	}

	/**
	 * In the SEO box of a page, under its search preview: its last
	 * scores, and the link that tests it.
	 *
	 * @param mixed $object_type post or term.
	 * @param mixed $object_id   Object ID.
	 */
	public static function panel_block( $object_type, $object_id ): void {
		if ( ! is_string( $object_type ) ) {
			return;
		}
		$type      = 'term' === $object_type ? 'term' : 'post';
		$object_id = (int) $object_id;
		$may_test  = current_user_can( 'manage_options' );
		if ( 'post' === $type && 'publish' !== get_post_status( $object_id ) ) {
			return; // Google can only open a page that is online.
		}
		$path = $object_id > 0 ? Results::path_of( $type, $object_id ) : '';
		if ( '' === $path ) {
			return;
		}
		$page    = Results::of( $path );
		$mobile  = isset( $page['mobile'] ) && is_array( $page['mobile'] ) ? $page['mobile'] : array();
		$desktop = isset( $page['desktop'] ) && is_array( $page['desktop'] ) ? $page['desktop'] : array();
		$at      = max( isset( $mobile['at'] ) ? (int) $mobile['at'] : 0, isset( $desktop['at'] ) ? (int) $desktop['at'] : 0 );
		if ( 0 === $at && ! $may_test ) {
			return;
		}
		echo '<div class="nxp-ps"><span class="nxp-label">' . esc_html__( 'Speed, by Google PageSpeed', 'seosonar' ) . '</span>';
		if ( $at > 0 ) {
			echo '<p class="nxp-ps-scores">' . wp_kses( self::pill( __( 'Phone', 'seosonar' ), $mobile ), \SEOsonar\Kses::admin() ) . wp_kses( self::pill( __( 'Computer', 'seosonar' ), $desktop ), \SEOsonar\Kses::admin() ) . '</p>';
			/* translators: %s: a length of time, such as "3 hours". */
			echo '<p class="nxp-ps-when">' . esc_html( sprintf( __( 'Tested %s ago.', 'seosonar' ), human_time_diff( $at, time() ) ) ) . '</p>';
		}
		if ( $may_test ) {
			$link = wp_nonce_url(
				add_query_arg(
					array(
						'action' => self::ONE,
						'type'   => $type,
						'id'     => $object_id,
					),
					admin_url( 'admin-post.php' )
				),
				self::ONE
			);
			echo '<p><a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $at > 0 ? __( 'Test again', 'seosonar' ) : __( 'Test the speed of this page', 'seosonar' ) ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'seosonar' ) . '</span></a></p>';
		}
		echo '</div>';
	}
}
