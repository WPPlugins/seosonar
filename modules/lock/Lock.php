<?php
/**
 * Password lock: the state and the checks.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * A password on the SEOsonar settings, on top of the WordPress roles. The
 * password and the secret answer are only ever kept hashed; the unlock lasts a
 * couple of hours and is per person; wrong tries are counted and slowed down.
 */
final class Lock {

	/** Where the lock is kept: the plugin's own table, never wp_options. */
	const OPTION = 'seosonar_lock';

	/** How long an unlock lasts. */
	const TTL = 7200;

	/** Wrong tries allowed before a short wait. */
	const MAX_TRIES = 5;

	/** Wrong tries of everyone together, in the same time, before the whole site must wait (1.3.6). */
	const MAX_TRIES_ALL = 20;

	/**
	 * How long the whole site waits after that many wrong tries (1.4.0).
	 * In 1.3.6 it was the wait of one person, a day by default: twenty wrong
	 * tries by one account then kept everyone out for a day. A quarter of
	 * an hour slows guessing just as surely (twenty tries, then nothing for
	 * fifteen minutes, whoever asks), and each person still has their own
	 * few tries and their own long wait.
	 */
	const WAIT_ALL = 900;

	/** Store key of that count. */
	const TRIES_ALL = 'seosonar_lock_tries_all';

	/** Answers to the secret question tried in a day, by everyone together (1.3.6): a name is quickly guessed. */
	const MAX_ANSWERS_DAY = 10;

	/** Store key of that count. */
	const ANSWERS_DAY = 'seosonar_lock_answers_day';

	/** Default block length after too many wrong tries (24 hours). */
	const LOCKOUT = 86400;

	/** The block lengths the owner can choose, in seconds. */
	const LOCKOUTS = array( 900, 3600, 86400 );

	/**
	 * The stored lock, each field to its type.
	 *
	 * @return array{enabled:bool,pass:string,question:string,answer:string}
	 */
	public static function data(): array {
		$stored = \SEOsonar\Store::get( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled'  => ! empty( $stored['enabled'] ),
			'pass'     => isset( $stored['pass'] ) && is_string( $stored['pass'] ) ? $stored['pass'] : '',
			'question' => isset( $stored['question'] ) && is_string( $stored['question'] ) ? $stored['question'] : '',
			'answer'   => isset( $stored['answer'] ) && is_string( $stored['answer'] ) ? $stored['answer'] : '',
			'lockout'  => self::clamp_lockout( isset( $stored['lockout'] ) ? (int) $stored['lockout'] : self::LOCKOUT ),
			// Kept through every save: see generation().
			'gen'      => isset( $stored['gen'] ) ? max( 1, (int) $stored['gen'] ) : 1,
		);
	}

	/**
	 * A chosen block length, held to one of the allowed values.
	 *
	 * @param int $seconds Wanted length.
	 * @return int
	 */
	public static function clamp_lockout( int $seconds ): int {
		return in_array( $seconds, self::LOCKOUTS, true ) ? $seconds : self::LOCKOUT;
	}

	/**
	 * The current block length, in seconds.
	 *
	 * @return int
	 */
	public static function lockout(): int {
		return self::data()['lockout'];
	}

	/**
	 * Whether the lock is on and set up (a password is stored).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$data = self::data();
		return $data['enabled'] && '' !== $data['pass'];
	}

	/**
	 * A way out for a site owner who is locked out: define SEOSONAR_LOCK_OFF as
	 * true in wp-config.php to pass the lock.
	 *
	 * @return bool
	 */
	public static function bypassed(): bool {
		return defined( 'SEOSONAR_LOCK_OFF' ) && SEOSONAR_LOCK_OFF;
	}

	/**
	 * Whether SEOsonar is locked for the person right now.
	 *
	 * @return bool
	 */
	public static function is_locked(): bool {
		// A record that could not be read is not a lock that is off (1.3.6): closed until the table answers.
		if ( \SEOsonar\Store::troubled() && ! self::bypassed() ) {
			return true;
		}
		return self::enabled() && ! self::bypassed() && ! self::is_open();
	}

