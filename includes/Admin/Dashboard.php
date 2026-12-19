<?php
/**
 * Dashboard screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Builder;
use SEOsonar\Health;
use SEOsonar\Installer;
use SEOsonar\Resolver;
use SEOsonar\Rest;
use SEOsonar\Settings;
use SEOsonar\Sitemaps;
use SEOsonar\Social;
use SEOsonar\Uri_Resolver;
use SEOsonar\Visitor;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's home: where the site stands, what to fix, and a way to see
 * the tags of any page. Every figure is counted on the site's own content.
 */
final class Dashboard {

	const PREVIEW = 'seosonar_preview';

	/**
	 * Prints the dashboard.
	 *
	 * @param array $settings All settings.
	 */
	public static function render( array $settings ): void {
		$report = Health::report();
		// Texts typed in WPBakery's own SEO panel that SEOsonar does not have: said first, they are shown nowhere.
		if ( class_exists( '\SEOsonar\Modules\Import\Admin' ) ) {
			\SEOsonar\Modules\Import\Admin::wpbakery_note();
		}
		?>
		<div class="nx-tiles">
			<?php self::tiles( $settings ); ?>
		</div>
		<?php if ( \SEOsonar\Roles::admin() ) : ?>
			<p class="nx-setup-again">
				<a class="button button-secondary" href="<?php echo esc_url( Settings_Page::url( Setup_Page::SLUG ) ); ?>"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php echo esc_html( Setup_Page::state()['pending'] ? __( 'Set up SEOsonar', 'seosonar' ) : __( 'Run the setup again', 'seosonar' ) ); ?></a>
				<span class="nx-muted"><?php esc_html_e( 'Four questions: kind of site, who is behind it, sitemap and IndexNow, import.', 'seosonar' ); ?></span>
			</p>
		<?php endif; ?>

		<?php Tasks::render(); ?>

		<div class="nx-grid">
			<div class="nx-col">
				<?php
				// The health of the content first: the gauge is what the eye looks for. The cards with tables come under it.
				self::health( $report );

				/**
				 * Fires in the dashboard's first column, under the health
				 * card. A module prints its own card here.
				 */
				do_action( 'seosonar_dashboard_cards' );

				self::coverage( $report );
				?>
			</div>
			<div class="nx-col">
				<?php
				/**
				 * Fires at the top of the dashboard's second column (1.1.0):
				 * a module prints here a card of figures to see at a glance.
				 */
				do_action( 'seosonar_dashboard_side' );

				self::preview( $settings );
				?>
			</div>
		</div>
		<?php
		// The modules, on the whole width, as a grid of cards (1.1.0): one long column of twenty lines made the screen twice as long.
		self::modules();
	}

