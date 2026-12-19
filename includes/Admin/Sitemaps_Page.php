<?php
/**
 * Sitemaps screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Installer;
use SEOsonar\Settings;
use SEOsonar\Sitemaps;

defined( 'ABSPATH' ) || exit;

/**
 * Where the owner sees what the sitemaps contain, chooses what goes in,
 * and rebuilds them.
 */
final class Sitemaps_Page {

	const SLUG    = 'seosonar-sitemaps';
	const REBUILD = 'seosonar_rebuild_sitemaps';
	const STEP    = 'seosonar_sitemap_step';
	const FINISH  = 'finish';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_' . self::REBUILD, array( __CLASS__, 'rebuild' ) );
		add_action( 'wp_ajax_' . self::STEP, array( __CLASS__, 'step' ) );
	}

	/**
	 * The steps of a rebuild run from the screen: one per content type,
	 * the other addresses, then the index.
	 *
	 * @return array<string,string> Step key => label.
	 */
	public static function steps(): array {
		$steps                    = Sitemaps::types();
		$steps[ Sitemaps::EXTRA ] = __( 'Other addresses', 'seosonar' );
		foreach ( Sitemaps::specials() as $special => $label ) {
			if ( Sitemaps::special_on( $special ) ) {
				$steps[ $special ] = $label;
			}
		}
		$steps[ self::FINISH ]    = __( 'Index', 'seosonar' );
		return $steps;
	}

	/**
	 * Runs one step of a rebuild and answers in JSON. The screen calls the
	 * steps one after the other and moves its progress bar; each call is a
	 * short request of its own, so a large catalogue does not have to fit
	 * in a single one.
	 */
	public static function step(): void {
		if ( ! \SEOsonar\Roles::tools() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::STEP, 'nonce' );

		$key   = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$steps = self::steps();
		if ( ! isset( $steps[ $key ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown step.', 'seosonar' ) ), 400 );
		}
		if ( ! Sitemaps::active() ) {
			wp_send_json_error( array( 'message' => __( 'Sitemaps are switched off.', 'seosonar' ) ), 409 );
		}

		$last  = self::FINISH === $key;
		$state = $last ? Sitemaps::rebuild( array(), true ) : Sitemaps::rebuild( array( $key ) );

		if ( ! empty( $state['locked'] ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'A rebuild is already running. Try again in a minute.', 'seosonar' ),
					'busy'    => true,
				),
				409
			);
		}
		if ( '' !== $state['error'] ) {
			wp_send_json_error( array( 'message' => $state['error'] ), 500 );
		}

		if ( $last ) {
			$urls  = 0;
			$files = 0;
			foreach ( $state['types'] as $type ) {
				$urls  += is_array( $type ) && isset( $type['urls'] ) ? (int) $type['urls'] : 0;
				$files += is_array( $type ) && isset( $type['files'] ) && is_array( $type['files'] ) ? count( $type['files'] ) : 0;
			}
			$problem = Sitemaps::last_error();
			wp_send_json_success(
				array(
					'done'    => true,
					'problem' => '' !== $problem,
					'built'   => __( 'Just now', 'seosonar' ),
					'message' => '' !== $problem
						? $problem
						/* translators: 1: number of addresses, 2: number of files. */
						: sprintf( __( 'Done: %1$s addresses in %2$s files.', 'seosonar' ), number_format_i18n( $urls ), number_format_i18n( $files ) ),
				)
			);
		}

		$built = isset( $state['types'][ $key ] ) && is_array( $state['types'][ $key ] ) ? $state['types'][ $key ] : array();
		if ( isset( Sitemaps::specials()[ $key ] ) ) {
			$badge = ! empty( $built['built'] ) && empty( $built['error'] ) && empty( $built['urls'] )
				? array(
					'state' => 'idle',
					'text'  => __( 'Nothing to list', 'seosonar' ),
				)
				: self::badge_parts( '', $built );
		} else {
			$badge = self::badge_parts( Sitemaps::EXTRA === $key ? '' : Sitemaps::type_excluded( $key ), $built );
		}
		wp_send_json_success(
			array(
				'key'   => $key,
				'urls'  => number_format_i18n( isset( $built['urls'] ) ? (int) $built['urls'] : 0 ),
				'files' => number_format_i18n( isset( $built['files'] ) && is_array( $built['files'] ) ? count( $built['files'] ) : 0 ),
				'badge' => $badge,
			)
		);
	}

	/**
	 * What the "Rebuild now" button needs to run the steps itself.
	 */
	private static function rebuild_config(): string {
		$steps = array();
		foreach ( self::steps() as $key => $label ) {
			$steps[] = array(
				'key'   => (string) $key,
				'label' => (string) $label,
			);
		}
		return (string) wp_json_encode(
			array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => self::STEP,
				'nonce'  => wp_create_nonce( self::STEP ),
				'steps'  => $steps,
				'text'   => array(
					/* translators: 1: content type, 2: step number, 3: number of steps. */
					'building' => __( 'Building %1$s… (%2$s of %3$s)', 'seosonar' ),
					'row'      => __( 'Building…', 'seosonar' ),
					'waiting'  => __( 'Another rebuild is running. Waiting for it to finish…', 'seosonar' ),
					'expired'  => __( 'Your session expired. Reload the page and try again.', 'seosonar' ),
					/* translators: 1: a kind of page (Posts, Products…), 2: number of addresses. */
					'listed'   => __( '%1$s: %2$s', 'seosonar' ),
					'done'     => __( 'Sitemaps rebuilt.', 'seosonar' ),
					'failed'   => __( 'The sitemaps were not rebuilt', 'seosonar' ),
					/* translators: %1$s: content type. */
					'stopped'  => __( 'The server did not answer while building %1$s. The files already written stay in place. Try again.', 'seosonar' ),
				),
			)
		);
	}

	/**
	 * Rebuilds everything now.
	 */
	public static function rebuild(): void {
		if ( ! \SEOsonar\Roles::tools() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::REBUILD );

		$state = Sitemaps::rebuild();
		wp_safe_redirect( Settings_Page::url( self::SLUG, array( 'rebuilt' => ! empty( $state['locked'] ) ? 'busy' : '1' ) ) );
		exit;
	}

	/**
	 * Prints the screen.
	 *
	 * @param array $settings All settings.
	 */
	public static function render( array $settings ): void {
		$sitemaps  = $settings['sitemaps'];
		$state     = Sitemaps::state();
		$conflicts = Installer::detect_conflicts();
		$name      = 'seosonar[sitemaps]';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only.
		$rebuilt = isset( $_GET['rebuilt'] ) ? sanitize_key( wp_unslash( $_GET['rebuilt'] ) ) : '';
		if ( 'busy' === $rebuilt ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'A rebuild is already running. Try again in a minute.', 'seosonar' ) . '</p></div>';
		} elseif ( '1' === $rebuilt && '' === Sitemaps::last_error() ) {
			// What was built, kind by kind, for the report in the corner of the screen.
			$built_lines = array();
			foreach ( Sitemaps::state()['types'] as $built_key => $built_type ) {
				if ( ! is_array( $built_type ) || empty( $built_type['included'] ) ) {
					continue;
				}
				$built_parts = explode( ':', (string) $built_key, 2 );
				$built_kind  = isset( $built_parts[1] ) ? ( 'tax' === $built_parts[0] ? get_taxonomy( $built_parts[1] ) : get_post_type_object( $built_parts[1] ) ) : null;
				/* translators: 1: a kind of page (Posts, Products…), 2: number of addresses. */
				$built_lines[] = sprintf( __( '%1$s: %2$s', 'seosonar' ), $built_kind && isset( $built_kind->labels->name ) ? (string) $built_kind->labels->name : (string) $built_key, number_format_i18n( isset( $built_type['urls'] ) ? (int) $built_type['urls'] : 0 ) );
			}
			echo '<div class="notice notice-success is-dismissible" data-nx-report="' . esc_attr( Settings_Page::report_json( true, __( 'Sitemaps rebuilt.', 'seosonar' ), $built_lines ) ) . '"><p>' . esc_html__( 'Sitemaps rebuilt.', 'seosonar' ) . '</p></div>';
		}

		$actions = array();
		if ( Sitemaps::active() && $state['built'] > 0 ) {
			$actions[] = array(
				'label' => __( 'View XML Sitemap', 'seosonar' ),
				'url'   => Sitemaps::index_url(),
			);
		}

		Settings_Page::card_open( __( 'XML Sitemaps', 'seosonar' ), __( 'Turn on XML sitemaps to help search engines index your site. An XML sitemap lists your important pages so search engines can find and crawl them faster.', 'seosonar' ), 'sitemaps', $actions );
		Settings_Page::switch_row( $name . '[enabled]', ! empty( $sitemaps['enabled'] ), __( 'Generate XML Sitemap', 'seosonar' ), __( 'One index, then one set of files per content type. Only the type that changed is rewritten, a few minutes after the change. Replaces the sitemaps WordPress makes on its own.', 'seosonar' ), '', array( __( 'Sitemap enabled', 'seosonar' ), __( 'Sitemap disabled', 'seosonar' ) ) );

		if ( ! empty( $conflicts ) ) {
			printf(
				'<p class="nx-empty">%s</p>',
				/* translators: %s: list of plugin names. */
				esc_html( sprintf( __( 'On hold while another SEO plugin is active (%s): one site must not publish two sets of sitemaps.', 'seosonar' ), implode( ', ', $conflicts ) ) )
			);
		} elseif ( ! empty( $sitemaps['enabled'] ) ) {
			?>
			<dl class="nx-facts">
				<dt><?php esc_html_e( 'Files', 'seosonar' ); ?></dt>
				<dd><code><?php echo esc_html( Sitemaps::dir() ); ?></code></dd>
				<dt><?php esc_html_e( 'Last build', 'seosonar' ); ?></dt>
				<dd>
					<?php
					if ( $state['built'] > 0 ) {
						/* translators: %s: a duration, e.g. "5 mins". */
						$built_text = sprintf( __( '%s ago', 'seosonar' ), human_time_diff( $state['built'], time() ) );
					} else {
						$built_text = __( 'Not built yet', 'seosonar' );
					}
					?>
					<span id="nx-sm-built"><?php echo esc_html( $built_text ); ?></span>
					&nbsp;<a class="button button-small" id="nx-sm-rebuild" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', self::REBUILD, admin_url( 'admin-post.php' ) ), self::REBUILD ) ); ?>" data-nx-rebuild="<?php echo esc_attr( self::rebuild_config() ); ?>"><?php esc_html_e( 'Rebuild now', 'seosonar' ); ?></a>
				</dd>
				<?php if ( Settings::is_forced_noindex() ) : ?>
					<dt><?php esc_html_e( 'robots.txt', 'seosonar' ); ?></dt>
					<dd><?php esc_html_e( 'Not announced: search engines are kept out of this site.', 'seosonar' ); ?></dd>
				<?php endif; ?>
			</dl>
			<div class="nx-progress" id="nx-sm-progress" hidden>
				<div class="nx-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="<?php esc_attr_e( 'Rebuilding the sitemaps', 'seosonar' ); ?>"><span class="nx-progress-fill"></span></div>
				<p class="nx-progress-text" aria-live="polite"></p>
			</div>
			<?php
		}
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Content types', 'seosonar' ), __( 'Switch off a type to leave it out. A type set to noindex in Content SEO is always left out, and so is any single item set to noindex.', 'seosonar' ), 'sitemap-types' );
		?>
		<div class="nx-table-wrap">
			<table class="nx-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Content type', 'seosonar' ); ?></th>
						<th scope="col"><?php esc_html_e( 'In the sitemap', 'seosonar' ); ?></th>
						<th scope="col" class="nx-num"><?php esc_html_e( 'Addresses', 'seosonar' ); ?></th>
						<th scope="col" class="nx-num"><?php esc_html_e( 'Files', 'seosonar' ); ?></th>
						<th scope="col"><?php esc_html_e( 'State', 'seosonar' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( Sitemaps::types() as $type_key => $label ) :
						$built    = isset( $state['types'][ $type_key ] ) && is_array( $state['types'][ $type_key ] ) ? $state['types'][ $type_key ] : array();
						$excluded = Sitemaps::type_excluded( $type_key );
						?>
						<tr data-nx-type="<?php echo esc_attr( $type_key ); ?>">
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<td>
								<label class="nx-switch">
									<input type="hidden" name="<?php echo esc_attr( $name . '[types][' . $type_key . ']' ); ?>" value="0" />
									<input type="checkbox" name="<?php echo esc_attr( $name . '[types][' . $type_key . ']' ); ?>" value="1" <?php checked( 'off' !== $excluded ); ?> />
									<span class="nx-switch-track" aria-hidden="true"></span>
									<span class="screen-reader-text"><?php echo esc_html( $label ); ?></span>
								</label>
							</td>
							<td class="nx-num nx-sm-urls"><?php echo esc_html( number_format_i18n( isset( $built['urls'] ) ? (int) $built['urls'] : 0 ) ); ?></td>
							<td class="nx-num nx-sm-files"><?php echo esc_html( number_format_i18n( isset( $built['files'] ) && is_array( $built['files'] ) ? count( $built['files'] ) : 0 ) ); ?></td>
							<td class="nx-sm-state"><?php self::badge( $excluded, $built ); ?></td>
						</tr>
					<?php endforeach; ?>
					<?php $extra = isset( $state['types'][ Sitemaps::EXTRA ] ) && is_array( $state['types'][ Sitemaps::EXTRA ] ) ? $state['types'][ Sitemaps::EXTRA ] : array(); ?>
					<tr data-nx-type="<?php echo esc_attr( Sitemaps::EXTRA ); ?>">
						<th scope="row"><?php esc_html_e( 'Other addresses', 'seosonar' ); ?></th>
						<td>&mdash;</td>
						<td class="nx-num nx-sm-urls"><?php echo esc_html( number_format_i18n( isset( $extra['urls'] ) ? (int) $extra['urls'] : 0 ) ); ?></td>
						<td class="nx-num nx-sm-files"><?php echo esc_html( number_format_i18n( isset( $extra['files'] ) && is_array( $extra['files'] ) ? count( $extra['files'] ) : 0 ) ); ?></td>
						<td class="nx-sm-state"><?php self::badge( '', $extra ); ?></td>
					</tr>
					<?php
					foreach ( Sitemaps::specials() as $special => $label ) :
						$built = isset( $state['types'][ $special ] ) && is_array( $state['types'][ $special ] ) ? $state['types'][ $special ] : array();
						$is_on = Sitemaps::special_on( $special );
						?>
						<tr data-nx-type="<?php echo esc_attr( $special ); ?>">
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<td>
								<label class="nx-switch">
									<input type="hidden" name="<?php echo esc_attr( $name . '[' . $special . ']' ); ?>" value="0" />
									<input type="checkbox" name="<?php echo esc_attr( $name . '[' . $special . ']' ); ?>" value="1" <?php checked( $is_on ); ?> />
									<span class="nx-switch-track" aria-hidden="true"></span>
									<span class="screen-reader-text"><?php echo esc_html( $label ); ?></span>
								</label>
							</td>
							<td class="nx-num nx-sm-urls"><?php echo esc_html( number_format_i18n( isset( $built['urls'] ) ? (int) $built['urls'] : 0 ) ); ?></td>
							<td class="nx-num nx-sm-files"><?php echo esc_html( number_format_i18n( isset( $built['files'] ) && is_array( $built['files'] ) ? count( $built['files'] ) : 0 ) ); ?></td>
							<td class="nx-sm-state"><?php self::special_badge( $is_on, $built ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Options', 'seosonar' ), '', 'sitemap-options' );
		Settings_Page::switch_row( $name . '[images]', ! empty( $sitemaps['images'] ), __( 'Include Images in Sitemap', 'seosonar' ), __( 'Lists the main image of each item with its page.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Addresses per File', 'seosonar' ), 'nx-sm-size' );
		?>
		<input type="number" class="small-text" id="nx-sm-size" name="<?php echo esc_attr( $name . '[page_size]' ); ?>" value="<?php echo esc_attr( (string) (int) $sitemaps['page_size'] ); ?>" min="100" max="5000" step="100" />
		<?php
		Settings_Page::field_close( __( 'A type with more items is split into several files.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Site-Wide Change Date', 'seosonar' ), 'nx-sm-date' );
		?>
		<input type="date" id="nx-sm-date" name="<?php echo esc_attr( $name . '[template_date]' ); ?>" value="<?php echo esc_attr( (string) $sitemaps['template_date'] ); ?>" max="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>" />
		<?php
		Settings_Page::field_close( __( 'Optional. When the design or the data of your pages changes for every item at once, set that day here: no page is then announced as older than it, so search engines visit them again. Dates are otherwise the real date of the last change, never "now".', 'seosonar' ) );

		Settings_Page::field_open( __( 'Extra Addresses', 'seosonar' ), 'nx-sm-urls' );
		?>
		<textarea class="large-text code" rows="4" id="nx-sm-urls" name="<?php echo esc_attr( $name . '[extra_urls]' ); ?>" placeholder="/promotions/"><?php echo esc_textarea( implode( "\n", (array) $sitemaps['extra_urls'] ) ); ?></textarea>
		<?php
		Settings_Page::field_close( __( 'One per line. Pages of your site that WordPress does not know, written exactly as visitors reach them.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Extra Sitemaps', 'seosonar' ), 'nx-sm-maps' );
		?>
		<textarea class="large-text code" rows="2" id="nx-sm-maps" name="<?php echo esc_attr( $name . '[extra_sitemaps]' ); ?>"><?php echo esc_textarea( implode( "\n", (array) $sitemaps['extra_sitemaps'] ) ); ?></textarea>
		<?php
		Settings_Page::field_close( __( 'One per line. Sitemaps made by another tool on this site, added to the index.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Videos', 'seosonar' ), __( 'The videos shown in your published pages (YouTube, Vimeo, and the video files of the site) are listed in a sitemap of their own, with the title and the description of their page and a thumbnail, and described to search engines on their page. A video without a thumbnail is left out. Switch "Videos" off in the table above to stop both.', 'seosonar' ), 'sitemap-videos' );
		Settings_Page::switch_row( $name . '[video_remote]', ! empty( $sitemaps['video_remote'] ), __( 'Ask Vimeo for the Thumbnail of Its Videos', 'seosonar' ), __( 'Once per video, in the background, when the sitemap is built: the address of the video is sent to Vimeo, which answers with its thumbnail. Off, the main image of the page is used. YouTube and the files of the site are never asked about.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'News', 'seosonar' ), __( 'For a site that publishes news and is read by Google News: the articles of the last two days, in a sitemap of their own, and named as news articles in their structured data. Of no use to another site. Switch "News" on in the table above to start.', 'seosonar' ), 'sitemap-news' );
		Settings_Page::field_open( __( 'Name of the Publication', 'seosonar' ), 'nx-sm-news-name' );
		?>
		<input type="text" class="regular-text" id="nx-sm-news-name" name="<?php echo esc_attr( $name . '[news_name]' ); ?>" value="<?php echo esc_attr( (string) $sitemaps['news_name'] ); ?>" maxlength="100" placeholder="<?php echo esc_attr( Settings::site_name() ); ?>" />
		<?php
		Settings_Page::field_close( __( 'As Google News knows it. Empty, the name of the site is used.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Content Types', 'seosonar' ) );
		echo '<input type="hidden" name="' . esc_attr( $name . '[news_types]' ) . '" value="" />';
		foreach ( Sitemaps::types() as $type_key => $label ) {
			if ( 0 !== strpos( $type_key, 'post:' ) ) {
				continue;
			}
			$type = substr( $type_key, 5 );
			echo '<label class="nx-pick"><input type="checkbox" name="' . esc_attr( $name . '[news_types][]' ) . '" value="' . esc_attr( $type ) . '"' . checked( in_array( $type, (array) $sitemaps['news_types'], true ), true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		}
		Settings_Page::field_close( __( 'The types whose new items are news.', 'seosonar' ) );

		$categories = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'number'     => 100,
				'orderby'    => 'name',
			)
		);
		if ( is_array( $categories ) && ! empty( $categories ) ) {
			Settings_Page::field_open( __( 'Categories', 'seosonar' ) );
			echo '<input type="hidden" name="' . esc_attr( $name . '[news_terms]' ) . '" value="" />';
			foreach ( $categories as $category ) {
				if ( $category instanceof \WP_Term ) {
					echo '<label class="nx-pick"><input type="checkbox" name="' . esc_attr( $name . '[news_terms][]' ) . '" value="' . esc_attr( (string) (int) $category->term_id ) . '"' . checked( in_array( (int) $category->term_id, array_map( 'intval', (array) $sitemaps['news_terms'] ), true ), true, false ) . ' /> ' . esc_html( $category->name ) . '</label> ';
				}
			}
			Settings_Page::field_close( __( 'Tick the categories that hold news. None ticked: every article is news.', 'seosonar' ) );
		}
		Settings_Page::card_close();
	}

	/**
	 * State of the videos or of the news as a badge.
	 *
	 * @param bool  $is_on Whether it is switched on.
	 * @param array $built What the last build did.
	 */
	private static function special_badge( bool $is_on, array $built ): void {
		if ( $is_on && ! empty( $built['built'] ) && empty( $built['error'] ) && empty( $built['urls'] ) ) {
			echo '<span class="nx-badge nx-badge-idle">' . esc_html__( 'Nothing to list', 'seosonar' ) . '</span>';
			return;
		}
		self::badge( $is_on ? '' : 'off', $built );
	}

	/**
	 * State of one type as a badge.
	 *
	 * @param string $excluded "", "off" or "noindex".
	 * @param array  $built    What the last build did for the type.
	 */
	private static function badge( string $excluded, array $built ): void {
		$badge = self::badge_parts( $excluded, $built );
		echo '<span class="nx-badge nx-badge-' . esc_attr( $badge['state'] ) . '">' . esc_html( $badge['text'] ) . '</span>';
	}

	/**
	 * State of one type: a colour and a few words.
	 *
	 * @param string $excluded "", "off" or "noindex".
	 * @param array  $built    What the last build did for the type.
	 * @return array{state:string,text:string}
	 */
	private static function badge_parts( string $excluded, array $built ): array {
		if ( 'off' === $excluded ) {
			return array(
				'state' => 'idle',
				'text'  => __( 'Left out', 'seosonar' ),
			);
		}
		if ( 'noindex' === $excluded ) {
			return array(
				'state' => 'idle',
				'text'  => __( 'Noindex', 'seosonar' ),
			);
		}
		if ( ! empty( $built['error'] ) ) {
			return array(
				'state' => 'bad',
				'text'  => (string) $built['error'],
			);
		}
		if ( empty( $built ) || empty( $built['built'] ) ) {
			return array(
				'state' => 'warn',
				'text'  => __( 'Waiting for a build', 'seosonar' ),
			);
		}
		return array(
			'state' => 'good',
			'text'  => __( 'Written', 'seosonar' ),
		);
	}
}
