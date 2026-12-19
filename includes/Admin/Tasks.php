<?php
/**
 * The list of SEO tasks of the dashboard (1.0.15): the few things worth
 * doing once on a site, each ticked by SEOsonar itself when it sees it done.
 * Nothing is stored and nothing is written: the list is read from the state
 * of the site each time it is shown.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Identity;
use SEOsonar\Sitemaps;
use SEOsonar\Social;

defined( 'ABSPATH' ) || exit;

/**
 * The tasks of the dashboard.
 */
final class Tasks {

	/**
	 * The tasks this person can act on: one whose screen does not exist on
	 * this site (its module is off) or that they may not open is left out.
	 *
	 * @return array<int,array{id:string,label:string,why:string,done:bool,url:string}>
	 */
	public static function all(): array {
		$identity = Identity::settings();
		$social   = Social::settings();
		$setup    = Setup_Page::state();
		$sitemap  = Sitemaps::state();

		$tasks = array(
			array(
				'id'    => 'setup',
				'slug'  => Setup_Page::SLUG,
				'label' => __( 'Answer the questions of the setup', 'seosonar' ),
				'why'   => __( 'Two minutes: the kind of site, who is behind it, and the main settings are done for you.', 'seosonar' ),
				'done'  => '' !== $setup['kind'],
			),
			array(
				'id'    => 'identity',
				'slug'  => Settings_Page::SLUG . '-identity',
				'label' => __( 'Say who is behind the site', 'seosonar' ),
				'why'   => __( 'Search engines and AI assistants show the name, the logo and the contact of a site they can tie to a person or an organization.', 'seosonar' ),
				'done'  => ! empty( $identity['enabled'] ) && '' !== trim( (string) $identity['name'] ),
			),
			array(
				'id'    => 'sitemap',
				'slug'  => Sitemaps_Page::SLUG,
				'label' => __( 'Give search engines the sitemap', 'seosonar' ),
				'why'   => __( 'The list of your pages, built by SEOsonar and kept up to date, so that none is missed.', 'seosonar' ),
				'done'  => Sitemaps::active() && $sitemap['built'] > 0,
			),
			array(
				'id'    => 'share_image',
				'slug'  => Social_Page::SLUG,
				'label' => __( 'Choose the image shown when a page is shared', 'seosonar' ),
				'why'   => __( 'A link shared without an image is passed over. This one is used by every page that has none of its own.', 'seosonar' ),
				'done'  => (int) $social['image'] > 0,
			),
			array(
				'id'    => 'profiles',
				'slug'  => Social_Page::SLUG,
				'label' => __( 'Add the social profiles of the site', 'seosonar' ),
				'why'   => __( 'LinkedIn, Facebook, YouTube…: search engines use them to know these profiles are yours.', 'seosonar' ),
				'done'  => ! empty( $identity['profiles'] ),
			),
		);
		if ( class_exists( '\SEOsonar\Modules\Gsc\Store' ) ) {
			$tasks[] = array(
				'id'    => 'search_console',
				'slug'  => 'seosonar-gsc',
				'label' => __( 'Connect Google Search Console', 'seosonar' ),
				'why'   => __( 'The searches that bring visitors, and the pages Google shows, read here beside your pages.', 'seosonar' ),
				'done'  => \SEOsonar\Modules\Gsc\Store::connected(),
			);
		}
		if ( class_exists( '\SEOsonar\Modules\Indexnow\Ping' ) ) {
			$tasks[] = array(
				'id'    => 'indexnow',
				'slug'  => 'seosonar-indexnow',
				'label' => __( 'Tell search engines at once about what changes', 'seosonar' ),
				'why'   => __( 'With IndexNow, Bing and others are told the minute a page is published or updated.', 'seosonar' ),
				'done'  => \SEOsonar\Modules\Indexnow\Ping::enabled(),
			);
		}
		if ( class_exists( '\SEOsonar\Modules\Structure\Finder' ) ) {
			$tasks[] = array(
				'id'    => 'key_pages',
				'slug'  => 'seosonar-structure',
				'label' => __( 'Mark the key pages of the site', 'seosonar' ),
				'why'   => __( 'The few pages you most want found. SEOsonar then watches that they stay up to date and that other pages link to them.', 'seosonar' ),
				'done'  => array() !== \SEOsonar\Modules\Structure\Finder::key_ids(),
			);
		}
		if ( class_exists( '\SEOsonar\Modules\Lock\Lock' ) ) {
			$tasks[] = array(
				'id'    => 'lock',
				'slug'  => 'seosonar-lock',
				'label' => __( 'Protect these settings with a password', 'seosonar' ),
				'why'   => __( 'So that nobody changes the SEO of the site by mistake, whatever their account.', 'seosonar' ),
				'done'  => \SEOsonar\Modules\Lock\Lock::enabled(),
			);
		}

		$pages = Settings_Page::pages();
		$out   = array();
		foreach ( $tasks as $task ) {
			if ( ! isset( $pages[ $task['slug'] ] ) || ! Settings_Page::may_open( $task['slug'] ) ) {
				continue;
			}
			$out[] = array(
				'id'    => $task['id'],
				'label' => $task['label'],
				'why'   => $task['why'],
				'done'  => (bool) $task['done'],
				'url'   => Settings_Page::url( $task['slug'] ),
			);
		}
		return $out;
	}