	/**
	 * Four status tiles.
	 *
	 * @param array $settings All settings.
	 */
	private static function tiles( array $settings ): void {
		$conflicts = Installer::detect_conflicts();
		$forced    = Settings::is_forced_noindex();

		$sitemaps = Sitemaps::active();
		$built    = Sitemaps::state();
		$listed   = 0;
		foreach ( $built['types'] as $type ) {
			$listed += is_array( $type ) && isset( $type['urls'] ) ? (int) $type['urls'] : 0;
		}
		if ( ! $sitemaps ) {
			$sitemap_note = empty( $conflicts ) ? __( 'Switched off', 'seosonar' ) : __( 'On hold: another SEO plugin is active', 'seosonar' );
		} elseif ( '' !== Sitemaps::last_error() ) {
			$sitemap_note = __( 'The last build met a problem', 'seosonar' );
		} elseif ( $built['built'] < 1 ) {
			$sitemap_note = __( 'Waiting for the first build', 'seosonar' );
		} else {
			/* translators: %s: number of addresses. */
			$sitemap_note = sprintf( _n( '%s address listed', '%s addresses listed', $listed, 'seosonar' ), number_format_i18n( $listed ) );
		}

		$tiles = array(
			array(
				'label' => __( 'Tags in the page head', 'seosonar' ),
				'value' => ! empty( $settings['render_enabled'] ) ? __( 'On', 'seosonar' ) : __( 'Off', 'seosonar' ),
				'state' => ! empty( $settings['render_enabled'] ) ? 'good' : 'idle',
				'note'  => ! empty( $settings['render_enabled'] ) ? __( 'Printed on every page', 'seosonar' ) : __( 'Nothing is printed in your pages', 'seosonar' ),
			),
			array(
				'label' => __( 'Search engines', 'seosonar' ),
				'value' => $forced ? __( 'Kept out', 'seosonar' ) : __( 'Allowed', 'seosonar' ),
				'state' => $forced ? 'warn' : 'good',
				/* translators: %s: environment type, e.g. staging. */
				'note'  => $forced ? sprintf( __( 'Environment: %s, or search engines discouraged in Settings → Reading', 'seosonar' ), wp_get_environment_type() ) : __( 'Each page follows its own rule', 'seosonar' ),
			),
			array(
				'label' => __( 'Sitemaps', 'seosonar' ),
				'value' => $sitemaps ? __( 'On', 'seosonar' ) : __( 'Off', 'seosonar' ),
				'state' => $sitemaps ? ( '' === Sitemaps::last_error() ? 'good' : 'bad' ) : 'idle',
				'note'  => $sitemap_note,
			),
			array(
				'label' => __( 'Other SEO plugins', 'seosonar' ),
				'value' => empty( $conflicts ) ? __( 'None', 'seosonar' ) : (string) count( $conflicts ),
				'state' => empty( $conflicts ) ? 'good' : 'bad',
				'note'  => empty( $conflicts ) ? __( 'No duplicate tags', 'seosonar' ) : implode( ', ', $conflicts ),
			),
		);

		foreach ( $tiles as $tile ) {
			printf(
				'<div class="nx-tile is-%1$s"><span class="nx-tile-label">%2$s</span><span class="nx-tile-value"><i class="nx-dot" aria-hidden="true"></i>%3$s</span><span class="nx-tile-note">%4$s</span></div>',
				esc_attr( $tile['state'] ),
				esc_html( $tile['label'] ),
				esc_html( $tile['value'] ),
				esc_html( $tile['note'] )
			);
		}
	}

