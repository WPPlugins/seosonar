<?php
/**
 * The SEOsonar box on the home screen of the WordPress admin.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Health;
use SEOsonar\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * One box on the "Dashboard" of WordPress, for the people who may open the
 * SEOsonar screens: the health score of the content, drawn as on the
 * SEOsonar dashboard, how the published pages stand, the broken links and
 * the addresses visitors did not find, and a button to SEOsonar.
 *
 * The box comes first on the screen. Once a person has moved it, WordPress
 * keeps the place that person gave it.
 *
 * Its figures are the ones the plugin already keeps. They are counted at
 * most once every ten minutes, so the home screen stays fast.
 */
final class Home_Box {

	const ID       = 'seosonar_home';
	const TEMP     = 'seosonar_home_box_v2';
	const LIFETIME = 600;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Adds the box, for those who may open SEOsonar: first of its column,
	 * its title with the logo beside the name.
	 */
	public static function register(): void {
		if ( ! Roles::settings() ) {
			return;
		}
		// "high" is the place WordPress gives to what comes first; a person who then moves the box keeps their own order.
		wp_add_dashboard_widget( self::ID, 'SEOsonar', array( __CLASS__, 'render' ), null, null, 'normal', 'high' );

		// The title as it is printed: the logo, then the name. The plain name stays the one WordPress uses in "Screen Options"
		// and for the buttons that move the box. Should WordPress keep its boxes another way one day, the title stays plain.
		global $wp_meta_boxes;
		if ( isset( $wp_meta_boxes['dashboard']['normal']['high'][ self::ID ]['title'] ) && 'SEOsonar' === $wp_meta_boxes['dashboard']['normal']['high'][ self::ID ]['title'] ) {
			$wp_meta_boxes['dashboard']['normal']['high'][ self::ID ]['title'] = '<span class="nxh-title">' . Brand::logo( 22 ) . '<span>SEOsonar</span></span>'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the title of the plugin's own box, fixed markup.
		}
	}

	/**
	 * The style of the box, on the home screen only.
	 *
	 * @param string $hook Screen.
	 */
	public static function assets( $hook ): void {
		if ( 'index.php' !== $hook || ! Roles::settings() ) {
			return;
		}
		Gauge::style();
		wp_enqueue_style( 'seosonar-home-box', SEOSONAR_URL . 'assets/home-box.css', array( Gauge::STYLE ), SEOSONAR_VERSION );
	}

	/**
	 * Forgets the kept figures.
	 */
	public static function flush(): void {
		\SEOsonar\Store::delete_temp( self::TEMP );
	}

	/**
	 * The figures of the box.
	 *
	 * @param bool $fresh Count again now.
	 * @return array{score:int|null,pages:int[]|null,broken:int|null,scanned:bool,missing:int|null,generated:int} pages: not scored, problem, to improve, good; null where the module is off.
	 */
	public static function figures( bool $fresh = false ): array {
		$kept = $fresh ? false : \SEOsonar\Store::get_temp( self::TEMP );
		if ( is_array( $kept ) && isset( $kept['generated'] ) && array_key_exists( 'score', $kept ) && array_key_exists( 'pages', $kept ) && array_key_exists( 'broken', $kept ) && array_key_exists( 'missing', $kept ) && array_key_exists( 'parts', $kept ) ) {
			return self::clean( $kept );
		}

		$report = Health::report();
		$out    = array(
			'score'     => isset( $report['score'] ) && null !== $report['score'] ? (int) $report['score'] : null,
			// The lines of the health card: the circle draws one part for each.
			'parts'     => Gauge::parts( isset( $report['checks'] ) ? $report['checks'] : array() ),
			'pages'     => null,
			'broken'    => null,
			'scanned'   => false,
			'missing'   => null,
			'generated' => time(),
		);

		// How the published content stands, all kinds of content together.
		if ( class_exists( '\\SEOsonar\\Modules\\Scores\\Store' ) && \SEOsonar\Modules\Scores\Store::ready() ) {
			$pages = array( 0, 0, 0, 0 );
			foreach ( \SEOsonar\Modules\Scores\Store::summary() as $type ) {
				foreach ( $pages as $state => $count ) {
					$pages[ $state ] = $count + ( isset( $type['seo'][ $state ] ) ? (int) $type['seo'][ $state ] : 0 );
				}
			}
			$out['pages'] = $pages;
		}

		// The broken links found by the last scan.
		if ( class_exists( '\\SEOsonar\\Modules\\Links\\Store' ) && \SEOsonar\Modules\Links\Store::ready() ) {
			$links          = \SEOsonar\Modules\Links\Store::summary();
			$out['broken']  = (int) $links['broken'];
			$out['scanned'] = $links['pages'] > 0 || \SEOsonar\Modules\Links\Scanner::state()['finished_at'] > 0;
		}

		// The addresses visitors asked for and did not find.
		if ( class_exists( '\\SEOsonar\\Modules\\Redirects\\Rules' ) && \SEOsonar\Modules\Redirects\Rules::ready() ) {
			$out['missing'] = \SEOsonar\Modules\Redirects\Rules::missing_count();
		}

		\SEOsonar\Store::set_temp( self::TEMP, $out, self::LIFETIME );
		return $out;
	}

