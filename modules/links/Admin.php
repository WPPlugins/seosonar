<?php
/**
 * The "Broken links" screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Links;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Broken links: the figures, the scan, and the list of links
 * that lead nowhere, each with the page it was found on.
 */
final class Admin {

	const SLUG     = 'seosonar-links';
	const PER_PAGE = 50;

	/**
	 * Adds the screen, under "Tools".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Broken links', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				// The screen holds one setting: the weekly scan.
				'form'     => true,
				'order'    => 60,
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
		$modules['links'] = array(
			'name'  => __( 'Broken link checker', 'seosonar' ),
			'text'  => __( 'Links and images that lead nowhere, found without slowing the site', 'seosonar' ),
			'state' => Store::ready() ? 'active' : 'inactive',
		);
		return $modules;
	}

	/**
	 * Loads the script of the scan on this screen only. It is the one
	 * the dashboard uses for its own scan.
	 *
	 * @param mixed $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( ! is_string( $hook ) || '_page_' . self::SLUG !== substr( $hook, -strlen( '_page_' . self::SLUG ) ) ) {
			return;
		}
		wp_enqueue_script( 'seosonar-scan', SEOSONAR_URL . 'modules/scores/scores.js', array(), SEOSONAR_VERSION, true );
	}

	/**
	 * A row in the SEO box of a page: its broken links, as read when the
	 * page was last saved or scanned.
	 *
	 * @param mixed $checks  Checks so far.
	 * @param mixed $context The page.
	 * @return mixed
	 */
	public static function panel_check( $checks, $context = null ) {
		if ( ! is_array( $checks ) || ! $context instanceof Context ) {
			return $checks;
		}
		$object = $context->object;
		if ( $object instanceof \WP_Post ) {
			$found = Store::of_page( 'post', (int) $object->ID );
		} elseif ( $object instanceof \WP_Term ) {
			$found = Store::of_page( 'term', (int) $object->term_id );
		} else {
			return $checks;
		}
		// A page never read, or without a link: nothing to say.
		if ( null === $found ) {
			return $checks;
		}
		if ( $found[0] > 0 ) {
			$checks[] = array(
				'id'    => 'broken_links',
				'state' => 'bad',
				/* translators: %s: number of links. */
				'text'  => sprintf( _n( '%s link or image of this page led nowhere when it was last saved. See Tools, Broken links.', '%s links or images of this page led nowhere when it was last saved. See Tools, Broken links.', $found[0], 'seosonar' ), number_format_i18n( $found[0] ) ),
			);
		} else {
			$checks[] = array(
				'id'    => 'broken_links',
				'state' => 'good',
				'text'  => __( 'No link of this page to this site was broken when it was last saved.', 'seosonar' ),
			);
		}
		return $checks;
	}

	/**
	 * Where a broken link was found: the name of the page and the
	 * address of its edit screen.
	 *
	 * @param string $source_type post or term.
	 * @param int    $source_id   Object ID.
	 * @return array{0:string,1:string,2:string} Name, edit address, kind of content.
	 */
	private static function source( string $source_type, int $source_id ): array {
		if ( 'term' === $source_type ) {
			$term = get_term( $source_id );
			if ( ! $term instanceof \WP_Term ) {
				return array( '#' . $source_id, '', '' );
			}
			$taxonomy = get_taxonomy( $term->taxonomy );
			$edit     = current_user_can( 'edit_term', $term->term_id ) ? (string) get_edit_term_link( $term->term_id, $term->taxonomy ) : '';
			return array( (string) $term->name, $edit, $taxonomy ? (string) $taxonomy->labels->singular_name : '' );
		}
		$post = get_post( $source_id );
		if ( ! $post instanceof \WP_Post ) {
			return array( '#' . $source_id, '', '' );
		}
		$type  = get_post_type_object( $post->post_type );
		$edit  = current_user_can( 'edit_post', $post->ID ) ? (string) get_edit_post_link( $post->ID, 'raw' ) : '';
		$title = '' !== trim( (string) $post->post_title ) ? (string) $post->post_title : __( '(no title)', 'seosonar' );
		return array( $title, $edit, $type ? (string) $type->labels->singular_name : '' );
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			return;
		}
		Store::install();
		if ( ! Store::ready() ) {
			Settings_Page::card_open( __( 'Broken links', 'seosonar' ), __( 'The table of links could not be created.', 'seosonar' ) );
			Settings_Page::card_close();
			return;
		}