	/**
	 * Health card: score and checks.
	 *
	 * @param array $report Health report.
	 */
	private static function health( array $report ): void {
		$score = $report['score'];

		Settings_Page::card_open( __( 'Content health', 'seosonar' ), __( 'Counted on your published content. The score is the average share of items that pass each check. A line marked "counts double" weighs twice in that average, and its part of the circle is twice as long.', 'seosonar' ), 'health' );

		if ( null === $score ) {
			echo '<p class="nx-empty">' . esc_html__( 'Nothing published yet to check.', 'seosonar' ) . '</p>';
		} else {
			$score = max( 0, min( 100, (int) $score ) );
			$state = Gauge::state( $score );
			// The drawing of each state, written here: a tick, an "i", a warning triangle.
			$icons  = array(
				'good' => array( '<circle cx="10" cy="10" r="8.5" fill="currentColor"/><path d="M6.2 10.3l2.6 2.6 5-5.4" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>', __( 'Good', 'seosonar' ) ),
				'warn' => array( '<circle cx="10" cy="10" r="8.5" fill="currentColor"/><path d="M10 9.2v4.8" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/><circle cx="10" cy="6.2" r="1.1" fill="#fff"/>', __( 'To improve', 'seosonar' ) ),
				'bad'  => array( '<path d="M10 2.6 18.2 16.8H1.8z" fill="currentColor" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M10 7.6v4" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/><circle cx="10" cy="14.4" r="1" fill="#fff"/>', __( 'Problem', 'seosonar' ) ),
			);
			?>
			<div class="nx-health is-<?php echo esc_attr( $state ); ?>">
				<?php
				// The lines are counted once, for the circle and for the list: a part of the circle always says what its line says.
				$parts = Gauge::parts( $report['checks'] );
				Gauge::render( $score, $parts );
				?>
				<ul class="nx-checks">
					<?php
					foreach ( $parts as $check ) :
						$passed = $check['passed'];
						$rate   = $check['rate'];
						$level  = $check['level'];
						?>
						<li class="nx-check is-<?php echo esc_attr( $level ); ?>">
							<div class="nx-check-row">
								<span class="nx-check-label"><?php echo esc_html( $check['label'] ); ?><svg class="nx-check-icon" viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><?php echo wp_kses( $icons[ $level ][0], \SEOsonar\Kses::admin() ); ?></svg><span class="screen-reader-text"><?php echo esc_html( $icons[ $level ][1] ); ?></span>
									<?php if ( $check['weight'] > 1 ) : ?>
										<span class="nx-check-weight">
											<?php
											/* translators: %s: a number from 3 to 5. */
											echo esc_html( 2 === $check['weight'] ? __( 'counts double', 'seosonar' ) : sprintf( __( 'counts %s times', 'seosonar' ), number_format_i18n( $check['weight'] ) ) );
											?>
										</span>
									<?php endif; ?>
								</span>
								<span class="nx-check-count"><?php echo esc_html( number_format_i18n( $passed ) . ' / ' . number_format_i18n( $check['total'] ) ); ?></span>
							</div>
							<div class="nx-bar" aria-hidden="true"><span style="width: <?php echo esc_attr( (string) $rate ); ?>%;"></span></div>
							<?php if ( $check['missing'] > 0 ) : ?>
								<p class="nx-check-note">
									<strong>
										<?php
										/* translators: %s: number of items. */
										echo esc_html( sprintf( _n( '%s missing.', '%s missing.', $check['missing'], 'seosonar' ), number_format_i18n( $check['missing'] ) ) );
										?>
									</strong>
									<?php echo esc_html( $check['hint'] ); ?>
								</p>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php
		}
		?>
		<p class="nx-foot">
			<?php
			/* translators: %s: a duration, e.g. "5 mins". */
			echo esc_html( sprintf( __( 'Counted %s ago.', 'seosonar' ), human_time_diff( (int) $report['generated'], time() ) ) );
			?>
			<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', Settings_Page::REFRESH, admin_url( 'admin-post.php' ) ), Settings_Page::REFRESH ) ); ?>"><?php esc_html_e( 'Recalculate', 'seosonar' ); ?></a>
		</p>
		<?php
		Settings_Page::card_close();
	}

