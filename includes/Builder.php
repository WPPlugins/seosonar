<?php
/**
 * Output containers.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Turns resolved values into containers: title, meta tags, link tags, JSON-LD.
 * The same containers feed the page head, the page preview and, with the
 * Headless module, the REST route: every reader gets identical tags.
 */
final class Builder {

	/**
	 * Builds the containers of a page.
	 *
	 * @param Context $context Page being rendered.
	 * @return array {
	 *     @type string $title  Document title, plain text.
	 *     @type array  $meta   List of [ name|property => ..., content => ... ].
	 *     @type array  $links  List of [ rel => ..., href => ... ].
	 *     @type array  $jsonld List of JSON-LD nodes (arrays).
	 * }
	 */
	public static function build( Context $context ): array {
		$resolved = Resolver::resolve( $context );

		$containers = array(
			'title'  => (string) $resolved['title']['value'],
			'meta'   => array(),
			'links'  => array(),
			'jsonld' => array(),
		);

		if ( '' !== $resolved['description']['value'] ) {
			$containers['meta'][] = array(
				'name'    => 'description',
				'content' => (string) $resolved['description']['value'],
			);
		}

		$containers['meta'][] = array(
			'name'    => 'robots',
			'content' => self::robots_string( (array) $resolved['robots']['value'] ),
		);

		if ( '' !== $resolved['canonical']['value'] ) {
			$containers['links'][] = array(
				'rel'  => 'canonical',
				'href' => (string) $resolved['canonical']['value'],
			);
		}

		/**
		 * Filters the containers of a page. Modules add Open Graph tags,
		 * JSON-LD nodes and more here.
		 *
		 * @param array   $containers Containers.
		 * @param Context $context    Page being rendered.
		 * @param array   $resolved   Resolved values with their sources.
		 */
		$filtered = apply_filters( 'seosonar_containers', $containers, $context, $resolved );

		return is_array( $filtered ) ? array_merge( $containers, array_intersect_key( $filtered, $containers ) ) : $containers;
	}

	/**
	 * Robots map to a content string.
	 *
	 * @param array $map Robots map.
	 */
	public static function robots_string( array $map ): string {
		$index  = ! isset( $map['index'] ) || $map['index'];
		$follow = ! isset( $map['follow'] ) || $map['follow'];

		$parts = array(
			$index ? 'index' : 'noindex',
			$follow ? 'follow' : 'nofollow',
		);
		foreach ( array( 'noarchive', 'nosnippet', 'noimageindex' ) as $flag ) {
			if ( ! empty( $map[ $flag ] ) ) {
				$parts[] = $flag;
			}
		}
		if ( $index && empty( $map['nosnippet'] ) && empty( $map['noimageindex'] ) ) {
			$parts[] = 'max-image-preview:large';
		}
		return implode( ', ', $parts );
	}
}
