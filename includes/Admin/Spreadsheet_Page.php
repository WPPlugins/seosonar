<?php
/**
 * The Spreadsheet screen: export the SEO fields to a CSV file, import them back.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Roles;
use SEOsonar\Spreadsheet;
use SEOsonar\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Export streams the file at once. Import reads the file, shows what would
 * change and writes nothing until the person confirms; the changes are then
 * written in batches, so a shop of thousands of products never runs into the
 * time limit of one request.
 */
final class Spreadsheet_Page {

	const SLUG   = 'seosonar-spreadsheet';
	const EXPORT = 'seosonar_csv_export';
	const UPLOAD = 'seosonar_csv_upload';
	const APPLY  = 'seosonar_csv_apply';
	const BATCH  = 300;
	const SHOWN  = 200;

	/** Store key, followed by the user ID: the separator this user exported with last. */
	const SEPARATOR_KEY = 'csv_sep_';

	/**
	 * The separator to offer this user: the one they exported with last, or
	 * the one Excel expects for the language of the site.
	 *
	 * @return string ';', ',' or 'tab'.
	 */
	public static function separator(): string {
		$kept = Store::get( self::SEPARATOR_KEY . get_current_user_id(), '' );
		return in_array( $kept, array( ';', ',', 'tab' ), true ) ? $kept : Spreadsheet::default_separator();
	}

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_admin_pages', array( __CLASS__, 'page' ) );
		add_action( 'admin_post_' . self::EXPORT, array( __CLASS__, 'export' ) );
		add_action( 'admin_post_' . self::UPLOAD, array( __CLASS__, 'upload' ) );
		add_action( 'admin_post_' . self::APPLY, array( __CLASS__, 'apply' ) );
	}

	/**
	 * Adds the screen to the tools.
	 *
	 * @param array $pages Screens.
	 * @return array
	 */
	public static function page( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Spreadsheet', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => false,
				'order'    => 45,
				'group'    => 'tools',
			);
		}
		return $pages;
	}

	/**
	 * Name of the stored plan of a person.
	 *
	 * @param string $token Token of the plan.
	 */
	private static function key( string $token ): string {
		return 'csv_' . get_current_user_id() . '_' . $token;
	}

	/**
	 * Stops a request from someone without the SEOsonar screens.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( string $action ): void {
		if ( ! Roles::settings() || ! Roles::tools() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the screen.
	 *
	 * @param array $args Query arguments.
	 */
	private static function back( array $args = array() ): void {
		wp_safe_redirect( Settings_Page::url( self::SLUG, $args ) );
		exit;
	}

	/**
	 * Sends the CSV file.
	 */
	public static function export(): void {
		self::guard( self::EXPORT );
		check_admin_referer( self::EXPORT );
		$types     = isset( $_POST['types'] ) && is_array( $_POST['types'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['types'] ) ) : array();
		$separator = isset( $_POST['separator'] ) ? sanitize_text_field( wp_unslash( $_POST['separator'] ) ) : '';
		$separator = in_array( $separator, array( ';', ',', 'tab' ), true ) ? $separator : self::separator();
		$types = array_values( array_intersect( $types, array_keys( Spreadsheet::types() ) ) );
		if ( array() === $types ) {
			self::back( array( 'csv_error' => 'types' ) );
		}
		// The separator chosen is kept for this user: the next export starts
		// with the one their spreadsheet program understood.
		Store::set( self::SEPARATOR_KEY . get_current_user_id(), $separator, false );
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a spreadsheet of a large site takes longer than the usual limit of a page; asked once, for this request only, by a person who started it.
			set_time_limit( 300 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="seosonar-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			Spreadsheet::export( $out, $types, 'tab' === $separator ? "\t" : $separator );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output, the download itself: not a file on the disk.
			fclose( $out );
		}
		exit;
	}

	/**
	 * Reads the file sent, works out the changes and keeps them for the
	 * check screen. Nothing is written to the items here.
	 */
	public static function upload(): void {
		self::guard( self::UPLOAD );
		check_admin_referer( self::UPLOAD );
		// Each part of the upload is read with the function of its type (1.11.8). The file is then checked: it must be
		// one PHP itself received in this request, of a size within the limit, with the name of a spreadsheet.
		$path  = isset( $_FILES['csv']['tmp_name'] ) && is_string( $_FILES['csv']['tmp_name'] ) ? sanitize_text_field( $_FILES['csv']['tmp_name'] ) : '';
		$error = isset( $_FILES['csv']['error'] ) ? absint( $_FILES['csv']['error'] ) : UPLOAD_ERR_NO_FILE;
		$size  = isset( $_FILES['csv']['size'] ) ? absint( $_FILES['csv']['size'] ) : 0;
		$name  = isset( $_FILES['csv']['name'] ) && is_string( $_FILES['csv']['name'] ) ? sanitize_file_name( $_FILES['csv']['name'] ) : '';
		if ( '' === $path || UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $path ) || ! in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), array( 'csv', 'txt', 'tsv' ), true ) ) {
			self::back( array( 'csv_error' => 'upload' ) );
		}
		if ( $size > Spreadsheet::MAX_BYTES || filesize( $path ) > Spreadsheet::MAX_BYTES ) {
			self::back( array( 'csv_error' => 'size' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file just sent by the browser, read once.
		$text   = (string) file_get_contents( $path );
		$parsed = Spreadsheet::parse( $text );
		if ( '' !== $parsed['error'] ) {
			Store::set_temp( 'csv_error_' . get_current_user_id(), $parsed['error'], 600 );
			self::back( array( 'csv_error' => 'read' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a spreadsheet of a large site takes longer than the usual limit of a page; asked once, for this request only, by a person who started it.
			set_time_limit( 300 );
		}
		$plan            = Spreadsheet::plan( $parsed );
		$plan['done']    = 0;
		$plan['wrote']   = 0;
		// A file can keep many pages out of search engines at once: the same proof as in the bulk editor is then asked before the first line is written (1.0.21).
		$plan['hiding']  = self::hiding( $plan['changes'] );
		$plan['proof']   = self::asks_proof( $plan['hiding'], self::hidden_lately() );
		$plan['proved']  = false;
		$plan['covered'] = 0;
		$plan['changed'] = 0;
		$plan['skipped'] = array();
		$token           = wp_generate_password( 20, false );
		Store::set_temp( self::key( $token ), $plan, HOUR_IN_SECONDS );
		self::back( array( 'csv' => $token ) );
	}

	/**
	 * Writes the next batch of changes of a plan the person confirmed.
	 */
	public static function apply(): void {
		self::guard( self::APPLY );
		check_admin_referer( self::APPLY );
		$token = isset( $_POST['csv'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['csv'] ) ) ) : '';
		$plan  = '' !== $token ? Store::get_temp( self::key( $token ) ) : false;
		if ( ! is_array( $plan ) || ! isset( $plan['changes'], $plan['done'] ) ) {
			self::back( array( 'csv_error' => 'expired' ) );
		}
		// What a file hides is counted lot by lot, just before each lot is written, with the settings as they are at
		// that moment (1.3.4), not as they were when the file was sent: a content type kept out of search engines
		// since then changes what an empty cell does. The pages of the lot are added, in one move no other request
		// can share, to those this person hid lately (here or in the bulk editor), and the question "is a proof
		// needed?" is answered with the number that move returned and with all that is left of the file (1.3.3).
		// Not counted, not written.
		//
		// Since 1.3.5 the count no longer looks at the rule a page has of its own, neither as it was when the file
		// was sent nor as it is now: that rule can change at any moment before the line is written, and a count that
		// leans on it can be made wrong. A line counts by what it writes and by the rule of its content type alone
		// (see hides()), so that it is never too low.
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a spreadsheet of a large site takes longer than the usual limit of a page; asked once, for this request only, by a person who started it.
			set_time_limit( 120 );
		}
		// The rules of the content types, as the table holds them now.
		\SEOsonar\Settings::reload();
		$total  = count( $plan['changes'] );
		$from   = max( 0, (int) $plan['done'] );
		$end    = min( $total, $from + self::BATCH );
		$rest   = self::hiding( array_slice( $plan['changes'], $from ) );
		$left   = (int) array_sum( $rest );
		$marked = array();
		for ( $i = $from; $i < $end; $i++ ) {
			if ( self::hides( $plan['changes'][ $i ] ) ) {
				$marked[ $i ] = true;
			}
		}
		$hiding = count( $marked );
		$count  = 'seosonar_bulk_hidden_' . (int) get_current_user_id();
		$all    = $hiding > 0 ? Store::bump_temp( $count, $hiding, Bulk_Editor::NOINDEX_WINDOW ) : (int) Store::get_temp( $count );
		if ( null === $all ) {
			self::back(
				array(
					'csv'       => $token,
					'csv_error' => 'count',
				)
			);
		}
		// A proof holds for the number of pages the screen showed when it was given, and for no more (1.3.5): once
		// given, it is asked again as soon as what is left of the file hides more pages than it still covers.
		$covered = ! empty( $plan['proved'] ) && isset( $plan['covered'] ) ? max( 0, (int) $plan['covered'] ) : 0;
		$asks    = ! empty( $plan['proved'] ) ? $left > $covered : ( ! empty( $plan['proof'] ) || self::asks_proof( $rest, $all - $hiding ) );
		if ( $asks ) {
			$shown = isset( $plan['hiding'] ) && is_array( $plan['hiding'] ) ? (int) array_sum( $plan['hiding'] ) : 0;
			$why   = '';
			if ( $left > $shown ) {
				// The screen showed fewer pages than the file hides now: the proof typed under that number is not looked at.
				$why = 'more';
			} elseif ( ! Guard::passed( 'bulk_noindex', self::APPLY ) ) {
				$why = 'confirm';
			}
			if ( '' !== $why ) {
				// Refused: what was counted for this lot is given back. If that cannot be written, the count stays too high, never too low.
				if ( $hiding > 0 ) {
					Store::bump_temp( $count, -$hiding, Bulk_Editor::NOINDEX_WINDOW );
				}
				// Kept with the plan, so that the screen asks for the proof, under the number of pages of this moment.
				$plan['proof']   = true;
				$plan['proved']  = false;
				$plan['covered'] = 0;
				$plan['hiding']  = $rest;
				Store::set_temp( self::key( $token ), $plan, HOUR_IN_SECONDS );
				self::back(
					array(
						'csv'       => $token,
						'csv_error' => $why,
					)
				);
			}
			$plan['proof']  = true;
			$plan['proved'] = true;
			$covered        = $shown;
		}
		$stop   = $end;
		$past   = 0;
		$hidden = 0;
		$plan['changed'] = isset( $plan['changed'] ) ? (int) $plan['changed'] : 0;
		$plan['skipped'] = isset( $plan['skipped'] ) && is_array( $plan['skipped'] ) ? $plan['skipped'] : array();
		for ( $i = $from; $i < $end; $i++ ) {
			$change = $plan['changes'][ $i ];
			if ( ! isset( $marked[ $i ] ) && self::gives_back( $change ) ) {
				// An empty index cell that was not counted: its content type was public when the lot began. This lot can
				// run for a while, so the rule of that type is read from the table again just before the line is written.
				// Kept out since then? The lot stops in front of the line: the next one counts it, and asks for the
				// proof if need be. A rule that changes after this reading is the act of whoever changes it, as if it
				// came after the line.
				\SEOsonar\Settings::reload();
				if ( self::hides( $change ) ) {
					$stop = $i;
					break;
				}
			}
			// Written only if the item still says what the check screen showed (see Spreadsheet::write()).
			$did = Spreadsheet::write( $change );
			if ( 'written' === $did ) {
				++$plan['wrote'];
			} elseif ( 'changed' === $did ) {
				++$plan['changed'];
				if ( count( $plan['skipped'] ) < self::SHOWN ) {
					$plan['skipped'][] = array(
						'id'   => isset( $change['id'] ) ? (int) $change['id'] : 0,
						'name' => isset( $change['name'] ) && is_string( $change['name'] ) ? $change['name'] : '',
					);
				}
			}
			if ( isset( $marked[ $i ] ) ) {
				++$past;
				if ( 'written' === $did ) {
					++$hidden;
				}
			}
		}
		if ( $hidden < $hiding ) {
			// Counted and not hidden: the lot stopped early (the next lot counts those lines again), or a line was left
			// out. The difference is given back. If that cannot be written, the count stays too high, never too low.
			Store::bump_temp( $count, $hidden - $hiding, Bulk_Editor::NOINDEX_WINDOW );
		}
		if ( ! empty( $plan['proved'] ) ) {
			$plan['covered'] = max( 0, $covered - $past );
		}
		$plan['done'] = $stop;
		Store::set_temp( self::key( $token ), $plan, HOUR_IN_SECONDS );
		self::back( array( 'csv' => $token ) );
	}

	/**
	 * How many pages the changes of a file would keep out of search engines,
	 * by type of content.
	 *
	 * @param array $changes Changes of a plan.
	 * @return array<string,int> Type key => pages.
	 */
	public static function hiding( array $changes ): array {
		$out = array();
		foreach ( $changes as $change ) {
			if ( self::hides( $change ) ) {
				$out[ $change['type'] ] = ( isset( $out[ $change['type'] ] ) ? $out[ $change['type'] ] : 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * Whether a line counts as keeping its page out of search engines.
	 *
	 * Two ways lead there: the cell says "noindex"; or the cell is empty,
	 * which gives the rule back to the content type (1.3.0), and that type
	 * is kept out. The answer never depends on the rule the page has of its
	 * own (1.3.5): neither the one read when the file was sent, which may be
	 * old, nor the one stored now, which someone can change before the line
	 * is written. A page that was already out is then counted once too
	 * often; a page is never hidden without being counted.
	 *
	 * @param mixed $change One change of a plan.
	 */
	public static function hides( $change ): bool {
		if ( ! is_array( $change ) || ! isset( $change['type'], $change['diff']['index'][1] ) || ! is_string( $change['type'] ) ) {
			return false;
		}
		if ( 'noindex' === $change['diff']['index'][1] ) {
			return true;
		}
		return self::gives_back( $change ) && ! \SEOsonar\Sitemaps::type_indexable( $change['type'] );
	}

	/**
	 * Whether a line empties the index cell: the page then follows the rule
	 * of its content type, whatever that rule is when the line is written.
	 *
	 * @param mixed $change One change of a plan.
	 */
	private static function gives_back( $change ): bool {
		return is_array( $change ) && isset( $change['type'], $change['diff']['index'][1] ) && is_string( $change['type'] ) && '' === $change['diff']['index'][1];
	}

	/**
	 * Whether a file asks for the proof of a mass "noindex": from the limit
	 * of the bulk editor in all, or from the limit of one of its types of
	 * content (half its pages on a small site).
	 *
	 * @param array<string,int> $hiding Result of hiding().
	 * @param int               $lately Pages this person kept out of search engines lately, here or in the bulk editor (1.3.2).
	 * @return bool
	 */
	public static function asks_proof( array $hiding, int $lately = 0 ): bool {
		$pages_all = array_sum( $hiding );
		if ( $pages_all < 1 ) {
			return false;
		}
		if ( $pages_all + $lately >= Bulk_Editor::NOINDEX_LIMIT ) {
			return true;
		}
		foreach ( $hiding as $type_key => $pages ) {
			$kind = Bulk_Editor::kind( $type_key );
			if ( $pages > 0 && null !== $kind && $pages + $lately >= Bulk_Editor::noindex_limit( $kind ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pages this person kept out of search engines lately, as the bulk
	 * editor counts them.
	 */
	private static function hidden_lately(): int {
		return (int) Store::get_temp( 'seosonar_bulk_hidden_' . (int) get_current_user_id() );
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! Roles::settings() || ! Roles::tools() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- which plan or message to show; nothing is changed.
		$token = isset( $_GET['csv'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['csv'] ) ) ) : '';
		$error = isset( $_GET['csv_error'] ) ? sanitize_key( wp_unslash( $_GET['csv_error'] ) ) : '';
		// phpcs:enable
		self::error( $error );
		$plan = '' !== $token ? Store::get_temp( self::key( $token ) ) : false;
		if ( is_array( $plan ) && isset( $plan['changes'] ) ) {
			self::render_plan( $token, $plan, '' !== $error );
			return;
		}
		self::render_export();
		self::render_import();
	}

	/**
	 * Prints the message of an error.
	 *
	 * @param string $error Error code.
	 */
	private static function error( string $error ): void {
		$messages = array(
			'types'   => __( 'Choose at least one content type.', 'seosonar' ),
			'upload'  => __( 'The file did not arrive. Choose a CSV file and try again.', 'seosonar' ),
			'size'    => __( 'The file is too big: 5 MB at most.', 'seosonar' ),
			'expired' => __( 'This check is no longer available: send the file again.', 'seosonar' ),
			'count'   => __( 'Nothing was written: the count of pages kept out of search engines could not be saved. Try again in a moment.', 'seosonar' ),
			'more'    => __( 'Not confirmed: this file now keeps more pages out of search engines than this screen showed. Check the number below, then confirm. Nothing was written in the meantime.', 'seosonar' ),
			'confirm' => Guard::lock_on()
				? __( 'Not confirmed: the password did not match. Nothing was written.', 'seosonar' )
				/* translators: %s: a word to type, such as NOINDEX. */
				: sprintf( __( 'Not confirmed: type %s in the confirmation box. Nothing was written.', 'seosonar' ), Guard::word( 'bulk_noindex' ) ),
		);
		$message = isset( $messages[ $error ] ) ? $messages[ $error ] : '';
		if ( 'read' === $error ) {
			$stored  = Store::get_temp( 'csv_error_' . get_current_user_id() );
			$message = is_string( $stored ) ? $stored : __( 'The file could not be read.', 'seosonar' );
		}
		if ( '' !== $message ) {
			echo '<div class="notice notice-error" data-nx-report="' . esc_attr( Settings_Page::report_json( false, __( 'The spreadsheet was not imported', 'seosonar' ), array( $message ) ) ) . '"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/**
	 * The export card.
	 */
	private static function render_export(): void {
		$separator = self::separator();
		Settings_Page::card_open( __( 'Export to a spreadsheet', 'seosonar' ), __( 'One line per item, with its SEO title, meta description, focus keyphrase and index rule. Open it in Excel, LibreOffice or Google Sheets, edit, save as CSV and import it below. Empty cells mean "the template of the content type".', 'seosonar' ), 'spreadsheet' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::EXPORT ); ?>" />
			<?php wp_nonce_field( self::EXPORT ); ?>
			<?php Settings_Page::field_open( __( 'Content Types', 'seosonar' ) ); ?>
			<?php foreach ( Spreadsheet::types() as $key => $label ) : ?>
				<label class="nx-inline"><input type="checkbox" name="types[]" value="<?php echo esc_attr( $key ); ?>" checked="checked" /> <?php echo esc_html( $label ); ?></label>
			<?php endforeach; ?>
			<?php Settings_Page::field_close( __( 'Drafts, scheduled and private items are included; only items you may edit go in the file.', 'seosonar' ) ); ?>
			<?php Settings_Page::field_open( __( 'Separator', 'seosonar' ), 'nx-csv-sep' ); ?>
			<select id="nx-csv-sep" name="separator">
				<option value=";" <?php selected( $separator, ';' ); ?>><?php esc_html_e( 'Semicolon (Excel in French, German, Spanish…)', 'seosonar' ); ?></option>
				<option value="," <?php selected( $separator, ',' ); ?>><?php esc_html_e( 'Comma (Excel in English, Google Sheets)', 'seosonar' ); ?></option>
				<option value="tab" <?php selected( $separator, 'tab' ); ?>><?php esc_html_e( 'Tab', 'seosonar' ); ?></option>
			</select>
			<?php Settings_Page::field_close( __( 'If your spreadsheet program shows everything in one column, download again with the other separator. Your choice is remembered. The import finds the separator by itself.', 'seosonar' ) ); ?>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Download the CSV file', 'seosonar' ); ?></button></p>
		</form>
		<?php
		Settings_Page::card_close();
	}

	/**
	 * The import card.
	 */
	private static function render_import(): void {
		Settings_Page::card_open( __( 'Import from a spreadsheet', 'seosonar' ), __( 'Send a CSV file with the columns "type" and "id", and the columns to change: seo_title, seo_description, keyphrase, index. A column left out changes nothing, and "name" and "address" are only there to read. Nothing is written before you have seen and confirmed the changes.', 'seosonar' ), 'spreadsheet' );
		?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::UPLOAD ); ?>" />
			<?php wp_nonce_field( self::UPLOAD ); ?>
			<?php Settings_Page::field_open( __( 'CSV File', 'seosonar' ), 'nx-csv-file' ); ?>
			<input type="file" id="nx-csv-file" name="csv" accept=".csv,text/csv" required="required" />
			<?php Settings_Page::field_close( __( '5 MB at most. In Excel: File, Save as, "CSV UTF-8".', 'seosonar' ) ); ?>
			<p><button type="submit" class="button"><?php esc_html_e( 'Check the file', 'seosonar' ); ?></button></p>
		</form>
		<?php
		Settings_Page::card_close();
	}

	/**
	 * The check screen of a file, then its progress and its result.
	 *
	 * @param string $token  Token of the plan.
	 * @param array  $plan   Plan.
	 * @param bool   $failed Whether the last request ended on an error, shown above.
	 */
	private static function render_plan( string $token, array $plan, bool $failed = false ): void {
		$total   = count( $plan['changes'] );
		$done    = (int) $plan['done'];
		$labels  = array(
			'seo_title'       => __( 'SEO title', 'seosonar' ),
			'seo_description' => __( 'Description', 'seosonar' ),
			'keyphrase'       => __( 'Keyphrase', 'seosonar' ),
			'index'           => __( 'Indexing', 'seosonar' ),
		);
		$running = $done > 0 && $done < $total;
		// The proof can be asked in the middle of a file too (1.3.5): the form then waits for the person instead of going on by itself.
		// It waits as well after an error: sending the same lot again at once would only repeat it.
		$asks = ! empty( $plan['proof'] ) && empty( $plan['proved'] );
		$auto = $running && ! $asks && ! $failed;
		Settings_Page::card_open( $done >= $total && $done > 0 ? __( 'Import done', 'seosonar' ) : __( 'Check before writing', 'seosonar' ), '', 'spreadsheet' );

		if ( $done >= $total && $done > 0 ) {
			/* translators: %s: number of items. */
			$wrote_text = sprintf( _n( '%s item was changed.', '%s items were changed.', (int) $plan['wrote'], 'seosonar' ), number_format_i18n( (int) $plan['wrote'] ) );
			// The card is the result of the import: it says it once, here, with no report beside it (1.0.18).
			echo '<p>' . esc_html( $wrote_text ) . '</p>';
			self::render_skipped( $plan );
			echo '<p><a class="button" href="' . esc_url( Settings_Page::url( self::SLUG ) ) . '">' . esc_html__( 'Back to the spreadsheet', 'seosonar' ) . '</a></p>';
			Settings_Page::card_close();
			return;
		}

		echo '<ul class="nx-list">';
		/* translators: %s: number of items. */
		echo '<li>' . esc_html( sprintf( _n( '%s item will change.', '%s items will change.', $total, 'seosonar' ), number_format_i18n( $total ) ) ) . '</li>';
		/* translators: %s: number of items. */
		echo '<li>' . esc_html( sprintf( _n( '%s item is already as in the file.', '%s items are already as in the file.', (int) $plan['unchanged'], 'seosonar' ), number_format_i18n( (int) $plan['unchanged'] ) ) ) . '</li>';
		if ( ! empty( $plan['errors'] ) ) {
			/* translators: %s: number of lines. */
			echo '<li>' . esc_html( sprintf( _n( '%s line is left out (see below).', '%s lines are left out (see below).', count( $plan['errors'] ), 'seosonar' ), number_format_i18n( count( $plan['errors'] ) ) ) ) . '</li>';
		}
		echo '</ul>';

		if ( $total > 0 ) {
			if ( $running ) {
				/* translators: 1: items written, 2: items in all. */
				echo '<p>' . esc_html( sprintf( __( 'Writing… %1$s of %2$s.', 'seosonar' ), number_format_i18n( $done ), number_format_i18n( $total ) ) ) . '</p>';
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="nx-csv-apply"<?php echo $auto ? ' data-nx-auto="1"' : ''; ?>>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::APPLY ); ?>" />
				<input type="hidden" name="csv" value="<?php echo esc_attr( $token ); ?>" />
				<?php wp_nonce_field( self::APPLY ); ?>
				<?php if ( $asks ) : ?>
					<?php $hidden = isset( $plan['hiding'] ) && is_array( $plan['hiding'] ) ? (int) array_sum( $plan['hiding'] ) : 0; ?>
					<div class="nx-csv-proof">
						<p><strong>
						<?php
						if ( $running ) {
							/* translators: %s: number of pages. */
							echo esc_html( sprintf( _n( 'The rest of this file keeps %s page out of search engines.', 'The rest of this file keeps %s pages out of search engines.', $hidden, 'seosonar' ), number_format_i18n( $hidden ) ) );
						} else {
							/* translators: %s: number of pages. */
							echo esc_html( sprintf( _n( 'This file keeps %s page out of search engines.', 'This file keeps %s pages out of search engines.', $hidden, 'seosonar' ), number_format_i18n( $hidden ) ) );
						}
						?>
						</strong> <?php esc_html_e( 'They will leave Google and the others. Confirm that this is what you want.', 'seosonar' ); ?></p>
						<p><?php Guard::field( 'bulk_noindex' ); ?></p>
					</div>
				<?php endif; ?>
				<p>
					<button type="submit" class="button button-primary"><?php echo esc_html( $running ? __( 'Continue', 'seosonar' ) : sprintf( /* translators: %s: number of items. */ _n( 'Write %s change', 'Write %s changes', $total, 'seosonar' ), number_format_i18n( $total ) ) ); ?></button>
					<?php if ( ! $running ) : ?>
						<a class="button-link" href="<?php echo esc_url( Settings_Page::url( self::SLUG ) ); ?>"><?php esc_html_e( 'Cancel', 'seosonar' ); ?></a>
					<?php endif; ?>
				</p>
			</form>
			<?php
			echo '<table class="widefat striped nx-table"><thead><tr><th>' . esc_html__( 'Item', 'seosonar' ) . '</th><th>' . esc_html__( 'Field', 'seosonar' ) . '</th><th>' . esc_html__( 'Now', 'seosonar' ) . '</th><th>' . esc_html__( 'After', 'seosonar' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $plan['changes'], 0, self::SHOWN ) as $change ) {
				foreach ( $change['diff'] as $column => $pair ) {
					echo '<tr><td>' . esc_html( $change['name'] ) . ' <span class="nx-muted">#' . esc_html( (string) $change['id'] ) . '</span></td><td>' . esc_html( isset( $labels[ $column ] ) ? $labels[ $column ] : $column ) . '</td><td>' . wp_kses( self::cell( (string) $pair[0] ), \SEOsonar\Kses::admin() ) . '</td><td>' . wp_kses( self::cell( (string) $pair[1] ), \SEOsonar\Kses::admin() ) . '</td></tr>';
				}
			}
			echo '</tbody></table>';
			if ( $total > self::SHOWN ) {
				/* translators: %s: number of items. */
				echo '<p class="nx-muted">' . esc_html( sprintf( __( 'The first 200 are shown, of %s.', 'seosonar' ), number_format_i18n( $total ) ) ) . '</p>';
			}
		} else {
			echo '<p>' . esc_html__( 'Nothing to change.', 'seosonar' ) . ' <a href="' . esc_url( Settings_Page::url( self::SLUG ) ) . '">' . esc_html__( 'Back to the spreadsheet', 'seosonar' ) . '</a></p>';
		}

		if ( ! empty( $plan['errors'] ) ) {
			echo '<h3>' . esc_html__( 'Lines left out', 'seosonar' ) . '</h3><table class="widefat striped nx-table"><thead><tr><th>' . esc_html__( 'Line', 'seosonar' ) . '</th><th>' . esc_html__( 'Why', 'seosonar' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $plan['errors'], 0, self::SHOWN ) as $error ) {
				echo '<tr><td>' . esc_html( (string) $error['line'] ) . '</td><td>' . esc_html( $error['message'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		Settings_Page::card_close();
	}

	/**
	 * The lines left out because their item changed after the file was
	 * checked (1.3.5): how many, which, and what to do.
	 *
	 * @param array $plan Plan.
	 */
	private static function render_skipped( array $plan ): void {
		$changed = isset( $plan['changed'] ) ? (int) $plan['changed'] : 0;
		if ( $changed < 1 ) {
			return;
		}
		/* translators: %s: number of lines. */
		$text = sprintf( _n( '%s line was left out: its item was changed by someone else after you checked the file.', '%s lines were left out: their items were changed by someone else after you checked the file.', $changed, 'seosonar' ), number_format_i18n( $changed ) );
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( $text ) . '</strong> ' . esc_html__( 'Nothing was written over what they saved. Send the file again to check these lines against what is stored now.', 'seosonar' ) . '</p></div>';
		$skipped = isset( $plan['skipped'] ) && is_array( $plan['skipped'] ) ? $plan['skipped'] : array();
		if ( array() !== $skipped ) {
			echo '<ul class="nx-list">';
			foreach ( $skipped as $item ) {
				if ( is_array( $item ) && isset( $item['id'], $item['name'] ) ) {
					echo '<li>' . esc_html( (string) $item['name'] ) . ' <span class="nx-muted">#' . esc_html( (string) (int) $item['id'] ) . '</span></li>';
				}
			}
			echo '</ul>';
		}
	}

	/**
	 * A value in the check table: empty shows as "template".
	 *
	 * @param string $value Value.
	 */
	private static function cell( string $value ): string {
		return '' === $value ? '<em class="nx-muted">' . esc_html__( '(template)', 'seosonar' ) . '</em>' : esc_html( $value );
	}
}
