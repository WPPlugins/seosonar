<?php
/**
 * Schema: the structured data of a page, built from its choice.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Schema;

use SEOsonar\Context;
use SEOsonar\Identity;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Turns what a page holds into JSON-LD nodes. A field left empty takes
 * the value of the page when it has one (its title, its description,
 * its image…). A schema that lacks a field Google needs is not printed:
 * a half-filled one would only earn a warning in Search Console.
 */
final class Graph {

	/**
	 * Settings of the module.
	 *
	 * @return array{defaults:array<string,string>}
	 */
	public static function settings(): array {
		$stored   = Settings::module( 'schema', array( 'defaults' => array( 'post' => 'Article/BlogPosting' ) ) );
		$defaults = array();
		foreach ( is_array( $stored['defaults'] ) ? $stored['defaults'] : array() as $post_type => $choice ) {
			if ( is_string( $post_type ) && is_string( $choice ) && '' !== self::split( $choice )[0] ) {
				$defaults[ $post_type ] = $choice;
			}
		}
		return array( 'defaults' => $defaults );
	}

	/**
	 * A default as stored, "Type" or "Type/Subtype", split in two. Empty
	 * when it names no known type.
	 *
	 * @param string $choice Stored choice.
	 * @return array{0:string,1:string}
	 */
	public static function split( string $choice ): array {
		$parts = explode( '/', $choice, 2 );
		$type  = Types::get( $parts[0] );
		if ( null === $type ) {
			return array( '', '' );
		}
		$sub = '';
		if ( ! empty( $type['subtypes'] ) ) {
			$sub = isset( $parts[1] ) && isset( $type['subtypes'][ $parts[1] ] ) ? $parts[1] : (string) array_key_first( $type['subtypes'] );
		}
		return array( $parts[0], $sub );
	}

	/**
	 * The default of a content type, as an item. Null when there is none.
	 *
	 * @param string $post_type Content type.
	 */
	public static function default_item( string $post_type ): ?array {
		$choice = self::settings()['defaults'][ $post_type ] ?? '';
		list( $type, $sub ) = self::split( $choice );
		if ( '' === $type || ! isset( Types::offered( $post_type )[ $type ] ) ) {
			return null;
		}
		return array(
			'type'    => $type,
			'subtype' => $sub,
			'fields'  => array(),
		);
	}

	/**
	 * The schemas that apply to a page: its own, its default, or none.
	 *
	 * @param \WP_Post $post Page.
	 * @param array    $data What it holds, when already read.
	 * @return array[] Items.
	 */
	public static function items( \WP_Post $post, ?array $data = null ): array {
		$data = null === $data ? Data::get( (int) $post->ID ) : $data;
		if ( 'none' === $data['mode'] ) {
			return array();
		}
		if ( 'custom' === $data['mode'] ) {
			return $data['items'];
		}
		$default = self::default_item( (string) $post->post_type );
		if ( null !== $default ) {
			/**
			 * Filters the default schema of a page: the one of its content type.
			 * The news sitemap uses it to name an article as a news article.
			 * Only another kind of the same type is taken.
			 *
			 * @param array    $default type, subtype, fields.
			 * @param \WP_Post $post    Page.
			 */
			$changed = apply_filters( 'seosonar_schema_default_item', $default, $post );
			$type    = Types::get( $default['type'] );
			if ( is_array( $changed ) && isset( $changed['type'], $changed['subtype'] ) && $changed['type'] === $default['type'] && is_string( $changed['subtype'] ) && isset( $type['subtypes'][ $changed['subtype'] ] ) ) {
				$default['subtype'] = $changed['subtype'];
			}
		}
		return null === $default ? array() : array( $default );
	}

