<?php
/**
 * Uninstall. SEOsonar keeps all its data in tables of its own, so there
 * is nothing to look for in the tables of WordPress: the secrets are
 * removed from the plugin's own storage, always, and the tables
 * themselves are dropped when the owner asked for the data to go.
 *
 * On a multisite network the same cleaning runs for every site, so no
 * other site keeps a key, a sealed password or a table behind.
 *
 * @package SEOsonar
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

/**
 * Removes SEOsonar from one site: its scheduled work, the secrets in its
 * storage (always), the files it wrote outside the database, and, when the
 * owner asked for the data to go, every table of its own. A closure, so the
 * file stays safe to include more than once without declaring a function of
 * its own. It reads $wpdb, whose prefix points at the site being cleaned.
 */
$seosonar_clean_site = function () {
	global $wpdb;

	// The background tasks: WordPress keeps their schedule, per site.
	foreach ( array( 'seosonar_license_daily', 'seosonar_sitemaps_daily', 'seosonar_sitemaps_refresh', 'seosonar_gsc_daily', 'seosonar_gsc_run', 'seosonar_links_weekly', 'seosonar_links_run', 'seosonar_links_confirm_soon', 'seosonar_pagespeed_weekly', 'seosonar_pagespeed_run', 'seosonar_indexnow_send', 'seosonar_llms_build', 'seosonar_autopilot_tick', 'seosonar_ranks_daily', 'seosonar_ranks_run', 'seosonar_sentinel_daily', 'seosonar_sentinel_run', 'seosonar_reports_daily', 'seosonar_outlinks_weekly', 'seosonar_outlinks_run', 'seosonar_altai_tick', 'seosonar_depth_weekly' ) as $seosonar_hook ) {
		wp_clear_scheduled_hook( $seosonar_hook );
	}

	$seosonar_store = $wpdb->prefix . 'seosonar_store';
	$seosonar_shown = $wpdb->suppress_errors( true );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read once on uninstall.
	$seosonar_settings = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE name = %s', $seosonar_store, 'settings' ) ), true );

	// Secrets never outlive the plugin: the keys of the AI services, the key
	// that reads Search Console, the licence of the Pro edition (its place on
	// the licence server is freed from the account on nuxwp.com, or by "Remove
	// from this site" before deleting), and the secret shared with a separate
	// front (1.4.0: it was left behind), and the user and sealed password the
	// sentinel signs in with on a password-protected site (1.9.1). Neither does
	// anything that was only remembered for a while.
	// The lock is kept with the settings, on purpose: its password and its
	// recovery answers are stored as one-way prints, never in clear, and a lock
	// that left with the files would be opened by deleting the plugin and
	// installing it again. It goes with everything else when "delete data on
	// uninstall" is on.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE name IN ( %s, %s, %s, %s, %s, %s, %s ) OR name LIKE %s', $seosonar_store, 'ai_keys', 'seosonar_sentinel_settings', 'gsc_key', 'pagespeed_key', 'license', 'license_auto', 'front_secret', $wpdb->esc_like( 't:' ) . '%' ) );

	if ( is_array( $seosonar_settings ) && ! empty( $seosonar_settings['delete_data_on_uninstall'] ) ) {
		// Every table of the plugin, the storage itself last.
		foreach ( array( 'meta', 'scores', 'links', 'gsc', 'redirects', '404', 'schema', 'ranks', 'sentinel', 'outlinks', 'log', 'autopilot', 'store' ) as $seosonar_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping the plugin's own tables on uninstall.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'seosonar_' . $seosonar_table ) );
		}

		// The sitemap files.
		$seosonar_uploads = wp_upload_dir();
		if ( is_array( $seosonar_uploads ) && ! empty( $seosonar_uploads['basedir'] ) ) {
			$seosonar_dir   = trailingslashit( $seosonar_uploads['basedir'] ) . 'seosonar/sitemaps/';
			$seosonar_files = is_dir( $seosonar_dir ) ? glob( $seosonar_dir . 'sitemap*.xml*' ) : array();
			foreach ( is_array( $seosonar_files ) ? $seosonar_files : array() as $seosonar_file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's own generated files.
				@unlink( $seosonar_file );
			}
			foreach ( array( $seosonar_dir . 'index.php', $seosonar_dir . '.htaccess' ) as $seosonar_file ) {
				if ( is_file( $seosonar_file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's own generated files.
					@unlink( $seosonar_file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- only removed when empty.
			@rmdir( $seosonar_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- only removed when empty.
			@rmdir( dirname( $seosonar_dir ) );
		}
	}

	$wpdb->suppress_errors( $seosonar_shown );

	// Whatever an object cache kept of the storage.
	wp_cache_delete( '~autoload', 'seosonar' );
	foreach ( array( 'settings', 'ai_keys', 'gsc_key', 'pagespeed_key', 'license', 'license_auto', 'front_secret' ) as $seosonar_name ) {
		wp_cache_delete( $seosonar_name, 'seosonar' );
	}
};

if ( is_multisite() ) {
	// Clean every site of the network, not only the one uninstall runs in,
	// so no other site keeps a key, a sealed password or a table behind.
	foreach ( get_sites( array( 'number' => 0, 'fields' => 'ids' ) ) as $seosonar_blog_id ) {
		switch_to_blog( (int) $seosonar_blog_id );
		$seosonar_clean_site();
		restore_current_blog();
	}
} else {
	$seosonar_clean_site();
}
