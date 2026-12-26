<?php
/**
 * The run lock: one runner at a time, taken with an atomic insert and stale after 60 seconds (SPEC §9 component 8, §6 Must never 4, F3).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Run;

/**
 * Owns the one row in wp_options. Writes only that row; callers decide what runs under it.
 *
 * Core's add_option() can report success for a row that already exists, so the take is a raw
 * INSERT IGNORE and the lock is owned only when exactly one row was written.
 */
final class Lock {

	public const OPTION = 'perfexpiry_lock';

	/** A lock taken longer ago than this many seconds is stale and may be taken over (SPEC §9 #8). */
	public const STALE_AFTER = 60;

	/**
	 * Takes the lock if it is free or stale. Returns false, never throws, when another runner holds it.
	 *
	 * @param int $now Unix time now.
	 */
	public static function acquire( int $now ): bool {
		if ( self::insert( $now ) ) {
			return true;
		}

		$held = self::stored_value();
		if ( null === $held || (int) $held > $now - self::STALE_AFTER ) {
			return false;
		}

		self::delete_stale( $held );

		return self::insert( $now );
	}

	/**
	 * Frees the lock. The batch runner calls this in a finally block.
	 */
	public static function release(): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::forget_cache();
	}

	/**
	 * Inserts the lock row if none exists. INSERT IGNORE writes nothing when the unique option_name is taken.
	 *
	 * @param int $now Unix time now.
	 */
	private static function insert( int $now ): bool {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				self::OPTION,
				(string) $now
			)
		);
		$taken = 1 === (int) $wpdb->rows_affected;

		self::forget_cache();

		return $taken;
	}

	/**
	 * The stored take time, read from the table so a cached copy cannot hide a live lock. Null when no row exists.
	 */
	private static function stored_value(): ?string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return null === $value ? null : (string) $value;
	}

	/**
	 * Deletes the row only while it still holds the stale value, so two takers cannot both delete a fresh lock.
	 *
	 * @param string $stale The stale value that was read.
	 */
	private static function delete_stale( string $stale ): void {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, $stale ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		self::forget_cache();
	}

	/**
	 * Drops the cached copies of the row, including a cached "no such option", so the next get_option() sees the table.
	 */
	private static function forget_cache(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
