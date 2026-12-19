<?php
/**
 * Password lock: the setup screen, the lock screen, and the unlocking.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Lock;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * The screen where the lock is set up, the screen that asks for the password,
 * and the handlers that unlock, recover and save. Every handler checks the role
 * and a nonce, and slows down after too many wrong tries.
 */
final class Admin {

	/** The setup screen's address. */
	const SLUG = 'seosonar-lock';

	/** The unlock, recover and save actions. */
	const UNLOCK  = 'seosonar_lock_unlock';
	const RECOVER = 'seosonar_lock_recover';
	const SAVE    = 'seosonar_lock_save';
	const NOW     = 'seosonar_lock_now';

	/** AJAX twins of the unlock and recover handlers (no page reload). */
	const UNLOCK_AJAX  = 'seosonar_lock_unlock_ajax';
	const RECOVER_AJAX = 'seosonar_lock_recover_ajax';

	/**
	 * A "Lock now" button in the settings header, shown only when the lock is on
	 * and SEOsonar is currently open.
	 */
	public static function header_button(): void {
		if ( ! current_user_can( Roles::SETTINGS ) || ! Lock::enabled() || Lock::is_locked() ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nx-lock-now">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::NOW ) . '" />';
		wp_nonce_field( self::NOW );
		echo '<button type="submit" class="nx-lock-now-btn" title="' . esc_attr__( 'Lock SEOsonar now', 'seosonar' ) . '"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . esc_html__( 'Lock now', 'seosonar' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Locks SEOsonar at once for this person and shows the lock screen.
	 */
	public static function lock_now(): void {
		if ( ! current_user_can( Roles::SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::NOW );
		Lock::close();
		wp_safe_redirect( Settings_Page::url( Settings_Page::SLUG ) );
		exit;
	}

	/**
	 * Adds the setup screen to the settings.
	 *
	 * @param mixed $pages The screens so far.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				// "Security" since 1.0.21: the name people look for. The address of the screen is unchanged.
				'title'    => __( 'Security', 'seosonar' ),
				'callback' => array( __CLASS__, 'render_setup' ),
				'form'     => false,
				'order'    => 95,
				'group'    => 'settings',
			);
		}
		return $pages;
	}

	/**
	 * Draws the lock screen in place of a settings screen when SEOsonar is locked.
	 *
	 * @param string $slug The screen that was asked for.
	 */
	public static function render_lock( string $slug ): void {
		$data    = Lock::data();
		$waiting = Lock::waiting();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the message to show.
		$bad = isset( $_GET['nx_lock'] ) ? sanitize_key( wp_unslash( $_GET['nx_lock'] ) ) : '';
		?>
		<div class="wrap nx-app">
			<div class="nx-lock-screen">
				<div class="nx-lock-card">
					<h1 class="nx-lock-title"><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e( 'SEOsonar is locked', 'seosonar' ); ?></h1>
					<p class="nx-lock-text"><?php esc_html_e( 'Enter your password to open the SEO settings.', 'seosonar' ); ?></p>
					<?php if ( $waiting ) : ?>
						<div class="nx-lock-blocked">
							<p class="nx-lock-error"><?php echo esc_html( self::blocked() ); ?></p>
							<p><?php esc_html_e( 'To get back in now, add this line to wp-config.php, or contact your administrator:', 'seosonar' ); ?></p>
							<code class="nx-lock-code">define('SEOSONAR_LOCK_OFF', true);</code>
						</div>
					<?php elseif ( 'bad' === $bad ) : ?>
						<p class="nx-lock-error"><?php esc_html_e( 'Wrong password.', 'seosonar' ); ?></p>
					<?php elseif ( 'badanswer' === $bad ) : ?>
						<p class="nx-lock-error"><?php esc_html_e( 'Wrong answer.', 'seosonar' ); ?></p>
					<?php elseif ( 'failed' === $bad ) : ?>
						<p class="nx-lock-error"><?php echo esc_html( self::failed() ); ?></p>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nx-lock-form">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::UNLOCK ); ?>" />
						<input type="hidden" name="from" value="<?php echo esc_attr( $slug ); ?>" />
						<?php wp_nonce_field( self::UNLOCK ); ?>
						<input type="password" name="password" class="regular-text nx-pass" autocomplete="current-password" placeholder="<?php esc_attr_e( 'Password', 'seosonar' ); ?>"<?php echo $waiting ? ' disabled' : ''; ?> />
						<button type="submit" class="button button-primary"<?php echo $waiting ? ' disabled' : ''; ?>><?php esc_html_e( 'Unlock', 'seosonar' ); ?></button>
					</form>

					<?php if ( ! $waiting ) : ?>
						<details class="nx-lock-recover">
							<summary><?php esc_html_e( 'Forgot your password?', 'seosonar' ); ?></summary>
							<?php if ( '' !== $data['question'] && '' !== $data['answer'] ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nx-lock-form">
								<input type="hidden" name="action" value="<?php echo esc_attr( self::RECOVER ); ?>" />
								<input type="hidden" name="from" value="<?php echo esc_attr( $slug ); ?>" />
								<?php wp_nonce_field( self::RECOVER ); ?>
								<p class="nx-lock-question"><?php echo esc_html( self::question_label( $data['question'] ) ); ?></p>
								<input type="text" name="answer" class="regular-text" autocomplete="off" placeholder="<?php esc_attr_e( 'Your answer', 'seosonar' ); ?>" />
								<input type="password" name="password" class="regular-text nx-pass" autocomplete="new-password" placeholder="<?php esc_attr_e( 'New password', 'seosonar' ); ?>" />
								<button type="submit" class="button"><?php esc_html_e( 'Set new password and unlock', 'seosonar' ); ?></button>
							</form>
							<?php else : ?>
								<p class="nx-lock-help"><?php esc_html_e( 'No secret question is set, so the password cannot be reset from here. To get back in, add this line to wp-config.php, then set a new password from the Lock screen:', 'seosonar' ); ?></p>
								<code class="nx-lock-code">define('SEOSONAR_LOCK_OFF', true);</code>
							<?php endif; ?>
						</details>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Draws the setup screen (shown only when SEOsonar is open).
	 */
	public static function render_setup(): void {
		if ( ! current_user_can( Roles::SETTINGS ) ) {
			return;
		}
		if ( ! Roles::admin() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Only an administrator sets up the lock, changes its password or switches it off.', 'seosonar' ) . '</p></div>';
			return;
		}
		$data = Lock::data();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the message to show.
		$done = isset( $_GET['nx_lock'] ) ? sanitize_key( wp_unslash( $_GET['nx_lock'] ) ) : '';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nx-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '" />';
		wp_nonce_field( self::SAVE );

		if ( 'recovered' === $done ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Your answer was right. Set a new password below.', 'seosonar' ) . '</p></div>';
		} elseif ( 'saved' === $done ) {
			echo '<div class="notice notice-success inline" data-nx-report="' . esc_attr( Settings_Page::report_json( true, __( 'Lock saved.', 'seosonar' ), array(), true ) ) . '"><p>' . esc_html__( 'Lock saved.', 'seosonar' ) . '</p></div>';
		} elseif ( 'mismatch' === $done ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The two passwords did not match, or the password was too short (6 characters or more).', 'seosonar' ) . '</p></div>';
		} elseif ( 'failed' === $done ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::failed() ) . '</p></div>';
		} elseif ( 'nopass' === $done ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Set a password before turning the lock on.', 'seosonar' ) . '</p></div>';
		} elseif ( 'current' === $done ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( Lock::waiting() ? __( 'Too many wrong tries. Wait a while, then try again. Nothing was changed.', 'seosonar' ) : __( 'Nothing was changed: enter the current password of the lock to change it or to switch it off.', 'seosonar' ) ) . '</p></div>';
		}

		Settings_Page::card_open(
			__( 'Lock SEOsonar', 'seosonar' ),
			__( 'A password on the SEOsonar settings, on top of the WordPress roles. It covers the settings screens, not the SEO box on each post. The password and the answer are only ever kept hashed. If you are ever locked out, define SEOSONAR_LOCK_OFF as true in wp-config.php.', 'seosonar' ),
			'lock'
		);

		Settings_Page::switch_row( 'seosonar_lock_enabled', $data['enabled'], __( 'Lock the SEOsonar settings', 'seosonar' ), __( 'Everyone who opens the SEOsonar settings must enter the password. The unlock lasts about two hours.', 'seosonar' ) );

		$set = '' !== $data['pass'];
		if ( $set && ! empty( $data['enabled'] ) && ! Lock::bypassed() ) {
			Settings_Page::field_open( __( 'Current password', 'seosonar' ), 'nx-lock-current' );
			echo '<input type="password" class="regular-text nx-pass" id="nx-lock-current" name="current" autocomplete="current-password" required="required" />';
			Settings_Page::field_close( __( 'Asked again to change the lock or to switch it off.', 'seosonar' ) );
		}
		Settings_Page::field_open( $set ? __( 'New password (leave empty to keep the current one)', 'seosonar' ) : __( 'Password', 'seosonar' ), 'nx-lock-pass' );
		echo '<input type="password" class="regular-text nx-pass" id="nx-lock-pass" name="password" autocomplete="new-password" />';
		Settings_Page::field_close();
		Settings_Page::field_open( __( 'Repeat the password', 'seosonar' ), 'nx-lock-pass2' );
		echo '<input type="password" class="regular-text nx-pass" id="nx-lock-pass2" name="password2" autocomplete="new-password" />';
		Settings_Page::field_close( __( 'Choose a password that is not the one of your WordPress account: whoever learns one must not hold the other.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Secret question', 'seosonar' ), 'nx-lock-q' );
		echo '<select id="nx-lock-q" name="question">';
		echo '<option value="">' . esc_html__( '— No secret question —', 'seosonar' ) . '</option>';
		foreach ( self::question_choices() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $data['question'], $key, false ), esc_html( $label ) );
		}
		echo '</select>';
		Settings_Page::field_close( __( 'Used to unlock if you forget the password.', 'seosonar' ) );
		Settings_Page::field_open( '' !== $data['answer'] ? __( 'Answer (leave empty to keep the current one)', 'seosonar' ) : __( 'Answer', 'seosonar' ), 'nx-lock-a' );
		echo '<input type="text" class="regular-text" id="nx-lock-a" name="answer" autocomplete="off" maxlength="200" />';
		Settings_Page::field_close();

		Settings_Page::field_open( __( 'Block length after 5 wrong tries', 'seosonar' ), 'nx-lock-lockout' );
		echo '<select id="nx-lock-lockout" name="lockout">';
		foreach ( self::lockout_choices() as $seconds => $label ) {
			printf( '<option value="%d"%s>%s</option>', (int) $seconds, selected( $data['lockout'], $seconds, false ), esc_html( $label ) );
		}
		echo '</select>';
		Settings_Page::field_close( __( 'How long someone is blocked after five wrong password or answer tries. The wp-config.php way out always works.', 'seosonar' ) );

		Settings_Page::card_close();
		echo '<div class="nx-savebar">';
		submit_button( __( 'Save lock', 'seosonar' ), 'primary', 'submit', false );
		echo '</div></form>';
	}

	/**
	 * Saves the lock setup.
	 */
	public static function save(): void {
		// Setting the lock up, changing it or switching it off is for administrators (1.3.1): an account that was
		// only given the SEO settings could otherwise put a password on them and keep the administrators out.
		if ( ! Roles::admin() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::SAVE );

		$enabled  = ! empty( $_POST['seosonar_lock_enabled'] );
		$password = \SEOsonar\Input::secret( 'password', self::SAVE );
		$password2 = \SEOsonar\Input::secret( 'password2', self::SAVE );
		$question = isset( $_POST['question'] ) ? sanitize_key( wp_unslash( $_POST['question'] ) ) : '';
		if ( '' !== $question && ! isset( self::question_choices()[ $question ] ) ) {
			$question = '';
		}
		$answer   = \SEOsonar\Input::secret( 'answer', self::SAVE );
		$lockout  = isset( $_POST['lockout'] ) ? absint( wp_unslash( $_POST['lockout'] ) ) : null;

		if ( '' !== $password && ( $password !== $password2 || strlen( $password ) < 6 ) ) {
			self::back( self::SLUG, 'mismatch' );
		}
		// A lock that is on is changed or switched off only by someone who gives its password again (1.3.6): an unlock
		// lasts about two hours, and whoever sits at that screen meanwhile could otherwise set a password of their own.
		// The try is counted like any other. A lock that is off protects nothing yet, and SEOSONAR_LOCK_OFF is the way
		// back for an owner who forgot the password.
		$now = Lock::data();
		if ( ! empty( $now['enabled'] ) && '' !== $now['pass'] && ! Lock::bypassed() ) {
			$current = \SEOsonar\Input::secret( 'current', self::SAVE );
			if ( ! Lock::try_password( $current ) ) {
				self::back( self::SLUG, 'current' );
			}
		}
		if ( $enabled && '' === $password && '' === Lock::data()['pass'] ) {
			self::back( self::SLUG, 'nopass' );
		}

		// Nothing is said saved, and nothing is opened, unless the database took the lock as asked (1.3.2).
		if ( ! Lock::save( $enabled, $password, $question, $answer, $lockout ) ) {
			self::back( self::SLUG, 'failed' );
		}
		if ( '' !== $password ) {
			Lock::open();
		}
		self::back( self::SLUG, 'saved' );
	}

	/**
	 * Checks the password and opens SEOsonar.
	 */
	public static function unlock(): void {
		if ( ! current_user_can( Roles::SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::UNLOCK );
		$from = self::from( self::UNLOCK );
		if ( Lock::waiting() ) {
			self::back( $from, 'bad' );
		}
		$password = \SEOsonar\Input::secret( 'password', self::UNLOCK );
		// The try is counted before the password is compared (1.3.2).
		if ( Lock::try_password( $password ) ) {
			self::back( $from, Lock::open() ? '' : 'failed' );
		}
		self::back( $from, 'bad' );
	}

	/**
	 * Checks the secret answer, opens SEOsonar and sends the owner to set a new
	 * password.
	 */
	public static function recover(): void {
		if ( ! current_user_can( Roles::SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::RECOVER );
		$from = self::from( self::RECOVER );
		if ( Lock::waiting() ) {
			self::back( $from, 'badanswer' );
		}
		$answer = \SEOsonar\Input::secret( 'answer', self::RECOVER );
		if ( Lock::try_answer( $answer ) ) {
			// A recovery closes every unlock made before it, then opens this session alone (1.3.1).
			// If the database did not take it, nothing is opened: the lock stays as it was (1.3.2).
			if ( ! Lock::revoke() || ! Lock::open() ) {
				self::back( $from, 'failed' );
			}
			self::back( self::SLUG, 'recovered' );
		}
		self::back( $from, 'badanswer' );
	}

	/**
	 * AJAX: checks the password and opens SEOsonar, with no page reload.
	 */
	public static function unlock_ajax(): void {
		if ( ! current_user_can( Roles::SETTINGS ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::UNLOCK );
		if ( Lock::waiting() ) {
			wp_send_json_error( array( 'message' => self::blocked(), 'blocked' => true ) );
		}
		$password = \SEOsonar\Input::secret( 'password', self::UNLOCK );
		if ( '' === $password ) {
			wp_send_json_error( array( 'message' => __( 'Enter your password.', 'seosonar' ) ) );
		}
		if ( Lock::try_password( $password ) ) {
			if ( ! Lock::open() ) {
				wp_send_json_error( array( 'message' => self::failed() ) );
			}
			wp_send_json_success( array( 'message' => __( 'Unlocked.', 'seosonar' ), 'redirect' => Settings_Page::url( self::from( self::UNLOCK ) ) ) );
		}
		if ( Lock::waiting() ) {
			wp_send_json_error( array( 'message' => self::blocked(), 'blocked' => true ) );
		}
		wp_send_json_error( array( 'message' => __( 'Wrong password.', 'seosonar' ) ) );
	}

	/**
	 * AJAX: checks the secret answer, sets the new password and opens SEOsonar,
	 * all on the one screen. A wrong answer counts as a try; a right answer with a
	 * weak new password does not.
	 */
	public static function recover_ajax(): void {
		if ( ! current_user_can( Roles::SETTINGS ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::RECOVER );
		if ( Lock::waiting() ) {
			wp_send_json_error( array( 'message' => self::blocked(), 'blocked' => true ) );
		}
		$answer   = \SEOsonar\Input::secret( 'answer', self::RECOVER );
		$password = \SEOsonar\Input::secret( 'password', self::RECOVER );
		if ( '' === $answer ) {
			wp_send_json_error( array( 'message' => __( 'Enter your answer.', 'seosonar' ) ) );
		}
		// A new password that would be refused is said first: the answer is not spent on it.
		if ( strlen( $password ) < 6 ) {
			wp_send_json_error( array( 'message' => __( 'The new password must be 6 characters or more.', 'seosonar' ) ) );
		}
		if ( ! Lock::try_answer( $answer ) ) {
			if ( Lock::waiting() ) {
				wp_send_json_error( array( 'message' => self::blocked(), 'blocked' => true ) );
			}
			wp_send_json_error( array( 'message' => __( 'Wrong answer.', 'seosonar' ) ) );
		}
		$data = Lock::data();
		// The new password closes every unlock made before it. Not stored, it opens nothing (1.3.2).
		if ( ! Lock::save( true, $password, $data['question'], '' ) ) {
			wp_send_json_error( array( 'message' => self::failed() ) );
		}
		if ( ! Lock::open() ) {
			wp_send_json_error( array( 'message' => __( 'New password set, but SEOsonar could not be opened. Unlock it with the new password.', 'seosonar' ) ) );
		}
		wp_send_json_success( array( 'message' => __( 'New password set. Unlocked.', 'seosonar' ), 'redirect' => Settings_Page::url( self::from( self::RECOVER ) ) ) );
	}

	/**
	 * The secret questions the owner can pick, each key to its wording. The key
	 * is stored, so the question is always shown in the site's language.
	 *
	 * @return array<string,string>
	 */
	public static function question_choices(): array {
		return array(
			'cat'        => __( 'What is the name of your cat?', 'seosonar' ),
			'singer'     => __( 'Who is your favourite singer?', 'seosonar' ),
			'footballer' => __( 'Who is your favourite footballer?', 'seosonar' ),
		);
	}

	/**
	 * The wording of a stored question key, or '' if none/unknown.
	 *
	 * @param string $key Stored key.
	 * @return string
	 */
	public static function question_label( string $key ): string {
		$choices = self::question_choices();
		return isset( $choices[ $key ] ) ? $choices[ $key ] : '';
	}

	/**
	 * The block lengths the owner can choose, each to its label.
	 *
	 * @return array<int,string>
	 */
	public static function lockout_choices(): array {
		return array(
			900   => __( '15 minutes', 'seosonar' ),
			3600  => __( '1 hour', 'seosonar' ),
			86400 => __( '24 hours', 'seosonar' ),
		);
	}

	/**
	 * The "locked for <time>" line, worded to the chosen block length.
	 *
	 * @return string
	 */
	private static function blocked(): string {
		$choices = self::lockout_choices();
		$label   = isset( $choices[ Lock::lockout() ] ) ? $choices[ Lock::lockout() ] : $choices[ Lock::LOCKOUT ];
		/* translators: %s is a length of time, such as "24 hours". */
		return sprintf( __( 'Too many wrong attempts. SEOsonar is locked for %s.', 'seosonar' ), $label );
	}

	/**
	 * What is said when the database did not take a change of the lock.
	 */
	private static function failed(): string {
		return __( 'The lock could not be saved: the database refused the change. Nothing was changed and nothing was opened. Try again.', 'seosonar' );
	}

	/**
	 * The screen the lock screen was shown for.
	 *
	 * @param string $nonce_action Nonce action of the form.
	 * @param string $nonce_field  Name of the field that holds the nonce.
	 * @return string
	 */
	private static function from( string $nonce_action, string $nonce_field = '_wpnonce' ): string {
		// Read under the nonce of the form that carries it, verified here too, whatever the caller already did (1.11.8).
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) {
			return self::SLUG;
		}
		$from = isset( $_POST['from'] ) ? sanitize_key( wp_unslash( $_POST['from'] ) ) : self::SLUG;
		return '' !== $from ? $from : self::SLUG;
	}

	/**
	 * Sends the owner back to a screen with a short message, and stops.
	 *
	 * @param string $slug    The screen.
	 * @param string $message The message code, or '' for none.
	 */
	private static function back( string $slug, string $message ): void {
		$args = '' !== $message ? array( 'nx_lock' => $message ) : array();
		wp_safe_redirect( Settings_Page::url( $slug, $args ) );
		exit;
	}
}