	/**
	 * Prints the card: what is left to do first, what is done folded under it.
	 */
	public static function render(): void {
		$tasks = self::all();
		if ( empty( $tasks ) ) {
			return;
		}
		$done = array_values( array_filter( $tasks, static function ( $task ) { return $task['done']; } ) );
		$left = array_values( array_filter( $tasks, static function ( $task ) { return ! $task['done']; } ) );
		$all  = count( $tasks );
		$part = (int) round( 100 * count( $done ) / $all );

		echo '<section class="nx-card nx-tasks' . ( empty( $left ) ? ' is-complete' : '' ) . '" data-nx-tasks>';
		echo '<div class="nx-tasks-head"><h2>' . esc_html__( 'Your SEO tasks', 'seosonar' ) . '</h2>';
		/* translators: 1: tasks done, 2: tasks in all. */
		echo '<span class="nx-tasks-count">' . esc_html( sprintf( __( '%1$s of %2$s done', 'seosonar' ), number_format_i18n( count( $done ) ), number_format_i18n( $all ) ) ) . '</span></div>';
		echo '<div class="nx-tasks-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $part ) . '"><span style="width:' . esc_attr( (string) $part ) . '%"></span></div>';

		if ( empty( $left ) ) {
			echo '<p class="nx-tasks-all">' . esc_html__( 'Everything is done. SEOsonar ticks these by itself, and will tell you here if one comes undone.', 'seosonar' ) . '</p>';
		} else {
			echo '<ul class="nx-tasks-list">';
			foreach ( $left as $task ) {
				echo '<li class="nx-task" data-nx-task="' . esc_attr( $task['id'] ) . '"><span class="nx-task-mark" aria-hidden="true"></span>';
				echo '<span class="nx-task-text"><strong>' . esc_html( $task['label'] ) . '</strong><span>' . esc_html( $task['why'] ) . '</span></span>';
				echo '<a class="button button-secondary" href="' . esc_url( $task['url'] ) . '">' . esc_html__( 'Do it', 'seosonar' ) . '<span class="screen-reader-text">: ' . esc_html( $task['label'] ) . '</span></a></li>';
			}
			echo '</ul>';
		}
		if ( ! empty( $done ) ) {
			/* translators: %s: number of tasks. */
			echo '<details class="nx-tasks-done"><summary>' . esc_html( sprintf( _n( '%s task done', '%s tasks done', count( $done ), 'seosonar' ), number_format_i18n( count( $done ) ) ) ) . '</summary><ul class="nx-tasks-list">';
			foreach ( $done as $task ) {
				echo '<li class="nx-task is-done" data-nx-task="' . esc_attr( $task['id'] ) . '"><span class="nx-task-mark" aria-hidden="true"></span>';
				echo '<span class="nx-task-text"><strong>' . esc_html( $task['label'] ) . '</strong></span>';
				echo '<a href="' . esc_url( $task['url'] ) . '">' . esc_html__( 'Open', 'seosonar' ) . '<span class="screen-reader-text">: ' . esc_html( $task['label'] ) . '</span></a></li>';
			}
			echo '</ul></details>';
		}
		echo '</section>';
	}
}
