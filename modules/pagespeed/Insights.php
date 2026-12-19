<?php
/**
 * Google's PageSpeed Insights, asked for one page.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Pagespeed;

use SEOsonar\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one address to PageSpeed Insights and keeps what matters of its
 * long answer: the score, five measures and what to improve first.
 *
 * Google runs the test from its own servers. The request goes straight
 * from this server to Google, with the owner's own key when one is saved.
 */
final class Insights {

	const KEY      = 'seosonar_pagespeed_key';
	const PURPOSE  = 'pagespeed';
	const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
	const TIMEOUT  = 50;
	const WHOLE    = 'seosonar_pagespeed_whole';
	const CHECK    = 'seosonar_pagespeed_keycheck';

	/**
	 * The parts of Google's answer that are read. Asking for them alone
	 * leaves out the screenshots and the rest of the report, more than
	 * half of the answer.
	 *
	 * The audits are asked for whole: Google refuses a list that picks
	 * inside them ("audits/*(score,…)": Cannot find field 'value') or
	 * inside their details ("details/overallSavingsMs": Cannot find
	 * matching fields), as seen on a real site with 0.41.2. This list is
	 * the one Google answered with 200.
	 */
	const FIELDS = 'lighthouseResult(lighthouseVersion,runtimeError,categories/performance(score,auditRefs(id,group)),audits),loadingExperience,originLoadingExperience';

	/**
	 * The five measures of the performance score, in the order of the report.
	 *
	 * @return array<string,string> Our short name => Lighthouse audit.
	 */
	public static function measures(): array {
		return array(
			'fcp' => 'first-contentful-paint',
			'lcp' => 'largest-contentful-paint',
			'tbt' => 'total-blocking-time',
			'cls' => 'cumulative-layout-shift',
			'si'  => 'speed-index',
		);
	}

	/**
	 * Where Google is asked.
	 */
	public static function endpoint(): string {
		/**
		 * Filters the address of PageSpeed Insights (for tests).
		 *
		 * @param string $endpoint Address.
		 */
		$filtered = apply_filters( 'seosonar_pagespeed_endpoint', self::ENDPOINT );
		$filtered = is_string( $filtered ) ? esc_url_raw( $filtered, array( 'https', 'http' ) ) : '';
		return '' !== $filtered ? $filtered : self::ENDPOINT;
	}

	/**
	 * An API key as Google writes them. Empty when it cannot be one.
	 *
	 * @param mixed $raw What was typed.
	 */
	public static function clean_key( $raw ): string {
		$key = is_string( $raw ) ? trim( $raw ) : '';
		return 1 === preg_match( '/^[A-Za-z0-9_\-]{20,200}$/', $key ) ? $key : '';
	}

	/**
	 * Keeps the key, sealed; null forgets it.
	 *
	 * @param string|null $key Key.
	 * @return bool False when this server cannot seal it, or when the database refused: the key is then as it was.
	 */
	public static function store_key( ?string $key ): bool {
		// What was said of the key before no longer holds for another one.
		\SEOsonar\Store::delete( self::CHECK );
		if ( null === $key ) {
			return \SEOsonar\Store::erase( self::KEY );
		}
		$sealed = Vault::seal( $key, self::PURPOSE );
		if ( '' === $sealed ) {
			return false;
		}
		if ( false === \SEOsonar\Store::get( self::KEY, false ) ) {
			return \SEOsonar\Store::add( self::KEY, $sealed, '', false ); // Never loaded with every page.
		}
		return \SEOsonar\Store::set( self::KEY, $sealed, false );
	}

	/**
	 * The saved key, opened. Empty when there is none or it no longer opens.
	 */
	public static function key(): string {
		return self::clean_key( Vault::open( \SEOsonar\Store::get( self::KEY, false ), self::PURPOSE ) );
	}

	/**
	 * Whether a key is saved.
	 */
	public static function has_key(): bool {
		$stored = \SEOsonar\Store::get( self::KEY, false );
		return is_string( $stored ) && '' !== $stored;
	}

	/**
	 * Whether another way to run the tests is installed beside this
	 * plugin. Nothing in this plugin provides one: the tests then go
	 * straight to Google.
	 */
	public static function relay_on(): bool {
		/**
		 * Filters whether an add-on runs the tests in place of the direct request to Google.
		 *
		 * @param bool $on False: the request goes straight to Google.
		 */
		return true === apply_filters( 'seosonar_pagespeed_relay_on', false );
	}

