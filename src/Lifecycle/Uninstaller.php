<?php
/**
 * Uninstall: the registry of everything the plugin stores, and its removal (SPEC §9 #17, F9, §14).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Lifecycle;

/**
 * Removes the plugin's data per site, unless that site ticked "keep". Statuses already changed are never touched.
 */
final class Uninstaller {

	/**
	 * Post meta keys; removed unless "keep" is ticked.
	 */
	public const META_KEYS = array(
		'_perfexpiry_at',
		'_perfexpiry_action',
		'_perfexpiry_confirmed',
		'_perfexpiry_set_by',
		'_perfexpiry_prev_status',
		'_perfexpiry_refused',
	);

	/**
	 * Options removed unless "keep" is ticked.
	 */
	public const OPTIONS = array(
		'perfexpiry_history',
		'perfexpiry_post_types',
		'perfexpiry_keep_data',
	);

	/**
	 * Options removed even when "keep" is ticked: derived or transient state, and the email settings, the address being personal data (SPEC §9 data table, §13).
	 */
	public const ALWAYS_OPTIONS = array(
		'perfexpiry_next_due',
		'perfexpiry_lock',
		'perfexpiry_notify',
		'perfexpiry_notify_address',
	);

	public const EVENT = 'perfexpiry_run';

	/**
	 * Uninstall this site, or every site of a network, 100 at a time.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::run_site();
			return;
		}
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				self::run_site();
				restore_current_blog();
			}
			$offset += 100;
			$more    = 100 === count( $ids );
		} while ( $more );
	}

	/**
	 * Uninstall the current site, honouring its own keep box.
	 */
	private static function run_site(): void {
		$keep = (bool) get_option( 'perfexpiry_keep_data', 0 );

		wp_clear_scheduled_hook( self::EVENT );
		foreach ( self::ALWAYS_OPTIONS as $option ) {
			delete_option( $option );
		}
		if ( $keep ) {
			return;
		}
		foreach ( self::META_KEYS as $key ) {
			delete_post_meta_by_key( $key );
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}
}
