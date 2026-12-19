<?php
/**
 * Site identity: who is behind the site, told to search engines.
 *
 * Written as schema.org data on the home page only: a WebSite node with
 * the name of the site, and an Organization or a Person node that owns
 * it. Off until the owner switches it on, so an update changes nothing
 * by itself.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Settings and structured data of the site's identity.
 */
final class Identity {

	/**
	 * Kinds of organisation offered, as schema.org names them.
	 */
	const ORG_TYPES = array( 'Organization', 'Corporation', 'OnlineStore', 'NGO', 'EducationalOrganization', 'NewsMediaOrganization' );

	/**
	 * Kinds of place customers come to (1.3.0), as schema.org names them:
	 * a shop with a counter, an office, a restaurant. One place per site.
	 */
	const LOCAL_TYPES = array( 'LocalBusiness', 'Store', 'HardwareStore', 'ElectronicsStore', 'ClothingStore', 'FurnitureStore', 'GroceryStore', 'HomeAndConstructionBusiness', 'Electrician', 'Plumber', 'AutoRepair', 'Restaurant', 'CafeOrCoffeeShop', 'Bakery', 'BarOrPub', 'LodgingBusiness', 'BeautySalon', 'HairSalon', 'MedicalBusiness', 'Dentist', 'LegalService', 'AccountingService', 'RealEstateAgent', 'TravelAgency', 'ProfessionalService', 'SportsActivityLocation', 'EntertainmentBusiness' );

