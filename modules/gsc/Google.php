<?php
/**
 * Talks to Google Search Console.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Gsc;

use SEOsonar\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * The connection to Google, with a key file (a "service account").
 *
 * The owner creates an account for the plugin in their own Google Cloud
 * project, gives it the right to read their Search Console property,
 * and pastes its key here. The key signs a short request for a pass
 * that lasts an hour; the pass reads the figures. Nothing goes through
 * nuxwp.com, and the pass can only read: the plugin asks for the
 * read-only right and nothing more.
 *
 * Only this class knows how a pass is obtained. Another way to connect
 * (a "Connect with Google" button) gives its pass through the filter
 * seosonar_gsc_token and nothing else has to change.
 */
final class Google {

	const KEY   = 'seosonar_gsc_key';
	const TOKEN = 'seosonar_gsc_token';
	const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

	/**
	 * Where Google answers.
	 *
	 * @return array{token:string,api:string}
	 */
	public static function endpoints(): array {
		$endpoints = array(
			'token' => 'https://oauth2.googleapis.com/token',
			'api'   => 'https://www.googleapis.com/webmasters/v3',
		);

		/**
		 * Filters the addresses of Google. For tests against a stand-in.
		 *
		 * @param array $endpoints token, api.
		 */
		$filtered = apply_filters( 'seosonar_gsc_endpoints', $endpoints );
		foreach ( array( 'token', 'api' ) as $name ) {
			if ( is_array( $filtered ) && isset( $filtered[ $name ] ) && is_string( $filtered[ $name ] ) && 1 === preg_match( '#^https?://#i', $filtered[ $name ] ) ) {
				$endpoints[ $name ] = untrailingslashit( $filtered[ $name ] );
			}
		}
		return $endpoints;
	}

	/**
	 * Whether this server can sign with a key file.
	 */
	public static function can_sign(): bool {
		return function_exists( 'openssl_sign' ) && function_exists( 'openssl_pkey_get_private' );
	}

	/**
	 * Reads a key file as pasted.
	 *
	 * @param mixed $json Content of the file.
	 * @return array{client_email:string,private_key:string}|\WP_Error
	 */
	public static function parse_key( $json ) {
		$bad = new \WP_Error( 'seosonar_gsc_key', __( 'This is not the key file of a service account: paste the whole content of the .json file Google gave you.', 'seosonar' ) );
		if ( ! is_string( $json ) || strlen( $json ) > 20000 ) {
			return $bad;
		}
		$data = json_decode( trim( $json ), true );
		if ( ! is_array( $data ) || empty( $data['client_email'] ) || empty( $data['private_key'] ) || ! is_string( $data['client_email'] ) || ! is_string( $data['private_key'] ) ) {
			return $bad;
		}
		if ( isset( $data['type'] ) && 'service_account' !== $data['type'] ) {
			return $bad;
		}
		$email = sanitize_email( $data['client_email'] );
		if ( '' === $email || $email !== $data['client_email'] || false === strpos( $data['private_key'], 'PRIVATE KEY' ) ) {
			return $bad;
		}
		if ( ! self::can_sign() ) {
			return new \WP_Error( 'seosonar_gsc_openssl', __( 'This server cannot sign with a key file: its PHP has no OpenSSL. Ask your host to switch it on.', 'seosonar' ) );
		}
		$key = openssl_pkey_get_private( $data['private_key'] );
		if ( false === $key ) {
			return new \WP_Error( 'seosonar_gsc_key', __( 'The private key in this file cannot be read. Download a new key from Google and paste it whole.', 'seosonar' ) );
		}
		return array(
			'client_email' => $email,
			'private_key'  => $data['private_key'],
		);
	}

	/**
	 * Keeps a key file, sealed, or forgets it when given null.
	 *
	 * @param array{client_email:string,private_key:string}|null $key Parsed key.
	 * @return bool False when the key could not be sealed: it is then not kept at all.
	 */
	public static function store_key( ?array $key ): bool {
		\SEOsonar\Store::delete_temp( self::TOKEN );
		if ( null === $key ) {
			return \SEOsonar\Store::erase( self::KEY );
		}
		$sealed = Vault::seal( $key['private_key'], 'gsc' );
		if ( '' === $sealed ) {
			return false;
		}
		$value = array(
			'client_email' => $key['client_email'],
			'private_key'  => $sealed,
		);
		if ( false === \SEOsonar\Store::get( self::KEY, false ) ) {
			return \SEOsonar\Store::add( self::KEY, $value, '', false ); // Never loaded with every page.
		}
		return \SEOsonar\Store::set( self::KEY, $value, false );
	}

	/**
	 * The address of the account the key belongs to: shown on the screen
	 * so the owner knows which account to give access to. Empty when no
	 * key is kept.
	 */
	public static function account(): string {
		$stored = \SEOsonar\Store::get( self::KEY, array() );
		return is_array( $stored ) && ! empty( $stored['client_email'] ) && is_string( $stored['client_email'] ) ? $stored['client_email'] : '';
	}

