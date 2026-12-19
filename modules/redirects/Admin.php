<?php
/**
 * Redirections: the screen under Tools.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Redirects;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The screen, its forms, and the import and export of rules.
 */
final class Admin {

	const SLUG   = 'seosonar-redirects';
	const ACTION = 'seosonar_redirects';
	const EXPORT = 'seosonar_redirects_export';
	const FLASH  = 'seosonar_redirects_flash_';
	const PER    = 50;

	/**
	 * Adds the screen, under "Tools".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Redirections', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => false,
				'order'    => 70,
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
		$modules['redirects'] = array(
			'name'  => __( 'Redirections', 'seosonar' ),
			'text'  => __( 'Old addresses sent to their new one, and the missing addresses visitors ask for', 'seosonar' ),
			'state' => 'active',
		);
		return $modules;
	}

	/**
	 * Address of the screen, with an old address ready in its form.
	 *
	 * @param string $from Old address.
	 */
	public static function add_url( string $from ): string {
		return Settings_Page::url( self::SLUG, array( 'from' => rawurlencode( $from ) ) ) . '#nx-redirect-form';
	}

	/**
	 * Leaves a message for the next screen.
	 *
	 * @param string $text  Message.
	 * @param bool   $error True for a refusal.
	 * @param array  $back  What was typed, to fill the form again.
	 */
	private static function flash( string $text, bool $error = false, array $back = array() ): void {
		Store::set_temp(
			self::FLASH . (int) get_current_user_id(),
			array(
				'text'  => $text,
				'error' => $error,
				'back'  => $back,
			),
			120
		);
	}

