<?php
/**
 * The Waiting list query: one page of items with an expiry date, in a fixed number of queries (SPEC §9 component 16, §10).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Rest;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Run\Expirer;
use Performant\PostExpiry\Time\SiteTime;

/**
 * Reads only. Two queries of our own (the page of ids, one count), then core primes the posts and their meta in bulk.
 */
final class WaitingQuery {

	public const PER_PAGE = 50;

	/**
	 * One page of waiting items.
	 *
	 * @param int $page Page number from 1.
	 * @param int $now  Unix time now.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int, overdue_count: int}
	 */
	public static function page( int $page, int $now ): array {
		global $wpdb;

		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$from   = "FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status NOT IN ( 'trash', 'auto-draft' )";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live list; $from holds only table names.
		$counts = $wpdb->get_row(
			$wpdb->prepare( "SELECT COUNT(*) AS total, COALESCE( SUM( CAST( m.meta_value AS UNSIGNED ) <= %d ), 0 ) AS overdue {$from}", $now, MetaFields::AT ),
			ARRAY_A
		);
		$ids    = $wpdb->get_col(
			$wpdb->prepare( "SELECT m.post_id {$from} ORDER BY CAST( m.meta_value AS UNSIGNED ) ASC, m.post_id ASC LIMIT %d OFFSET %d", MetaFields::AT, self::PER_PAGE, $offset )
		);
		// phpcs:enable

		$ids   = array_map( 'intval', (array) $ids );
		$total = (int) ( $counts['total'] ?? 0 );

		return array(
			'items'         => self::items( $ids, $now ),
			'total'         => $total,
			'pages'         => (int) ceil( $total / self::PER_PAGE ),
			'overdue_count' => (int) ( $counts['overdue'] ?? 0 ),
		);
	}

	/**
	 * The rows for a page of ids, with posts, meta and editing users primed in bulk.
	 *
	 * @param int[] $ids Post ids, in order.
	 * @param int   $now Unix time now.
	 * @return array<int, array<string, mixed>>
	 */
	private static function items( array $ids, int $now ): array {
		if ( array() === $ids ) {
			return array();
		}
		_prime_post_caches( $ids, false, true );

		$editors = array();
		foreach ( $ids as $id ) {
			$editors[ $id ] = self::editor_of( $id, $now );
		}
		$user_ids = array_filter( $editors );
		if ( $user_ids ) {
			cache_users( array_values( array_unique( $user_ids ) ) );
		}

		$items = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$at      = (int) get_post_meta( $id, MetaFields::AT, true );
			$type    = get_post_type_object( $post->post_type );
			$overdue = $at <= $now;
			$user    = $editors[ $id ] > 0 ? get_userdata( $editors[ $id ] ) : false;
			$items[] = array(
				'id'         => $id,
				'title'      => get_the_title( $post ),
				'edit_link'  => (string) get_edit_post_link( $id, 'raw' ),
				'type_label' => $type ? $type->labels->singular_name : $post->post_type,
				'action'     => (string) get_post_meta( $id, MetaFields::ACTION, true ),
				'at'         => $at,
				'at_text'    => SiteTime::format( $at ),
				'overdue'    => $overdue,
				'state'      => self::state( $id, $editors[ $id ], $overdue ),
				'editor'     => $user ? $user->display_name : '',
			);
		}

		return $items;
	}

	/**
	 * The state shown for one item. Display names are read here, at render time (SPEC §13).
	 *
	 * @param int  $id      Post id.
	 * @param int  $editor  User id holding a fresh edit lock, or 0.
	 * @param bool $overdue Whether the time has passed.
	 */
	private static function state( int $id, int $editor, bool $overdue ): string {
		if ( '' !== (string) get_post_meta( $id, Expirer::REFUSED, true ) ) {
			return 'needs_confirmation';
		}
		if ( $editor > 0 ) {
			return 'editing';
		}
		return $overdue ? 'overdue' : 'waiting';
	}

	/**
	 * The user who has the item open within core's lock window, or 0.
	 *
	 * @param int $id  Post id.
	 * @param int $now Unix time now.
	 */
	private static function editor_of( int $id, int $now ): int {
		$lock = explode( ':', (string) get_post_meta( $id, '_edit_lock', true ) );
		if ( count( $lock ) < 2 ) {
			return 0;
		}
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		return (int) $lock[0] > $now - $window ? (int) $lock[1] : 0;
	}
}
