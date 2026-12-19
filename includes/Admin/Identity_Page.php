<?php
/**
 * The "Site identity" screen.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Identity;
use SEOsonar\Settings;
use SEOsonar\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Who is behind the site: the fields, and what they write.
 */
final class Identity_Page {

	/**
	 * Name of a field of this screen.
	 *
	 * @param string $key Setting.
	 */
	private static function name( string $key ): string {
		return 'seosonar[identity][' . $key . ']';
	}

	/**
	 * The kinds of organisation, in words.
	 *
	 * @return array<string,string>
	 */
	private static function org_types(): array {
		return array(
			'Organization'            => __( 'Organisation (any kind)', 'seosonar' ),
			'Corporation'             => __( 'Company', 'seosonar' ),
			'OnlineStore'             => __( 'Online shop', 'seosonar' ),
			'NGO'                     => __( 'Association or NGO', 'seosonar' ),
			'EducationalOrganization' => __( 'School or training body', 'seosonar' ),
			'NewsMediaOrganization'   => __( 'News media', 'seosonar' ),
		);
	}

	/**
	 * The kinds of place customers come to, in words.
	 *
	 * @return array<string,string>
	 */
	public static function local_types(): array {
		return array(
			'LocalBusiness'               => __( 'Local business (any kind)', 'seosonar' ),
			'Store'                       => __( 'Shop', 'seosonar' ),
			'HardwareStore'               => __( 'Hardware or DIY shop', 'seosonar' ),
			'ElectronicsStore'            => __( 'Electronics shop', 'seosonar' ),
			'ClothingStore'               => __( 'Clothing shop', 'seosonar' ),
			'FurnitureStore'              => __( 'Furniture shop', 'seosonar' ),
			'GroceryStore'                => __( 'Grocery shop', 'seosonar' ),
			'HomeAndConstructionBusiness' => __( 'Building or home trade', 'seosonar' ),
			'Electrician'                 => __( 'Electrician', 'seosonar' ),
			'Plumber'                     => __( 'Plumber', 'seosonar' ),
			'AutoRepair'                  => __( 'Car repair', 'seosonar' ),
			'Restaurant'                  => __( 'Restaurant', 'seosonar' ),
			'CafeOrCoffeeShop'            => __( 'Café', 'seosonar' ),
			'Bakery'                      => __( 'Bakery', 'seosonar' ),
			'BarOrPub'                    => __( 'Bar or pub', 'seosonar' ),
			'LodgingBusiness'             => __( 'Hotel or lodging', 'seosonar' ),
			'BeautySalon'                 => __( 'Beauty salon', 'seosonar' ),
			'HairSalon'                   => __( 'Hairdresser', 'seosonar' ),
			'MedicalBusiness'             => __( 'Medical practice', 'seosonar' ),
			'Dentist'                     => __( 'Dentist', 'seosonar' ),
			'LegalService'                => __( 'Lawyer or legal service', 'seosonar' ),
			'AccountingService'           => __( 'Accountant', 'seosonar' ),
			'RealEstateAgent'             => __( 'Estate agent', 'seosonar' ),
			'TravelAgency'                => __( 'Travel agency', 'seosonar' ),
			'ProfessionalService'         => __( 'Professional service', 'seosonar' ),
			'SportsActivityLocation'      => __( 'Sports venue or gym', 'seosonar' ),
			'EntertainmentBusiness'       => __( 'Leisure or entertainment', 'seosonar' ),
		);
	}

	/**
	 * The days of the week, in words, Monday first.
	 *
	 * @return string[]
	 */
	private static function days(): array {
		return array( __( 'Monday', 'seosonar' ), __( 'Tuesday', 'seosonar' ), __( 'Wednesday', 'seosonar' ), __( 'Thursday', 'seosonar' ), __( 'Friday', 'seosonar' ), __( 'Saturday', 'seosonar' ), __( 'Sunday', 'seosonar' ) );
	}