	/**
	 * What fills an empty field, for this page.
	 *
	 * @param string   $auto        Name of the value.
	 * @param \WP_Post $post        Page.
	 * @param string   $url         Public address of the page.
	 * @param string   $description Meta description of the page.
	 * @param int      $image       ID of the main image of the page.
	 * @return string Empty when the page has none.
	 */
	private static function auto( string $auto, \WP_Post $post, string $url, string $description, int $image ): string {
		switch ( $auto ) {
			case 'title':
				return Settings::clean_text( \SEOsonar\Tokens::plain( get_the_title( $post ) ), 300 );
			case 'description':
				return '' !== $description ? $description : Settings::clean_text( (string) $post->post_excerpt, 500 );
			case 'image':
				return $image > 0 ? (string) Social::image( $image )['url'] : '';
			case 'author':
				return Settings::clean_text( (string) get_the_author_meta( 'display_name', (int) $post->post_author ), 120 );
			case 'published':
				$date = get_post_datetime( $post, 'date' );
				return $date instanceof \DateTimeImmutable ? $date->format( 'c' ) : '';
			case 'modified':
				$date = get_post_datetime( $post, 'modified' );
				return $date instanceof \DateTimeImmutable ? $date->format( 'c' ) : '';
			case 'url':
				return $url;
			case 'owner':
				$name = Identity::name();
				return '' !== $name ? $name : Settings::site_name();
			case 'home':
				$home = Identity::home();
				return '' !== $home ? $home : (string) Resolver::public_url( home_url( '/' ) );
			case 'site':
				return Settings::site_name();
		}
		return '';
	}

	/**
	 * A stored value as it is written in the structured data.
	 *
	 * @param array        $field Description of the field.
	 * @param string|array $value Stored value.
	 * @return mixed Null when there is nothing to write.
	 */
	private static function out( array $field, $value ) {
		$kind = isset( $field['kind'] ) ? (string) $field['kind'] : 'text';
		switch ( $kind ) {
			case 'image':
				$url = wp_get_attachment_image_url( (int) $value, 'full' );
				return is_string( $url ) && '' !== $url ? $url : null;
			case 'datetime':
				$date = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', (string) $value, wp_timezone() );
				return $date instanceof \DateTimeImmutable ? $date->format( 'c' ) : null;
			case 'duration':
				$minutes = (int) $value;
				return 'PT' . ( $minutes >= 60 ? intdiv( $minutes, 60 ) . 'H' : '' ) . ( 0 !== $minutes % 60 ? ( $minutes % 60 ) . 'M' : '' );
			case 'clock':
				$parts   = array_map( 'intval', explode( ':', (string) $value ) );
				$seconds = 3 === count( $parts ) ? $parts[0] * 3600 + $parts[1] * 60 + $parts[2] : $parts[0] * 60 + $parts[1];
				return 'PT' . ( $seconds >= 3600 ? intdiv( $seconds, 3600 ) . 'H' : '' ) . ( $seconds % 3600 >= 60 ? intdiv( $seconds % 3600, 60 ) . 'M' : '' ) . ( 0 !== $seconds % 60 ? ( $seconds % 60 ) . 'S' : '' );
			case 'check':
				return isset( $field['value'] ) ? (string) $field['value'] : true;
			case 'lines':
				$list = array();
				foreach ( (array) $value as $line ) {
					$list[] = empty( $field['item'] ) ? (string) $line : array(
						'@type'                                         => (string) $field['item'],
						( isset( $field['item_key'] ) ? (string) $field['item_key'] : 'name' ) => (string) $line,
					);
				}
				return empty( $list ) ? null : $list;
		}
		return '' === $value ? null : $value;
	}

	/**
	 * Writes a value at its path, making the nested objects on the way.
	 *
	 * @param array  $node  Node.
	 * @param string $path  Dotted path.
	 * @param mixed  $value Value.
	 * @param array  $nest  Path => @type of the nested objects.
	 */
	private static function put( array &$node, string $path, $value, array $nest ): void {
		if ( '' === $path ) {
			return;
		}
		$keys  = explode( '.', $path );
		$last  = array_pop( $keys );
		$here  = &$node;
		$trail = '';
		foreach ( $keys as $key ) {
			$trail = '' === $trail ? $key : $trail . '.' . $key;
			if ( ! isset( $here[ $key ] ) || ! is_array( $here[ $key ] ) ) {
				$here[ $key ] = isset( $nest[ $trail ] ) ? array( '@type' => $nest[ $trail ] ) : array();
			}
			$here = &$here[ $key ];
		}
		$here[ $last ] = $value;
		unset( $here );
	}