	/**
	 * The days of the week, as schema.org names them, Monday first.
	 */
	const DAYS = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );

	/**
	 * Most profiles kept.
	 */
	const MAX_PROFILES = 20;

	/**
	 * Registers the hook that adds the nodes to the home page.
	 */
	public static function init(): void {
		add_filter( 'seosonar_containers', array( __CLASS__, 'containers' ), 6, 2 );
	}

	/**
	 * Default settings.
	 */
	public static function defaults(): array {
		return array(
			'enabled'        => false,
			'type'           => 'organization',
			'org_type'       => 'Organization',
			'name'           => '',
			'alternate_name' => '',
			'legal_name'     => '',
			'description'    => '',
			'logo'           => 0,
			'email'          => '',
			'phone'          => '',
			'street'         => '',
			'city'           => '',
			'region'         => '',
			'postal_code'    => '',
			'country'        => '',
			'profiles'       => array(),
			// A place customers come to (1.3.0).
			'local'          => false,
			'local_type'     => 'LocalBusiness',
			'hours'          => array(),
			'latitude'       => '',
			'longitude'      => '',
			'map_url'        => '',
			'price_range'    => '',
		);
	}

	/**
	 * Current settings.
	 */
	public static function settings(): array {
		$stored = Settings::get( 'identity', array() );
		$out    = array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array() );
		if ( ! is_array( $out['profiles'] ) ) {
			$out['profiles'] = array();
		}
		$out['hours'] = self::clean_hours( $out['hours'] );
		return $out;
	}

	/**
	 * Cleans settings sent by the settings screen.
	 *
	 * @param array $current Stored settings.
	 * @param mixed $raw     Unslashed input. Missing keys keep their value.
	 */
	public static function sanitize( array $current, $raw ): array {
		$out = array_merge( self::defaults(), array_intersect_key( $current, self::defaults() ) );
		if ( ! is_array( $out['profiles'] ) ) {
			$out['profiles'] = array();
		}
		if ( ! is_array( $raw ) ) {
			return $out;
		}

		if ( array_key_exists( 'enabled', $raw ) ) {
			$out['enabled'] = (bool) wp_validate_boolean( $raw['enabled'] );
		}
		if ( isset( $raw['type'] ) && in_array( $raw['type'], array( 'organization', 'person' ), true ) ) {
			$out['type'] = $raw['type'];
		}
		if ( isset( $raw['org_type'] ) && in_array( $raw['org_type'], self::ORG_TYPES, true ) ) {
			$out['org_type'] = $raw['org_type'];
		}
		$lengths = array(
			'name'           => 150,
			'alternate_name' => 150,
			'legal_name'     => 150,
			'description'    => 600,
			'street'         => 200,
			'city'           => 100,
			'region'         => 100,
			'postal_code'    => 20,
		);
		foreach ( $lengths as $key => $length ) {
			if ( array_key_exists( $key, $raw ) ) {
				$out[ $key ] = Settings::clean_text( $raw[ $key ], $length );
			}
		}
		if ( array_key_exists( 'logo', $raw ) ) {
			$logo        = is_scalar( $raw['logo'] ) ? absint( $raw['logo'] ) : 0;
			$out['logo'] = $logo > 0 && function_exists( 'wp_attachment_is_image' ) && wp_attachment_is_image( $logo ) ? $logo : 0;
		}
		if ( array_key_exists( 'email', $raw ) ) {
			$email        = is_scalar( $raw['email'] ) ? sanitize_email( trim( (string) $raw['email'] ) ) : '';
			$out['email'] = '' !== $email && is_email( $email ) && strlen( $email ) <= 150 ? $email : '';
		}
		if ( array_key_exists( 'phone', $raw ) ) {
			$out['phone'] = self::clean_phone( $raw['phone'] );
		}
		if ( array_key_exists( 'country', $raw ) ) {
			$country        = is_scalar( $raw['country'] ) ? strtoupper( trim( (string) $raw['country'] ) ) : '';
			$out['country'] = 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
		}
		if ( array_key_exists( 'profiles', $raw ) ) {
			$out['profiles'] = self::clean_profiles( $raw['profiles'] );
		}
		if ( array_key_exists( 'local', $raw ) ) {
			$out['local'] = (bool) wp_validate_boolean( $raw['local'] );
		}
		if ( isset( $raw['local_type'] ) && in_array( $raw['local_type'], self::LOCAL_TYPES, true ) ) {
			$out['local_type'] = $raw['local_type'];
		}
		if ( array_key_exists( 'hours', $raw ) ) {
			$out['hours'] = self::clean_hours( $raw['hours'] );
		}
		if ( array_key_exists( 'latitude', $raw ) ) {
			$out['latitude'] = self::clean_coordinate( $raw['latitude'], 90 );
		}
		if ( array_key_exists( 'longitude', $raw ) ) {
			$out['longitude'] = self::clean_coordinate( $raw['longitude'], 180 );
		}
		if ( array_key_exists( 'map_url', $raw ) ) {
			$map            = is_scalar( $raw['map_url'] ) ? esc_url_raw( trim( mb_substr( (string) $raw['map_url'], 0, 500 ) ), array( 'http', 'https' ) ) : '';
			$out['map_url'] = 1 === preg_match( '#^https?://[^/\s]+#i', $map ) ? $map : '';
		}
		if ( array_key_exists( 'price_range', $raw ) ) {
			$out['price_range'] = Settings::clean_text( $raw['price_range'], 20 );
		}
		return $out;
	}

	/**
	 * A time of the day as HH:MM, or an empty string.
	 *
	 * @param mixed $raw Value typed.
	 */
	private static function clean_time( $raw ): string {
		$time = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		return 1 === preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $time ) ? $time : '';
	}

	/**
	 * Opening hours: for each day of the week (0 is Monday), one or two
	 * spans of time, the second for a day cut in two by a break. A span
	 * needs its two ends; a day without a span is a day closed, and is not kept.
	 *
	 * @param mixed $raw Hours sent or stored.
	 * @return array<int,array<int,array{0:string,1:string}>> Day => spans.
	 */
	public static function clean_hours( $raw ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( array_keys( self::DAYS ) as $day ) {
			$spans = isset( $raw[ $day ] ) && is_array( $raw[ $day ] ) ? array_slice( array_values( $raw[ $day ] ), 0, 2 ) : array();
			foreach ( $spans as $span ) {
				$from = is_array( $span ) ? self::clean_time( $span[0] ?? ( $span['from'] ?? '' ) ) : '';
				$to   = is_array( $span ) ? self::clean_time( $span[1] ?? ( $span['to'] ?? '' ) ) : '';
				if ( '' !== $from && '' !== $to && $from !== $to ) {
					$out[ $day ][] = array( $from, $to );
				}
			}
		}
		return $out;
	}

	/**
	 * A latitude or a longitude in degrees, with seven decimals at most, or an empty string.
	 *
	 * @param mixed $raw   Value typed. A comma is read as the decimal point.
	 * @param int   $limit 90 for a latitude, 180 for a longitude.
	 */
	public static function clean_coordinate( $raw, int $limit ): string {
		$value = is_scalar( $raw ) ? str_replace( ',', '.', trim( (string) $raw ) ) : '';
		if ( 1 !== preg_match( '/^-?[0-9]{1,3}(?:\.[0-9]{1,12})?$/', $value ) || abs( (float) $value ) > $limit ) {
			return '';
		}
		return rtrim( rtrim( number_format( (float) $value, 7, '.', '' ), '0' ), '.' );
	}

	/**
	 * Whether the site is announced as a place customers come to: asked for,
	 * by an organisation, with an address that says at least where.
	 *
	 * @param array|null $settings Settings, when already read.
	 */
	public static function is_local( ?array $settings = null ): bool {
		$settings = null === $settings ? self::settings() : $settings;
		return ! empty( $settings['enabled'] ) && 'person' !== $settings['type'] && ! empty( $settings['local'] ) && ( '' !== $settings['street'] || '' !== $settings['city'] );
	}

	/**
	 * Opening hours as schema.org writes them: the days that share their hours in one entry.
	 *
	 * @param array $hours Cleaned hours.
	 * @return array[]
	 */
	public static function opening_hours( array $hours ): array {
		$groups = array();
		foreach ( self::clean_hours( $hours ) as $day => $spans ) {
			foreach ( $spans as $span ) {
				$groups[ $span[0] . '-' . $span[1] ][] = self::DAYS[ $day ];
			}
		}
		$out = array();
		foreach ( $groups as $key => $days ) {
			list( $from, $to ) = explode( '-', $key );
			$out[]             = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => $days,
				'opens'     => $from,
				'closes'    => $to,
			);
		}
		return $out;
	}

	/**
	 * A phone number as it is written for people: digits, spaces and the
	 * few signs numbers carry. Anything else is dropped; a value without
	 * enough digits is no number.
	 *
	 * @param mixed $raw Value typed.
	 */
	public static function clean_phone( $raw ): string {
		$phone  = is_scalar( $raw ) ? trim( (string) preg_replace( '/[^0-9+().\- ]/', '', (string) $raw ) ) : '';
		$phone  = trim( (string) preg_replace( '/ {2,}/', ' ', substr( $phone, 0, 30 ) ) );
		$digits = strlen( (string) preg_replace( '/[^0-9]/', '', $phone ) );
		return $digits >= 6 && $digits <= 15 ? $phone : '';
	}

	/**
	 * Addresses of profiles: one per line, http or https only, each once.
	 *
	 * @param mixed $raw Text of the field, or a list.
	 * @return string[]
	 */
	public static function clean_profiles( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", mb_substr( $raw, 0, 8000 ) ) );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $raw, 0, 200 ) as $line ) {
			$line = is_scalar( $line ) ? trim( (string) $line ) : '';
			// The address of a profile holds no space, quote or angle bracket: a line that does is no address.
			if ( '' === $line || strlen( $line ) > 300 || 1 !== preg_match( '#^https?://[^\s/"\'<>]+\.[^\s"\'<>]+$#i', $line ) ) {
				continue;
			}
			$url = esc_url_raw( $line, array( 'http', 'https' ) );
			$key = strtolower( untrailingslashit( $url ) );
			if ( '' !== $url && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $url;
			}
			if ( count( $out ) >= self::MAX_PROFILES ) {
				break;
			}
		}
		return array_values( $out );
	}

	/**
	 * The name the identity goes by: the one typed, the name of the site
	 * otherwise.
	 */
	public static function name(): string {
		$name = (string) self::settings()['name'];
		return '' !== $name ? $name : Settings::site_name();
	}

	/**
	 * Address of the home page as visitors see it.
	 */
	public static function home(): string {
		return trailingslashit( Resolver::public_url( home_url( '/' ) ) );
	}

	/**
	 * The two nodes, whatever the page: the site, then who owns it.
	 * Empty when the identity is switched off. Fields left empty are left
	 * out: nothing is ever invented.
	 *
	 * @return array[]
	 */
	public static function nodes(): array {
		$settings = self::settings();
		if ( empty( $settings['enabled'] ) ) {
			return array();
		}
		$home  = self::home();
		$name  = self::name();
		$site  = Settings::site_name();
		$owner = $home . '#identity';
		if ( '' === $name || '' === $home ) {
			return array();
		}

		$website = array(
			'@context' => 'https://schema.org',
			'@type'    => 'WebSite',
			'@id'      => $home . '#website',
			'url'      => $home,
			'name'     => '' !== $site ? $site : $name,
		);
		if ( '' !== $settings['alternate_name'] && $settings['alternate_name'] !== $website['name'] ) {
			$website['alternateName'] = (string) $settings['alternate_name'];
		}
		$language = str_replace( '_', '-', (string) get_bloginfo( 'language' ) );
		if ( 1 === preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $language ) ) {
			$website['inLanguage'] = $language;
		}
		$website['publisher'] = array( '@id' => $owner );

		$person = 'person' === $settings['type'];
		$local  = self::is_local( $settings );
		$kind   = in_array( $settings['org_type'], self::ORG_TYPES, true ) ? $settings['org_type'] : 'Organization';
		if ( $local ) {
			$kind = in_array( $settings['local_type'], self::LOCAL_TYPES, true ) ? $settings['local_type'] : 'LocalBusiness';
		}
		$node = array(
			'@context' => 'https://schema.org',
			'@type'    => $person ? 'Person' : $kind,
			'@id'      => $owner,
			'name'     => $name,
			'url'      => $home,
		);
		if ( '' !== $settings['alternate_name'] && $settings['alternate_name'] !== $name ) {
			$node['alternateName'] = (string) $settings['alternate_name'];
		}
		if ( ! $person && '' !== $settings['legal_name'] ) {
			$node['legalName'] = (string) $settings['legal_name'];
		}
		if ( '' !== $settings['description'] ) {
			$node['description'] = (string) $settings['description'];
		}

		$image = Social::image( (int) $settings['logo'] );
		if ( '' !== $image['url'] ) {
			if ( ! $person ) {
				$logo = array(
					'@type' => 'ImageObject',
					'url'   => $image['url'],
				);
				if ( $image['width'] > 0 && $image['height'] > 0 ) {
					$logo['width']  = $image['width'];
					$logo['height'] = $image['height'];
				}
				$node['logo'] = $logo;
			}
			$node['image'] = $image['url'];
		}
		if ( '' !== $settings['email'] ) {
			$node['email'] = (string) $settings['email'];
		}
		if ( '' !== $settings['phone'] ) {
			$node['telephone'] = (string) $settings['phone'];
		}

		// An address is one when it says at least where: a street or a city.
		if ( ! $person && ( '' !== $settings['street'] || '' !== $settings['city'] ) ) {
			$address = array( '@type' => 'PostalAddress' );
			$parts   = array(
				'streetAddress'   => 'street',
				'addressLocality' => 'city',
				'addressRegion'   => 'region',
				'postalCode'      => 'postal_code',
				'addressCountry'  => 'country',
			);
			foreach ( $parts as $property => $key ) {
				if ( '' !== $settings[ $key ] ) {
					$address[ $property ] = (string) $settings[ $key ];
				}
			}
			$node['address'] = $address;
		}

		// A place customers come to: when it is open, where it is on a map, how dear it is.
		if ( $local ) {
			$hours = self::opening_hours( (array) $settings['hours'] );
			if ( ! empty( $hours ) ) {
				$node['openingHoursSpecification'] = $hours;
			}
			if ( '' !== $settings['latitude'] && '' !== $settings['longitude'] ) {
				$node['geo'] = array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => (float) $settings['latitude'],
					'longitude' => (float) $settings['longitude'],
				);
			}
			if ( '' !== $settings['map_url'] ) {
				$node['hasMap'] = (string) $settings['map_url'];
			}
			if ( '' !== $settings['price_range'] ) {
				$node['priceRange'] = (string) $settings['price_range'];
			}
		}

		$profiles = array_values( array_filter( array_map( 'strval', array_slice( $settings['profiles'], 0, self::MAX_PROFILES ) ) ) );
		if ( ! empty( $profiles ) ) {
			$node['sameAs'] = $profiles;
		}

		/**
		 * Filters the structured data of the site's identity: the WebSite
		 * node, then the Organization or Person node. Return an empty
		 * array to write none.
		 *
		 * @param array[] $nodes    The two nodes.
		 * @param array   $settings Settings of the identity.
		 */
		$nodes = apply_filters( 'seosonar_identity_nodes', array( $website, $node ), $settings );
		return is_array( $nodes ) ? array_values( array_filter( $nodes, 'is_array' ) ) : array();
	}

	/**
	 * Adds the nodes to the home page, and to no other page.
	 *
	 * @param mixed $containers Containers of the page.
	 * @param mixed $context    The page.
	 * @return mixed
	 */
	public static function containers( $containers, $context ) {
		if ( ! is_array( $containers ) || ! $context instanceof Context || 'home' !== $context->kind || (int) $context->paged > 1 ) {
			return $containers;
		}
		$nodes = self::nodes();
		if ( empty( $nodes ) ) {
			return $containers;
		}
		$containers['jsonld'] = array_merge( isset( $containers['jsonld'] ) && is_array( $containers['jsonld'] ) ? $containers['jsonld'] : array(), $nodes );
		return $containers;
	}
}
