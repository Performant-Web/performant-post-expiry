<?php
/**
 * Expires one item: re-read, check, store the previous status, change the status only (SPEC §9 component 10, F2, F3).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Run;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\SpecialPages;
use Performant\PostExpiry\Log\History;

/**
 * Runs only from the runner, which owns the lock and the batch limit. There is no current user, so no capability check.
 */
final class Expirer {

	public const PREV_STATUS = '_perfexpiry_prev_status';
	public const REFUSED     = '_perfexpiry_refused';

	/**
	 * Clearing a refusal when the date is written again in the editor (SPEC §9 data table).
	 */
	public static function init(): void {
		add_action( 'added_post_meta', array( self::class, 'forget_refusal' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'forget_refusal' ), 10, 3 );
	}

	/**
	 * Hook callback: a new write of the date means the owner looked at it again.
	 *
	 * @param int|string $meta_id  Meta id (unused).
	 * @param int        $post_id  Post id.
	 * @param string     $meta_key Meta key.
	 */
	public static function forget_refusal( $meta_id, $post_id, $meta_key ): void {
		if ( MetaFields::AT === $meta_key && (int) $post_id > 0 ) {
			delete_post_meta( (int) $post_id, self::REFUSED );
		}
	}

	/**
	 * Expires one item.
	 *
	 * @param int    $post_id Post id.
	 * @param string $how     How the run started: cron, request or button.
	 * @param int    $now     The run time, a UTC Unix timestamp.
	 * @return string One of expired, skipped, refused, waiting, gone.
	 */
	public static function expire( int $post_id, string $how, int $now ): string {
		clean_post_cache( $post_id );
		wp_cache_delete( $post_id, 'post_meta' );

		$post_id = max( 1, $post_id );
		$post    = get_post( $post_id );
		$due     = (int) get_post_meta( $post_id, MetaFields::AT, true );
		if ( ! $post || $due < 1 || $due > $now ) {
			return 'gone';
		}

		$row = array(
			'post_id' => $post_id,
			'title'   => get_the_title( $post ),
			'from'    => $post->post_status,
			'due'     => $due,
			'ran'     => $now,
			'how'     => $how,
			'set_by'  => (int) get_post_meta( $post_id, MetaFields::SET_BY, true ),
		);

		if ( 'publish' !== $post->post_status ) {
			self::clear( $post_id );
			return self::record( $row, 'skipped', __( 'Not published at the due time', 'performant-post-expiry' ), 'skipped' );
		}

		if ( self::is_being_edited( $post_id, $now ) ) {
			return 'waiting';
		}

		$role = SpecialPages::role_of( $post_id );
		if ( null !== $role && (string) get_post_meta( $post_id, MetaFields::CONFIRMED, true ) !== $role ) {
			update_post_meta( $post_id, self::REFUSED, $role );
			return self::record( $row, 'refused', SpecialPages::refusal( $role ), 'refused' );
		}

		/**
		 * Lets a site block one expiry. A blocked item loses its date so it is not retried on every request.
		 *
		 * @param bool     $can  Whether it may expire; default true.
		 * @param \WP_Post $post The item.
		 */
		if ( ! apply_filters( 'perfexpiry_can_expire', true, $post ) ) {
			self::clear( $post_id );
			return self::record( $row, 'refused', __( 'Blocked by a site filter (perfexpiry_can_expire)', 'performant-post-expiry' ), 'refused' );
		}

		return self::change_status( $post, $row );
	}

