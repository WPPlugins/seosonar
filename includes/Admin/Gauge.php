<?php
/**
 * The circle of the health score.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One drawing of the health score, for every place that shows it: the
 * SEOsonar dashboard and the box on the home screen of the WordPress
 * admin. Its style is in assets/gauge.css, which holds all it needs.
 */
final class Gauge {

	const STYLE = 'seosonar-gauge';

	/**
	 * How many circles this page has drawn: the colours of a part are
	 * found by a name, and a name must be one of a kind in a page.
	 *
	 * @var int
	 */
	private static $drawn = 0;

	/**
	 * Loads the style of the circle.
	 */
	public static function style(): void {
		wp_enqueue_style( self::STYLE, SEOSONAR_URL . 'assets/gauge.css', array(), SEOSONAR_VERSION );
	}

	/**
	 * The state a score stands for.
	 *
	 * @param int $score Score out of 100.
	 * @return string good, warn or bad.
	 */
	public static function state( int $score ): string {
		return $score >= 90 ? 'good' : ( $score >= 60 ? 'warn' : 'bad' );
	}

	/**
	 * The lines of the health card, counted once for the lines and for
	 * the circle: one per check that has something to count, with how
	 * many items pass, the share they make and the colour that share
	 * earns (green when nothing is missing, orange from 90 %, red under).
	 *
	 * @param mixed $checks The checks of Health::report(), or parts kept earlier.
	 * @return array<int,array{label:string,hint:string,passed:int,total:int,missing:int,rate:int,level:string,weight:int}>
	 */
	public static function parts( $checks ): array {
		$parts = array();
		foreach ( is_array( $checks ) ? array_slice( $checks, 0, 30 ) : array() as $check ) {
			if ( ! is_array( $check ) || ! isset( $check['total'] ) || ! is_numeric( $check['total'] ) || (int) $check['total'] < 1 ) {
				continue;
			}
			$total = (int) $check['total'];
			if ( isset( $check['passed'] ) && is_numeric( $check['passed'] ) ) {
				$passed = max( 0, min( $total, (int) $check['passed'] ) );
			} else {
				$passed = $total - max( 0, min( $total, isset( $check['missing'] ) && is_numeric( $check['missing'] ) ? (int) $check['missing'] : 0 ) );
			}
			$rate    = (int) floor( 100 * $passed / $total );
			$parts[] = array(
				'label'   => isset( $check['label'] ) && is_scalar( $check['label'] ) ? (string) $check['label'] : '',
				'hint'    => isset( $check['hint'] ) && is_scalar( $check['hint'] ) ? (string) $check['hint'] : '',
				'passed'  => $passed,
				'total'   => $total,
				'missing' => $total - $passed,
				'rate'    => $rate,
				'level'   => $passed === $total ? 'good' : ( $rate >= 90 ? 'warn' : 'bad' ),
				// How many times the line counts in the score: its part of the circle is that many times as long.
				'weight'  => \SEOsonar\Health::weight( $check ),
			);
		}
		return $parts;
	}