	/**
	 * Coverage card: hand-written titles and descriptions by content type.
	 *
	 * @param array $report Health report.
	 */
	private static function coverage( array $report ): void {
		Settings_Page::card_open( __( 'Written by hand', 'seosonar' ), __( 'Published items whose title or description was typed in the SEO panel. The others use your templates.', 'seosonar' ), 'by-hand' );
		?>
		<div class="nx-table-wrap">
			<table class="nx-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Content type', 'seosonar' ); ?></th>
						<th scope="col" class="nx-num"><?php esc_html_e( 'Published', 'seosonar' ); ?></th>
						<th scope="col" class="nx-num"><?php esc_html_e( 'Own title', 'seosonar' ); ?></th>
						<th scope="col" class="nx-num"><?php esc_html_e( 'Own description', 'seosonar' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $report['coverage'] as $row ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $row['label'] ); ?></th>
							<td class="nx-num"><?php echo esc_html( number_format_i18n( $row['total'] ) ); ?></td>
							<td class="nx-num"><?php echo esc_html( number_format_i18n( $row['titles'] ) ); ?></td>
							<td class="nx-num"><?php echo esc_html( number_format_i18n( $row['descriptions'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		Settings_Page::card_close();
	}

	/**
	 * Preview card: the tags of any address, as a visitor gets them.
	 *
	 * @param array $settings All settings.
	 */
	private static function preview( array $settings ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified just below, before the value is used.
		$asked = isset( $_GET['seosonar_uri'] ) && is_string( $_GET['seosonar_uri'] ) ? Settings::clean_text( wp_strip_all_tags( wp_unslash( $_GET['seosonar_uri'] ) ), 500 ) : '';
		$nonce = isset( $_GET['seosonar_nonce'] ) ? sanitize_key( wp_unslash( $_GET['seosonar_nonce'] ) ) : '';
		// phpcs:enable

		Settings_Page::card_open( __( 'Preview a page', 'seosonar' ), __( 'Type the address of any page of your site to see the tags a visitor and a search engine receive.', 'seosonar' ), 'preview' );
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="nx-preview-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( Settings_Page::SLUG ); ?>" />
			<?php wp_nonce_field( self::PREVIEW, 'seosonar_nonce', false ); ?>
			<label class="screen-reader-text" for="nx-preview-uri"><?php esc_html_e( 'Page address', 'seosonar' ); ?></label>
			<input type="text" class="regular-text code" id="nx-preview-uri" name="seosonar_uri" value="<?php echo esc_attr( '' !== $asked ? $asked : '/' ); ?>" placeholder="/" maxlength="500" />
			<button type="submit" class="button"><?php esc_html_e( 'Preview', 'seosonar' ); ?></button>
		</form>
		<?php
		if ( '' === $asked ) {
			// Nothing asked yet: the home page, so the card is never empty.
			self::preview_result( '/', $settings );
		} elseif ( wp_verify_nonce( $nonce, self::PREVIEW ) ) {
			self::preview_result( $asked, $settings );
		}
		Settings_Page::card_close();
	}

	/**
	 * Prints the result of a preview.
	 *
	 * @param string $asked    Address typed.
	 * @param array  $settings All settings.
	 */
	private static function preview_result( string $asked, array $settings ): void {
		$uri = Rest::normalize_uri( $asked );
		if ( is_wp_error( $uri ) ) {
			echo '<p class="nx-empty">' . esc_html__( 'This is not an address of your site.', 'seosonar' ) . '</p>';
			return;
		}

		// Built as a visitor sees it, never with the rights of the admin looking.
		$data = Visitor::run(
			static function () use ( $uri ) {
				$resolved = Uri_Resolver::resolve( $uri );
				return array(
					'status'     => (int) $resolved['status'],
					'context'    => $resolved['context'],
					'containers' => Builder::build( $resolved['context'] ),
				);
			}
		);

		$containers  = $data['containers'];
		$description = '';
		$robots      = '';
		foreach ( $containers['meta'] as $tag ) {
			if ( isset( $tag['name'], $tag['content'] ) && 'description' === $tag['name'] ) {
				$description = (string) $tag['content'];
			}
			if ( isset( $tag['name'], $tag['content'] ) && 'robots' === $tag['name'] ) {
				$robots = (string) $tag['content'];
			}
		}
		$canonical = '';
		foreach ( $containers['links'] as $tag ) {
			if ( isset( $tag['rel'], $tag['href'] ) && 'canonical' === $tag['rel'] ) {
				$canonical = (string) $tag['href'];
			}
		}
		$types = array();
		foreach ( $containers['jsonld'] as $node ) {
			if ( is_array( $node ) && isset( $node['@type'] ) && is_string( $node['@type'] ) ) {
				$types[] = $node['@type'];
			}
		}

		$path    = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$shown   = '' !== $canonical ? $canonical : Resolver::public_url( home_url( $path ) );
		$found   = 200 === $data['status'];
		$indexed = 0 === strpos( $robots, 'index' );
		?>
		<div class="nx-snippet<?php echo $found ? '' : ' is-missing'; ?>">
			<span class="nx-snippet-url"><?php echo esc_html( $shown ); ?></span>
			<span class="nx-snippet-title"><?php echo esc_html( (string) $containers['title'] ); ?></span>
			<span class="nx-snippet-text"><?php echo '' !== $description ? esc_html( $description ) : esc_html__( 'No description: search engines will pick a passage of the page themselves.', 'seosonar' ); ?></span>
		</div>
		<dl class="nx-facts">
			<dt><?php esc_html_e( 'Found', 'seosonar' ); ?></dt>
			<dd><span class="nx-badge <?php echo $found ? 'nx-badge-good' : 'nx-badge-bad'; ?>"><?php echo esc_html( (string) $data['status'] ); ?></span> <code><?php echo esc_html( $data['context']->type_key ); ?></code></dd>
			<dt><?php esc_html_e( 'Search engines', 'seosonar' ); ?></dt>
			<dd><span class="nx-badge <?php echo $indexed ? 'nx-badge-good' : 'nx-badge-warn'; ?>"><?php echo esc_html( $robots ); ?></span></dd>
			<dt><?php esc_html_e( 'Canonical', 'seosonar' ); ?></dt>
			<dd><?php echo '' !== $canonical ? '<code>' . esc_html( $canonical ) . '</code>' : esc_html__( 'None', 'seosonar' ); ?></dd>
			<dt><?php esc_html_e( 'Structured data', 'seosonar' ); ?></dt>
			<dd><?php echo empty( $types ) ? esc_html__( 'None', 'seosonar' ) : esc_html( implode( ', ', $types ) ); ?></dd>
		</dl>
		<?php
	}

	/**
	 * Modules card: what is built in, what is on its way.
	 */
	private static function modules(): void {
		$modules = array(
			'core'     => array(
				'name'  => __( 'Core engine', 'seosonar' ),
				'text'  => __( 'Titles, descriptions, robots, canonical, structured data', 'seosonar' ),
				'state' => 'active',
			),
			'sitemaps' => array(
				'name'  => __( 'Sitemaps', 'seosonar' ),
				'text'  => __( 'One file per content type, with images and honest dates', 'seosonar' ),
				'state' => Sitemaps::active() ? 'active' : 'inactive',
			),
			'social'   => array(
				'name'  => __( 'Social previews', 'seosonar' ),
				'text'  => __( 'Open Graph and X cards', 'seosonar' ),
				'state' => ! empty( Social::settings()['enabled'] ) ? 'active' : 'inactive',
			),
			'identity' => array(
				'name'  => __( 'Site identity', 'seosonar' ),
				'text'  => __( 'Who is behind the site, told to search engines: name, logo, profiles', 'seosonar' ),
				'state' => ! empty( \SEOsonar\Identity::settings()['enabled'] ) ? 'active' : 'inactive',
			),
			'ai'       => array(
				'name'  => __( 'AI generator', 'seosonar' ),
				'text'  => __( 'Titles and descriptions written with Claude, OpenAI or Gemini', 'seosonar' ),
				'state' => 'planned',
			),
			'grid'     => array(
				'name'  => __( 'Bulk editor', 'seosonar' ),
				'text'  => __( 'Edit hundreds of items in one grid', 'seosonar' ),
				'state' => 'active',
				'link'  => Settings_Page::url( Bulk_Editor::SLUG ),
			),
			'console'  => array(
				'name'  => __( 'Search Console', 'seosonar' ),
				'text'  => __( 'Clicks, impressions and indexing status next to your content', 'seosonar' ),
				'state' => 'planned',
			),
		);

		/**
		 * Filters the modules listed on the dashboard. A module adds itself
		 * with: name, text, state (active, inactive or planned), "link" when
		 * it has a screen of its own in this admin, and "icon", the name of
		 * a Dashicon without its prefix ("shield"). A module the
		 * owner switches on and off also gives "toggle": its own ID, the one
		 * its settings are stored under. It then receives "enabled" through
		 * the seosonar_sanitize_modules filter.
		 *
		 * @param array $modules Module ID => module.
		 */
		$filtered = apply_filters( 'seosonar_dashboard_modules', $modules );
		$modules  = is_array( $filtered ) ? $filtered : $modules;

		$labels = array(
			'active'   => array( __( 'Active', 'seosonar' ), 'nx-badge-good' ),
			'inactive' => array( __( 'Inactive', 'seosonar' ), 'nx-badge-idle' ),
			'planned'  => array( __( 'Planned', 'seosonar' ), 'nx-badge-idle' ),
		);

		// Where each module is set, and the drawing in front of its name. A module may give "link" and "icon" itself.
		$screens = array(
			'core'        => array( '-global', '' ),
			'woocommerce' => array( '-woocommerce', '' ),
			'sitemaps'    => array( '-sitemaps', '' ),
			'social'      => array( '-social', 'nx-seosonar-social-enabled' ),
			'identity'    => array( '-identity', '' ),
			'ai'          => array( '-ai', '' ),
			'grid'        => array( '-bulk-editor', '' ),
			'console'     => array( '-gsc', '' ),
			'files'       => array( '-files', '' ),
			'headless'    => array( '-headless', '' ),
			'images'      => array( '-images', '' ),
			'indexnow'    => array( '-indexnow', '' ),
			'licence'     => array( '-licence', '' ),
			'links'       => array( '-links', '' ),
			'llms'        => array( '-llms', '' ),
			'pagespeed'   => array( '-pagespeed', '' ),
			'redirects'   => array( '-redirects', '' ),
			'schema'      => array( '-schema', '' ),
			'bots'        => array( '-bots', '' ),
		);
		$icons   = array(
			'core'        => 'admin-generic',
			'woocommerce' => 'cart',
			'sitemaps'    => 'networking',
			'social'      => 'share',
			'identity'    => 'id-alt',
			'ai'          => 'lightbulb',
			'grid'        => 'grid-view',
			'console'     => 'search',
			'files'       => 'media-text',
			'headless'    => 'cloud',
			'images'      => 'format-image',
			'indexnow'    => 'megaphone',
			'licence'     => 'admin-network',
			'links'       => 'editor-unlink',
			'llms'        => 'text-page',
			'pagespeed'   => 'performance',
			'redirects'   => 'randomize',
			'schema'      => 'editor-code',
			'bots'        => 'shield',
		);
		$pages   = Settings_Page::pages();
		$admin   = admin_url( 'admin.php?page=seosonar' );

		// Built first, to count what is on: the title of the section says it while the section is closed (1.1.0).
		$on_count = 0;
		$count    = 0;
		ob_start();
		echo '<ul class="nx-modules">';
		foreach ( $modules as $id => $module ) {
			if ( ! is_array( $module ) || empty( $module['name'] ) || ! is_string( $module['name'] ) ) {
				continue;
			}
			$state  = isset( $module['state'], $labels[ $module['state'] ] ) ? $module['state'] : 'planned';
			// Switching modules on or off stays with administrators (see Roles).
			$toggle = \SEOsonar\Roles::admin() && 'planned' !== $state && isset( $module['toggle'] ) && is_string( $module['toggle'] ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $module['toggle'] ) ? $module['toggle'] : '';

			// The screen of the module: the one it names, or the one known here; only a screen of this admin that the person may open.
			$link = '';
			if ( 'planned' !== $state ) {
				if ( isset( $module['link'] ) && is_string( $module['link'] ) && 0 === strpos( $module['link'], $admin ) ) {
					$link = $module['link'];
				} elseif ( is_string( $id ) && isset( $screens[ $id ] ) ) {
					$slug = Settings_Page::SLUG . $screens[ $id ][0];
					if ( isset( $pages[ $slug ] ) && Settings_Page::may_open( $slug ) ) {
						$link = Settings_Page::url( $slug ) . ( '' !== $screens[ $id ][1] ? '#' . $screens[ $id ][1] : '' );
					}
				}
			}
			$icon = isset( $module['icon'] ) && is_string( $module['icon'] ) && 1 === preg_match( '/^[a-z0-9\-]{2,40}$/', $module['icon'] ) ? $module['icon'] : ( is_string( $id ) && isset( $icons[ $id ] ) ? $icons[ $id ] : 'admin-plugins' );
			if ( 'planned' !== $state ) {
				++$count;
				$on_count += 'active' === $state ? 1 : 0;
			}

			printf(
				'<li class="is-%1$s%6$s"><span class="nx-module-icon dashicons dashicons-%7$s" aria-hidden="true"></span><span class="nx-module-name">%2$s</span><span class="nx-module-text">%3$s</span><span class="nx-badge %4$s">%5$s</span>',
				esc_attr( $state ),
				esc_html( $module['name'] ),
				esc_html( isset( $module['text'] ) && is_string( $module['text'] ) ? $module['text'] : '' ),
				esc_attr( $labels[ $state ][1] ),
				esc_html( $labels[ $state ][0] ),
				'' !== $toggle ? ' has-switch' : '',
				esc_attr( $icon )
			);

			// A switch for a module that goes on or off at once (asked by Kais, 23/11/2026, in place of the "Turn on"
			// button of 17/11); "Set up" for one that needs something first (a key, a name, a code): a switch that
			// opened another screen instead of switching would mislead. "Settings" for a module that is on.
			echo '<span class="nx-module-acts">';
			if ( '' !== $toggle ) {
				self::module_switch( $toggle, 'active' === $state, $module['name'] );
			}
			if ( '' !== $link && 'active' === $state ) {
				/* translators: %s: module name. */
				printf( '<a class="button nx-module-go" href="%1$s" aria-label="%2$s">%3$s</a>', esc_url( $link ), esc_attr( sprintf( __( 'Settings of %s', 'seosonar' ), $module['name'] ) ), esc_html__( 'Settings', 'seosonar' ) );
			} elseif ( '' !== $link && 'inactive' === $state && '' === $toggle ) {
				/* translators: %s: module name. */
				printf( '<a class="button button-primary nx-module-go" href="%1$s" aria-label="%2$s">%3$s</a>', esc_url( $link ), esc_attr( sprintf( __( 'Set up %s', 'seosonar' ), $module['name'] ) ), esc_html__( 'Set up', 'seosonar' ) );
			}
			echo '</span></li>';
		}
		echo '</ul>';
		$list = (string) ob_get_clean();

		// The section is a title to click (asked by Kais, 23/11/2026): closed, it says how many modules are on; the
		// script keeps it as the person left it. Without the script it opens and closes all the same.
		/* translators: 1: modules switched on, 2: modules in all. */
		$summary = sprintf( __( '%1$s of %2$s on', 'seosonar' ), number_format_i18n( $on_count ), number_format_i18n( $count ) );
		?>
		<section class="nx-card nx-modules-card" data-nx-modules>
			<details class="nx-fold" data-nx-fold="modules">
				<summary class="nx-fold-head">
					<h2><?php esc_html_e( 'Modules', 'seosonar' ); ?></h2>
					<span class="nx-badge nx-badge-idle nx-fold-count"><?php echo esc_html( $summary ); ?></span>
					<span class="nx-fold-arrow dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</summary>
				<div class="nx-fold-body">
					<?php $more = Help::link( 'modules' ); ?>
					<?php if ( '' !== $more ) : ?>
						<p class="nx-fold-more"><?php echo wp_kses( $more, \SEOsonar\Kses::admin() ); ?></p>
					<?php endif; ?>
					<?php echo wp_kses( $list, \SEOsonar\Kses::admin() ); ?>
				</div>
			</details>
		</section>
		<?php
	}

	/**
	 * The on/off button of a module.
	 *
	 * @param string $module Module ID.
	 * @param bool   $on     Whether the module is on now.
	 * @param string $name   Module name.
	 */
	private static function module_switch( string $module, bool $on, string $name ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nx-module-switch">
			<input type="hidden" name="action" value="<?php echo esc_attr( Settings_Page::TOGGLE ); ?>" />
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( Settings_Page::TOGGLE ) ); ?>" />
			<input type="hidden" name="seosonar_module" value="<?php echo esc_attr( $module ); ?>" />
			<input type="hidden" name="seosonar_enable" value="<?php echo $on ? '0' : '1'; ?>" />
			<?php // A switch: one click turns the module on or off. A button, so that it works without the script; with it, the page is not loaded again. ?>
			<button type="submit" class="nx-module-toggle<?php echo $on ? ' is-on' : ''; ?>" role="switch" aria-checked="<?php echo $on ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: module name. */ $on ? __( 'Turn off %s', 'seosonar' ) : __( 'Turn on %s', 'seosonar' ), $name ) ); ?>"><span class="nx-switch-track" aria-hidden="true"></span><span class="screen-reader-text"><?php echo esc_html( $on ? __( 'Turn off', 'seosonar' ) : __( 'Turn on', 'seosonar' ) ); ?></span></button>
		</form>
		<?php
	}
}