	/**
	 * One schema of a page: its node, and what it lacks for Google.
	 *
	 * @param array    $item        Item: type, subtype, fields.
	 * @param \WP_Post $post        Page.
	 * @param string   $url         Public address of the page.
	 * @param string   $description Meta description of the page.
	 * @param int      $image       ID of the main image of the page.
	 * @param int      $index       Place of the schema on the page, from 1.
	 * @return array{node:array,missing:string[]}
	 */
	public static function build( array $item, \WP_Post $post, string $url, string $description, int $image, int $index ): array {
		$type = Types::get( $item['type'] ?? '' );
		if ( null === $type ) {
			return array(
				'node'    => array(),
				'missing' => array(),
			);
		}
		$stored = isset( $item['fields'] ) && is_array( $item['fields'] ) ? $item['fields'] : array();
		$nest   = isset( $type['nest'] ) && is_array( $type['nest'] ) ? $type['nest'] : array();
		$node   = array(
			'@context' => 'https://schema.org',
			'@type'    => '' !== ( $item['subtype'] ?? '' ) ? (string) $item['subtype'] : (string) $item['type'],
			'@id'      => $url . '#schema-' . $index,
		);
		$filled = array();

		foreach ( $type['fields'] as $field ) {
			$key   = (string) $field['key'];
			$value = $stored[ $key ] ?? '';
			if ( 'list' === $field['kind'] ) {
				$rows  = array();
				$needs = isset( $field['needs'] ) && is_array( $field['needs'] ) ? $field['needs'] : array();
				foreach ( is_array( $value ) ? $value : array() as $row ) {
					if ( count( array_intersect_key( $row, array_flip( $needs ) ) ) < count( $needs ) ) {
						continue; // A question without its answer is no question at all.
					}
					$one = array( '@type' => (string) $field['item'] );
					foreach ( $field['fields'] as $sub ) {
						if ( isset( $row[ $sub['key'] ] ) ) {
							$written = self::out( $sub, $row[ $sub['key'] ] );
							if ( null !== $written ) {
								self::put( $one, (string) $sub['path'], $written, isset( $field['nest'] ) ? $field['nest'] : array() );
							}
						}
					}
					$rows[] = $one;
				}
				if ( ! empty( $rows ) ) {
					self::put( $node, (string) $field['path'], $rows, $nest );
					$filled[ $key ] = true;
				}
				continue;
			}
			if ( '' === $value || array() === $value ) {
				$value = isset( $field['auto'] ) ? self::auto( (string) $field['auto'], $post, $url, $description, $image ) : '';
				if ( '' === $value ) {
					continue;
				}
				$written = 'image' === $field['kind'] ? $value : ( in_array( $field['kind'], array( 'date', 'datetime' ), true ) ? $value : self::out( $field, $value ) );
				if ( 'date' === $field['kind'] ) {
					$written = substr( $value, 0, 10 );
				}
			} else {
				$written = self::out( $field, $value );
			}
			if ( null === $written ) {
				continue;
			}
			$filled[ $key ] = true;
			self::put( $node, (string) $field['path'], $written, $nest );
		}

		self::finish( $node, (string) $item['type'], $stored, $url );

		$missing = array();
		foreach ( isset( $type['required'] ) && is_array( $type['required'] ) ? $type['required'] : array() as $need ) {
			if ( empty( $filled[ $need ] ) ) {
				$field     = Types::field( $type, (string) $need );
				$missing[] = null !== $field ? (string) $field['label'] : (string) $need;
			}
		}

		/**
		 * Filters one schema node of a page.
		 *
		 * @param array    $node Node.
		 * @param array    $item What the page holds for it.
		 * @param \WP_Post $post Page.
		 */
		$node = apply_filters( 'seosonar_schema_node', $node, $item, $post );
		return array(
			'node'    => is_array( $node ) ? $node : array(),
			'missing' => $missing,
		);
	}