	/**
	 * A one-line text field.
	 *
	 * @param string $key    Setting.
	 * @param string $label  Label.
	 * @param string $value  Current value.
	 * @param string $help   Help under the field.
	 * @param array  $extras Attributes: type, placeholder, maxlength, class, autocomplete.
	 */
	private static function text( string $key, string $label, string $value, string $help = '', array $extras = array() ): void {
		$id = 'nx-identity-' . str_replace( '_', '-', $key );
		Settings_Page::field_open( $label, $id );
		printf(
			'<input type="%1$s" class="%2$s" id="%3$s" name="%4$s" value="%5$s" placeholder="%6$s" maxlength="%7$d" autocomplete="%8$s" />',
			esc_attr( isset( $extras['type'] ) ? $extras['type'] : 'text' ),
			esc_attr( isset( $extras['class'] ) ? $extras['class'] : 'regular-text' ),
			esc_attr( $id ),
			esc_attr( self::name( $key ) ),
			esc_attr( $value ),
			esc_attr( isset( $extras['placeholder'] ) ? $extras['placeholder'] : '' ),
			(int) ( isset( $extras['maxlength'] ) ? $extras['maxlength'] : 150 ),
			esc_attr( isset( $extras['autocomplete'] ) ? $extras['autocomplete'] : 'off' )
		);
		Settings_Page::field_close( $help );
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		$settings = Identity::settings();
		$site     = Settings::site_name();
		$image    = Social::image( (int) $settings['logo'] );

		Settings_Page::card_open( __( 'Who is behind this site', 'seosonar' ), __( 'Search engines use this to show the right name and logo for your site, and to tie it to your profiles elsewhere. It is written as schema.org data on the home page only: visitors see no change.', 'seosonar' ), 'identity' );
		Settings_Page::switch_row( self::name( 'enabled' ), ! empty( $settings['enabled'] ), __( 'Site identity', 'seosonar' ), __( 'Off: nothing about the owner of the site is written. Fields left empty are always left out.', 'seosonar' ) );

		Settings_Page::field_open( __( 'The site belongs to', 'seosonar' ), 'nx-identity-type' );
		echo '<select id="nx-identity-type" name="' . esc_attr( self::name( 'type' ) ) . '">';
		echo '<option value="organization"' . selected( $settings['type'], 'organization', false ) . '>' . esc_html__( 'An organisation', 'seosonar' ) . '</option>';
		echo '<option value="person"' . selected( $settings['type'], 'person', false ) . '>' . esc_html__( 'A person', 'seosonar' ) . '</option>';
		echo '</select>';
		Settings_Page::field_close( __( 'A person: a personal site, a freelance, an author. An organisation: everything else.', 'seosonar' ) );

		/* translators: %s: name of the site. */
		self::text( 'name', __( 'Name', 'seosonar' ), (string) $settings['name'], sprintf( __( 'The name people know. Empty: the name of the site, "%s".', 'seosonar' ), $site ), array( 'placeholder' => $site ) );
		self::text( 'alternate_name', __( 'Other name', 'seosonar' ), (string) $settings['alternate_name'], __( 'A short form or an acronym people also use. Optional.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Description', 'seosonar' ), 'nx-identity-description' );
		printf( '<textarea class="large-text" rows="3" id="nx-identity-description" name="%1$s" maxlength="600">%2$s</textarea>', esc_attr( self::name( 'description' ) ), esc_textarea( (string) $settings['description'] ) );
		Settings_Page::field_close( __( 'One or two sentences on what the organisation or the person does. Optional.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Logo or photo', 'seosonar' ) );
		?>
		<div class="nxp-media" data-nxp-media>
			<img class="nx-social-default" src="<?php echo esc_url( $image['url'] ); ?>" alt="" data-nxp-media-preview<?php echo '' === $image['url'] ? ' hidden' : ''; ?> />
			<input type="hidden" name="<?php echo esc_attr( self::name( 'logo' ) ); ?>" value="<?php echo esc_attr( (int) $settings['logo'] > 0 ? (string) (int) $settings['logo'] : '' ); ?>" data-nxp-media-id />
			<button type="button" class="button" data-nxp-media-choose data-title="<?php esc_attr_e( 'Choose the logo or the photo', 'seosonar' ); ?>" data-button="<?php esc_attr_e( 'Use this image', 'seosonar' ); ?>"><?php esc_html_e( 'Choose an image', 'seosonar' ); ?></button>
			<button type="button" class="button-link nxp-media-remove" data-nxp-media-remove<?php echo (int) $settings['logo'] > 0 ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'seosonar' ); ?></button>
		</div>
		<?php
		Settings_Page::field_close( __( 'The logo of the organisation, or a photo of the person. A square image of 112 pixels or more, on a plain background.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Profiles elsewhere', 'seosonar' ), 'nx-identity-profiles' );
		printf(
			'<textarea class="large-text code" rows="5" id="nx-identity-profiles" name="%1$s" spellcheck="false" wrap="off" placeholder="%2$s">%3$s</textarea>',
			esc_attr( self::name( 'profiles' ) ),
			esc_attr( "https://www.linkedin.com/company/example\nhttps://www.facebook.com/example" ),
			esc_textarea( implode( "\n", array_map( 'strval', (array) $settings['profiles'] ) ) )
		);
		/* translators: %s: a number. */
		Settings_Page::field_close( sprintf( __( 'One address per line: LinkedIn, Facebook, X, YouTube, Instagram, a Wikipedia page. %s at most.', 'seosonar' ), number_format_i18n( Identity::MAX_PROFILES ) ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'Organisation details', 'seosonar' ), __( 'Used only when the site belongs to an organisation. All optional: fill in what you are happy to make public.', 'seosonar' ), 'identity-details' );
		Settings_Page::field_open( __( 'Kind of organisation', 'seosonar' ), 'nx-identity-org-type' );
		echo '<select id="nx-identity-org-type" name="' . esc_attr( self::name( 'org_type' ) ) . '">';
		foreach ( self::org_types() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $settings['org_type'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		Settings_Page::field_close( __( 'When in doubt, keep the first one.', 'seosonar' ) );
		self::text( 'legal_name', __( 'Legal name', 'seosonar' ), (string) $settings['legal_name'], __( 'The registered name, when it differs from the name above.', 'seosonar' ) );
		self::text( 'email', __( 'E-mail', 'seosonar' ), (string) $settings['email'], __( 'A contact address you already show on the site.', 'seosonar' ), array( 'type' => 'email' ) );
		self::text( 'phone', __( 'Phone', 'seosonar' ), (string) $settings['phone'], __( 'With the country code, such as +33 1 23 45 67 89.', 'seosonar' ), array( 'type' => 'tel', 'maxlength' => 30 ) );
		self::text( 'street', __( 'Street', 'seosonar' ), (string) $settings['street'], '', array( 'maxlength' => 200 ) );
		self::text( 'postal_code', __( 'Postal code', 'seosonar' ), (string) $settings['postal_code'], '', array( 'maxlength' => 20, 'class' => 'small-text' ) );
		self::text( 'city', __( 'City', 'seosonar' ), (string) $settings['city'], '', array( 'maxlength' => 100 ) );
		self::text( 'region', __( 'Region or state', 'seosonar' ), (string) $settings['region'], '', array( 'maxlength' => 100 ) );
		self::text( 'country', __( 'Country', 'seosonar' ), (string) $settings['country'], __( 'Its two-letter code: FR, BE, CH, CA, US, GB…', 'seosonar' ), array( 'maxlength' => 2, 'class' => 'small-text code' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'A place customers come to', 'seosonar' ), __( 'For a shop with a counter, an office, a restaurant: search engines can then show your opening hours and your place on a map. It uses the address above, which must say at least the street or the city. One place per site. Used only when the site belongs to an organisation.', 'seosonar' ), 'identity-local' );
		Settings_Page::switch_row( self::name( 'local' ), ! empty( $settings['local'] ), __( 'Customers Come to This Address', 'seosonar' ), __( 'Off: the site is announced as an organisation, without opening hours.', 'seosonar' ) );
		if ( ! empty( $settings['local'] ) && ! Identity::is_local( $settings ) ) {
			echo '<p class="nx-local-warn"><span class="nx-badge nx-badge-warn">' . esc_html__( 'To do', 'seosonar' ) . '</span> ' . esc_html__( 'Not announced yet: switch the site identity on, choose "An organisation", and fill in the street or the city above.', 'seosonar' ) . '</p>';
		}
		Settings_Page::field_open( __( 'Kind of place', 'seosonar' ), 'nx-identity-local-type' );
		echo '<select id="nx-identity-local-type" name="' . esc_attr( self::name( 'local_type' ) ) . '">';
		foreach ( self::local_types() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $settings['local_type'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		Settings_Page::field_close( __( 'The closest one. When in doubt, keep the first one.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Opening hours', 'seosonar' ) );
		echo '<div class="nx-table-wrap nx-hours-wrap"><table class="nx-table nx-hours"><thead><tr><th scope="col">' . esc_html__( 'Day', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Opens – closes', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'And again (after a break)', 'seosonar' ) . '</th></tr></thead><tbody>';
		foreach ( self::days() as $day => $label ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			for ( $span = 0; $span < 2; $span++ ) {
				$from = isset( $settings['hours'][ $day ][ $span ][0] ) ? (string) $settings['hours'][ $day ][ $span ][0] : '';
				$to   = isset( $settings['hours'][ $day ][ $span ][1] ) ? (string) $settings['hours'][ $day ][ $span ][1] : '';
				/* translators: 1: a day of the week, 2: "opens" or "opens again". */
				$opens = sprintf( __( '%1$s, %2$s', 'seosonar' ), $label, 0 === $span ? __( 'opens at', 'seosonar' ) : __( 'opens again at', 'seosonar' ) );
				/* translators: 1: a day of the week, 2: "closes" or "closes again". */
				$closes = sprintf( __( '%1$s, %2$s', 'seosonar' ), $label, 0 === $span ? __( 'closes at', 'seosonar' ) : __( 'closes again at', 'seosonar' ) );
				echo '<td><input type="time" name="' . esc_attr( self::name( 'hours' ) . '[' . $day . '][' . $span . '][0]' ) . '" value="' . esc_attr( $from ) . '" aria-label="' . esc_attr( $opens ) . '" /> &ndash; <input type="time" name="' . esc_attr( self::name( 'hours' ) . '[' . $day . '][' . $span . '][1]' ) . '" value="' . esc_attr( $to ) . '" aria-label="' . esc_attr( $closes ) . '" /></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		Settings_Page::field_close( __( 'Leave a day empty when the place is closed. The second pair is for a day cut in two, such as 09:00–12:00 then 14:00–18:00.', 'seosonar' ) );

		self::text( 'map_url', __( 'Link to the map', 'seosonar' ), (string) $settings['map_url'], __( 'The address of your place on Google Maps or another map, as you would share it. Optional.', 'seosonar' ), array( 'type' => 'url', 'maxlength' => 500, 'class' => 'large-text code' ) );
		self::text( 'latitude', __( 'Latitude', 'seosonar' ), (string) $settings['latitude'], __( 'In degrees, such as 48.8936. Optional, with the longitude.', 'seosonar' ), array( 'maxlength' => 20, 'class' => 'nx-coordinate code' ) );
		self::text( 'longitude', __( 'Longitude', 'seosonar' ), (string) $settings['longitude'], __( 'In degrees, such as 2.4131.', 'seosonar' ), array( 'maxlength' => 20, 'class' => 'nx-coordinate code' ) );
		self::text( 'price_range', __( 'Price range', 'seosonar' ), (string) $settings['price_range'], __( 'As customers would read it: €, €€, €€€, or "10–50 €". Optional.', 'seosonar' ), array( 'maxlength' => 20, 'class' => 'small-text' ) );
		Settings_Page::card_close();

		// What the settings as they are saved write, shown as it is sent.
		$nodes = Identity::nodes();
		Settings_Page::card_open( __( 'What is written', 'seosonar' ), empty( $nodes ) ? __( 'Nothing: the site identity is switched off.', 'seosonar' ) : __( 'On the home page, as saved. Save the screen to see a change here.', 'seosonar' ), 'structured-data' );
		if ( ! empty( $nodes ) ) {
			echo '<pre class="nx-identity-code">' . esc_html( (string) wp_json_encode( $nodes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</pre>';
		}
		Settings_Page::card_close();
	}
}
