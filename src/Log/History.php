<?php
/**
 * The run history: one row per expiry, undo, refusal or failed expiry email, the last 200 kept (SPEC §9 component 11, F3, F6).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Log;

/**
 * Keeps rows newest first in one non-autoloaded option. Writes only that option; callers own the run lock and the capabilities.
 */
final class History {

	public const OPTION = 'perfexpiry_history';

	/** Rows kept; the oldest (lowest id) are dropped past this (F6). */
	public const CAP = 200;

	private const RESULTS = array( 'expired', 'skipped', 'refused', 'undone', 'mail_failed' );

	/**
	 * Adds a row, filling its id from the counter, and returns the new id.
	 *
	 * @param array<string, mixed> $row Row fields; unknown keys are ignored.
	 */
	public static function add( array $row ): int {
		$data = self::read();
		$id   = $data['next_id'];

		$fields = array_merge( self::blank(), array_intersect_key( $row, self::blank() ), array( 'id' => $id ) );

		array_unshift( $data['rows'], $fields );
		$data['rows']    = array_slice( $data['rows'], 0, self::CAP );
		$data['next_id'] = $id + 1;

		self::write( $data );

		return $id;
	}

	/**
	 * The id the next row will get, so a batch can find the rows it wrote (F12).
	 */
	public static function next_id(): int {
		return self::read()['next_id'];
	}

	/**
	 * The kept rows with an id from $first_id up, oldest first.
	 *
	 * @param int $first_id Lowest id to return.
	 * @return array<int, array<string, mixed>>
	 */
	public static function since( int $first_id ): array {
		$rows = array_filter( self::read()['rows'], static fn( $row ) => (int) $row['id'] >= $first_id );

		return array_reverse( array_values( $rows ) );
	}

	/**
	 * One page of rows, newest first.
	 *
	 * @param int $page     Page number from 1.
	 * @param int $per_page Rows per page, 1 to CAP.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function page( int $page, int $per_page = 50 ): array {
		$rows     = self::read()['rows'];
		$per_page = max( 1, min( self::CAP, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;

		return array(
			'rows'  => array_slice( $rows, $offset, $per_page ),
			'total' => count( $rows ),
		);
	}

	/**
	 * One row by id, or null when it is not kept.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		foreach ( self::read()['rows'] as $row ) {
			if ( (int) $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Changes one row's result, for Undo. Returns false for an unknown result or a missing row.
	 *
	 * @param int    $id     Row id.
	 * @param string $result New result: expired, skipped, refused or undone.
	 */
	public static function set_result( int $id, string $result ): bool {
		if ( ! in_array( $result, self::RESULTS, true ) ) {
			return false;
		}

		$data = self::read();
		foreach ( $data['rows'] as $index => $row ) {
			if ( (int) $row['id'] === $id ) {
				$data['rows'][ $index ]['result'] = $result;
				self::write( $data );
				return true;
			}
		}

		return false;
	}

	/**
	 * The rows one user set the date for, oldest first, for the privacy exporter (SPEC §13).
	 *
	 * @param int $user_id User id; 0 matches nothing.
	 * @return array<int, array<string, mixed>>
	 */
	public static function by_setter( int $user_id ): array {
		if ( $user_id < 1 ) {
			return array();
		}
		$rows = array_filter( self::read()['rows'], static fn( $row ) => (int) $row['set_by'] === $user_id );

		return array_reverse( array_values( $rows ) );
	}

	/**
	 * Sets set_by to 0 on one user's rows, for the privacy eraser. Returns how many rows changed.
	 *
	 * @param int $user_id User id; 0 changes nothing.
	 */
	public static function forget_setter( int $user_id ): int {
		if ( $user_id < 1 ) {
			return 0;
		}

		$data    = self::read();
		$changed = 0;
		foreach ( $data['rows'] as $index => $row ) {
			if ( (int) $row['set_by'] === $user_id ) {
				$data['rows'][ $index ]['set_by'] = 0;
				++$changed;
			}
		}
		if ( $changed > 0 ) {
			self::write( $data );
		}

		return $changed;
	}

	/**
	 * The stored data, read fresh: a cached copy could be stale after another request wrote it.
	 *
	 * @return array{next_id: int, rows: array<int, array<string, mixed>>}
	 */
	private static function read(): array {
		wp_cache_delete( self::OPTION, 'options' );

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'next_id' => isset( $stored['next_id'] ) ? max( 1, (int) $stored['next_id'] ) : 1,
			'rows'    => isset( $stored['rows'] ) && is_array( $stored['rows'] ) ? $stored['rows'] : array(),
		);
	}

	/**
	 * Stores the data without autoload: it is read only on the History screen and by Undo, never per request.
	 *
	 * @param array{next_id: int, rows: array<int, array<string, mixed>>} $data The data to store.
	 */
	private static function write( array $data ): void {
		update_option( self::OPTION, $data, false );
	}

	/**
	 * The fields of a row, in their stored order, with empty values.
	 *
	 * @return array<string, mixed>
	 */
	private static function blank(): array {
		return array(
			'id'      => 0,
			'post_id' => 0,
			'title'   => '',
			'from'    => '',
			'to'      => '',
			'due'     => 0,
			'ran'     => 0,
			'how'     => '',
			'set_by'  => 0,
			'result'  => '',
			'reason'  => '',
		);
	}
}