	/**
	 * Answers every form of the screen.
	 */
	public static function handle(): void {
		if ( ! \SEOsonar\Roles::tools() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::ACTION );
		Rules::install();

		$do = isset( $_POST['seosonar_do'] ) ? sanitize_key( wp_unslash( $_POST['seosonar_do'] ) ) : '';
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;

		switch ( $do ) {
			case 'save':
				$kind = isset( $_POST['kind'] ) ? absint( wp_unslash( $_POST['kind'] ) ) : Rules::EXACT;
				// Cleaned as it is read, so that nothing raw is ever kept, even when the save is refused and the form is shown again.
				// A regular expression is no markup: its signs ("<" in a lookbehind) are kept, control signs go; it is
				// validated, not cleaned (see Input::pattern()), and checked whole in Rules::save().
				if ( Rules::REGEX === $kind ) {
					$source = Rules::clean_pattern( \SEOsonar\Input::pattern( 'source', 600, self::ACTION ) );
				} else {
					$source = isset( $_POST['source'] ) && is_string( $_POST['source'] ) ? wp_strip_all_tags( wp_unslash( $_POST['source'] ), true ) : '';
				}
				$target = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? wp_strip_all_tags( wp_unslash( $_POST['target'] ), true ) : '';
				$raw    = array(
					'source' => $source,
					'target' => $target,
					'kind'   => $kind,
					'code'   => isset( $_POST['code'] ) ? absint( wp_unslash( $_POST['code'] ) ) : 301,
				);
				$done = Rules::save( $raw + array( 'allow_live' => ! empty( $_POST['allow_live'] ) ), $id );
				if ( is_wp_error( $done ) ) {
					$what = 'seosonar_redirects_live' === $done->get_error_code() ? $done->get_error_data() : null;
					$text = $done->get_error_message();
					if ( is_array( $what ) && isset( $what['title'] ) ) {
						/* translators: %s: title of a page or product. */
						$text .= ' ' . sprintf( __( 'It is "%s".', 'seosonar' ), (string) $what['title'] ) . ' ' . __( 'Tick "Redirect anyway" if that is what you want.', 'seosonar' );
					}
					self::flash( $text, true, $raw + array( 'id' => $id, 'live' => is_array( $what ) ) );
				} else {
					self::flash( $id > 0 ? __( 'Redirection changed.', 'seosonar' ) : __( 'Redirection added.', 'seosonar' ) );
				}
				break;
			case 'off_live':
				$hiding = Rules::hiding();
				foreach ( array_keys( $hiding ) as $rule ) {
					Rules::toggle( (int) $rule, false );
				}
				self::flash(
					sprintf(
						/* translators: %s: number of redirections. */
						_n( '%s redirection switched off: the page it hid is reachable again.', '%s redirections switched off: the pages they hid are reachable again.', count( $hiding ), 'seosonar' ),
						number_format_i18n( count( $hiding ) )
					)
				);
				break;
			case 'delete':
				Rules::delete( $id );
				self::flash( __( 'Redirection removed.', 'seosonar' ) );
				break;
			case 'on':
			case 'off':
				Rules::toggle( $id, 'on' === $do );
				self::flash( 'on' === $do ? __( 'Redirection switched on.', 'seosonar' ) : __( 'Redirection switched off.', 'seosonar' ) );
				break;
			case 'ignore':
				Rules::forget_missing( $id );
				break;
			case 'clear':
				Rules::forget_missing( 0 );
				self::flash( __( 'The list of missing addresses is empty.', 'seosonar' ) );
				break;
			case 'settings':
				Settings::update(
					array(
						'modules' => array(
							Rules::ID => array(
								'auto' => ! empty( $_POST['auto'] ),
								'log'  => ! empty( $_POST['log'] ),
							),
						),
					)
				);
				self::flash( __( 'Settings saved.', 'seosonar' ) );
				break;
			case 'import':
				self::import();
				break;
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/**
	 * Reads an uploaded CSV file: old address, new address, type.
	 */
	private static function import(): void {
		// The nonce of the form, checked here too, where the upload is read (1.11.8).
		check_admin_referer( self::ACTION );
		// Each part of the upload is read with the function of its type.
		$path  = isset( $_FILES['csv']['tmp_name'] ) && is_string( $_FILES['csv']['tmp_name'] ) ? sanitize_text_field( $_FILES['csv']['tmp_name'] ) : '';
		$error = isset( $_FILES['csv']['error'] ) ? absint( $_FILES['csv']['error'] ) : UPLOAD_ERR_NO_FILE;
		$size  = isset( $_FILES['csv']['size'] ) ? absint( $_FILES['csv']['size'] ) : 0;
		$name  = isset( $_FILES['csv']['name'] ) && is_string( $_FILES['csv']['name'] ) ? sanitize_file_name( $_FILES['csv']['name'] ) : '';
		if ( '' === $path || UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $path ) || $size < 1 ) {
			self::flash( __( 'No file was received.', 'seosonar' ), true );
			return;
		}
		if ( $size > MB_IN_BYTES || 'csv' !== strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			self::flash( __( 'The file must be a .csv of one megabyte at most.', 'seosonar' ), true );
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an uploaded file read once, line by line.
		$handle = fopen( $path, 'r' );
		if ( false === $handle ) {
			self::flash( __( 'The file could not be read.', 'seosonar' ), true );
			return;
		}
		$added   = 0;
		$refused = 0;
		$lines   = 0;
		$first   = (string) fgets( $handle );
		$comma   = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		rewind( $handle );
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the usual way to read a CSV.
		while ( false !== ( $row = fgetcsv( $handle, 6000, $comma, '"', '' ) ) && $lines < 5000 ) {
			++$lines;
			$row = array_map(
				static function ( $cell ) {
					// A cell that a spreadsheet protected with a leading quote is read without it.
					return ltrim( trim( (string) $cell, " \t\n\r\0\x0B\xEF\xBB\xBF" ), "'" );
				},
				is_array( $row ) ? $row : array()
			);
			if ( empty( $row[0] ) ) {
				continue;
			}
			$kind = isset( $row[3] ) && 'prefix' === strtolower( $row[3] ) ? Rules::PREFIX : ( isset( $row[3] ) && 'regex' === strtolower( $row[3] ) ? Rules::REGEX : Rules::EXACT );
			if ( Rules::REGEX !== $kind && 1 !== preg_match( '~^(/|https?://)~i', $row[0] ) ) {
				// The line of column names is passed over; any other line that is not an address is counted as left out.
				$refused += 1 === $lines ? 0 : 1;
				continue;
			}
			$code = isset( $row[2] ) && in_array( (int) $row[2], Rules::CODES, true ) ? (int) $row[2] : ( empty( $row[1] ) ? 410 : 301 );
			$done = Rules::save(
				array(
					'source' => $row[0],
					'target' => isset( $row[1] ) ? $row[1] : '',
					'code'   => $code,
					'kind'   => $kind,
					'origin' => Rules::IMPORT,
				)
			);
			if ( is_wp_error( $done ) ) {
				++$refused;
			} else {
				++$added;
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the handle opened above.
		fclose( $handle );
		/* translators: 1: number of redirections added, 2: number of lines left out. */
		self::flash( sprintf( __( '%1$s redirections added, %2$s lines left out (already there, or not an address).', 'seosonar' ), number_format_i18n( $added ), number_format_i18n( $refused ) ), 0 === $added && $refused > 0 );
	}

	/**
	 * Sends the rules as a CSV file.
	 */
	public static function export(): void {
		if ( ! \SEOsonar\Roles::tools() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::EXPORT );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="seosonar-redirections-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the output of this request.
		$out = fopen( 'php://output', 'w' );
		$kinds = array(
			Rules::EXACT  => 'exact',
			Rules::PREFIX => 'prefix',
			Rules::REGEX  => 'regex',
		);
		fputcsv( $out, array( 'old address', 'new address', 'type', 'match' ), ',', '"', '' );
		foreach ( Rules::listing( '', 1, 5000 )['rows'] as $row ) {
			$cells = array( $row['source'], $row['target'], (string) $row['code'], $kinds[ $row['kind'] ] ?? 'exact' );
			foreach ( $cells as $i => $cell ) {
				// A cell a spreadsheet would run as a formula is written as text.
				if ( '' !== $cell && false !== strpos( "=+-@\t\r", $cell[0] ) ) {
					$cells[ $i ] = "'" . $cell;
				}
			}
			// No escape character (1.3.6): with one, a quote after a backslash is not doubled, and a spreadsheet ends the cell there.
			fputcsv( $out, $cells, ',', '"', '' );
		}
		exit;
	}

	/**
	 * A small form that is one button.
	 *
	 * @param string $do    What the button does.
	 * @param int    $id    Row it acts on.
	 * @param string $label Words on the button.
	 * @param string $class Extra class of the button.
	 */
	private static function button( string $do, int $id, string $label, string $class = '' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nx-inline-form"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="seosonar_do" value="' . esc_attr( $do ) . '" /><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '" />' . wp_nonce_field( self::ACTION, '_wpnonce', true, false ) . '<button type="submit" class="button-link ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Opens a form of the screen.
	 *
	 * @param string   $do    What the form does.
	 * @param string[] $attrs Extra attributes of the form, name => value.
	 */
	private static function form_open( string $do, array $attrs = array() ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"';
		foreach ( $attrs as $name => $value ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		echo '><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="seosonar_do" value="' . esc_attr( $do ) . '" />';
		wp_nonce_field( self::ACTION );
	}

	/**
	 * What a type of redirection is called.
	 *
	 * @return array<int,string>
	 */
	private static function codes(): array {
		return array(
			301 => __( '301, moved for good', 'seosonar' ),
			302 => __( '302, moved for now', 'seosonar' ),
			307 => __( '307, moved for now (strict)', 'seosonar' ),
			410 => __( '410, gone for good', 'seosonar' ),
		);
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! \SEOsonar\Roles::tools() ) {
			return;
		}
		Rules::install();
		if ( ! Rules::ready() ) {
			Settings_Page::card_open( __( 'Redirections', 'seosonar' ), __( 'The table of redirections could not be created.', 'seosonar' ) );
			Settings_Page::card_close();
			return;
		}

		$flash = Store::get_temp( self::FLASH . (int) get_current_user_id() );
		$back  = array();
		if ( is_array( $flash ) && isset( $flash['text'] ) ) {
			Store::delete_temp( self::FLASH . (int) get_current_user_id() );
			$back = isset( $flash['back'] ) && is_array( $flash['back'] ) ? $flash['back'] : array();
			echo '<div class="notice ' . ( ! empty( $flash['error'] ) ? 'notice-error' : 'notice-success' ) . ' inline" data-nx-report="' . esc_attr( Settings_Page::report_json( empty( $flash['error'] ), __( 'Redirections', 'seosonar' ), array( (string) $flash['text'] ) ) ) . '"><p>' . esc_html( (string) $flash['text'] ) . '</p></div>';
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading which rule to show in the form, nothing is changed.
		$edit   = isset( $_GET['edit'] ) ? Rules::get( absint( wp_unslash( $_GET['edit'] ) ) ) : null;
		$from   = isset( $_GET['from'] ) && is_string( $_GET['from'] ) ? Rules::normalize( wp_strip_all_tags( wp_unslash( $_GET['from'] ), true ) ) : '';
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? Settings::clean_text( wp_strip_all_tags( wp_unslash( $_GET['s'] ) ), 100 ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$form = array(
			'id'     => $edit ? $edit['id'] : ( isset( $back['id'] ) ? (int) $back['id'] : 0 ),
			'source' => $edit ? $edit['source'] : ( isset( $back['source'] ) ? (string) $back['source'] : $from ),
			'target' => $edit ? $edit['target'] : ( isset( $back['target'] ) ? (string) $back['target'] : '' ),
			'kind'   => $edit ? $edit['kind'] : ( isset( $back['kind'] ) ? (int) $back['kind'] : Rules::EXACT ),
			'code'   => $edit ? $edit['code'] : ( isset( $back['code'] ) ? (int) $back['code'] : 301 ),
		);

		// The rules that hide a page still online.
		$hiding = Rules::hiding();
		if ( ! empty( $hiding ) ) {
			echo '<div class="nx-redirect-warn">';
			Settings_Page::card_open(
				sprintf(
					/* translators: %s: number of redirections. */
					_n( '%s redirection hides a live page', '%s redirections hide a live page', count( $hiding ), 'seosonar' ),
					number_format_i18n( count( $hiding ) )
				),
				__( 'Their old address is a page, product or category that is online today: visitors and search engines are sent away from it and never see it. Usually old rules, brought over from another plugin or left from a past change of addresses.', 'seosonar' ),
				'redirects'
			);
			echo '<ul class="nx-redirect-hiding">';
			foreach ( array_slice( $hiding, 0, 20, true ) as $rule => $what ) {
				$edit = 'post' === $what['type'] ? get_edit_post_link( $what['id'] ) : get_edit_term_link( $what['id'] );
				echo '<li><code>' . esc_html( $what['source'] ) . '</code> — ' . ( is_string( $edit ) && '' !== $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $what['title'] ) . '</a>' : esc_html( $what['title'] ) ) . '</li>';
			}
			echo '</ul>';
			if ( count( $hiding ) > 20 ) {
				/* translators: %s: number of redirections. */
				echo '<p class="nx-muted">' . esc_html( sprintf( __( 'And %s more, marked in the list below.', 'seosonar' ), number_format_i18n( count( $hiding ) - 20 ) ) ) . '</p>';
			}
			self::form_open( 'off_live' );
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Switch these redirections off', 'seosonar' ) . '</button> <span class="description">' . esc_html__( 'Nothing is deleted: each can be switched on again from the list.', 'seosonar' ) . '</span></p></form>';
			Settings_Page::card_close();
			echo '</div>';
		}

		// The form.
		Settings_Page::card_open( $form['id'] > 0 ? __( 'Change a redirection', 'seosonar' ) : __( 'Add a redirection', 'seosonar' ), __( 'When a page changes address or goes away, a redirection sends its visitors, and the search engines, to the right place instead of an error page.', 'seosonar' ), 'redirects' );
		self::form_open(
			'save',
			array(
				'id'    => 'nx-redirect-form',
				'class' => 'nx-redirect-form',
			)
		);
		echo '<input type="hidden" name="id" value="' . esc_attr( (string) $form['id'] ) . '" />';
		Settings_Page::field_open( __( 'Old address', 'seosonar' ), 'nx-redirect-source' );
		echo '<input type="text" class="regular-text code" id="nx-redirect-source" name="source" value="' . esc_attr( $form['source'] ) . '" placeholder="/old-page/" maxlength="600" required />';
		echo ' <select name="kind" aria-label="' . esc_attr__( 'How the old address is compared', 'seosonar' ) . '">';
		foreach ( array(
			Rules::EXACT  => __( 'exactly this address', 'seosonar' ),
			Rules::PREFIX => __( 'every address that starts with it', 'seosonar' ),
			Rules::REGEX  => __( 'regular expression', 'seosonar' ),
		) as $kind => $label ) {
			echo '<option value="' . esc_attr( (string) $kind ) . '"' . selected( $form['kind'], $kind, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		Settings_Page::field_close( __( 'The path on this site, such as /old-page/. Capital letters and the last slash make no difference. With "exactly this address", a query counts too: /?product=12 is redirected, the home page is not. Tags of ads (utm_source, gclid…) are left out and follow the visitor.', 'seosonar' ) );
		Settings_Page::field_open( __( 'New address', 'seosonar' ), 'nx-redirect-target' );
		echo '<input type="text" class="regular-text code" id="nx-redirect-target" name="target" value="' . esc_attr( $form['target'] ) . '" placeholder="/new-page/" maxlength="2000" />';
		Settings_Page::field_close( __( 'A path of this site, or a full address with https://. Leave empty for "gone for good".', 'seosonar' ) );
		if ( ! empty( $back['live'] ) ) {
			echo '<div class="nx-field"><div class="nx-field-label"></div><div class="nx-field-control"><label class="nx-inline nx-redirect-anyway"><input type="checkbox" name="allow_live" value="1" /> ' . esc_html__( 'Redirect anyway: I know this page will no longer be reachable at that address.', 'seosonar' ) . '</label></div></div>';
		}
		Settings_Page::field_open( __( 'Type', 'seosonar' ), 'nx-redirect-code' );
		echo '<select id="nx-redirect-code" name="code">';
		foreach ( self::codes() as $code => $label ) {
			echo '<option value="' . esc_attr( (string) $code ) . '"' . selected( $form['code'], $code, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		Settings_Page::field_close( __( '301 is the one to use when a page moved: search engines pass its ranking on to the new address.', 'seosonar' ) );
		echo '<p class="nx-redirect-actions"><button type="submit" class="button button-primary">' . esc_html( $form['id'] > 0 ? __( 'Save the redirection', 'seosonar' ) : __( 'Add the redirection', 'seosonar' ) ) . '</button>';
		if ( $form['id'] > 0 ) {
			echo ' <a class="button" href="' . esc_url( Settings_Page::url( self::SLUG ) ) . '">' . esc_html__( 'Cancel', 'seosonar' ) . '</a>';
		}
		echo '</p></form>';
		Settings_Page::card_close();

		// The rules.
		$list  = Rules::listing( $search, $page, self::PER );
		$codes = self::codes();
		Settings_Page::card_open( __( 'Your redirections', 'seosonar' ) );
		if ( $list['total'] > self::PER || '' !== $search ) {
			echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="nx-redirect-search"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><label class="screen-reader-text" for="nx-redirect-s">' . esc_html__( 'Search the redirections', 'seosonar' ) . '</label><input type="search" id="nx-redirect-s" name="s" value="' . esc_attr( $search ) . '" /> <button type="submit" class="button">' . esc_html__( 'Search', 'seosonar' ) . '</button></form>';
		}
		if ( empty( $list['rows'] ) ) {
			echo '<p class="nx-scores-intro">' . esc_html( '' !== $search ? __( 'No redirection holds these words.', 'seosonar' ) : __( 'No redirection yet. When you change the address of a published page, SEOsonar writes one for you.', 'seosonar' ) ) . '</p>';
		} else {
			echo '<div class="nx-table-wrap"><table class="nx-table nx-redirects"><thead><tr><th scope="col">' . esc_html__( 'Old address', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'New address', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Type', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Used', 'seosonar' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'seosonar' ) . '</span></th></tr></thead><tbody>';
			$chained = Rules::chained( array_column( $list['rows'], 'target' ) );
			foreach ( $list['rows'] as $row ) {
				$marks = '';
				if ( Rules::PREFIX === $row['kind'] ) {
					$marks .= ' <span class="nx-badge nx-badge-idle">' . esc_html__( 'starts with', 'seosonar' ) . '</span>';
				} elseif ( Rules::REGEX === $row['kind'] ) {
					$marks .= ' <span class="nx-badge nx-badge-idle">' . esc_html__( 'expression', 'seosonar' ) . '</span>';
				}
				if ( Rules::AUTO === $row['origin'] ) {
					$marks .= ' <span class="nx-badge nx-badge-idle">' . esc_html__( 'automatic', 'seosonar' ) . '</span>';
				}
				if ( ! $row['enabled'] ) {
					$marks .= ' <span class="nx-badge nx-badge-warn">' . esc_html__( 'switched off', 'seosonar' ) . '</span>';
				}
				if ( isset( $hiding[ $row['id'] ] ) ) {
					/* translators: %s: title of a page or product. */
					$marks .= ' <span class="nx-badge nx-badge-bad" title="' . esc_attr( sprintf( __( 'Hides "%s", which is online.', 'seosonar' ), $hiding[ $row['id'] ]['title'] ) ) . '">' . esc_html__( 'live page', 'seosonar' ) . '</span>';
				}
				$used = $row['hits'] > 0 && '0000-00-00 00:00:00' !== $row['last_hit']
					/* translators: 1: number of times, 2: a length of time, such as "2 hours". */
					? sprintf( __( '%1$s, last %2$s ago', 'seosonar' ), number_format_i18n( $row['hits'] ), human_time_diff( (int) strtotime( $row['last_hit'] . ' UTC' ), time() ) )
					: '—';
				echo '<tr' . ( $row['enabled'] ? '' : ' class="is-off"' ) . '><td><code>' . esc_html( $row['source'] ) . '</code>' . wp_kses( $marks, \SEOsonar\Kses::admin() ) . '</td>';
				echo '<td>' . ( '' === $row['target'] ? '<span class="nx-muted">' . esc_html__( 'nowhere', 'seosonar' ) . '</span>' : '<code>' . esc_html( $row['target'] ) . '</code>' . ( isset( $chained[ $row['target'] ] ) ? ' <span class="nx-badge nx-badge-warn" title="' . esc_attr__( 'Visitors are sent on a second time from there. Point this one to the final address.', 'seosonar' ) . '">' . esc_html__( 'redirected again', 'seosonar' ) . '</span>' : '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) $row['code'] ) . '</td><td class="nx-num">' . esc_html( $used ) . '</td><td class="nx-redirect-row-actions">';
				echo '<a href="' . esc_url( Settings_Page::url( self::SLUG, array( 'edit' => $row['id'] ) ) . '#nx-redirect-form' ) . '">' . esc_html__( 'Change', 'seosonar' ) . '</a> ';
				echo wp_kses( self::button( $row['enabled'] ? 'off' : 'on', $row['id'], $row['enabled'] ? __( 'Switch off', 'seosonar' ) : __( 'Switch on', 'seosonar' ) ), \SEOsonar\Kses::admin() ) . ' ' . wp_kses( self::button( 'delete', $row['id'], __( 'Remove', 'seosonar' ), 'nx-danger' ), \SEOsonar\Kses::admin() );
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
			$pages = (int) ceil( $list['total'] / self::PER );
			if ( $pages > 1 ) {
				echo '<p class="nx-redirect-pages">';
				if ( $page > 1 ) {
					echo '<a class="button" href="' . esc_url( Settings_Page::url( self::SLUG, array_filter( array( 's' => rawurlencode( $search ), 'paged' => $page - 1 ) ) ) ) . '">' . esc_html__( 'Previous', 'seosonar' ) . '</a> ';
				}
				/* translators: 1: page number, 2: number of pages. */
				echo '<span>' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'seosonar' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) ) . '</span>';
				if ( $page < $pages ) {
					echo ' <a class="button" href="' . esc_url( Settings_Page::url( self::SLUG, array_filter( array( 's' => rawurlencode( $search ), 'paged' => $page + 1 ) ) ) ) . '">' . esc_html__( 'Next', 'seosonar' ) . '</a>';
				}
				echo '</p>';
			}
		}
		Settings_Page::card_close();

		// The addresses nothing answered.
		$settings = Rules::settings();
		$missing  = Rules::missing( 50 );
		Settings_Page::card_open( __( 'Missing addresses', 'seosonar' ), __( 'Addresses visitors or search engines asked for and that nothing answered, and pages you took offline. Only the address, the number of times and the last time are kept: nothing about who asked.', 'seosonar' ), 'redirects-missing' );
		if ( empty( $missing ) ) {
			echo '<p class="nx-scores-intro">' . esc_html( $settings['log'] ? __( 'Nothing missing so far.', 'seosonar' ) : __( 'The list is switched off.', 'seosonar' ) ) . '</p>';
		} else {
			echo '<div class="nx-table-wrap"><table class="nx-table nx-redirects nx-missing"><thead><tr><th scope="col">' . esc_html__( 'Address', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Asked for', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Last time', 'seosonar' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'seosonar' ) . '</span></th></tr></thead><tbody>';
			foreach ( $missing as $row ) {
				echo '<tr><td><code>' . esc_html( $row['url'] ) . '</code>' . ( $row['removed'] ? ' <span class="nx-badge nx-badge-warn">' . esc_html__( 'page taken offline', 'seosonar' ) . '</span>' : '' ) . '</td>';
				/* translators: %s: a length of time, such as "2 hours". */
				echo '<td class="nx-num">' . esc_html( number_format_i18n( $row['hits'] ) ) . '</td><td>' . esc_html( sprintf( __( '%s ago', 'seosonar' ), human_time_diff( (int) strtotime( $row['last_seen'] . ' UTC' ), time() ) ) ) . '</td>';
				echo '<td class="nx-redirect-row-actions"><a class="button button-small" href="' . esc_url( self::add_url( $row['url'] ) ) . '">' . esc_html__( 'Redirect this', 'seosonar' ) . '</a> ' . wp_kses( self::button( 'ignore', $row['id'], __( 'Ignore', 'seosonar' ) ), \SEOsonar\Kses::admin() ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			echo '<p class="nx-redirect-clear">' . wp_kses( self::button( 'clear', 0, __( 'Empty the list', 'seosonar' ) ), \SEOsonar\Kses::admin() ) . '</p>';
		}
		Settings_Page::card_close();

		// What happens by itself.
		Settings_Page::card_open( __( 'Done for you', 'seosonar' ), __( 'What SEOsonar does without being asked. Both can be switched off.', 'seosonar' ), 'redirects' );
		self::form_open( 'settings' );
		Settings_Page::switch_row( 'auto', $settings['auto'], __( 'Redirect When an Address Changes', 'seosonar' ), __( 'When you change the address of a published page, product or category, the old address is sent to the new one. WordPress does this for posts only, and only sometimes.', 'seosonar' ) );
		Settings_Page::switch_row( 'log', $settings['log'], __( 'List of Missing Addresses', 'seosonar' ), __( 'Notes the addresses nothing answers, so you can redirect the ones that matter. The 500 most recent are kept.', 'seosonar' ) );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'seosonar' ) . '</button></p></form>';
		Settings_Page::card_close();

		// In and out.
		Settings_Page::card_open( __( 'Import and export', 'seosonar' ), __( 'A CSV file with one redirection per line: old address, new address, type (301, 302, 307 or 410). The file SEOsonar exports can be imported as it is.', 'seosonar' ), 'redirects' );
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::EXPORT ), self::EXPORT ) ) . '">' . esc_html__( 'Export as CSV', 'seosonar' ) . '</a></p>';
		self::form_open(
			'import',
			array(
				'enctype' => 'multipart/form-data',
				'class'   => 'nx-redirect-import',
			)
		);
		echo '<label class="screen-reader-text" for="nx-redirect-csv">' . esc_html__( 'CSV file to import', 'seosonar' ) . '</label><input type="file" id="nx-redirect-csv" name="csv" accept=".csv,text/csv" required /> <button type="submit" class="button">' . esc_html__( 'Import', 'seosonar' ) . '</button></form>';
		Settings_Page::card_close();
	}
}