	/**
	 * Kept figures, brought back to their shape whatever was stored.
	 *
	 * @param array $kept Stored figures.
	 * @return array{score:int|null,pages:int[]|null,broken:int|null,scanned:bool,missing:int|null,generated:int}
	 */
	private static function clean( array $kept ): array {
		$pages = null;
		if ( is_array( $kept['pages'] ) ) {
			$pages = array( 0, 0, 0, 0 );
			foreach ( $pages as $state => $count ) {
				$pages[ $state ] = isset( $kept['pages'][ $state ] ) && is_numeric( $kept['pages'][ $state ] ) ? max( 0, (int) $kept['pages'][ $state ] ) : 0;
			}
		}
		return array(
			'score'     => is_numeric( $kept['score'] ) ? max( 0, min( 100, (int) $kept['score'] ) ) : null,
			'parts'     => Gauge::parts( $kept['parts'] ),
			'pages'     => $pages,
			'broken'    => is_numeric( $kept['broken'] ) ? max( 0, (int) $kept['broken'] ) : null,
			'scanned'   => ! empty( $kept['scanned'] ),
			'missing'   => is_numeric( $kept['missing'] ) ? max( 0, (int) $kept['missing'] ) : null,
			'generated' => is_numeric( $kept['generated'] ) ? (int) $kept['generated'] : 0,
		);
	}