	/**
	 * How the tests are run: "own" (straight to Google, with the owner's
	 * key when one is saved) or "relay" (through an add-on, when one is
	 * installed and the owner chose it).
	 */
	public static function source(): string {
		if ( ! self::relay_on() ) {
			return 'own';
		}
		$chosen = Results::settings()['source'];
		if ( '' !== $chosen ) {
			return $chosen;
		}
		return self::has_key() ? 'own' : 'relay';
	}

	/**
	 * Whether the tests go through an add-on.
	 */
	public static function relayed(): bool {
		return 'relay' === self::source();
	}

	/**
	 * Tests the saved key the only way Google offers: one real test, of
	 * the page given, as a phone. The answer is kept for the screen.
	 *
	 * @param string $url Address of a public page of the site, already checked.
	 * @return array{ok:bool|null,at:int,note:string} ok is null when the test could not tell.
	 */
	public static function check_key( string $url ): array {
		$result = self::direct( $url, 'mobile' );
		if ( is_array( $result ) ) {
			$ok = true;
			/* translators: %s: a score out of 100. */
			$note = sprintf( __( 'Google accepted the key. Home page on a phone: %s out of 100.', 'seosonar' ), number_format_i18n( (int) $result['score'] ) );
		} else {
			$code = (string) $result->get_error_code();
			if ( 'seosonar_pagespeed_key' === $code || 'seosonar_pagespeed_403' === $code ) {
				$ok   = false;
				$note = $result->get_error_message();
			} elseif ( 'seosonar_pagespeed_empty' === $code ) {
				// Google took the key and ran the test; it is the page it could not measure.
				$ok   = true;
				$note = __( 'Google accepted the key, but could not measure the home page.', 'seosonar' ) . ' ' . $result->get_error_message();
			} else {
				$ok   = null;
				$note = __( 'The key could not be checked this time.', 'seosonar' ) . ' ' . $result->get_error_message();
			}
		}
		$state = array(
			'ok'   => $ok,
			'at'   => time(),
			'note' => self::clean( $note, 500 ),
		);
		\SEOsonar\Store::set( self::CHECK, $state, false );
		return $state;
	}

