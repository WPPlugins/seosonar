<?php
/**
 * The "Social" screen (1.0.14): what a page shows when it is shared, and the
 * profiles of the site elsewhere. Until then a card of the "Global SEO" screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Identity;
use SEOsonar\Social;

defined( 'ABSPATH' ) || exit;

/**
 * The settings of social sharing, on a screen of their own.
 */
final class Social_Page {

	const SLUG = 'seosonar-social';

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		$social = Social::settings();
		$image  = Social::image( (int) $social['image'] );

		Settings_Page::card_open( __( 'Social sharing', 'seosonar' ), __( 'What Facebook, LinkedIn, WhatsApp, X and others show when a page of the site is shared.', 'seosonar' ), 'social' );
		Settings_Page::switch_row( 'seosonar[social][enabled]', ! empty( $social['enabled'] ), __( 'Social Tags', 'seosonar' ), __( 'Off: no social tag is printed in your pages, whatever is chosen below.', 'seosonar' ), 'social' );
		Settings_Page::switch_row( 'seosonar[social][og]', ! empty( $social['og'] ), __( 'Open Graph', 'seosonar' ), __( 'Read by Facebook, LinkedIn, WhatsApp, Slack, Pinterest and most others: the title, the description, the image and the address of the page.', 'seosonar' ) );
		Settings_Page::switch_row( 'seosonar[social][x]', ! empty( $social['x'] ), __( 'X Card', 'seosonar' ), __( 'The card X (Twitter) shows under a post that links to one of your pages.', 'seosonar' ) );
		Settings_Page::switch_row( 'seosonar[social][slack]', ! empty( $social['slack'] ), __( 'Slack Details', 'seosonar' ), __( 'Two more lines under a link shared in Slack: for an article, the name of its author and how long it takes to read; for a product, its price and whether it is in stock.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Image and X account', 'seosonar' ), __( 'Each page can have its own title, description and image for sharing, in its SEO box. These are for the pages that have none.', 'seosonar' ), 'social' );
		Settings_Page::field_open( __( 'Default Image', 'seosonar' ) );
		?>
		<div class="nxp-media" data-nxp-media>
			<img class="nx-social-default" src="<?php echo esc_url( $image['url'] ); ?>" alt="" data-nxp-media-preview<?php echo '' === $image['url'] ? ' hidden' : ''; ?> />
			<input type="hidden" name="seosonar[social][image]" value="<?php echo esc_attr( (int) $social['image'] > 0 ? (string) (int) $social['image'] : '' ); ?>" data-nxp-media-id />
			<button type="button" class="button" data-nxp-media-choose data-title="<?php esc_attr_e( 'Choose the image to share', 'seosonar' ); ?>" data-button="<?php esc_attr_e( 'Use this image', 'seosonar' ); ?>"><?php esc_html_e( 'Choose an image', 'seosonar' ); ?></button>
			<button type="button" class="button-link nxp-media-remove" data-nxp-media-remove<?php echo (int) $social['image'] > 0 ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'seosonar' ); ?></button>
		</div>
		<?php
		Settings_Page::field_close( __( 'Shown when a shared page has no image of its own. Best at 1200 by 630 pixels.', 'seosonar' ) );
		Settings_Page::field_open( __( 'X Account', 'seosonar' ), 'nx-social-handle' );
		?>
		<input type="text" class="regular-text" id="nx-social-handle" name="seosonar[social][x_handle]" value="<?php echo esc_attr( (string) $social['x_handle'] ); ?>" placeholder="@" maxlength="80" />
		<?php
		Settings_Page::field_close( __( 'The X (Twitter) account of the site, credited on shared pages. Leave empty when there is none.', 'seosonar' ) );
		Settings_Page::field_open( __( 'X Card', 'seosonar' ), 'nx-social-card' );
		?>
		<select id="nx-social-card" name="seosonar[social][card]">
			<option value="summary_large_image" <?php selected( $social['card'], 'summary_large_image' ); ?>><?php esc_html_e( 'Large image', 'seosonar' ); ?></option>
			<option value="summary" <?php selected( $social['card'], 'summary' ); ?>><?php esc_html_e( 'Small image beside the text', 'seosonar' ); ?></option>
		</select>
		<?php
		Settings_Page::field_close();
		Settings_Page::card_close();

		// The profiles of the site elsewhere: the very list of "Site identity", shown here too, where one looks for it.
		$identity = Identity::settings();
		Settings_Page::card_open( __( 'Social profiles', 'seosonar' ), __( 'The pages of the site on the social networks. Search engines use them to tie the site to its profiles. The same list is on the "Site identity" screen.', 'seosonar' ), 'identity' );
		Settings_Page::field_open( __( 'Profiles elsewhere', 'seosonar' ), 'nx-social-profiles' );
		printf(
			'<textarea class="large-text code" rows="5" id="nx-social-profiles" name="seosonar[identity][profiles]" spellcheck="false" wrap="off" placeholder="%1$s">%2$s</textarea>',
			esc_attr( "https://www.linkedin.com/company/example\nhttps://www.facebook.com/example" ),
			esc_textarea( implode( "\n", array_map( 'strval', (array) $identity['profiles'] ) ) )
		);
		/* translators: %s: a number. */
		Settings_Page::field_close( sprintf( __( 'One address per line: LinkedIn, Facebook, X, YouTube, Instagram, a Wikipedia page. %s at most.', 'seosonar' ), number_format_i18n( Identity::MAX_PROFILES ) ) );
		if ( empty( $identity['enabled'] ) ) {
			echo '<p class="description">' . esc_html__( 'The profiles are told to search engines once "Site identity" is switched on.', 'seosonar' ) . '</p>';
		}
		Settings_Page::card_close();
	}
}