	/**
	 * Prints the circle, its name and the words of its state. Two rings,
	 * one inside the other. The outer one is cut in as many parts as the
	 * health card has lines, in the same order from the top: each part
	 * has the colour of its line and is filled as far as its count. The
	 * colour of a part runs from dark to light along what is filled, as
	 * the whole ring did before 0.66.0, and its ends are round; where the
	 * lines are so many that a part gets too short for round ends, they
	 * are cut straight. A line that counts double in the score has a part
	 * twice as long. The inner one draws the score, in the colour of its
	 * state.
	 *
	 * @param int   $score  Score out of 100.
	 * @param array $checks The lines: what parts() gave, or the checks of Health::report(). Without any, the outer ring draws the score too.
	 */
	public static function render( int $score, array $checks = array() ): void {
		$score = max( 0, min( 100, $score ) );
		$state = self::state( $score );
		$parts = self::parts( $checks );
		$words = array(
			'good' => __( 'In good shape', 'seosonar' ),
			'warn' => __( 'Needs attention', 'seosonar' ),
			'bad'  => __( 'High attention required', 'seosonar' ),
		);
		$two = static function ( float $length ): string {
			return number_format( $length, 2, '.', '' );
		};
		// The wide ring has a radius of 72, the fine one of 54. The score draws its share of a ring.
		$share = static function ( int $radius ) use ( $score, $two ): string {
			$around = 2 * M_PI * $radius;
			return $two( $around * $score / 100 ) . ' ' . $two( $around );
		};
		// The wide ring, cut in parts with a small space between two of them. A line that counts double in the score has a part
		// twice as long: the ring is shared out as the score is. $slot is the length of a part that counts once.
		$around = 2 * M_PI * 72;
		$slot   = empty( $parts ) ? $around : $around / array_sum( array_column( $parts, 'weight' ) );
		$space  = count( $parts ) > 1 ? min( 5.0, $slot * 0.18 ) : 0.0;
		// Round ends reach half the width of the ring (7) past each end of what is drawn: the drawing is made that much shorter.
		$round  = ! empty( $parts ) && $slot - $space >= 40;
		$cap    = $round ? 7.0 : 0.0;
		$circle = ++self::$drawn;
		// Where a length along the ring stands, in the square of 172 the circle is drawn in.
		$point = static function ( float $along ): array {
			return array( 86 + 72 * cos( $along / 72 ), 86 + 72 * sin( $along / 72 ) );
		};
		$draw  = array();
		$sofar = 0.0;
		foreach ( $parts as $index => $part ) {
			$length = $slot * $part['weight'] - $space;
			$begin  = $sofar + $space / 2;
			$sofar += $slot * $part['weight'];
			$filled = $part['passed'] > 0 ? min( $length, max( $round ? 14.0 : 2.0, $length * $part['passed'] / $part['total'] ) ) : 0.0;
			// The colour runs from the first point of what is filled to its last; past half a turn, straight across the circle.
			$from = $point( $begin );
			$to   = $filled / 72 <= M_PI ? $point( $begin + $filled ) : array( 172 - $from[0], 172 - $from[1] );
			// A single line has the whole ring: a ring has no ends, and neither has what fills it all.
			$whole  = 1 === count( $parts );
			$inside = static function ( float $long, bool $closed ) use ( $cap, $around, $two ): string {
				$long = $closed ? $around : max( 0.01, $long - 2 * $cap );
				return $two( $long ) . ' ' . $two( $around - $long );
			};
			$draw[ $index ] = array(
				'name'   => 'nx-part-' . $circle . '-' . $index,
				'start'  => '-' . $two( $begin + $cap ),
				'track'  => $inside( $length, $whole ),
				'filled' => $filled,
				'fill'   => $inside( $filled, $whole && $filled >= $length ),
				'line'   => array( $two( $from[0] ), $two( $from[1] ), $two( $to[0] ), $two( $to[1] ) ),
			);
		}
		?>
		<div class="nx-gauge">
			<div class="nx-score is-<?php echo esc_attr( $state ); ?>" style="--nx-score: <?php echo esc_attr( (string) $score ); ?>;" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: score out of 100. */ __( 'Score: %d out of 100', 'seosonar' ), $score ) ); ?>">
				<svg class="nx-score-ring" viewBox="0 0 172 172" aria-hidden="true" focusable="false">
					<defs>
						<linearGradient id="nx-score-grad" x1="1" y1="0" x2="0" y2="1"><stop offset="0" class="nx-score-from" /><stop offset="1" class="nx-score-to" /></linearGradient>
						<?php foreach ( $parts as $index => $part ) : ?>
							<?php if ( $draw[ $index ]['filled'] > 0 ) : ?>
								<linearGradient id="<?php echo esc_attr( $draw[ $index ]['name'] ); ?>" gradientUnits="userSpaceOnUse" x1="<?php echo esc_attr( $draw[ $index ]['line'][0] ); ?>" y1="<?php echo esc_attr( $draw[ $index ]['line'][1] ); ?>" x2="<?php echo esc_attr( $draw[ $index ]['line'][2] ); ?>" y2="<?php echo esc_attr( $draw[ $index ]['line'][3] ); ?>"><stop offset="0" class="nx-part-from is-<?php echo esc_attr( $part['level'] ); ?>" /><stop offset="1" class="nx-part-to is-<?php echo esc_attr( $part['level'] ); ?>" /></linearGradient>
							<?php endif; ?>
						<?php endforeach; ?>
					</defs>
					<?php if ( empty( $parts ) ) : ?>
						<circle class="nx-score-track" cx="86" cy="86" r="72" />
						<?php if ( $score > 0 ) : ?>
							<circle class="nx-score-arc" cx="86" cy="86" r="72" stroke="url(#nx-score-grad)" stroke-dasharray="<?php echo esc_attr( $share( 72 ) ); ?>" />
						<?php endif; ?>
					<?php endif; ?>
					<?php foreach ( $parts as $index => $part ) : ?>
						<g class="nx-score-part is-<?php echo esc_attr( $part['level'] ); ?><?php echo $round ? ' is-round' : ''; ?>">
							<title><?php echo esc_html( ( '' !== $part['label'] ? $part['label'] . ': ' : '' ) . number_format_i18n( $part['passed'] ) . ' / ' . number_format_i18n( $part['total'] ) ); ?></title>
							<circle class="nx-score-part-track" cx="86" cy="86" r="72" stroke-dasharray="<?php echo esc_attr( $draw[ $index ]['track'] ); ?>" stroke-dashoffset="<?php echo esc_attr( $draw[ $index ]['start'] ); ?>" />
							<?php if ( $draw[ $index ]['filled'] > 0 ) : ?>
								<circle class="nx-score-part-fill" cx="86" cy="86" r="72" stroke="url(#<?php echo esc_attr( $draw[ $index ]['name'] ); ?>)" stroke-dasharray="<?php echo esc_attr( $draw[ $index ]['fill'] ); ?>" stroke-dashoffset="<?php echo esc_attr( $draw[ $index ]['start'] ); ?>" />
							<?php endif; ?>
						</g>
					<?php endforeach; ?>
					<circle class="nx-score-track is-inner" cx="86" cy="86" r="54" />
					<?php if ( $score > 0 ) : ?>
						<circle class="nx-score-arc is-inner" cx="86" cy="86" r="54" stroke="url(#nx-score-grad)" stroke-dasharray="<?php echo esc_attr( $share( 54 ) ); ?>" />
					<?php endif; ?>
				</svg>
				<span class="nx-score-disc"><span class="nx-score-value"><?php echo esc_html( (string) $score ); ?></span><span class="nx-score-max">/100</span></span>
			</div>
			<p class="nx-gauge-name"><?php esc_html_e( 'Health Score', 'seosonar' ); ?></p>
			<p class="nx-gauge-state"><span class="nx-pill is-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $words[ $state ] ); ?></span></p>
		</div>
		<?php
	}
}
