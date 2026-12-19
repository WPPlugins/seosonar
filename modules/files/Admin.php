<?php
/**
 * Text files: the screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Files;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Rest;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One card per file: a switch, the text, and what is worth knowing about
 * it. Saving goes through the core form handler (capability and nonce
 * checked there), then through Setup::sanitize().
 */
final class Admin {

	/**
	 * Field name of one value of one file.
	 *
	 * @param string $name File name, a key of Setup::FILES.
	 * @param string $key  enabled or content.
	 */
	private static function field( string $name, string $key ): string {
		return 'seosonar[modules][' . Setup::ID . '][' . $name . '][' . $key . ']';
	}

	/**
	 * What each file is for, in plain words.
	 *
	 * @return array<string,array{about:string,off:string,hint:string,example:string}>
	 */
	private static function texts(): array {
		$missing = __( 'Off: this address answers "not found", as it does today.', 'seosonar' );
		return array(
			'robots'   => array(
				'about'   => __( 'Tells search engines which parts of the site they may visit. It does not remove a page from search results: "noindex" does that.', 'seosonar' ),
				'off'     => __( 'Off: WordPress serves its own short robots.txt, as it does today.', 'seosonar' ),
				'hint'    => __( 'One rule per line. The address of your sitemap is added at the end by itself. To start again from what the site sends on its own, empty the text and save.', 'seosonar' ),
				'example' => '',
			),
			'ads'      => array(
				'about'   => __( 'Lists the companies allowed to sell advertising space on this site. Only useful when the site shows ads.', 'seosonar' ),
				'off'     => $missing,
				'hint'    => __( 'One seller per line, copied from your advertising account.', 'seosonar' ),
				'example' => 'google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0',
			),
			'humans'   => array(
				'about'   => __( 'Credits: the people and the tools behind the site. Read by curious visitors, not by search engines.', 'seosonar' ),
				'off'     => $missing,
				'hint'    => __( 'Free text.', 'seosonar' ),
				'example' => "/* TEAM */\nOwner: \nContact: \n\n/* SITE */\nBuilt with: WordPress",
			),
			'security' => array(
				'about'   => __( 'Tells security researchers how to report a problem they found on the site. Answered at /.well-known/security.txt and at /security.txt.', 'seosonar' ),
				'off'     => $missing,
				'hint'    => __( 'A "Contact:" line and an "Expires:" line are required. Change the date at least once a year.', 'seosonar' ),
				'example' => "Contact: mailto:security@example.com\nExpires: " . gmdate( 'Y-m-d', time() + 360 * DAY_IN_SECONDS ) . "T00:00:00Z\nPreferred-Languages: en",
			),
		);
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		$files = Setup::all();
		$texts = self::texts();
		$front = Settings::public_origin();
		$base  = Setup::base();

		if ( '' !== $front ) {
			/* translators: 1: address of the front, 2: address where the files can be read. */
			self::notice( sprintf( __( 'The pages of this site are served by %1$s: that front has to serve these files itself. It can read them at %2$s.', 'seosonar' ), $front, rest_url( Rest::ROUTE_NAMESPACE . '/files' ) ) );
		} elseif ( '/' !== $base ) {
			/* translators: %s: folder of the site, such as /shop/. */
			self::notice( sprintf( __( 'This site lives in the folder %s. Search engines and ad networks only read these files at the root of the domain: there, they have to be placed by hand.', 'seosonar' ), $base ) );
		}

		echo '<p class="description nx-file-lead">' . esc_html__( 'After a change, a browser that has already opened a file can keep showing its old text for up to 5 minutes. The "View" button always shows the file as it is now.', 'seosonar' ) . '</p>';

		foreach ( Setup::FILES as $name => $addresses ) {
			$file   = $files[ $name ];
			$text   = $texts[ $name ];
			$label  = basename( $addresses[0] );
			$real   = Setup::real_files( $name );
			$served = Setup::served( $name ) && empty( $real );
			$id     = 'nx-file-' . $name;

			Settings_Page::card_open(
				$label,
				$text['about'],
				'file-' . $name,
				$served ? array(
					array(
						'label' => __( 'View', 'seosonar' ),
						// The mark makes the browser ask for the file again, not show the copy it kept.
						'url'   => add_query_arg( 'v', (string) time(), Setup::url( $name ) ),
					),
				) : array()
			);

			$notes = array();
			if ( ! empty( $real ) ) {
				/* translators: %s: name of a file. */
				$notes[] = sprintf( __( 'A real file named %s sits in the folder of the site. The server sends that one, and the text below is not used. Delete or rename that file to use this screen.', 'seosonar' ), implode( ', ', $real ) );
			}
			if ( 'robots' === $name && Settings::is_forced_noindex() ) {
				$notes[] = __( 'This site is kept out of search engines for now: it is not in production, or "Discourage search engines" is ticked in Settings → Reading. That applies whatever this file says.', 'seosonar' );
			}
			if ( 'robots' === $name ) {
				$missing = Setup::missing_rules( $file['content'] );
				if ( ! empty( $missing ) ) {
					$shown = implode( ' · ', array_slice( $missing, 0, 6 ) ) . ( count( $missing ) > 6 ? ' …' : '' );
					/* translators: 1: number of rules, 2: the rules. */
					$notes[] = sprintf( _n( 'Another plugin adds %1$s rule your text does not have. While this file is on, that rule is not sent. Add it to your text to keep it: %2$s', 'Other plugins add %1$s rules your text does not have. While this file is on, those rules are not sent. Add them to your text to keep them: %2$s', count( $missing ), 'seosonar' ), number_format_i18n( count( $missing ) ), $shown );
				}
			}
			$notes = array_merge( $notes, Setup::checks( $name, $file['content'] ) );
			if ( ! empty( $notes ) ) {
				if ( ! $file['enabled'] ) {
					echo '<p class="nx-file-off">' . esc_html__( 'This file is switched off: nothing below is sent. The remarks are about the text kept in the box.', 'seosonar' ) . '</p>';
				}
				echo '<ul class="nx-file-notes">';
				foreach ( $notes as $note ) {
					echo '<li>' . esc_html( $note ) . '</li>';
				}
				echo '</ul>';
			}

			/* translators: %s: name of a file, such as robots.txt. */
			Settings_Page::switch_row( self::field( $name, 'enabled' ), $file['enabled'], sprintf( __( 'Serve %s', 'seosonar' ), $label ), $text['off'] );

			// robots.txt starts from what the site serves today, the rules other plugins add included, so switching it on changes nothing by itself.
			$value = 'robots' === $name && '' === $file['content'] ? Setup::site_robots() : $file['content'];

			Settings_Page::field_open( __( 'Text', 'seosonar' ), $id );
			printf(
				'<textarea class="large-text code nx-file-text" id="%1$s" name="%2$s" rows="%3$d" spellcheck="false" wrap="off" maxlength="%4$d" placeholder="%5$s">%6$s</textarea>',
				esc_attr( $id ),
				esc_attr( self::field( $name, 'content' ) ),
				(int) min( 18, max( 6, substr_count( $value, "\n" ) + 3 ) ),
				(int) Setup::MAX,
				esc_attr( $text['example'] ),
				esc_textarea( $value )
			);
			Settings_Page::field_close( $text['hint'] );

			Settings_Page::card_close();
		}
	}

	/**
	 * A note above the cards.
	 *
	 * @param string $text Text of the note.
	 */
	private static function notice( string $text ): void {
		echo '<div class="notice notice-info inline nx-file-notice"><p>' . esc_html( $text ) . '</p></div>';
	}
}
