<?php
/**
 * Import: carries the data of a source into SEOsonar, a few items at a
 * time, so a large site never runs out of time.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Import;

use SEOsonar\Meta_Store;
use SEOsonar\Modules\Redirects\Rules;
use SEOsonar\Settings;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The import, step by step.
 */
final class Runner {

	const STATE   = 'seosonar_import';
	const REPORT  = 'seosonar_import_report';
	const BATCH   = 100;
	const MAX_ROW = 5000;

	/**
	 * Why a page or a term was left as it was.
	 */
	const WHY = array( 'nothing', 'kept', 'gone' );

	/**
	 * Where the import stands.
	 *
	 * @return array{source:string,replace:bool,phase:string,after:int,done:int,total:int,counts:array<string,int>,finished_at:int}
	 */
	public static function state(): array {
		$stored = Store::get( self::STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$counts = isset( $stored['counts'] ) && is_array( $stored['counts'] ) ? $stored['counts'] : array();
		$clean  = array();
		foreach ( array( 'posts', 'terms', 'templates', 'redirects', 'kept' ) as $key ) {
			$clean[ $key ] = isset( $counts[ $key ] ) ? max( 0, (int) $counts[ $key ] ) : 0;
		}
		return array(
			'source'      => isset( $stored['source'] ) && isset( Sources::all()[ $stored['source'] ] ) ? (string) $stored['source'] : '',
			'replace'     => ! empty( $stored['replace'] ),
			'phase'       => isset( $stored['phase'] ) && in_array( $stored['phase'], array( 'ready', 'posts', 'terms', 'templates', 'redirects', 'done' ), true ) ? $stored['phase'] : 'done',
			'after'       => isset( $stored['after'] ) ? max( 0, (int) $stored['after'] ) : 0,
			'done'        => isset( $stored['done'] ) ? max( 0, (int) $stored['done'] ) : 0,
			'total'       => isset( $stored['total'] ) ? max( 0, (int) $stored['total'] ) : 0,
			'counts'      => $clean,
			'finished_at' => isset( $stored['finished_at'] ) ? (int) $stored['finished_at'] : 0,
		);
	}

	/**
	 * Chooses a source: nothing is imported yet.
	 *
	 * @param string $source  Source.
	 * @param bool   $replace True to replace what SEOsonar already holds.
	 */
	public static function prepare( string $source, bool $replace ): void {
		if ( ! isset( Sources::all()[ $source ] ) ) {
			self::cancel();
			return;
		}
		$counts = Sources::counts( $source );
		Store::delete( self::REPORT );
		Store::set(
			self::STATE,
			array(
				'source'  => $source,
				'replace' => $replace,
				'phase'   => 'ready',
				'after'   => 0,
				'done'    => 0,
				'total'   => $counts['posts'] + $counts['terms'] + $counts['templates'] + $counts['redirects'],
				'counts'  => array(),
			),
			false
		);
	}

	/**
	 * Forgets the chosen source.
	 */
	public static function cancel(): void {
		Store::delete( self::STATE );
		Store::delete( self::REPORT );
	}

	/*
	 * What was left as it was, and why.
	 */

	/**
	 * The report of the last import: counts per reason, and the items.
	 *
	 * @return array{source:string,why:array<string,array<string,int>>,rows:array<int,array{type:string,item:string,name:string,code:int,why:string}>,more:int}
	 */
	public static function report(): array {
		$stored = Store::get( self::REPORT, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$why    = array();
		foreach ( array( 'posts', 'terms', 'templates', 'redirects' ) as $group ) {
			$why[ $group ] = array();
			foreach ( isset( $stored['why'][ $group ] ) && is_array( $stored['why'][ $group ] ) ? $stored['why'][ $group ] : array() as $reason => $count ) {
				if ( is_string( $reason ) && '' !== $reason ) {
					$why[ $group ][ $reason ] = max( 0, (int) $count );
				}
			}
		}
		$rows = array();
		foreach ( isset( $stored['rows'] ) && is_array( $stored['rows'] ) ? $stored['rows'] : array() as $row ) {
			if ( is_array( $row ) && isset( $row['type'], $row['item'], $row['why'] ) && in_array( $row['type'], array( 'post', 'term', 'template', 'redirect' ), true ) ) {
				$rows[] = array(
					'type' => (string) $row['type'],
					'item' => (string) $row['item'],
					'name' => isset( $row['name'] ) ? (string) $row['name'] : '',
					'code' => isset( $row['code'] ) ? (int) $row['code'] : 0,
					'why'  => (string) $row['why'],
				);
			}
		}
		return array(
			'source' => isset( $stored['source'] ) && is_string( $stored['source'] ) ? $stored['source'] : '',
			'why'    => $why,
			'rows'   => $rows,
			'more'   => isset( $stored['more'] ) ? max( 0, (int) $stored['more'] ) : 0,
		);
	}

	/**
	 * Adds the items left during one step to the report.
	 *
	 * @param string $source Source.
	 * @param array  $left   Items: group, reason and row.
	 */
	private static function remember( string $source, array $left ): void {
		if ( empty( $left ) ) {
			return;
		}
		$report           = self::report();
		$report['source'] = $source;
		foreach ( $left as $one ) {
			$group = $one['group'];
			$why   = $one['why'];
			$report['why'][ $group ][ $why ] = ( $report['why'][ $group ][ $why ] ?? 0 ) + 1;
			if ( count( $report['rows'] ) < self::MAX_ROW ) {
				$report['rows'][] = $one['row'];
			} else {
				++$report['more'];
			}
		}
		Store::set( self::REPORT, $report, false );
	}

	/**
	 * Why a page or a term was left as it was.
	 *
	 * @param bool  $exists Whether it still exists.
	 * @param array $row    What the source holds for it.
	 */
	private static function why( bool $exists, array $row ): string {
		if ( ! $exists ) {
			return 'gone';
		}
		return empty( $row ) ? 'nothing' : 'kept';
	}

	/**
	 * One line of the report for a template, or the separator, of the
	 * other plugin that was left because SEOsonar has its own.
	 *
	 * @param string $key   "separator", or the kind of content: "post:page", "tax:category".
	 * @param string $field title or description; empty for the separator.
	 * @param string $value What the other plugin has there, in the words of SEOsonar.
	 * @return array{group:string,why:string,row:array<string,mixed>}
	 */
	private static function template_left( string $key, string $field, string $value ): array {
		return array(
			'group' => 'templates',
			'why'   => 'kept',
			'row'   => array(
				'type' => 'template',
				'item' => Settings::clean_text( '' !== $field ? $key . ' ' . $field : $key, 120 ),
				'name' => Settings::clean_text( $value, 300 ),
				'code' => 0,
				'why'  => 'kept',
			),
		);
	}

	/**
	 * Writes what a source holds for one post or term. Without
	 * "replace", a value SEOsonar already holds is never changed.
	 *
	 * @param string $type    post or term.
	 * @param int    $id      Object ID.
	 * @param array  $row     Values, from Sources::row().
	 * @param bool   $replace Replace what is there.
	 * @return bool True when something was written.
	 */
	public static function apply( string $type, int $id, array $row, bool $replace ): bool {
		if ( empty( $row ) ) {
			return false;
		}
		$now  = Meta_Store::get( $type, $id );
		$save = array();
		foreach ( array( 'title', 'description', 'canonical' ) as $field ) {
			if ( isset( $row[ $field ] ) && ( $replace || '' === $now[ $field ] ) ) {
				$save[ $field ] = $row[ $field ];
			}
		}
		if ( ( isset( $row['index'] ) || isset( $row['follow'] ) ) && ( $replace || empty( $now['robots'] ) ) ) {
			$robots = $replace ? array() : $now['robots'];
			foreach ( array( 'index', 'follow' ) as $field ) {
				if ( isset( $row[ $field ] ) ) {
					$robots[ $field ] = (bool) $row[ $field ];
				}
			}
			$save['robots'] = $robots;
		}
		$extra   = $now['extra'];
		$changed = false;
		foreach ( array( 'keyphrase', 'social_title', 'social_description', 'social_image' ) as $field ) {
			if ( isset( $row[ $field ] ) && ( $replace || ! isset( $extra[ $field ] ) || '' === (string) $extra[ $field ] ) ) {
				$extra[ $field ] = $row[ $field ];
				$changed         = true;
			}
		}
		// The title is the one of the other plugin: it is shown as it was there, with or without the name of the site.
		// Without "Replace", a tick set here by hand is never taken off.
		if ( isset( $save['title'] ) ) {
			$plain = ! empty( $row['plain_title'] );
			if ( $plain && ! Meta_Store::no_site_name( $now ) ) {
				$extra[ Meta_Store::NO_SITE_NAME ] = '1';
				$changed                           = true;
			} elseif ( ! $plain && $replace && Meta_Store::no_site_name( $now ) ) {
				$extra[ Meta_Store::NO_SITE_NAME ] = '';
				$changed                           = true;
			}
		}
		// The related keyphrases go as a set: filled when SEOsonar has none, or all replaced.
		if ( ! empty( $row['related'] ) && is_array( $row['related'] ) ) {
			$none = true;
			foreach ( Meta_Store::related_keys() as $key ) {
				$none = $none && ( ! isset( $extra[ $key ] ) || '' === (string) $extra[ $key ] );
			}
			if ( $replace || $none ) {
				foreach ( Meta_Store::related_keys() as $index => $key ) {
					$extra[ $key ] = isset( $row['related'][ $index ] ) ? (string) $row['related'][ $index ] : '';
				}
				$changed = true;
			}
		}
		if ( $changed ) {
			$save['extra'] = $extra;
		}
		if ( empty( $save ) ) {
			return false;
		}
		Meta_Store::save( $type, $id, $save );
		return true;
	}

	/**
	 * Does one step of the import.
	 *
	 * @param bool $restart True for the first step of a click.
	 * @return array State after the step.
	 */
	public static function step( bool $restart = false ): array {
		$state = self::state();
		if ( '' === $state['source'] ) {
			return $state;
		}
		if ( $restart || 'ready' === $state['phase'] ) {
			$state['phase']  = 'posts';
			$state['after']  = 0;
			$state['done']   = 0;
			$state['counts'] = array( 'posts' => 0, 'terms' => 0, 'templates' => 0, 'redirects' => 0, 'kept' => 0 );
			Store::delete( self::REPORT );
		}
		$left    = array();
		$source  = $state['source'];
		$replace = $state['replace'];

		switch ( $state['phase'] ) {
			case 'posts':
				$ids = Sources::post_ids( $source, $state['after'], self::BATCH );
				foreach ( $ids as $id ) {
					$post   = get_post( $id );
					$exists = $post instanceof \WP_Post && 'revision' !== $post->post_type;
					$row    = $exists ? Sources::row( $source, 'post', $id ) : array();
					if ( $exists && self::apply( 'post', $id, $row, $replace ) ) {
						++$state['counts']['posts'];
					} else {
						++$state['counts']['kept'];
						$left[] = array(
							'group' => 'posts',
							'why'   => self::why( $exists, $row ),
							'row'   => array(
								'type' => 'post',
								'item' => (string) (int) $id,
								'name' => $exists ? (string) $post->post_title : '',
								'code' => 0,
								'why'  => self::why( $exists, $row ),
							),
						);
					}
					++$state['done'];
				}
				if ( count( $ids ) < self::BATCH ) {
					$state['phase'] = 'terms';
					$state['after'] = 0;
				} else {
					$state['after'] = (int) end( $ids );
				}
				break;

			case 'terms':
				$refs = array_slice( Sources::term_refs( $source ), $state['after'], self::BATCH );
				foreach ( $refs as $ref ) {
					list( $group, $id ) = array_pad( explode( ':', $ref, 2 ), 2, '0' );
					$term               = get_term( (int) $id );
					$exists             = $term instanceof \WP_Term && ( '' === $group || $group === $term->taxonomy );
					$row                = $exists ? Sources::row( $source, 'term', (int) $id, $term->taxonomy ) : array();
					if ( $exists && self::apply( 'term', (int) $id, $row, $replace ) ) {
						++$state['counts']['terms'];
					} else {
						++$state['counts']['kept'];
						$left[] = array(
							'group' => 'terms',
							'why'   => self::why( $exists, $row ),
							'row'   => array(
								'type' => 'term',
								'item' => ( '' !== $group ? $group : ( $exists ? $term->taxonomy : '' ) ) . ':' . (int) $id,
								'name' => $exists ? (string) $term->name : '',
								'code' => 0,
								'why'  => self::why( $exists, $row ),
							),
						);
					}
					++$state['done'];
				}
				$state['after'] += self::BATCH;
				if ( count( $refs ) < self::BATCH ) {
					$state['phase'] = 'templates';
					$state['after'] = 0;
				}
				break;

			case 'templates':
				$theirs  = 'redirection' === $source ? array( 'separator' => '', 'types' => array() ) : Sources::settings( $source );
				$ours    = Settings::all();
				$default = Settings::defaults();
				$update  = array();
				if ( '' !== $theirs['separator'] && ( $replace || $ours['separator'] === $default['separator'] ) && $theirs['separator'] !== $ours['separator'] ) {
					$update['separator'] = $theirs['separator'];
					++$state['counts']['templates'];
				} elseif ( '' !== $theirs['separator'] && $theirs['separator'] !== $ours['separator'] ) {
					// Ours was chosen here and "Replace" is not ticked: theirs is left, and said (0.75.0: it was left without a word).
					++$state['counts']['kept'];
					$left[] = self::template_left( 'separator', '', $theirs['separator'] );
				}
				foreach ( $theirs['types'] as $key => $fields ) {
					$mine = isset( $ours['types'][ $key ] ) && is_array( $ours['types'][ $key ] ) ? $ours['types'][ $key ] : array();
					$put  = array();
					foreach ( $fields as $field => $value ) {
						if ( $replace || ! isset( $mine[ $field ] ) || '' === (string) $mine[ $field ] ) {
							$put[ $field ] = $value;
						} elseif ( (string) $mine[ $field ] !== (string) $value ) {
							// SEOsonar has its own template there: theirs is left, and said. One that says the same is not a loss.
							++$state['counts']['kept'];
							$left[] = self::template_left( (string) $key, (string) $field, (string) $value );
						}
					}
					if ( ! empty( $put ) ) {
						$update['types'][ $key ] = $put;
						++$state['counts']['templates'];
					}
				}
				if ( ! empty( $update ) ) {
					Settings::update( $update );
				}
				$state['done']  = min( $state['total'], $state['done'] + count( $theirs['types'] ) + ( '' !== $theirs['separator'] ? 1 : 0 ) );
				$state['phase'] = 'redirects';
				break;

			case 'redirects':
				Rules::install();
				foreach ( Sources::redirects( $source ) as $rule ) {
					$done = Rules::ready() ? Rules::save( $rule + array( 'origin' => Rules::IMPORT, 'replace' => $replace ) ) : new \WP_Error( 'none' );
					if ( is_wp_error( $done ) ) {
						++$state['counts']['kept'];
						$message = Settings::clean_text( $done->get_error_message(), 200 );
						$left[]  = array(
							'group' => 'redirects',
							'why'   => $message,
							'row'   => array(
								'type' => 'redirect',
								'item' => Settings::clean_text( $rule['source'], 300 ),
								'name' => 410 === (int) $rule['code'] ? '' : Settings::clean_text( $rule['target'], 300 ),
								'code' => (int) $rule['code'],
								'why'  => $message,
							),
						);
					} else {
						++$state['counts']['redirects'];
					}
					++$state['done'];
				}
				$state['phase']       = 'done';
				$state['done']        = $state['total'];
				$state['finished_at'] = time();
				// The proof given to replace what is stored was for this run (1.3.6): once it is done, starting the
				// import again without choosing the source again, and confirming again, only fills what is empty.
				$state['replace']     = false;
				// What was waiting in WPBakery's panel is counted again.
				Store::delete_temp( \SEOsonar\Wpbakery_Seo::TEMP );
				break;
		}
		self::remember( $source, $left );
		Store::set( self::STATE, $state, false );
		return $state;
	}
}
