<?php
/**
 * The next-due time and the single cron event (SPEC §9 component 6, §6 Must never 6, F9).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Schedule;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;

/**
 * Keeps the autoloaded option `perfexpiry_next_due` equal to the earliest expiry time, so a request can
 * tell "nothing due" by reading one option already in memory. 0 means nothing is waiting.
 */
final class NextDue {

	public const OPTION = 'perfexpiry_next_due';
	public const HOOK   = 'perfexpiry_run';
	/**
	 * Meta the batch runner sets on items held for a confirmation, so they don't make every request run a batch.
	 */
	public const REFUSED = '_perfexpiry_refused';

	/**
	 * Whether a recompute is already queued for shutdown in this request.
	 *
	 * @var bool
	 */
	private static bool $queued = false;

	/**
	 * Recompute when an expiry time is added, changed or removed.
	 */
	public static function init(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_meta_change' ), 10, 3 );
		}
		add_action( 'wp_initialize_site', array( self::class, 'on_new_site' ), 10, 1 );
	}

	/**
	 * Queue one recompute for shutdown, however many writes a save makes.
	 *
	 * @param int    $meta_id  Unused.
	 * @param int    $post_id  Unused.
	 * @param string $meta_key Meta key written.
	 */
	public static function on_meta_change( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id, $post_id );
		if ( MetaFields::AT !== $meta_key || self::$queued ) {
			return;
		}
		self::$queued = true;
		add_action( 'shutdown', array( self::class, 'run_queued' ) );
	}

	/**
	 * Shutdown callback.
	 */
	public static function run_queued(): void {
		self::$queued = false;
		self::recompute();
	}

	/**
	 * A site created while the plugin is network-active gets the option too.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function on_new_site( $site ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! is_plugin_active_for_network( plugin_basename( PERFEXPIRY_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::activate_site();
		restore_current_blog();
	}

	/**
	 * Store the earliest waiting time (one query) and make sure a cron event is due by then (one write).
	 *
	 * @return int The earliest time, 0 when nothing waits. On a failed query, the stored value.
	 */
	public static function recompute(): int {
		global $wpdb;

		$stored = (int) get_option( self::OPTION, 0 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One MIN over the meta table is the point; caching would defeat it.
		$min = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN( CAST( meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id NOT IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s )",
				MetaFields::AT,
				self::REFUSED
			)
		);
		// phpcs:enable
		if ( '' !== $wpdb->last_error ) {
			return $stored;
		}
		$min = (int) $min;

		if ( $min !== $stored || false === get_option( self::OPTION ) ) {
			update_option( self::OPTION, $min, true );
		}
		if ( $min > 0 ) {
			self::ensure_event( $min );
		}
		return $min;
	}

	/**
	 * After a batch: drop the event and schedule the next one.
	 */
	public static function reschedule_after_run(): void {
		wp_clear_scheduled_hook( self::HOOK );
		$min = self::recompute();
		if ( $min > 0 && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( max( $min, time() ), self::HOOK );
		}
	}

	/**
	 * Schedule the event unless one already exists at or before the time. A later, stale one is left:
	 * when it fires the runner finds nothing due and recomputes.
	 *
	 * @param int $min Earliest waiting time.
	 */
	private static function ensure_event( int $min ): void {
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( (int) $timestamp <= $min && isset( $hooks[ self::HOOK ] ) ) {
				return;
			}
		}
		wp_schedule_single_event( max( $min, time() ), self::HOOK );
	}

	/**
	 * Activate for the current site (SPEC §14): the options exist, autoloaded, so no request ever queries
	 * for them; overdue items are picked up on the next request.
	 */
	public static function activate_site(): void {
		add_option( self::OPTION, 0, '', true );
		PostTypes::install();
		self::recompute();
	}

	/**
	 * Deactivate for the current site: only the event goes; every option and meta is kept.
	 */
	public static function deactivate_site(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
