<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\PostExpiry
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfexpiry_like  = '%' . $wpdb->esc_like( 'perfexpiry' ) . '%';
$perfexpiry_found = array();
$perfexpiry_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfexpiry_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfexpiry_found[] = $where . ':' . $name;
	}
};

$perfexpiry_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfexpiry_sites as $perfexpiry_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfexpiry_site );
	}
	$perfexpiry_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfexpiry_like ) );
	$perfexpiry_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfexpiry_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfexpiry_hooks ) {
		foreach ( array_keys( (array) $perfexpiry_hooks ) as $perfexpiry_hook ) {
			if ( false !== strpos( (string) $perfexpiry_hook, 'perfexpiry' ) ) {
				$perfexpiry_found[] = 'cron:' . $perfexpiry_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfexpiry_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfexpiry' ) . '%' ) );
	$perfexpiry_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfexpiry_groups ) ) ) ) {
		$perfexpiry_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfexpiry_groups} WHERE slug LIKE %s", $perfexpiry_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfexpiry_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfexpiry_like ) );
}
$perfexpiry_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfexpiry_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfexpiry*' ) as $perfexpiry_path ) {
	$perfexpiry_found[] = 'uploads:' . basename( (string) $perfexpiry_path );
}

$perfexpiry_found = array_values( array_unique( $perfexpiry_found ) );
sort( $perfexpiry_found );
echo wp_json_encode( $perfexpiry_found );
