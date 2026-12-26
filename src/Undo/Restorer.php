<?php
/**
 * Undoes one expiry: restores the previous status when nobody changed it since (SPEC §9 component 12, F6).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Undo;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\Expirer;
use WP_Error;

/**
 * Does no capability check: the REST route does that (SPEC §9), so this class can be tested on its own.
 */
final class Restorer {

	/**
	 * Restores one history row's item to its previous status.
	 *
	 * @param int $row_id History row id.
	 * @return true|WP_Error True when restored; otherwise an error carrying an HTTP status in its data.
	 */
	public static function undo( int $row_id ) {
		$row = History::find( $row_id );
		if ( null === $row ) {
			return self::error( 'perfexpiry_no_row', __( 'This history row no longer exists.', 'performant-post-expiry' ), 404 );
		}

		// Once only: a restored row is 'undone', so a second press finds nothing to undo (F6).
		if ( 'expired' !== $row['result'] ) {
			return self::error( 'perfexpiry_not_undoable', __( 'Only an expiry can be undone.', 'performant-post-expiry' ), 409 );
		}

		$id   = max( 1, (int) $row['post_id'] );
		$post = self::current_post( $id );
		if ( null === $post ) {
			return self::error( 'perfexpiry_gone', __( 'This item was deleted.', 'performant-post-expiry' ), 410 );
		}

		if ( (string) $row['to'] !== $post->post_status ) {
			return self::changed_since( $post->post_status );
		}

		// The status we stored before expiring. A missing value falls back to the row's own 'from' (Planner decision).
		$prev = (string) get_post_meta( $id, Expirer::PREV_STATUS, true );
		if ( '' === $prev ) {
			$prev = (string) $row['from'];
		}

		$result = Expirer::write_status( $id, $prev );
		if ( is_wp_error( $result ) ) {
			return self::error( (string) $result->get_error_code(), $result->get_error_message(), 500 );
		}

		History::set_result( $row_id, 'undone' );
		delete_post_meta( $id, Expirer::PREV_STATUS );

		return true;
	}

	/**
	 * The item as it is now, with its cache cleared first; null when it no longer exists.
	 *
	 * @param int $id Post id.
	 */
	private static function current_post( int $id ): ?\WP_Post {
		clean_post_cache( $id );
		$post = get_post( $id );

		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * The refusal when someone changed the status after the expiry. Nothing is written.
	 *
	 * @param string $status The status now.
	 */
	private static function changed_since( string $status ): WP_Error {
		$object = get_post_status_object( $status );
		$label  = $object ? $object->label : $status;

		return self::error(
			'perfexpiry_changed',
			/* translators: %s: the item's current status label, such as Pending. */
			sprintf( __( 'The status changed since (now %s).', 'performant-post-expiry' ), $label ),
			409
		);
	}

	/**
	 * An error with the HTTP status the REST route will send.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message for the owner.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
