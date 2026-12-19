<?php
/**
 * Import: the screen under Tools.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Import;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * The screen and its two actions: choose a source, then run.
 */
final class Admin {

	const SLUG   = 'seosonar-import';
	const ACTION = 'seosonar_import';
	const CSV    = 'seosonar_import_report';
	const SHOWN  = 100;

	/**
	 * Adds the screen, under "Tools".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Import', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => false,
				'order'    => 80,
				'group'    => 'tools',
			);
		}
		return $pages;
	}

	/**
	 * Loads the script of the progress bar on this screen only.
	 *
	 * @param mixed $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( is_string( $hook ) && '_page_' . self::SLUG === substr( $hook, -strlen( '_page_' . self::SLUG ) ) ) {
			wp_enqueue_script( 'seosonar-scan', SEOSONAR_URL . 'modules/scores/scores.js', array(), SEOSONAR_VERSION, true );
		}
	}

	/**
	 * Chooses a source, or gives it up.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		if ( '' === $source ) {
			Runner::cancel();
		} else {
			$replace = ! empty( $_POST['replace'] );
			if ( $replace && ! \SEOsonar\Admin\Guard::passed( 'import_replace', self::ACTION ) ) {
				wp_safe_redirect( Settings_Page::url( self::SLUG, array( 'nx_confirm' => '1' ) ) );
				exit;
			}
			Runner::prepare( $source, $replace );
		}
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/**
	 * Runs the import, one step per request.
	 */
	public static function ajax(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );
		$state = Runner::step( ! empty( $_POST['start'] ) );
		wp_send_json_success(
			array(
				'done'     => $state['done'],
				'total'    => max( $state['total'], $state['done'] ),
				'finished' => 'done' === $state['phase'] || '' === $state['source'],
			)
		);
	}

	/**
	 * Why a page or a term was left, in words.
	 *
	 * @param string $why nothing, kept or gone.
	 * @param string $group posts or terms.
	 */
	private static function why( string $why, string $group ): string {
		switch ( $why ) {
			case 'nothing':
				return 'terms' === $group
					? __( 'Nothing to bring over: the other plugin holds only its own scores for it, or empty fields.', 'seosonar' )
					: __( 'Nothing to bring over: the other plugin holds only empty fields for it.', 'seosonar' );
			case 'kept':
				return __( 'SEOsonar already holds its own values, and "Replace" was not ticked.', 'seosonar' );
			case 'gone':
				return 'terms' === $group
					? __( 'Deleted from the site since: the other plugin still keeps a line for it.', 'seosonar' )
					: __( 'No longer on the site.', 'seosonar' );
		}
		return $why;
	}

	/**
	 * The name of a template left as it was, for a reader: "Pages: SEO
	 * title", "Product categories: Meta description", "Separator".
	 *
	 * @param string $item As the report keeps it: "separator", or the kind of content and the field ("post:page title").
	 */
	private static function template_name( string $item ): string {
		if ( 'separator' === $item ) {
			return __( 'Separator', 'seosonar' );
		}
		list( $key, $field ) = array_pad( explode( ' ', $item, 2 ), 2, '' );
		list( $kind, $slug ) = array_pad( explode( ':', $key, 2 ), 2, '' );
		$name                = $key;
		if ( 'post' === $kind && post_type_exists( $slug ) ) {
			$name = (string) get_post_type_object( $slug )->labels->name;
		} elseif ( 'tax' === $kind && taxonomy_exists( $slug ) ) {
			$name = (string) get_taxonomy( $slug )->labels->name;
		}
		$part = 'title' === $field ? __( 'SEO title', 'seosonar' ) : ( 'description' === $field ? __( 'Meta description', 'seosonar' ) : $field );
		return '' !== $part ? $name . ': ' . $part : $name;
	}

	/**
	 * A cell of the CSV file: a text a spreadsheet will not run as a formula.
	 *
	 * @param mixed $value Value.
	 */
	public static function cell( $value ): string {
		$text = str_replace( array( "\r", "\n" ), ' ', (string) $value );
		if ( '' !== $text && in_array( $text[0], array( '=', '+', '-', '@', "\t" ), true ) ) {
			$text = "'" . $text;
		}
		return '"' . str_replace( '"', '""', $text ) . '"';
	}

	/**
	 * Downloads the list of what was left, as a CSV file.
	 */
	public static function download(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::CSV );
		$report = Runner::report();
		$lines  = array( implode( ',', array_map( array( __CLASS__, 'cell' ), array( __( 'Type of item', 'seosonar' ), __( 'Item', 'seosonar' ), __( 'Name or new address', 'seosonar' ), __( 'Code', 'seosonar' ), __( 'Reason', 'seosonar' ) ) ) ) );
		$kinds  = array(
			'post'     => __( 'Page or product', 'seosonar' ),
			'term'     => __( 'Category or tag', 'seosonar' ),
			'template' => __( 'Template or separator', 'seosonar' ),
			'redirect' => __( 'Redirection', 'seosonar' ),
		);
		foreach ( $report['rows'] as $row ) {
			$group   = 'post' === $row['type'] ? 'posts' : ( 'term' === $row['type'] ? 'terms' : ( 'template' === $row['type'] ? 'templates' : 'redirects' ) );
			$lines[] = implode(
				',',
				array_map(
					array( __CLASS__, 'cell' ),
					array( $kinds[ $row['type'] ], 'template' === $row['type'] ? self::template_name( $row['item'] ) : $row['item'], $row['name'], $row['code'] > 0 ? (string) $row['code'] : '', 'redirects' === $group ? $row['why'] : self::why( $row['why'], $group ) )
				)
			);
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="seosonar-import-left-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		// A byte-order mark, so a spreadsheet reads the accents right. Each cell is quoted and kept from running as a formula.
		\SEOsonar\Output::file( "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n" );
		exit;
	}

	/**
	 * What the last import left as it was, and why.
	 *
	 * @param string $source Source of the last import.
	 */
	private static function render_report( string $source ): void {
		$report = Runner::report();
		$total  = 0;
		foreach ( $report['why'] as $reasons ) {
			$total += array_sum( $reasons );
		}
		if ( 0 === $total || $report['source'] !== $source ) {
			return;
		}
		/* translators: %s: number of items. */
		Settings_Page::card_open( sprintf( __( 'Left as they were: %s', 'seosonar' ), number_format_i18n( $total ) ), __( 'What was not brought over, and why. Nothing here was changed, neither in SEOsonar nor in the other plugin.', 'seosonar' ), 'import' );
		$titles = array(
			'posts'     => __( 'Pages and products', 'seosonar' ),
			'terms'     => __( 'Categories and tags', 'seosonar' ),
			'templates' => __( 'Templates and separator', 'seosonar' ),
			'redirects' => __( 'Redirections', 'seosonar' ),
		);
		echo '<div class="nx-table-wrap"><table class="nx-table nx-import-why"><thead><tr><th scope="col">' . esc_html__( 'What', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Reason', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Number', 'seosonar' ) . '</th></tr></thead><tbody>';
		foreach ( $report['why'] as $group => $reasons ) {
			arsort( $reasons );
			foreach ( $reasons as $why => $count ) {
				if ( $count < 1 ) {
					continue;
				}
				echo '<tr><td>' . esc_html( $titles[ $group ] ) . '</td><td>' . esc_html( 'redirects' === $group ? (string) $why : self::why( (string) $why, $group ) ) . '</td><td class="nx-num">' . esc_html( number_format_i18n( $count ) ) . '</td></tr>';
			}
		}
		echo '</tbody></table></div>';

		// The templates and the separator left as they were, one by one, in the words of SEOsonar: ready to be copied by hand.
		$templates = array_values(
			array_filter(
				$report['rows'],
				static function ( $row ) {
					return 'template' === $row['type'];
				}
			)
		);
		if ( ! empty( $templates ) ) {
			/* translators: %s: number of templates. */
			echo '<details class="nx-import-fold nx-import-templates"><summary>' . esc_html( sprintf( __( 'Templates left as they were (%s): show the list', 'seosonar' ), number_format_i18n( count( $templates ) ) ) ) . '</summary>';
			echo '<div class="nx-table-wrap"><table class="nx-table nx-import-left"><thead><tr><th scope="col">' . esc_html__( 'Template', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'In the other plugin', 'seosonar' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $templates, 0, self::SHOWN ) as $row ) {
				echo '<tr><td>' . esc_html( self::template_name( $row['item'] ) ) . '</td><td><code>' . esc_html( $row['name'] ) . '</code></td></tr>';
			}
			echo '</tbody></table></div></details>';
		}

		// The redirections, one by one: each may need a look.
		$redirects = array_values(
			array_filter(
				$report['rows'],
				static function ( $row ) {
					return 'redirect' === $row['type'];
				}
			)
		);
		if ( ! empty( $redirects ) ) {
			// The rare reasons first: they are the ones worth a look.
			$often = array_count_values( array_column( $redirects, 'why' ) );
			$order = array_flip( array_keys( $redirects ) );
			uksort(
				$redirects,
				static function ( $a, $b ) use ( $redirects, $often, $order ) {
					return array( $often[ $redirects[ $a ]['why'] ], $order[ $a ] ) <=> array( $often[ $redirects[ $b ]['why'] ], $order[ $b ] );
				}
			);
			$redirects = array_values( $redirects );
			/* translators: %s: number of redirections. */
			echo '<details class="nx-import-fold"><summary>' . esc_html( sprintf( __( 'Redirections left out (%s): show the list', 'seosonar' ), number_format_i18n( count( $redirects ) ) ) ) . '</summary>';
			echo '<div class="nx-table-wrap"><table class="nx-table nx-import-left"><thead><tr><th scope="col">' . esc_html__( 'Old address', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'New address', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Code', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Reason', 'seosonar' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $redirects, 0, self::SHOWN ) as $row ) {
				echo '<tr><td><code>' . esc_html( $row['item'] ) . '</code></td><td>' . ( '' !== $row['name'] ? '<code>' . esc_html( $row['name'] ) . '</code>' : '<span class="nx-muted">—</span>' ) . '</td><td class="nx-num">' . esc_html( (string) $row['code'] ) . '</td><td>' . esc_html( $row['why'] ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			if ( count( $redirects ) > self::SHOWN ) {
				/* translators: 1: number shown, 2: number in all. */
				echo '<p class="nx-muted">' . esc_html( sprintf( __( 'The first %1$s of %2$s. The file below holds them all.', 'seosonar' ), number_format_i18n( self::SHOWN ), number_format_i18n( count( $redirects ) ) ) ) . '</p>';
			}
			echo '</details>';
		}
		$link = wp_nonce_url( add_query_arg( 'action', self::CSV, admin_url( 'admin-post.php' ) ), self::CSV );
		echo '<p class="nx-import-actions"><a class="button" href="' . esc_url( $link ) . '">' . esc_html__( 'Download the full list (CSV)', 'seosonar' ) . '</a></p>';
		if ( $report['more'] > 0 ) {
			/* translators: %s: number of items. */
			echo '<p class="nx-muted">' . esc_html( sprintf( _n( '%s more item was counted but not listed: the list stops at 5,000.', '%s more items were counted but not listed: the list stops at 5,000.', $report['more'], 'seosonar' ), number_format_i18n( $report['more'] ) ) ) . '</p>';
		}
		Settings_Page::card_close();
	}

	/**
	 * On the dashboard of SEOsonar: says when the SEO panel of WPBakery
	 * Page Builder holds texts SEOsonar does not have, with the way to
	 * bring them over. Nothing is printed when there are none.
	 */
	public static function wpbakery_note(): void {
		if ( ! current_user_can( 'manage_options' ) || ! \SEOsonar\Wpbakery_Seo::on() ) {
			return;
		}
		$waiting = Sources::wpbakery_waiting();
		if ( $waiting < 1 ) {
			return;
		}
		printf(
			'<div class="notice notice-warning inline nx-wpbakery-note"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of pages. */
					_n(
						'The SEO panel of WPBakery Page Builder holds texts for %s page that SEOsonar does not have. SEOsonar writes the tags of your pages, so these texts are not shown to search engines.',
						'The SEO panel of WPBakery Page Builder holds texts for %s pages that SEOsonar does not have. SEOsonar writes the tags of your pages, so these texts are not shown to search engines.',
						$waiting,
						'seosonar'
					),
					number_format_i18n( $waiting )
				)
			),
			esc_url( Settings_Page::url( self::SLUG ) ),
			esc_html__( 'Bring them into SEOsonar', 'seosonar' )
		);
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state = Runner::state();
		$names = Sources::all();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks whether to show one notice.
		if ( isset( $_GET['nx_confirm'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html(
				\SEOsonar\Admin\Guard::lock_on()
					? __( 'The replace import was not started: the password did not match.', 'seosonar' )
					: sprintf(
						/* translators: %s: a word to type, such as REPLACE. */
						__( 'The replace import was not started: type %s in the confirmation box.', 'seosonar' ),
						\SEOsonar\Admin\Guard::word( 'import_replace' )
					)
			) . '</p></div>';
		}

		// A source is chosen: its count, and the button that starts.
		if ( '' !== $state['source'] && in_array( $state['phase'], array( 'ready', 'posts', 'terms', 'templates', 'redirects' ), true ) ) {
			/* translators: %s: name of a plugin, such as "Yoast SEO". */
			Settings_Page::card_open( sprintf( __( 'Import from %s', 'seosonar' ), $names[ $state['source'] ] ), $state['replace'] ? __( 'What SEOsonar already holds for a page will be replaced by what the other plugin holds.', 'seosonar' ) : __( 'A page that already has a value in SEOsonar keeps it: only what is empty is filled.', 'seosonar' ), 'import' );
			$config = array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => self::ACTION,
				'nonce'  => wp_create_nonce( self::ACTION ),
				'text'   => array(
					/* translators: 1: number of items done so far, 2: number of items. */
					'progress' => __( '%1$s of %2$s', 'seosonar' ),
					'done'     => __( 'Done. Showing the results…', 'seosonar' ),
					'failed'   => __( 'The import stopped. Click the button to go on.', 'seosonar' ),
				),
			);
			/* translators: %s: number of items. */
			echo '<p class="nx-scores-intro">' . esc_html( sprintf( _n( '%s item to read. Nothing of the other plugin is changed or removed.', '%s items to read. Nothing of the other plugin is changed or removed.', (int) $state['total'], 'seosonar' ), number_format_i18n( $state['total'] ) ) ) . '</p>';
			echo '<div class="nx-scores-actions" data-nx-scan="' . esc_attr( (string) wp_json_encode( $config ) ) . '"><button type="button" class="button button-primary" data-nx-scan-mode="all">' . esc_html( 'ready' === $state['phase'] ? __( 'Start the import', 'seosonar' ) : __( 'Go on with the import', 'seosonar' ) ) . '</button></div>';
			echo '<div class="nx-progress" data-nx-scan-progress hidden><div class="nx-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Importing', 'seosonar' ) . '"><span class="nx-progress-fill"></span></div><p class="nx-progress-text" aria-live="polite"></p></div>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nx-import-cancel"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="source" value="" />';
			wp_nonce_field( self::ACTION );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Choose another plugin', 'seosonar' ) . '</button></form>';
			Settings_Page::card_close();
			return;
		}

		// The last import, said in figures.
		if ( '' !== $state['source'] && 'done' === $state['phase'] && $state['finished_at'] > 0 ) {
			$c = $state['counts'];
			// Just finished: the figures are also said in the report in the corner of the screen. Later the notice alone recalls them.
			$fresh = time() - (int) $state['finished_at'] < 90 ? Settings_Page::report_json(
				true,
				/* translators: %s: name of a plugin. */
				sprintf( __( 'Import from %s finished.', 'seosonar' ), $names[ $state['source'] ] ),
				array(
					/* translators: %s: a number. */
					sprintf( __( 'Pages and products: %s', 'seosonar' ), number_format_i18n( $c['posts'] ) ),
					/* translators: %s: a number. */
					sprintf( __( 'Categories and tags: %s', 'seosonar' ), number_format_i18n( $c['terms'] ) ),
					/* translators: %s: a number. */
					sprintf( __( 'Templates: %s', 'seosonar' ), number_format_i18n( $c['templates'] ) ),
					/* translators: %s: a number. */
					sprintf( __( 'Redirections: %s', 'seosonar' ), number_format_i18n( $c['redirects'] ) ),
					/* translators: %s: a number. */
					sprintf( __( 'Left as they were: %s', 'seosonar' ), number_format_i18n( $c['kept'] ) ),
				)
			) : '';
			// The attribute is printed only while the report is fresh: the script reads any notice that carries it.
			echo '' !== $fresh ? '<div class="notice notice-success inline" data-nx-report="' . esc_attr( $fresh ) . '">' : '<div class="notice notice-success inline">';
			echo '<p><strong>' . esc_html(
				/* translators: %s: name of a plugin. */
				sprintf( __( 'Import from %s finished.', 'seosonar' ), $names[ $state['source'] ] )
			) . '</strong> ' . esc_html(
				/* translators: 1: pages, 2: categories and tags, 3: templates, 4: redirections, 5: items left as they were. */
				sprintf( __( 'Pages and products: %1$s · Categories and tags: %2$s · Templates: %3$s · Redirections: %4$s · Left as they were: %5$s', 'seosonar' ), number_format_i18n( $c['posts'] ), number_format_i18n( $c['terms'] ), number_format_i18n( $c['templates'] ), number_format_i18n( $c['redirects'] ), number_format_i18n( $c['kept'] ) )
			) . '</p></div>';
			self::render_report( $state['source'] );
		}

		Settings_Page::card_open( __( 'Import from another SEO plugin', 'seosonar' ), __( 'Coming from another plugin? SEOsonar reads what it saved on this site: SEO titles, meta descriptions, focus keyphrases, canonical addresses, "noindex" choices, social titles and pictures, title templates and redirections. The other plugin and its data are never changed: you can deactivate it once you are happy with the result.', 'seosonar' ), 'import' );
		$any = false;
		echo '<div class="nx-table-wrap"><table class="nx-table nx-import"><thead><tr><th scope="col">' . esc_html__( 'Plugin', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Pages and products', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Categories and tags', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Templates', 'seosonar' ) . '</th><th scope="col" class="nx-num">' . esc_html__( 'Redirections', 'seosonar' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'seosonar' ) . '</span></th></tr></thead><tbody>';
		foreach ( $names as $source => $name ) {
			$counts = Sources::counts( $source );
			$found  = array_sum( $counts ) > 0;
			$any    = $any || $found;
			echo '<tr' . ( $found ? '' : ' class="is-off"' ) . '><td><strong>' . esc_html( $name ) . '</strong></td>';
			foreach ( array( 'posts', 'terms', 'templates', 'redirects' ) as $key ) {
				echo '<td class="nx-num">' . esc_html( $counts[ $key ] > 0 ? number_format_i18n( $counts[ $key ] ) : '—' ) . '</td>';
			}
			echo '<td class="nx-redirect-row-actions">';
			if ( $found ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nx-import-choose"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="source" value="' . esc_attr( $source ) . '" />';
				wp_nonce_field( self::ACTION, '_wpnonce', true, true );
				echo '<label class="nx-inline"><input type="checkbox" name="replace" value="1" data-nx-replace /> ' . esc_html__( 'Replace what SEOsonar already holds', 'seosonar' ) . '</label> ';
				echo '<button type="submit" class="button">' . esc_html__( 'Import', 'seosonar' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></button>';
				echo '<span class="nx-confirm-wrap" hidden>';
				\SEOsonar\Admin\Guard::field( 'import_replace' );
				echo '</span></form>';
			} else {
				echo '<span class="nx-muted">' . esc_html__( 'Nothing found', 'seosonar' ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( ! $any ) {
			echo '<p class="nx-import-none">' . esc_html__( 'No data of another SEO plugin was found on this site.', 'seosonar' ) . '</p>';
		} else {
			// What the import does about the name of the site in a title (0.75.0), said before the click.
			echo '<p class="description nx-after-table nx-import-note">' . esc_html__( 'Titles stay as search engines know them. SEOsonar adds the name of the site to titles by itself: a title the other plugin showed without it keeps going without it, by the tick "Leave the site name out of the title of this page", set for that page by the import.', 'seosonar' ) . '</p>';
		}
		Settings_Page::card_close();
	}
}