	/**
	 * The last test of the key, if any.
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
	 * Whether Google can open an address at all: it tests from its own
	 * servers, so a site on a private network cannot be measured.
	 *
	 * @param string $url Address.
	 */
	public static function is_public( string $url ): bool {
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$public = '' !== $host && false !== strpos( $host, '.' ) && 1 !== preg_match( '/\.(local|localhost|test|invalid|example|internal|lan|home)$/', $host );
		if ( $public && false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
			$public = false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		/**
		 * Filters whether Google can reach an address (for tests).
		 *
		 * @param bool   $public Whether it can.
		 * @param string $url    Address.
		 */
		return (bool) apply_filters( 'seosonar_pagespeed_is_public', $public, $url );
	}

	/**
	 * A text of Google's report as plain words: no markup, no link, no
	 * code marks, and short.
	 *
	 * @param mixed $text Text.
	 * @param int   $max  Longest length kept.
	 */
	public static function clean( $text, int $max = 160 ): string {
		if ( ! is_string( $text ) && ! is_numeric( $text ) ) {
			return '';
		}
		$text = (string) preg_replace( '/\[([^\]]*)\]\([^)]*\)/', '$1', (string) $text );
		$text = str_replace( '`', '', wp_strip_all_tags( $text ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_substr( $text, 0, $max );
	}

	/**
	 * Tests one page.
	 *
	 * @param string $url      Address of the page, already checked.
	 * @param string $strategy mobile or desktop.
	 * @return array|\WP_Error score, measures, tips, version.
	 */
	public static function run( string $url, string $strategy ) {
		if ( self::relayed() ) {
			/**
			 * Lets an add-on run the test.
			 *
			 * @param array|\WP_Error|null $result   Null: nobody answered, Google is asked directly.
			 * @param string               $url      Address of the page.
			 * @param string               $strategy mobile or desktop.
			 */
			$result = apply_filters( 'seosonar_pagespeed_relay_run', null, $url, $strategy );
			if ( is_array( $result ) || is_wp_error( $result ) ) {
				return $result;
			}
		}
		return self::direct( $url, $strategy );
	}

	/**
	 * Tests one page straight from this server, with the owner's key
	 * when one is saved.
	 *
	 * @param string $url      Address of the page, already checked.
	 * @param string $strategy mobile or desktop.
	 * @return array|\WP_Error score, measures, tips, version.
	 */
	public static function direct( string $url, string $strategy ) {
		$strategy = 'desktop' === $strategy ? 'desktop' : 'mobile';
		$args     = array(
			'url'      => rawurlencode( $url ),
			'strategy' => $strategy,
			'category' => 'performance',
			'locale'   => rawurlencode( substr( str_replace( '_', '-', (string) determine_locale() ), 0, 10 ) ),
		);
		$key      = self::key();
		if ( '' !== $key ) {
			$args['key'] = rawurlencode( $key );
		}
		$short = false === \SEOsonar\Store::get_temp( self::WHOLE );
		list( $code, $body, $error ) = self::ask( $short ? $args + array( 'fields' => rawurlencode( self::FIELDS ) ) : $args );

		// Should Google refuse the request with the short form in it, the whole answer is asked for once;
		// if that one passes, the short form was the cause and is left alone for a week.
		if ( $short && 400 === $code && ! self::about_key( $body ) ) {
			list( $again, $whole, $failed ) = self::ask( $args );
			if ( null === $failed && $again >= 200 && $again < 300 ) {
				\SEOsonar\Store::set_temp( self::WHOLE, 1, WEEK_IN_SECONDS );
				$code = $again;
				$body = $whole;
			}
		}
		if ( null !== $error ) {
			return $error;
		}
		if ( $code < 200 || $code >= 300 ) {
			return self::refusal( $code, $body, '' !== $key );
		}
		if ( empty( $body ) ) {
			return new \WP_Error( 'seosonar_pagespeed_answer', __( 'The answer of Google could not be read: it was cut short or too large. Try again in a moment.', 'seosonar' ) );
		}
		return self::parse( $body );
	}

	/**
	 * One request to Google.
	 *
	 * @param array $args Query arguments, already encoded.
	 * @return array{0:int,1:array,2:\WP_Error|null} Status, decoded answer, and the error when Google was not reached.
	 */
	private static function ask( array $args ): array {
		$answer = wp_remote_get(
			add_query_arg( $args, self::endpoint() ),
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => 8 * MB_IN_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $answer ) ) {
			$slow = false !== stripos( $answer->get_error_message(), 'timed out' ) || false !== stripos( $answer->get_error_message(), 'timeout' );
			return array( 0, array(), new \WP_Error( 'seosonar_pagespeed_network', $slow ? __( 'Google took too long to answer. Try again: a second test is often faster.', 'seosonar' ) : __( 'Google could not be reached from this server. Try again in a moment.', 'seosonar' ) ) );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		return array( (int) wp_remote_retrieve_response_code( $answer ), is_array( $body ) ? $body : array(), null );
	}

	/**
	 * Whether Google's refusal is about the API key.
	 *
	 * @param array $body Answer.
	 */
	private static function about_key( array $body ): bool {
		$message = isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ? $body['error']['message'] : '';
		if ( false !== stripos( $message, 'API key' ) ) {
			return true;
		}
		foreach ( isset( $body['error']['details'] ) && is_array( $body['error']['details'] ) ? $body['error']['details'] : array() as $detail ) {
			if ( is_array( $detail ) && isset( $detail['reason'] ) && is_string( $detail['reason'] ) && 0 === strpos( $detail['reason'], 'API_KEY_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What Google says of a refusal: its message, and the first detail
	 * line when the message is the generic one. Google keeps the reason
	 * there ("Request contains an invalid argument." says nothing).
	 *
	 * @param array $body Answer.
	 */
	private static function said( array $body ): string {
		$said = isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ? $body['error']['message'] : '';
		foreach ( isset( $body['error']['details'] ) && is_array( $body['error']['details'] ) ? $body['error']['details'] : array() as $detail ) {
			foreach ( is_array( $detail ) && isset( $detail['fieldViolations'] ) && is_array( $detail['fieldViolations'] ) ? $detail['fieldViolations'] : array() as $violation ) {
				if ( is_array( $violation ) && isset( $violation['description'] ) && is_string( $violation['description'] ) && '' !== $violation['description'] ) {
					return self::clean( $said . ' ' . $violation['description'], 300 );
				}
			}
		}
		return self::clean( $said, 200 );
	}

	/**
	 * What to tell the owner when Google answers with an error.
	 *
	 * @param int   $code    HTTP status.
	 * @param array $body    Answer.
	 * @param bool  $has_key Whether a key was sent.
	 */
	public static function refusal( int $code, array $body, bool $has_key ): \WP_Error {
		$said = self::said( $body );
		$key  = self::about_key( $body );
		if ( 429 === $code ) {
			$text = $has_key ? __( 'Google asks to slow down: the daily allowance of your key is used up for now. Try again later.', 'seosonar' ) : __( 'Google asks to slow down: without a key, tests share a small allowance with everyone. Save your own key below, or try again later.', 'seosonar' );
		} elseif ( 400 === $code && $key ) {
			$text = __( 'Google refused the API key. Check that it was copied whole.', 'seosonar' );
		} elseif ( 403 === $code ) {
			$text = __( 'Google refused the API key. In its Google Cloud project, check that "PageSpeed Insights API" is switched on and that the key has no restriction that blocks this server.', 'seosonar' );
		} elseif ( 400 === $code ) {
			// The address was checked before it was sent: what Google refuses here is the request, not the page.
			$text = __( 'Google refused the request itself: your page and your key are not the cause. Please send what Google says to the support of SEOsonar.', 'seosonar' );
		} elseif ( 500 === $code ) {
			$text = __( 'Google could not open or measure this page. Check that the page is public and answers quickly, then try again.', 'seosonar' );
		} else {
			/* translators: %d: HTTP status code. */
			$text = sprintf( __( 'Google answered with an error (%d). Try again in a moment.', 'seosonar' ), $code );
		}
		$name = 400 === $code && $key ? 'key' : (string) $code;
		/* translators: %s: message from Google, in English. */
		return new \WP_Error( 'seosonar_pagespeed_' . $name, '' !== $said ? $text . ' ' . sprintf( __( 'Google says: %s', 'seosonar' ), $said ) : $text );
	}

	/**
	 * Keeps what matters of the report.
	 *
	 * @param array $body Answer of Google.
	 * @return array|\WP_Error
	 */
	public static function parse( array $body ) {
		$report = isset( $body['lighthouseResult'] ) && is_array( $body['lighthouseResult'] ) ? $body['lighthouseResult'] : array();
		$audits = isset( $report['audits'] ) && is_array( $report['audits'] ) ? $report['audits'] : array();
		$score  = $report['categories']['performance']['score'] ?? null;
		if ( ! is_numeric( $score ) ) {
			$why = isset( $report['runtimeError']['message'] ) ? self::clean( $report['runtimeError']['message'], 200 ) : '';
			$text = __( 'Google opened the page but could not give it a score. Try again in a moment.', 'seosonar' );
			/* translators: %s: message from Google, in English. */
			return new \WP_Error( 'seosonar_pagespeed_empty', '' !== $why ? $text . ' ' . sprintf( __( 'Google says: %s', 'seosonar' ), $why ) : $text );
		}

		$measures = array();
		foreach ( self::measures() as $name => $id ) {
			$audit = isset( $audits[ $id ] ) && is_array( $audits[ $id ] ) ? $audits[ $id ] : array();
			if ( ! isset( $audit['displayValue'] ) ) {
				continue;
			}
			$measures[ $name ] = array(
				'value' => self::clean( $audit['displayValue'], 24 ),
				'score' => isset( $audit['score'] ) && is_numeric( $audit['score'] ) ? (int) round( 100 * max( 0, min( 1, (float) $audit['score'] ) ) ) : -1,
			);
		}

		// What to improve first: the advice of the report that failed, the largest saving first.
		$tips = array();
		$refs = isset( $report['categories']['performance']['auditRefs'] ) && is_array( $report['categories']['performance']['auditRefs'] ) ? $report['categories']['performance']['auditRefs'] : array();
		foreach ( array_slice( $refs, 0, 300 ) as $ref ) {
			$id    = is_array( $ref ) && isset( $ref['id'] ) && is_string( $ref['id'] ) ? $ref['id'] : '';
			$group = is_array( $ref ) && isset( $ref['group'] ) && is_string( $ref['group'] ) ? $ref['group'] : '';
			$audit = '' !== $id && isset( $audits[ $id ] ) && is_array( $audits[ $id ] ) ? $audits[ $id ] : null;
			if ( null === $audit || in_array( $group, array( 'metrics', 'hidden' ), true ) || in_array( $id, self::measures(), true ) ) {
				continue;
			}
			$mode = isset( $audit['scoreDisplayMode'] ) ? (string) $audit['scoreDisplayMode'] : '';
			if ( in_array( $mode, array( 'notApplicable', 'manual', 'informative', 'error' ), true ) || ! isset( $audit['score'] ) || ! is_numeric( $audit['score'] ) || (float) $audit['score'] >= 0.9 ) {
				continue;
			}
			$title = self::clean( $audit['title'] ?? '', 140 );
			if ( '' === $title ) {
				continue;
			}
			$saving = isset( $audit['details']['overallSavingsMs'] ) && is_numeric( $audit['details']['overallSavingsMs'] ) ? (float) $audit['details']['overallSavingsMs'] : 0.0;
			if ( isset( $audit['metricSavings'] ) && is_array( $audit['metricSavings'] ) ) {
				foreach ( array( 'LCP', 'FCP', 'TBT' ) as $metric ) {
					$saving = max( $saving, isset( $audit['metricSavings'][ $metric ] ) && is_numeric( $audit['metricSavings'][ $metric ] ) ? (float) $audit['metricSavings'][ $metric ] : 0.0 );
				}
			}
			$tips[] = array(
				'title'  => $title,
				'value'  => self::clean( $audit['displayValue'] ?? '', 60 ),
				'weight' => $saving + ( 1 - (float) $audit['score'] ),
			);
		}
		usort(
			$tips,
			static function ( $a, $b ) {
				return $b['weight'] <=> $a['weight'];
			}
		);
		$tips = array_map(
			static function ( $tip ) {
				return array(
					'title' => $tip['title'],
					'value' => $tip['value'],
				);
			},
			array_slice( $tips, 0, 6 )
		);

		return array(
			'score'    => (int) round( 100 * max( 0, min( 1, (float) $score ) ) ),
			'measures' => $measures,
			'tips'     => $tips,
			'field'    => self::field( $body ),
			'version'  => self::clean( $report['lighthouseVersion'] ?? '', 20 ),
		);
	}

	/**
	 * The Core Web Vitals of real visitors (Chrome users, last 28 days),
	 * when Google has enough of them for the page or, failing that, for
	 * the whole site.
	 *
	 * @param array $body Answer of Google.
	 * @return array Empty when Google has no such figures.
	 */
	public static function field( array $body ): array {
		$found = array();
		$whole = false;
		foreach ( array( 'loadingExperience', 'originLoadingExperience' ) as $part ) {
			if ( isset( $body[ $part ]['metrics'] ) && is_array( $body[ $part ]['metrics'] ) && ! empty( $body[ $part ]['metrics'] ) ) {
				$found = $body[ $part ];
				$whole = 'originLoadingExperience' === $part || ! empty( $body[ $part ]['origin_fallback'] );
				break;
			}
		}
		if ( empty( $found ) ) {
			return array();
		}
		$rate = static function ( $category ) {
			$category = is_string( $category ) ? strtoupper( $category ) : '';
			return 'FAST' === $category ? 'good' : ( 'AVERAGE' === $category ? 'mid' : ( 'SLOW' === $category ? 'bad' : '' ) );
		};
		$out  = array();
		foreach ( array(
			'lcp' => 'LARGEST_CONTENTFUL_PAINT_MS',
			'inp' => 'INTERACTION_TO_NEXT_PAINT',
			'cls' => 'CUMULATIVE_LAYOUT_SHIFT_SCORE',
		) as $name => $id ) {
			$metric = isset( $found['metrics'][ $id ] ) && is_array( $found['metrics'][ $id ] ) ? $found['metrics'][ $id ] : array();
			$rated  = $rate( $metric['category'] ?? '' );
			if ( ! isset( $metric['percentile'] ) || ! is_numeric( $metric['percentile'] ) || '' === $rated ) {
				continue;
			}
			// Milliseconds for the two times; the layout shift comes multiplied by 100.
			$out[ $name ] = array(
				'value' => max( 0, min( 600000, (int) $metric['percentile'] ) ),
				'rate'  => $rated,
			);
			// How visitors split across good / needs-improvement / poor, as whole percents.
			$dist = array();
			if ( isset( $metric['distributions'] ) && is_array( $metric['distributions'] ) ) {
				foreach ( array_slice( array_values( $metric['distributions'] ), 0, 3 ) as $one ) {
					$dist[] = is_array( $one ) && isset( $one['proportion'] ) && is_numeric( $one['proportion'] ) ? max( 0, min( 100, (int) round( 100 * (float) $one['proportion'] ) ) ) : 0;
				}
			}
			if ( 3 === count( $dist ) && array_sum( $dist ) > 0 ) {
				$out[ $name ]['dist'] = $dist;
			}
		}
		if ( empty( $out ) ) {
			return array();
		}
		return array(
			'metrics' => $out,
			'whole'   => $whole,
		);
	}
}