	/**
	 * What a type needs beyond its fields.
	 *
	 * @param array  $node   Node.
	 * @param string $type   Type key.
	 * @param array  $stored Stored values.
	 * @param string $url    Public address of the page.
	 */
	private static function finish( array &$node, string $type, array $stored, string $url ): void {
		if ( ! isset( $node['url'] ) && 'ProfilePage' !== $type ) {
			$node['url'] = $url;
		}
		if ( 'Article' === $type ) {
			$node['mainEntityOfPage'] = $url;
			$identity                 = Identity::settings();
			$node['publisher']        = ! empty( $identity['enabled'] ) && '' !== Identity::name() && '' !== Identity::home()
				? array( '@id' => Identity::home() . '#identity' )
				: array(
					'@type' => 'Organization',
					'name'  => Settings::site_name(),
				);
		}
		if ( 'Event' === $type ) {
			$online = isset( $stored['online'] ) ? (string) $stored['online'] : '';
			$mode   = isset( $stored['mode'] ) ? (string) $stored['mode'] : '';
			$place  = isset( $node['location'] ) && is_array( $node['location'] ) ? $node['location'] : null;
			if ( '' !== $online ) {
				$virtual = array(
					'@type' => 'VirtualLocation',
					'url'   => $online,
				);
				if ( 'https://schema.org/OnlineEventAttendanceMode' === $mode || null === $place ) {
					$node['location'] = $virtual;
				} else {
					$node['location'] = array( $place, $virtual );
				}
				if ( '' === $mode ) {
					$node['eventAttendanceMode'] = null === $place ? 'https://schema.org/OnlineEventAttendanceMode' : 'https://schema.org/MixedEventAttendanceMode';
				}
			}
		}
	}

	/**
	 * Every schema of a page, built.
	 *
	 * @param \WP_Post $post        Page.
	 * @param string   $url         Public address of the page.
	 * @param string   $description Meta description of the page.
	 * @param int      $image       ID of the main image of the page.
	 * @param array    $data        What it holds, when already read.
	 * @return array<int,array{type:string,label:string,node:array,missing:string[]}>
	 */
	public static function page( \WP_Post $post, string $url, string $description, int $image, ?array $data = null ): array {
		$out = array();
		foreach ( self::items( $post, $data ) as $index => $item ) {
			$type  = Types::get( $item['type'] );
			$built = self::build( $item, $post, $url, $description, $image, $index + 1 );
			if ( null === $type || empty( $built['node'] ) ) {
				continue;
			}
			$label = (string) $type['label'];
			if ( '' !== ( $item['subtype'] ?? '' ) && isset( $type['subtypes'][ $item['subtype'] ] ) && $item['subtype'] !== $item['type'] ) {
				$label = (string) $type['subtypes'][ $item['subtype'] ];
			}
			$out[] = array(
				'type'    => (string) $item['type'],
				'label'   => $label,
				'node'    => $built['node'],
				'missing' => $built['missing'],
			);
		}
		return $out;
	}

	/**
	 * Adds the schemas of a page to what its head prints.
	 *
	 * @param mixed $containers Containers of the page.
	 * @param mixed $context    The page.
	 * @param mixed $resolved   Resolved values.
	 * @return mixed
	 */
	public static function containers( $containers, $context, $resolved = array() ) {
		if ( ! is_array( $containers ) || ! $context instanceof Context || ! $context->object instanceof \WP_Post || ! in_array( $context->kind, array( 'singular', 'home', 'posts_page' ), true ) ) {
			return $containers;
		}
		$post = $context->object;
		if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password || (int) $context->paged > 1 ) {
			return $containers;
		}
		$url         = isset( $resolved['canonical']['value'] ) && is_string( $resolved['canonical']['value'] ) && '' !== $resolved['canonical']['value'] ? $resolved['canonical']['value'] : (string) Resolver::public_url( (string) get_permalink( $post ) );
		$description = isset( $resolved['description']['value'] ) && is_string( $resolved['description']['value'] ) ? $resolved['description']['value'] : '';
		$nodes       = array();
		foreach ( self::page( $post, $url, $description, $context->main_image_id() ) as $schema ) {
			if ( empty( $schema['missing'] ) ) {
				$nodes[] = $schema['node'];
			}
		}
		if ( ! empty( $nodes ) ) {
			$containers['jsonld'] = array_merge( isset( $containers['jsonld'] ) && is_array( $containers['jsonld'] ) ? $containers['jsonld'] : array(), $nodes );
		}
		return $containers;
	}
}
