<?php
/**
 * Tests the Waiting list's query budget at 10,000 waiting items (SPEC §10).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use WP_REST_Request;
use WP_UnitTestCase;

// Bulk inserts: 10,000 posts through the factory would take minutes.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

/**
 * GET /waiting?page=3 stays within 8 queries.
 */
class WaitingBudgetTest extends WP_UnitTestCase {

	public function tear_down() {
		global $wpdb;
		// The bulk rows are removed here, not left to the transaction rollback, and the check proves nothing remains.
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_perfexpiry_at'" );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_title = 'Bulk'" );
		wp_cache_flush();
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_perfexpiry_at'" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = 'Bulk'" ) );
		parent::tear_down();
	}

	public function test_page_three_of_ten_thousand_takes_at_most_eight_queries() {
		global $wpdb;

		$insert = "INSERT INTO {$wpdb->posts} ( post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_type, to_ping, pinged, post_content_filtered, post_modified, post_modified_gmt ) SELECT 1, NOW(), NOW(), '', 'Bulk', '', 'publish', 'post', '', '', '', NOW(), NOW() FROM {$wpdb->posts} WHERE post_title = 'Bulk' LIMIT ";
		self::factory()->post->create( array( 'post_title' => 'Bulk' ) );
		// Doubling: each pass copies as many Bulk posts as it needs, so the table grows to 10,000 in about 14 queries.
		$have = 1;
		while ( $have < 10000 ) {
			$take = min( $have, 10000 - $have );
			$wpdb->query( $insert . (int) $take );
			$have += $take;
		}
		$this->assertSame( '', $wpdb->last_error );
		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title = 'Bulk'" );
		$this->assertCount( 10000, $ids );
		$at = time() + 3600;
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $id ) {
				$values[] = '(' . (int) $id . ", '_perfexpiry_at', " . ( $at + (int) $id ) . ')';
			}
			$wpdb->query( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES " . implode( ',', $values ) );
		}

		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		wp_cache_flush();

		$count   = 0;
		$counter = static function ( $sql ) use ( &$count ) {
			++$count;
			return $sql;
		};
		add_filter( 'query', $counter );
		$request = new WP_REST_Request( 'GET', '/performant-post-expiry/v1/waiting' );
		$request->set_param( 'page', 3 );
		$response = rest_do_request( $request );
		remove_filter( 'query', $counter );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 50, $response->get_data()['items'] );
		$this->assertSame( 10000, $response->get_data()['total'] );
		$this->assertLessThanOrEqual( 8, $count );
	}
}