		$summary = Store::summary();
		$state   = Scanner::state();
		$scanned = $state['finished_at'] > 0 || $summary['links'] > 0;

		Settings_Page::card_open( __( 'Links of your site', 'seosonar' ), __( 'A link or an image that leads nowhere sends a visitor to an error page, and search engines count it against the page. The scan reads every published page and looks up where each link to this site leads.', 'seosonar' ), 'links' );

		if ( $scanned ) {
			$tiles = array(
				array( __( 'Pages with links', 'seosonar' ), $summary['pages'], '' ),
				array( __( 'Links to this site', 'seosonar' ), $summary['internal'], '' ),
				array( __( 'Broken', 'seosonar' ), $summary['broken'], $summary['broken'] > 0 ? 'is-bad' : 'is-good' ),
				array( __( 'Links to other sites', 'seosonar' ), $summary['external'], '' ),
			);
			echo '<div class="nx-links-figures">';
			foreach ( $tiles as $tile ) {
				printf(
					'<div class="nx-links-figure %3$s"><span class="nx-links-number">%2$s</span><span class="nx-links-label">%1$s</span></div>',
					esc_html( $tile[0] ),
					esc_html( number_format_i18n( (int) $tile[1] ) ),
					esc_attr( $tile[2] )
				);
			}
			echo '</div>';
		} else {
			echo '<p class="nx-scores-intro">' . esc_html__( 'No page has been read yet. Start a scan: it takes a few seconds for a small site, a few minutes for a large one, and you can leave it and take it up again.', 'seosonar' ) . '</p>';
		}

		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => Scanner::ACTION,
			'nonce'  => wp_create_nonce( Scanner::ACTION ),
			'text'   => array(
				/* translators: 1: number of steps done so far, 2: number of steps. */
				'progress' => __( '%1$s of %2$s read', 'seosonar' ),
				'done'     => __( 'Done. Showing the results…', 'seosonar' ),
				'failed'   => __( 'The scan stopped. Click the button to take it up again.', 'seosonar' ),
			),
		);
		echo '<div class="nx-scores-actions" data-nx-scan="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		echo '<button type="button" class="button button-primary" data-nx-scan-mode="all">' . esc_html( $scanned ? __( 'Scan again', 'seosonar' ) : __( 'Scan the site', 'seosonar' ) ) . '</button>';
		echo '</div>';
		echo '<div class="nx-progress" data-nx-scan-progress hidden><div class="nx-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Reading the links', 'seosonar' ) . '"><span class="nx-progress-fill"></span></div><p class="nx-progress-text" aria-live="polite"></p></div>';

		$notes = array();
		if ( $state['finished_at'] > 0 ) {
			/* translators: %s: a length of time, such as "2 hours". */
			$notes[] = sprintf( __( 'Last scan finished %s ago.', 'seosonar' ), human_time_diff( $state['finished_at'], time() ) );
		} elseif ( 'done' !== $state['phase'] ) {
			$notes[] = __( 'A scan was left unfinished: start it again.', 'seosonar' );
		}
		$notes[] = __( 'Links to other sites are counted, not checked: asking other sites for every link would slow yours down.', 'seosonar' );
		echo '<p class="description nx-scores-note">' . esc_html( implode( ' ', $notes ) ) . '</p>';
		Settings_Page::card_close();

		self::render_list( $summary, $scanned );

		$auto = Scanner::settings()['auto_scan'];
		$next = $auto ? wp_next_scheduled( Scanner::CRON_WEEKLY ) : false;
		Settings_Page::card_open( __( 'Kept up to date', 'seosonar' ), __( 'When a page is put in the trash, taken offline, deleted or given another address, the links that lead to it are looked up again at once. The weekly scan covers the rest: an import, a change made outside the edit screens.', 'seosonar' ), 'links' );
		Settings_Page::switch_row(
			'seosonar[modules][' . Scanner::ID . '][auto_scan]',
			$auto,
			__( 'Weekly Scan', 'seosonar' ),
			$next
				/* translators: %s: a length of time, such as "6 days". */
				? sprintf( __( 'Reads the whole site once a week, in the background, a few pages at a time. Next one in %s.', 'seosonar' ), human_time_diff( time(), (int) $next ) )
				: __( 'Reads the whole site once a week, in the background, a few pages at a time.', 'seosonar' )
		);
		Settings_Page::card_close();
	}

	/**
	 * What the server answered, in words. "Not found" is only said of an
	 * answer that says so: until 0.61.0 every answer got those words, and
	 * a site that asks for a password showed "401 Page not found".
	 *
	 * @param int  $code  The answer: an HTTP status.
	 * @param bool $image Whether the link is an image.
	 */
	private static function answer_words( int $code, bool $image ): string {
		if ( 404 === $code ) {
			return $image ? __( 'File not found', 'seosonar' ) : __( 'Page not found', 'seosonar' );
		}
		if ( 410 === $code ) {
			return $image ? __( 'File removed', 'seosonar' ) : __( 'Page removed', 'seosonar' );
		}
		if ( 401 === $code ) {
			return __( 'Password asked', 'seosonar' );
		}
		if ( 403 === $code ) {
			return __( 'Access refused', 'seosonar' );
		}
		return $code >= 500 ? __( 'Server error', 'seosonar' ) : __( 'Refused by the server', 'seosonar' );
	}

	/**
	 * The list of broken links.
	 *
	 * @param array $summary The figures of the screen.
	 * @param bool  $scanned Whether the site was read at least once.
	 */
	private static function render_list( array $summary, bool $scanned ): void {
		if ( ! $scanned ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page of the list to show, nothing is changed.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$pages = max( 1, (int) ceil( $summary['broken'] / self::PER_PAGE ) );
		$paged = min( $paged, $pages );
		$rows  = Store::broken( $paged, self::PER_PAGE );

		Settings_Page::card_open(
			__( 'Broken links', 'seosonar' ),
			$summary['broken'] > 0
				? __( 'Open the page, then correct the link or take it out. The list follows as soon as the page is saved.', 'seosonar' )
				: __( 'None: every link to this site leads to a page, and every image is there.', 'seosonar' )
		);
		if ( ! empty( $rows ) ) {
			echo '<div class="nx-table-wrap"><table class="nx-table nx-links"><thead><tr><th scope="col">' . esc_html__( 'Link', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Found on', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Answer', 'seosonar' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'seosonar' ) . '</span></th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				// Looked at again as the report is shown: a page that is no longer public, or is behind a password, shows nothing of itself here.
				if ( 'post' === $row['source_type'] ) {
					$from = get_post( $row['source_id'] );
					if ( ! $from instanceof \WP_Post || 'publish' !== $from->post_status || '' !== (string) $from->post_password ) {
						continue;
					}
				}
				list( $name, $edit, $kind ) = self::source( $row['source_type'], $row['source_id'] );
				$image                      = Store::IMAGE === $row['kind'];
				$words                      = '' !== $row['anchor'] ? $row['anchor'] : ( $image ? __( 'Image without alternative text', 'seosonar' ) : __( 'Link without text', 'seosonar' ) );
				$answer                     = (int) ( $row['http'] >= 400 ? $row['http'] : $row['status'] );
				$typed                      = Store::mistyped( (string) $row['url'] );
				if ( '' !== $typed ) {
					// Not an address at all: the list says what stands in the page, not the address a browser makes of it.
					/* translators: %s: what is written in the page in place of an address, e.g. href= */
					$where = '<span class="nx-links-url nx-links-typed">' . sprintf( esc_html__( 'Written in the page: %s', 'seosonar' ), '<code>' . esc_html( $typed ) . '</code>' ) . '</span>';
					$said  = '<span class="nx-badge nx-badge-bad">' . esc_html( $image ? __( 'Image badly written', 'seosonar' ) : __( 'Link badly written', 'seosonar' ) ) . '</span><span class="nx-links-note">' . esc_html( ! $image && Store::scripted( $typed ) ? __( 'This is a piece of script, not an address. Open the page and give the link a real address, or take the link out.', 'seosonar' ) : __( 'This is not an address. Open the page and put the real address in its place.', 'seosonar' ) ) . '</span>';
				} else {
					$where = '<code class="nx-links-url">' . esc_html( $row['url'] ) . '</code>';
					$said  = '<span class="nx-badge nx-badge-bad">' . esc_html( (string) $answer ) . '</span> ' . esc_html( self::answer_words( $answer, $image ) );
					if ( Store::ASKS_PASSWORD === (int) $row['http'] || Store::REFUSES === (int) $row['http'] ) {
						// The site is closed to visitors: the call taught nothing, the answer above is the one of WordPress.
						$said .= '<span class="nx-links-note">' . esc_html( Store::ASKS_PASSWORD === (int) $row['http'] ? __( 'Your site asks for a password, so this answer comes from WordPress.', 'seosonar' ) : __( 'Your site refused the call of SEOsonar, so this answer comes from WordPress.', 'seosonar' ) ) . '</span>';
					} elseif ( 404 !== $answer && 410 !== $answer ) {
						// The server did not say "not found": what makes the link a broken one is told beside its answer.
						$said .= '<span class="nx-links-note">' . esc_html( $image ? __( 'No file at this address in the folders of the site.', 'seosonar' ) : __( 'WordPress finds no page at this address.', 'seosonar' ) ) . '</span>';
					}
				}
				printf(
					'<tr><td class="nx-links-what"><span class="nx-badge nx-badge-idle">%1$s</span> <strong>%2$s</strong>%3$s</td><td>%4$s%5$s</td><td class="nx-links-said">%6$s</td><td class="nx-links-do">%7$s</td></tr>',
					esc_html( $image ? __( 'Image', 'seosonar' ) : __( 'Link', 'seosonar' ) ),
					esc_html( $words ),
					wp_kses( $where, \SEOsonar\Kses::admin() ),
					esc_html( $name ),
					'' !== $kind ? ' <span class="nx-links-kind">' . esc_html( $kind ) . '</span>' : '',
					wp_kses( $said, \SEOsonar\Kses::admin() ),
					( '' !== $edit ? '<a class="button button-small" href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit the page', 'seosonar' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></a>' : '' )
					// A broken link to a page (not to an image) can also be mended from the other end: the old address is sent somewhere.
					// Not a link badly written: there is no old address to send anywhere, only a link to correct.
					. ( ! $image && '' === $typed && class_exists( '\\SEOsonar\\Modules\\Redirects\\Admin' ) && '' !== \SEOsonar\Modules\Redirects\Rules::normalize( $row['url'] ) ? ' <a class="button button-small nx-links-redirect" href="' . esc_url( \SEOsonar\Modules\Redirects\Admin::add_url( \SEOsonar\Modules\Redirects\Rules::normalize( $row['url'] ) ) ) . '">' . esc_html__( 'Redirect', 'seosonar' ) . '<span class="screen-reader-text"> ' . esc_html( $row['url'] ) . '</span></a>' : '' )
				);
			}
			echo '</tbody></table></div>';

			if ( $pages > 1 ) {
				echo '<nav class="nx-links-pager" aria-label="' . esc_attr__( 'Pages of the list', 'seosonar' ) . '">';
				if ( $paged > 1 ) {
					echo '<a class="button" href="' . esc_url( Settings_Page::url( self::SLUG, array( 'paged' => $paged - 1 ) ) ) . '">' . esc_html__( 'Previous', 'seosonar' ) . '</a>';
				}
				/* translators: 1: page of the list, 2: number of pages. */
				echo '<span class="nx-links-page">' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'seosonar' ), number_format_i18n( $paged ), number_format_i18n( $pages ) ) ) . '</span>';
				if ( $paged < $pages ) {
					echo '<a class="button" href="' . esc_url( Settings_Page::url( self::SLUG, array( 'paged' => $paged + 1 ) ) ) . '">' . esc_html__( 'Next', 'seosonar' ) . '</a>';
				}
				echo '</nav>';
			}
		}
		Settings_Page::card_close();
	}
}
