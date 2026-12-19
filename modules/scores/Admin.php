<?php
/**
 * Scores: the card of the dashboard.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Scores;

use SEOsonar\Admin\Item_Panel;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * How the site stands, by content type, and the button that scores
 * every page with a progress bar.
 */
final class Admin {

	/**
	 * Loads the small script of the scan on the dashboard only.
	 *
	 * @param mixed $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( 'toplevel_page_' . Settings_Page::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_script( 'seosonar-scores', SEOSONAR_URL . 'modules/scores/scores.js', array(), SEOSONAR_VERSION, true );
	}

	/**
	 * Three counts with their coloured dots.
	 *
	 * @param int[]  $counts Not scored, problem, to improve, good.
	 * @param string $link   Address of the list of that content, empty when it has none.
	 */
	private static function counts( array $counts, string $link ): string {
		$names = array(
			1 => 'bad',
			2 => 'warn',
			3 => 'good',
		);
		$words = Lists::labels();
		$out   = '';
		foreach ( $names as $state => $name ) {
			$number = number_format_i18n( $counts[ $state ] );
			$inner  = '<span class="nx-score-bars is-' . esc_attr( $name ) . '">' . Item_Panel::bars( 16 ) . '</span>' . esc_html( $number ) . '<span class="screen-reader-text"> ' . esc_html( $words[ $state ] ) . '</span>';
			if ( '' !== $link && $counts[ $state ] > 0 ) {
				$inner = '<a href="' . esc_url( add_query_arg( Lists::STATE, $name, $link ) ) . '" title="' . esc_attr( $words[ $state ] ) . '">' . $inner . '</a>';
			} else {
				$inner = '<span title="' . esc_attr( $words[ $state ] ) . '">' . $inner . '</span>';
			}
			// A count of zero is shown in grey: nothing to look at there.
			$out .= '<span class="nx-score-count' . ( $counts[ $state ] > 0 ? '' : ' is-empty' ) . '">' . $inner . '</span>';
		}
		return $out;
	}

	/**
	 * Prints the card.
	 */
	public static function card(): void {
		Store::install();
		if ( ! Store::ready() ) {
			Settings_Page::card_open( __( 'Scores of your pages', 'seosonar' ), __( 'The table of scores could not be created.', 'seosonar' ) );
			Settings_Page::card_close();
			return;
		}

		$summary = Store::summary();
		$scored  = 0;
		$total   = 0;
		foreach ( $summary as $row ) {
			$total  += $row['total'];
			$scored += $row['total'] - $row['seo'][0];
		}
		$missing = Scanner::count( false );
		$state   = Scanner::state();

		Settings_Page::card_open( __( 'Scores of your pages', 'seosonar' ), __( 'The SEO and Readability score of each page, the same its edit screen shows. Counted on your published content.', 'seosonar' ), 'scores' );

		if ( $scored > 0 ) {
			echo '<div class="nx-table-wrap nx-scores-wrap"><table class="nx-table nx-scores"><thead><tr><th scope="col">' . esc_html__( 'Content', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'SEO', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Readability', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Not scored', 'seosonar' ) . '</th></tr></thead><tbody>';
			foreach ( $summary as $row ) {
				if ( $row['total'] < 1 ) {
					continue;
				}
				$link = 'post' === $row['object'] ? admin_url( 'post' === $row['name'] ? 'edit.php' : 'edit.php?post_type=' . rawurlencode( $row['name'] ) ) : '';
				$none = number_format_i18n( $row['seo'][0] );
				if ( '' !== $link && $row['seo'][0] > 0 ) {
					$none = '<a href="' . esc_url( add_query_arg( Lists::STATE, 'none', $link ) ) . '">' . esc_html( $none ) . '</a>';
				} else {
					$none = esc_html( $none );
				}
				echo '<tr><th scope="row">' . esc_html( $row['label'] ) . '</th><td>' . wp_kses( self::counts( $row['seo'], $link ), \SEOsonar\Kses::admin() ) . '</td><td>' . wp_kses( self::counts( $row['readability'], '' ), \SEOsonar\Kses::admin() ) . '</td><td>' . wp_kses( $none, \SEOsonar\Kses::admin() ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="nx-scores-intro">' . esc_html__( 'No page has a score yet. A scan opens each page the way its edit screen does and keeps its two scores, so you can count them here and sort your lists by them.', 'seosonar' ) . '</p>';
		}

		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => Scanner::ACTION,
			'nonce'  => wp_create_nonce( Scanner::ACTION ),
			'text'   => array(
				/* translators: 1: number of pages scored so far, 2: number of pages to score. */
				'progress' => __( '%1$s of %2$s pages scored', 'seosonar' ),
				'done'     => __( 'Done. Showing the results…', 'seosonar' ),
				'failed'   => __( 'The scan stopped. Click the button to take it up again.', 'seosonar' ),
			),
		);
		echo '<div class="nx-scores-actions" data-nx-scan="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		if ( $missing > 0 ) {
			/* translators: %s: number of pages. */
			$label = $scored > 0 ? sprintf( _n( 'Scan the %s page not scored yet', 'Scan the %s pages not scored yet', $missing, 'seosonar' ), number_format_i18n( $missing ) ) : __( 'Scan all pages', 'seosonar' );
			echo '<button type="button" class="button button-primary" data-nx-scan-mode="missing">' . esc_html( $label ) . '</button>';
		}
		if ( $scored > 0 ) {
			echo '<button type="button" class="button" data-nx-scan-mode="all">' . esc_html__( 'Scan everything again', 'seosonar' ) . '</button>';
		}
		echo '</div>';
		echo '<div class="nx-progress" data-nx-scan-progress hidden><div class="nx-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Scanning the pages', 'seosonar' ) . '"><span class="nx-progress-fill"></span></div><p class="nx-progress-text" aria-live="polite"></p></div>';

		$notes = array();
		if ( $state['finished_at'] > 0 ) {
			/* translators: %s: a length of time, such as "2 hours". */
			$notes[] = sprintf( __( 'Last scan finished %s ago.', 'seosonar' ), human_time_diff( $state['finished_at'], time() ) );
		}
		$notes[] = __( 'A page saved from its edit screen or with "Quick Edit" is scored again at once. A page changed another way (an import, a bulk edit) goes back to "not scored" until the next scan. After changing your title templates, scan everything again.', 'seosonar' );
		echo '<p class="description nx-scores-note">' . esc_html( implode( ' ', $notes ) ) . '</p>';

		Settings_Page::card_close();
	}
}
