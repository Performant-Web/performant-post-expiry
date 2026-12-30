<?php
/**
 * Runs a batch of due items under the lock (SPEC §9 component 9, F3, §6 Must never 4 and 5).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Run;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Notify\ExpiryMail;
use Performant\PostExpiry\Schedule\NextDue;

/**
 * Takes the lock, expires up to 20 due items (earliest first), stops early after 5 seconds, then plans the next run.
 * After the lock is released, hands what the batch did to the expiry email.
 */
final class BatchRunner {

	public const MAX_PER_REQUEST = 20;
	public const MAX_SECONDS     = 5;
	private const WAIT_SECONDS   = 60;

	/**
	 * Items handled so far in this PHP request, across run() calls (SPEC §10).
	 *
	 * @var int
	 */
	private static int $handled = 0;

	/**
	 * Hooks the cron callback.
	 */
	public static function init(): void {
		add_action(
			NextDue::HOOK,
			static function (): void {
				self::run( 'cron' );
			}
		);
	}

	/**
	 * Forget the per-request count. Only tests call this, to act as a new request.
	 */
	public static function reset_request_count(): void {
		self::$handled = 0;
	}

	/**
	 * Runs one batch.
	 *
	 * @param string $how How the run started: cron, request or button.
	 * @return array{ran: bool, expired: int, skipped: int, refused: int, waiting: int, left: int}
	 */
	public static function run( string $how ): array {
		/**
		 * Result counts, in the order the caller reports them.
		 *
		 * @var array{ran: bool, expired: int, skipped: int, refused: int, waiting: int, left: int} $out
		 */
		$out   = array(
			'ran'     => false,
			'expired' => 0,
			'skipped' => 0,
			'refused' => 0,
			'waiting' => 0,
			'left'    => 0,
		);
		$start = microtime( true );
		$now   = time();
		$room  = self::MAX_PER_REQUEST - self::$handled;

		if ( $room < 1 || ! Lock::acquire( $now ) ) {
			return $out;
		}

		$out['ran'] = true;
		$first_row  = History::next_id();
		try {
			foreach ( self::due_ids( $now, $room ) as $id ) {
				if ( microtime( true ) - $start >= self::MAX_SECONDS ) {
					break;
				}
				++self::$handled;
				$result = Expirer::expire( $id, $how, $now );
				if ( 'expired' === $result ) {
					++$out['expired'];
				} elseif ( 'refused' === $result ) {
					++$out['refused'];
				} elseif ( 'waiting' === $result ) {
					++$out['waiting'];
				} else {
					++$out['skipped']; // Skipped, or gone before we got to it.
				}
			}
			self::plan_next( $out, $now );
			$out['left'] = self::count_due( $now );
		} finally {
			Lock::release();
		}

		// The email goes out after the lock is gone; the expiries stand whatever it does (F12).
		if ( $out['expired'] + $out['refused'] > 0 ) {
			ExpiryMail::after_batch( $first_row, $how );
		}

		return $out;
	}

	/**
	 * Recompute the next due time and the cron event; when only edit-locked items are due, try again in a minute.
	 *
	 * @param array<string, mixed> $out Result so far.
	 * @param int                  $now Run time.
	 */
	private static function plan_next( array $out, int $now ): void {
		NextDue::reschedule_after_run();
		if ( 0 === $out['expired'] && $out['waiting'] > 0 && 0 === $out['skipped'] && 0 === $out['refused'] ) {
			$later = $now + self::WAIT_SECONDS;
			update_option( NextDue::OPTION, $later, true );
			wp_clear_scheduled_hook( NextDue::HOOK );
			wp_schedule_single_event( $later, NextDue::HOOK );
		}
	}

	/**
	 * Ids of due items, earliest due time first, then lowest id.
	 *
	 * @param int $now   Run time.
	 * @param int $limit Most to return.
	 * @return int[]
	 */
	private static function due_ids( int $now, int $limit ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The due list must be live.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST( meta_value AS UNSIGNED ) <= %d AND post_id NOT IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ) ORDER BY CAST( meta_value AS UNSIGNED ) ASC, post_id ASC LIMIT %d",
				MetaFields::AT,
				$now,
				NextDue::REFUSED,
				$limit
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * How many items are still due.
	 *
	 * @param int $now Run time.
	 */
	private static function count_due( int $now ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST( meta_value AS UNSIGNED ) <= %d AND post_id NOT IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s )",
				MetaFields::AT,
				$now,
				NextDue::REFUSED
			)
		);
		// phpcs:enable
	}
}