	/**
	 * Stores the previous status, removes the date, changes the status, then reports.
	 *
	 * @param \WP_Post             $post Post as re-read.
	 * @param array<string, mixed> $row  History row so far.
	 */
	private static function change_status( \WP_Post $post, array $row ): string {
		$id     = max( 1, (int) $post->ID );
		$action = (string) get_post_meta( $id, MetaFields::ACTION, true );
		$action = in_array( $action, array( 'draft', 'private' ), true ) ? $action : 'draft';

		// Previous status first (SPEC §6.3), then the date, so a crash after the write cannot expire it twice.
		update_post_meta( $id, self::PREV_STATUS, 'publish' );
		delete_post_meta( $id, MetaFields::AT );

		$result = self::write_status( $id, $action );
		if ( is_wp_error( $result ) ) {
			update_post_meta( $id, MetaFields::AT, $row['due'] );
			delete_post_meta( $id, self::PREV_STATUS );
			return self::record( $row, 'refused', $result->get_error_message(), 'refused' );
		}

		/**
		 * Fires after an item was expired, after core's status hooks.
		 *
		 * @param int    $id   Post id.
		 * @param string $from Status before.
		 * @param string $to   Status now.
		 */
		do_action( 'perfexpiry_expired', $id, 'publish', $action );

		foreach ( array( MetaFields::ACTION, MetaFields::CONFIRMED, MetaFields::SET_BY ) as $key ) {
			delete_post_meta( $id, $key );
		}

		$row['to'] = $action;
		return self::record( $row, 'expired', '', 'expired' );
	}

	/**
	 * Changes the status through core. Without a user core's kses filters would rewrite the content, so they are
	 * lifted for this one call (Must never 1).
	 *
	 * @param int    $id     Post id.
	 * @param string $status New status.
	 * @return int|\WP_Error
	 */
	public static function write_status( int $id, string $status ) {
		$lifted = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $lifted ) {
			kses_remove_filters();
		}
		try {
			return wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $status,
				),
				true
			);
		} finally {
			if ( $lifted ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * The warning for an item that is published again after we expired it (SPEC §15 item 7): an editor left open
	 * sends the old status back on Update. Empty unless it is published, kept its previous status and its latest
	 * history row is still "expired". No notice means no extra query.
	 *
	 * @param \WP_Post $post The item whose editor is loading.
	 */
	public static function republished_notice( \WP_Post $post ): string {
		if ( 'publish' !== $post->post_status || '' === (string) get_post_meta( $post->ID, self::PREV_STATUS, true ) ) {
			return '';
		}
		foreach ( History::page( 1, History::CAP )['rows'] as $row ) {
			if ( (int) $row['post_id'] !== (int) $post->ID ) {
				continue;
			}
			if ( 'expired' !== $row['result'] ) {
				return '';
			}
			return sprintf(
				/* translators: %s: date and time the post expired. */
				__( 'This post expired on %s and was published again when it was updated. To take it off again, set a new date.', 'performant-post-expiry' ),
				wp_date( 'j M Y, H:i', (int) $row['ran'] )
			);
		}
		return '';
	}

	/**
	 * Whether someone has had the editor open within core's lock window. Read from meta: wp_check_post_lock() needs admin includes and a user.
	 *
	 * @param int $post_id Post id.
	 * @param int $now     Run time.
	 */
	private static function is_being_edited( int $post_id, int $now ): bool {
		$lock = (string) get_post_meta( $post_id, '_edit_lock', true );
		if ( '' === $lock ) {
			return false;
		}

		$time = (int) explode( ':', $lock )[0];
		// Core's own filter, applied so a site that widened the window gets the same one here.
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		return $time > $now - $window;
	}

	/**
	 * Removes the date and what goes with it.
	 *
	 * @param int $post_id Post id.
	 */
	private static function clear( int $post_id ): void {
		$post_id = max( 1, $post_id );
		foreach ( array( MetaFields::AT, MetaFields::ACTION, MetaFields::CONFIRMED, MetaFields::SET_BY ) as $key ) {
			delete_post_meta( $post_id, $key );
		}
	}

	/**
	 * Writes the history row and returns the outcome.
	 *
	 * @param array<string, mixed> $row     Row fields.
	 * @param string               $result  History result.
	 * @param string               $reason  Reason text.
	 * @param string               $outcome Outcome to return.
	 */
	private static function record( array $row, string $result, string $reason, string $outcome ): string {
		$row['result'] = $result;
		$row['reason'] = $reason;
		History::add( $row );
		return $outcome;
	}
}