	/**
	 * The requests that stay open while SEOsonar is locked: what the edit
	 * screens of a page use (its SEO box, the page builders, a speed test of
	 * that page), the proof a speed test asks of the site, the test report a
	 * person sends to their own address (it changes no setting), and the lock's
	 * own (to unlock, to recover, to lock now). Every other request of the
	 * plugin is refused until the person unlocks (1.0.15).
	 */
	const OPEN_ACTIONS = array(
		'seosonar_lock_unlock',
		'seosonar_lock_recover',
		'seosonar_lock_unlock_ajax',
		'seosonar_lock_recover_ajax',
		'seosonar_lock_now',
		'seosonar_panel',
		'seosonar_save_item',
		'seosonar_keyphrase_suggest',
		'seosonar_link_suggestions',
		'seosonar_ai_generate',
		'seosonar_elementor_save',
		'seosonar_wpbakery_save',
		'seosonar_indexnow_one',
		'seosonar_pagespeed_one',
		'seosonar_relay_proof',
		'seosonar_setup_dismiss',
		'seosonar_reports_test',
	);

	/**
	 * Refuses the requests of the plugin while it is locked, whatever screen
	 * or script sends them: a lock that only hides the screens would leave
	 * their forms open to whoever still holds a page loaded before. Runs
	 * before any handler, for admin-ajax.php and admin-post.php.
	 */
	public static function shield(): void {
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
		if ( ! wp_doing_ajax() && 'admin-post.php' !== $script ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only the name of the action is read, to refuse it; each handler checks its own nonce.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( ! self::is_locked() ) {
			return;
		}
		// The name read here is not always the one WordPress goes by (1.3.6): admin-post.php cleans it another way,
		// so "<x>seosonar_…" reads here as a request that is not ours and still runs our handler. The refusal is
		// therefore also tied to the handlers themselves: whatever the request says, the one WordPress runs is refused.
		self::bind( array( __CLASS__, 'refuse' ) );
		if ( 0 !== strpos( $action, 'seosonar_' ) ) {
			return;
		}

		/**
		 * Filters the requests that stay open while SEOsonar is locked.
		 *
		 * @param string[] $actions Names of actions.
		 */
		$open = apply_filters( 'seosonar_lock_open_actions', self::OPEN_ACTIONS );
		if ( is_array( $open ) && in_array( $action, $open, true ) ) {
			return;
		}
		/**
		 * Fires when a request of the plugin is refused before any handler runs.
		 *
		 * @param string $action Name of the action asked.
		 * @param string $why    "locked" or "read_only".
		 */
		do_action( 'seosonar_refused', $action, 'locked' );
		$message = __( 'SEOsonar is locked. Unlock it to change these settings.', 'seosonar' );
		if ( wp_doing_ajax() ) {
			wp_send_json_error(
				array(
					'message' => $message,
					'locked'  => true,
				),
				403
			);
		}
		wp_die( esc_html( $message ), 403 );
	}

	/**
	 * The filter the settings use to gate views and saves.
	 *
	 * @param mixed $locked Value so far.
	 * @return bool
	 */
	public static function gate( $locked ): bool {
		return $locked || self::is_locked();
	}

	/**
	 * Whether this person has unlocked SEOsonar within the last couple of hours.
	 *
	 * @return bool
	 */
	public static function is_open(): bool {
		$key = self::open_key();
		// Open means: unlocked in this very session, since the password and the answer were last set.
		return '' !== $key && self::generation() === (int) \SEOsonar\Store::get_temp( $key );
	}

	/**
	 * Closes every unlock made so far, in every session (1.3.1): asked when the
	 * lock is recovered with the secret answer, since whoever needed the answer
	 * cannot say who else holds an unlock.
	 *
	 * @return bool Whether it is done. When it is not (the database refused
	 *              the write), nothing may be opened on the strength of it (1.3.2).
	 */
	public static function revoke(): bool {
		// The record this request read, and against which the answer was just checked.
		$stored = \SEOsonar\Store::get( self::OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			return false;
		}
		$next        = self::generation() + 1;
		$new         = $stored;
		$new['gen']  = $next;
		// Written only if the lock is still that record (1.3.3): a password changed by someone else at the same
		// instant is not put back by this write, and this recovery then opens nothing.
		if ( ! \SEOsonar\Store::swap( self::OPTION, $stored, $new ) || ! self::written( $next ) ) {
			return false;
		}
		// What this request may open from now on is the record it has just written, and no later one (1.3.4).
		self::$verified = $next;
		return true;
	}

	/**
	 * Whether the lock, as the database holds it now, carries this number:
	 * read from the table itself, past what this request remembers.
	 *
	 * @param int $gen Number expected.
	 */
	private static function written( int $gen ): bool {
		$now = \SEOsonar\Store::read_now( self::OPTION );
		// A record kept since before the number existed counts as number 1, as generation() reads it.
		return is_array( $now ) && ! empty( $now ) && $gen === ( isset( $now['gen'] ) ? max( 1, (int) $now['gen'] ) : 1 );
	}

	/**
	 * A number that changes each time the password or the answer of the lock
	 * is set: an unlock made before the change no longer counts.
	 */
	private static function generation(): int {
		$data = \SEOsonar\Store::get( self::OPTION, array() );
		return is_array( $data ) && isset( $data['gen'] ) ? max( 1, (int) $data['gen'] ) : 1;
	}

	/**
	 * The number of the lock record this request has proved itself against:
	 * the one whose password or answer it gave, or the one it has just
	 * written. Null as long as it has proved nothing.
	 *
	 * @var int|null
	 */
	private static $verified = null;

	/**
	 * Marks SEOsonar open for this person.
	 *
	 * The unlock is tied to the exact record this request proved itself
	 * against (1.3.4), never to "whatever the lock is now": if the password
	 * is changed by someone else between the check and this moment, what is
	 * written here belongs to the older record and opens nothing. A request
	 * that has proved nothing opens nothing.
	 *
	 * @return bool Whether it is open now.
	 */
	public static function open(): bool {
		$key = self::open_key();
		if ( '' === $key || null === self::$verified ) {
			return false; // No session to tie the unlock to, or nothing proved in this request.
		}
		$gen = self::$verified;
		if ( ! \SEOsonar\Store::set_temp( $key, $gen, self::TTL ) ) {
			return false;
		}
		if ( ! self::written( $gen ) ) {
			// The lock has been changed since it was checked: this unlock is for a record that is no longer the lock.
			\SEOsonar\Store::delete_temp( $key );
			return false;
		}
		self::reset_tries();
		/**
		 * Fires when something happens to the lock: "opened", "closed", "wrong" (a wrong password or answer) or "saved".
		 *
		 * @param string $what What happened.
		 */
		do_action( 'seosonar_lock_event', 'opened' );
		return true;
	}

	/**
	 * Locks SEOsonar again for this person.
	 */
	public static function close(): void {
		if ( '' !== self::open_key() ) {
			\SEOsonar\Store::delete_temp( self::open_key() );
		}
		/** This action is documented in modules/lock/Lock.php */
		do_action( 'seosonar_lock_event', 'closed' );
	}

	/**
	 * Whether this person must wait after too many wrong tries.
	 *
	 * @return bool
	 */
	public static function waiting(): bool {
		return (int) \SEOsonar\Store::get_temp( self::tries_key() ) >= self::MAX_TRIES || (int) \SEOsonar\Store::get_temp( self::TRIES_ALL ) >= self::MAX_TRIES_ALL;
	}

	/**
	 * Takes one of the tries this person has left, before anything typed is
	 * compared (1.3.2). The count is raised first, in one move no other
	 * request can share: of many guesses sent at the same instant, only as
	 * many as there are tries left are ever compared. A count that cannot be
	 * written refuses the try.
	 *
	 * @return bool Whether what was typed may be compared.
	 */
	private static function take_try(): bool {
		// Counted for the whole site too (1.3.6): the count by person alone starts again with each new account.
		$all   = \SEOsonar\Store::bump_temp( self::TRIES_ALL, 1, min( self::WAIT_ALL, self::lockout() ) );
		$tries = \SEOsonar\Store::bump_temp( self::tries_key(), 1, self::lockout() );
		return null !== $tries && null !== $all && $tries <= self::MAX_TRIES && $all <= self::MAX_TRIES_ALL;
	}

	/**
	 * Tries a password: counted first, then compared. The count starts
	 * again from nothing once the password is the right one.
	 *
	 * @param string $input Typed password.
	 * @return bool Whether it is the password. Always false while this person must wait.
	 */
	public static function try_password( string $input ): bool {
		if ( '' === $input || self::waiting() || ! self::take_try() ) {
			return false;
		}
		if ( self::check_password( $input ) ) {
			// Proved against this record, and no other: see open().
			self::$verified = (int) self::data()['gen'];
			self::reset_tries();
			return true;
		}
		/** This action is documented in modules/lock/Lock.php */
		do_action( 'seosonar_lock_event', 'wrong' );
		return false;
	}

	/**
	 * Tries a secret answer, as try_password() tries a password.
	 *
	 * @param string $input Typed answer.
	 * @return bool Whether it is the answer. Always false while this person must wait.
	 */
	public static function try_answer( string $input ): bool {
		if ( '' === $input || self::waiting() ) {
			return false;
		}
		// An answer is a name, of a few thousand likely ones: a few are tried in a day, by everyone together, and no more (1.3.6).
		$today = \SEOsonar\Store::bump_temp( self::ANSWERS_DAY, 1, DAY_IN_SECONDS );
		if ( null === $today || $today > self::MAX_ANSWERS_DAY || ! self::take_try() ) {
			return false;
		}
		if ( self::check_answer( $input ) ) {
			// Proved against this record, and no other: see open() and revoke().
			self::$verified = (int) self::data()['gen'];
			self::reset_tries();
			return true;
		}
		/** This action is documented in modules/lock/Lock.php */
		do_action( 'seosonar_lock_event', 'wrong' );
		return false;
	}

	/**
	 * Clears the wrong-try count of this person. The count of the whole
	 * site (TRIES_ALL) is left to run out by itself: a right password by
	 * one person says nothing about the guesses of another.
	 */
	public static function reset_tries(): void {
		\SEOsonar\Store::delete_temp( self::tries_key() );
	}

	/**
	 * Puts a refusal in front of every handler of the plugin that
	 * WordPress can run for admin-post.php and admin-ajax.php (1.3.6).
	 *
	 * @param callable $refusal Runs before the handler; it ends the request or returns.
	 */
	public static function bind( callable $refusal ): void {
		global $wp_filter;
		foreach ( array_keys( is_array( $wp_filter ) ? $wp_filter : array() ) as $hook ) {
			if ( is_string( $hook ) && ( 0 === strpos( $hook, 'admin_post_seosonar_' ) || 0 === strpos( $hook, 'wp_ajax_seosonar_' ) ) && false === has_action( $hook, $refusal ) ) {
				add_action( $hook, $refusal, PHP_INT_MIN, 0 );
			}
		}
	}

	/**
	 * The action WordPress is running, from the hook itself.
	 */
	public static function running(): string {
		return (string) preg_replace( '/^(admin_post_|wp_ajax_)/', '', (string) current_filter() );
	}

	/**
	 * In front of a handler while SEOsonar is locked: ends the request
	 * unless the action stays open.
	 */
	public static function refuse(): void {
		$action = self::running();
		/** This filter is documented in modules/lock/Lock.php */
		$open = apply_filters( 'seosonar_lock_open_actions', self::OPEN_ACTIONS );
		if ( '' === $action || ! self::is_locked() || ( is_array( $open ) && in_array( $action, $open, true ) ) ) {
			return;
		}
		/** This action is documented in modules/lock/Lock.php */
		do_action( 'seosonar_refused', $action, 'locked' );
		$message = __( 'SEOsonar is locked. Unlock it to change these settings.', 'seosonar' );
		if ( wp_doing_ajax() ) {
			// The script of the plugin shows this in a toast of its own style.
			wp_send_json_error(
				array(
					'message' => $message,
					'locked'  => true,
				),
				403
			);
		}
		// A page the person reached by submitting a form or following a link is
		// sent to the unlock screen, where the lock says the same in the look of
		// the plugin and offers the way out — nicer than the plain error page of
		// WordPress. A request made by a script still gets a plain 403. Either
		// way the action is refused: it never reached its handler.
		$navigation = isset( $_SERVER['HTTP_SEC_FETCH_MODE'] ) && 'navigate' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ) );
		if ( $navigation && ! headers_sent() ) {
			wp_safe_redirect( \SEOsonar\Admin\Settings_Page::url( Admin::SLUG ), 303 );
			exit;
		}
		wp_die( esc_html( $message ), 403 );
	}

	/**
	 * Whether a password matches the stored one.
	 *
	 * @param string $input Typed password.
	 * @return bool
	 */
	private static function check_password( string $input ): bool {
		$data = self::data();
		// WordPress leaves the spaces before and after a password out when it hashes it (wp_hash_password()), and
		// takes them off a password typed at sign-in before it compares (wp_authenticate()). The same is done here
		// (1.11.8): until then a password set with a space at an end could only be typed back without it.
		return '' !== $data['pass'] && wp_check_password( trim( $input ), $data['pass'] );
	}

	/**
	 * Whether a secret answer matches the stored one (case and spaces ignored).
	 *
	 * @param string $input Typed answer.
	 * @return bool
	 */
	private static function check_answer( string $input ): bool {
		$data = self::data();
		return '' !== $data['answer'] && wp_check_password( self::fold( $input ), $data['answer'] );
	}

	/**
	 * Saves the lock. A blank password or answer keeps the one already stored, so
	 * the switch and the question can change without typing the secrets again.
	 *
	 * @param bool   $enabled  Whether the lock is on.
	 * @param string $password New password, or '' to keep the current one.
	 * @param string $question The secret question.
	 * @param string   $answer   New answer, or '' to keep the current one.
	 * @param int|null $lockout  Block length in seconds, or null to keep the current one.
	 * @return bool Whether the lock is stored as asked. When it is not, nothing was changed and nothing may be opened (1.3.2).
	 */
	public static function save( bool $enabled, string $password, string $question, string $answer, ?int $lockout = null ): bool {
		// The record this request read: the one a password or an answer was checked against, if any was.
		$read             = \SEOsonar\Store::get( self::OPTION, null );
		$data             = self::data();
		$data['enabled']  = $enabled;
		$data['question'] = sanitize_text_field( $question );
		if ( '' !== $password ) {
			$data['pass'] = wp_hash_password( $password );
		}
		if ( '' !== $answer ) {
			$data['answer'] = wp_hash_password( self::fold( $answer ) );
		}
		if ( null !== $lockout ) {
			$data['lockout'] = self::clamp_lockout( $lockout );
		}
		// A new password or a new answer closes every unlock made before it, in every session;
		// the session that just set it stays as it was.
		$was_open = self::is_open();
		if ( '' !== $password || '' !== $answer ) {
			$data['gen'] = self::generation() + 1;
		}
		// Written only if the lock is still the record that was read (1.3.3): of two changes made at the same
		// instant (a recovery and a new password, two administrators), the second is refused instead of writing
		// an older password or an older number over the first. Refused, it changes nothing and opens nothing.
		if ( ! \SEOsonar\Store::swap( self::OPTION, $read, $data ) || ! self::written( (int) $data['gen'] ) ) {
			return false;
		}
		// What this request may open from now on is the record it has just written, and no later one (1.3.4).
		self::$verified = (int) $data['gen'];
		if ( $was_open && '' !== self::open_key() ) {
			\SEOsonar\Store::set_temp( self::open_key(), (int) $data['gen'], self::TTL );
		}
		/** This action is documented in modules/lock/Lock.php */
		do_action( 'seosonar_lock_event', 'saved' );
		return true;
	}

	/**
	 * Filter: whether the lock is set up and on, for the destructive-action guard.
	 *
	 * @param mixed $value Value so far.
	 * @return bool
	 */
	public static function filter_active( $value ): bool {
		return (bool) $value || self::enabled();
	}

	/**
	 * Filter: whether a password matches, for the destructive-action guard.
	 *
	 * @param mixed  $value    Value so far.
	 * @param string $password Typed password.
	 * @return bool
	 */
	public static function filter_password_ok( $value, $password ): bool {
		// Counted like a try on the lock screen (1.3.2): this box must not be a place to guess the password without limit.
		return (bool) $value || self::try_password( (string) $password );
	}

	/**
	 * A folded answer, so "Paris" and " paris " match.
	 *
	 * @param string $value Answer.
	 * @return string
	 */
	private static function fold( string $value ): string {
		$value = trim( $value );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value ) : strtolower( $value );
	}

	/**
	 * The per-person key for the unlock state.
	 *
	 * @return string
	 */
	private static function open_key(): string {
		// Tied to the session of the browser, not to the account (1.3.0): another session of the
		// same account, on another computer or with a stolen cookie, has to unlock for itself.
		$token = function_exists( 'wp_get_session_token' ) ? (string) wp_get_session_token() : '';
		if ( '' === $token || get_current_user_id() < 1 ) {
			return '';
		}
		return 'seosonar_lock_open_' . get_current_user_id() . '_' . substr( hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ), 0, 24 );
	}

	/**
	 * The per-person key for the wrong-try count.
	 *
	 * @return string
	 */
	private static function tries_key(): string {
		return 'seosonar_lock_tries_' . get_current_user_id();
	}
}