	/**
	 * Prints the box.
	 */
	public static function render(): void {
		if ( ! Roles::settings() ) {
			return;
		}
		$figures = self::figures();
		$score   = $figures['score'];
		$home    = Settings_Page::url( Settings_Page::SLUG );

		echo '<div class="nxh">';

		// The health score of the content: the same circle as on the SEOsonar dashboard.
		echo '<div class="nxh-top">';
		if ( null === $score ) {
			echo '<p class="nxh-sub">' . esc_html__( 'Nothing published yet to check.', 'seosonar' ) . '</p>';
		} else {
			Gauge::render( (int) $score, $figures['parts'] );
		}
		echo '</div>';

		// The lines the circle is made of, in the order of its parts from the top: the box has no other place that names them.
		if ( null !== $score && ! empty( $figures['parts'] ) ) {
			$levels = array(
				'good' => __( 'Good', 'seosonar' ),
				'warn' => __( 'To improve', 'seosonar' ),
				'bad'  => __( 'Problem', 'seosonar' ),
			);
			echo '<ul class="nxh-lines">';
			foreach ( $figures['parts'] as $part ) {
				echo '<li class="nxh-line is-' . esc_attr( $part['level'] ) . '"><span class="nxh-dot" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $levels[ $part['level'] ] ) . ': </span><span class="nxh-line-name"><a href="' . esc_url( $home ) . '">' . esc_html( $part['label'] ) . '</a>';
				if ( 2 === $part['weight'] ) {
					echo ' <span class="nxh-line-weight">' . esc_html__( 'counts double', 'seosonar' ) . '</span>';
				} elseif ( $part['weight'] > 2 ) {
					/* translators: %s: a number from 3 to 5. */
					echo ' <span class="nxh-line-weight">' . esc_html( sprintf( __( 'counts %s times', 'seosonar' ), number_format_i18n( $part['weight'] ) ) ) . '</span>';
				}
				echo '</span><span class="nxh-line-count">' . esc_html( number_format_i18n( $part['passed'] ) . ' / ' . number_format_i18n( $part['total'] ) ) . '</span></li>';
			}
			echo '</ul>';
		}

		echo '<ul class="nxh-rows">';

		// The pages, by the state of their SEO score.
		if ( is_array( $figures['pages'] ) ) {
			$parts = array(
				array( 'good', __( 'Good', 'seosonar' ), $figures['pages'][3] ),
				array( 'warn', __( 'To improve', 'seosonar' ), $figures['pages'][2] ),
				array( 'bad', __( 'Problem', 'seosonar' ), $figures['pages'][1] ),
			);
			echo '<li><span class="nxh-label">' . esc_html__( 'SEO of your pages', 'seosonar' ) . '</span><span class="nxh-figs">';
			foreach ( $parts as $part ) {
				echo '<span class="nxh-fig is-' . esc_attr( $part[0] ) . '"><span class="nxh-dot" aria-hidden="true"></span>' . esc_html( $part[1] ) . ' <strong>' . esc_html( number_format_i18n( $part[2] ) ) . '</strong></span>';
			}
			if ( $figures['pages'][0] > 0 ) {
				echo '<span class="nxh-fig is-idle"><span class="nxh-dot" aria-hidden="true"></span>' . esc_html__( 'Not scored yet', 'seosonar' ) . ' <strong>' . esc_html( number_format_i18n( $figures['pages'][0] ) ) . '</strong></span>';
			}
			echo '</span></li>';
		}

		// The broken links.
		if ( null !== $figures['broken'] ) {
			$links = Settings_Page::url( \SEOsonar\Modules\Links\Admin::SLUG );
			echo '<li><span class="nxh-label">' . esc_html__( 'Broken links', 'seosonar' ) . '</span><span class="nxh-figs">';
			if ( ! $figures['scanned'] ) {
				echo '<a href="' . esc_url( $links ) . '">' . esc_html__( 'Not scanned yet', 'seosonar' ) . '</a>';
			} elseif ( $figures['broken'] > 0 ) {
				echo '<a class="nxh-count is-bad" href="' . esc_url( $links ) . '"><strong>' . esc_html( number_format_i18n( $figures['broken'] ) ) . '</strong></a>';
			} else {
				echo '<span class="nxh-count is-good"><strong>0</strong></span>';
			}
			echo '</span></li>';
		}

		// The addresses not found.
		if ( null !== $figures['missing'] ) {
			$redirects = Settings_Page::url( \SEOsonar\Modules\Redirects\Admin::SLUG );
			echo '<li><span class="nxh-label">' . esc_html__( 'Addresses not found (404)', 'seosonar' ) . '</span><span class="nxh-figs">';
			if ( $figures['missing'] > 0 ) {
				echo '<a class="nxh-count is-warn" href="' . esc_url( $redirects ) . '"><strong>' . esc_html( number_format_i18n( $figures['missing'] ) ) . '</strong></a>';
			} else {
				echo '<span class="nxh-count is-good"><strong>0</strong></span>';
			}
			echo '</span></li>';
		}

		echo '</ul>';

		echo '<p class="nxh-foot"><a class="button button-primary" href="' . esc_url( $home ) . '">' . esc_html__( 'Open SEOsonar', 'seosonar' ) . '</a>';
		if ( $figures['generated'] > 0 ) {
			/* translators: %s: a length of time, e.g. "5 minutes". */
			echo '<span class="nxh-when">' . esc_html( sprintf( __( 'Counted %s ago.', 'seosonar' ), human_time_diff( $figures['generated'], time() ) ) ) . '</span>';
		}
		echo '</p></div>';
	}
}