	/**
	 * Base64 as a web token wants it.
	 *
	 * @param string $data Bytes.
	 */
	private static function b64( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the encoding the token format requires.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * A pass to read the figures, kept until it is about to end.
	 *
	 * @return string|\WP_Error
	 */
	public static function token() {
		/**
		 * Filters the pass. Another way to connect answers here with a
		 * pass of its own, or with a WP_Error that says why it has none.
		 *
		 * @param string|\WP_Error|null $token Null: use the key file.
		 */
		$other = apply_filters( 'seosonar_gsc_token', null );
		if ( is_wp_error( $other ) || ( is_string( $other ) && '' !== $other ) ) {
			return $other;
		}

		$cached = \SEOsonar\Store::get_temp( self::TOKEN );
		$pass   = is_string( $cached ) && '' !== $cached ? Vault::open( $cached, 'gsc-token' ) : '';
		if ( '' !== $pass ) {
			return $pass;
		}

		$stored = \SEOsonar\Store::get( self::KEY, array() );
		$email  = self::account();
		$pem    = is_array( $stored ) && isset( $stored['private_key'] ) ? Vault::open( $stored['private_key'], 'gsc' ) : '';
		if ( '' === $email ) {
			return new \WP_Error( 'seosonar_gsc_no_key', __( 'No key file is saved yet.', 'seosonar' ) );
		}
		if ( '' === $pem ) {
			// Sealed with the secret keys of the site: when those change, the key cannot be opened any more.
			return new \WP_Error( 'seosonar_gsc_key', __( 'The saved key can no longer be opened, as happens when the secret keys of the site (its salts) were changed. Paste the key file again.', 'seosonar' ) );
		}
		if ( ! self::can_sign() ) {
			return new \WP_Error( 'seosonar_gsc_openssl', __( 'This server cannot sign with a key file: its PHP has no OpenSSL. Ask your host to switch it on.', 'seosonar' ) );
		}

		$endpoints = self::endpoints();
		$now       = time();
		$unsigned  = self::b64( (string) wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . self::b64(
			(string) wp_json_encode(
				array(
					'iss'   => $email,
					'scope' => self::SCOPE,
					'aud'   => 'https://oauth2.googleapis.com/token',
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);
		$signature = '';
		if ( ! openssl_sign( $unsigned, $signature, $pem, OPENSSL_ALGO_SHA256 ) ) {
			return new \WP_Error( 'seosonar_gsc_key', __( 'The saved key could not sign the request. Paste the key file again.', 'seosonar' ) );
		}

		$answer = wp_remote_post(
			$endpoints['token'],
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'body'        => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $unsigned . '.' . self::b64( $signature ),
				),
			)
		);
		$data = self::read( $answer );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
			return new \WP_Error( 'seosonar_gsc_answer', __( 'Google answered without a pass. Try again in a moment.', 'seosonar' ) );
		}
		$life   = isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600;
		$sealed = Vault::seal( $data['access_token'], 'gsc-token' );
		if ( '' !== $sealed ) {
			\SEOsonar\Store::set_temp( self::TOKEN, $sealed, max( 60, min( 3600, $life ) - 120 ) );
		}
		return $data['access_token'];
	}

	/**
	 * Reads an answer of Google.
	 *
	 * @param mixed $answer What the request returned.
	 * @return array|\WP_Error The decoded body, or what went wrong, in words.
	 */
	private static function read( $answer ) {
		if ( is_wp_error( $answer ) ) {
			return new \WP_Error( 'seosonar_gsc_network', __( 'Google could not be reached from this server. Try again in a moment.', 'seosonar' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $answer );
		$body = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$body = is_array( $body ) ? $body : array();
		if ( $code >= 200 && $code < 300 ) {
			return $body;
		}

		// What Google says, kept short and as plain text: it is shown on the screen.
		$said = '';
		if ( isset( $body['error_description'] ) && is_string( $body['error_description'] ) ) {
			$said = $body['error_description'];
		} elseif ( isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ) {
			$said = $body['error']['message'];
		}
		$said = mb_substr( trim( wp_strip_all_tags( $said ) ), 0, 200 );

		if ( 401 === $code || 400 === $code ) {
			\SEOsonar\Store::delete_temp( self::TOKEN );
			$text = __( 'Google refused the key. Check that the key file is the right one and was not deleted in Google Cloud.', 'seosonar' );
		} elseif ( 403 === $code ) {
			$text = __( 'Google refused access. In Search Console, add the account of the key file as a user of the property, and check that the Search Console API is switched on in the Google Cloud project.', 'seosonar' );
		} elseif ( 404 === $code ) {
			$text = __( 'Google does not know this property under the account of the key file.', 'seosonar' );
		} elseif ( 429 === $code ) {
			$text = __( 'Google asks to slow down. Try again in a few minutes.', 'seosonar' );
		} else {
			/* translators: %d: HTTP status code. */
			$text = sprintf( __( 'Google answered with an error (%d). Try again in a moment.', 'seosonar' ), $code );
		}
		return new \WP_Error( 'seosonar_gsc_' . $code, '' !== $said ? $text . ' ' . sprintf( /* translators: %s: message from Google, in English. */ __( 'Google says: %s', 'seosonar' ), $said ) : $text, array( 'status' => $code ) );
	}

	/**
	 * Asks the API.
	 *
	 * @param string     $path Path after the base of the API, starting with a slash.
	 * @param array|null $body Body of a POST; null for a GET.
	 * @return array|\WP_Error
	 */
	private static function call( string $path, ?array $body = null ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'timeout'     => 20,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);
		$url = self::endpoints()['api'] . $path;
		if ( null === $body ) {
			return self::read( wp_remote_get( $url, $args ) );
		}
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = (string) wp_json_encode( $body );
		return self::read( wp_remote_post( $url, $args ) );
	}

	/**
	 * The properties the account can read.
	 *
	 * @return string[]|\WP_Error
	 */
	public static function sites() {
		$data = self::call( '/sites' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( isset( $data['siteEntry'] ) && is_array( $data['siteEntry'] ) ? $data['siteEntry'] : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['siteUrl'] ) && is_string( $entry['siteUrl'] ) && ( ! isset( $entry['permissionLevel'] ) || 'siteUnverifiedUser' !== $entry['permissionLevel'] ) ) {
				$clean = self::clean_property( $entry['siteUrl'] );
				if ( '' !== $clean ) {
					$out[] = $clean;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * A property as Search Console names it: an address with its scheme,
	 * or "sc-domain:" and a domain name. Empty when it is neither.
	 *
	 * @param mixed $raw Name as typed or as Google gave it.
	 */
	public static function clean_property( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = trim( $raw );
		if ( 1 === preg_match( '/^sc-domain:[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/i', $raw ) ) {
			return strtolower( $raw );
		}
		if ( 1 === preg_match( '#^https?://[^\s<>"\']{1,300}$#i', $raw ) ) {
			return trailingslashit( esc_url_raw( $raw, array( 'http', 'https' ) ) );
		}
		return '';
	}

	/**
	 * One page of figures.
	 *
	 * @param string   $property   Property.
	 * @param string   $start      First day, Y-m-d.
	 * @param string   $end        Last day, Y-m-d.
	 * @param string[] $dimensions page, query, both, or none for the sums of the property.
	 * @param int      $start_row  First row.
	 * @param int      $limit      Rows asked for.
	 * @param array    $only       Optional (1.6.0): the figures of one search or one page alone. Each entry names a
	 *                             "dimension" (query or page) and the "expression" it must equal.
	 * @return array<int,array{keys:string[],clicks:int,impressions:int,position:float}>|\WP_Error
	 */
	public static function analytics( string $property, string $start, string $end, array $dimensions, int $start_row, int $limit, array $only = array() ) {
		$body = array(
			'startDate'  => $start,
			'endDate'    => $end,
			'dimensions' => array_values( array_intersect( $dimensions, array( 'page', 'query', 'date' ) ) ),
			'rowLimit'   => max( 1, min( 25000, $limit ) ),
			'startRow'   => max( 0, $start_row ),
		);
		$filters = array();
		foreach ( $only as $filter ) {
			if ( is_array( $filter ) && isset( $filter['dimension'], $filter['expression'] ) && in_array( $filter['dimension'], array( 'page', 'query' ), true ) && is_string( $filter['expression'] ) && '' !== $filter['expression'] && strlen( $filter['expression'] ) <= 2000 ) {
				$filters[] = array(
					'dimension'  => $filter['dimension'],
					'operator'   => 'equals',
					'expression' => $filter['expression'],
				);
			}
		}
		if ( ! empty( $filters ) ) {
			$body['dimensionFilterGroups'] = array(
				array(
					'groupType' => 'and',
					'filters'   => $filters,
				),
			);
		}
		$data = self::call( '/sites/' . rawurlencode( $property ) . '/searchAnalytics/query', $body );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$rows = array();
		foreach ( isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// Asked without a dimension, Google answers one row and no key: the sums of the property.
			$keys = array();
			foreach ( isset( $row['keys'] ) && is_array( $row['keys'] ) ? $row['keys'] : array() as $key ) {
				$keys[] = is_scalar( $key ) ? (string) $key : '';
			}
			$rows[] = array(
				'keys'        => $keys,
				'clicks'      => isset( $row['clicks'] ) ? max( 0, (int) round( (float) $row['clicks'] ) ) : 0,
				'impressions' => isset( $row['impressions'] ) ? max( 0, (int) round( (float) $row['impressions'] ) ) : 0,
				'position'    => isset( $row['position'] ) ? max( 0.0, min( 1000.0, (float) $row['position'] ) ) : 0.0,
			);
		}
		return $rows;
	}
}
