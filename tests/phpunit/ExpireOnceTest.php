<?php
/**
 * Tests for Run\Lock: one runner at a time, stored in a non-autoloaded option (SPEC §9 component 8, §6 Must never 4, F3).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\Lock;
use WP_UnitTestCase;

// The tests read and seed the options table directly: that is the thing being proven.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Covers the lock part of the expire-once rule: a second runner does nothing, a stale lock is taken over.
 */
class ExpireOnceTest extends WP_UnitTestCase {

	private const NOW = 1900000000;

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
	}

	public function tear_down() {
		delete_option( History::OPTION );
		Lock::release();
		parent::tear_down();
	}

	public function test_a_second_acquire_fails_until_the_lock_is_released() {
		$this->assertTrue( Lock::acquire( self::NOW ) );
		$this->assertFalse( Lock::acquire( self::NOW ) );

		Lock::release();

		$this->assertTrue( Lock::acquire( self::NOW ) );
	}

	public function test_a_lock_older_than_sixty_seconds_is_taken_over() {
		$this->assertTrue( Lock::acquire( self::NOW - 61 ) );

		$this->assertTrue( Lock::acquire( self::NOW ) );
	}

	public function test_a_lock_younger_than_sixty_seconds_is_not_taken_over() {
		$this->assertTrue( Lock::acquire( self::NOW - 30 ) );

		$this->assertFalse( Lock::acquire( self::NOW ) );
	}

	public function test_the_check_reads_the_database_not_the_object_cache() {
		global $wpdb;

		// Written straight to the table, so no cache entry is set: the lock must still be seen.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Lock::OPTION, (string) self::NOW ) );

		$this->assertFalse( Lock::acquire( self::NOW ) );
	}

	public function test_the_lock_row_is_stored_with_autoload_off() {
		global $wpdb;

		Lock::acquire( self::NOW );

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Lock::OPTION ) );

		$this->assertSame( 'off', $autoload );
	}

	public function test_the_lock_stores_the_time_it_was_taken() {
		global $wpdb;

		Lock::acquire( self::NOW );

		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Lock::OPTION ) );

		$this->assertSame( (string) self::NOW, $stored );
	}

	public function test_a_run_with_the_lock_held_changes_nothing() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_perfexpiry_at', time() - 10 );
		Lock::acquire( time() );

		$result = BatchRunner::run( 'cron' );

		$this->assertFalse( $result['ran'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_an_item_is_never_expired_twice_across_runs() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_perfexpiry_at', time() - 10 );

		BatchRunner::run( 'cron' );
		BatchRunner::reset_request_count();
		BatchRunner::run( 'cron' );

		$this->assertSame( 'draft', get_post_status( $id ) );
		$rows = array_filter(
			History::page( 1 )['rows'],
			static fn( $r ) => 'expired' === ( $r['result'] ?? '' )
		);
		$this->assertCount( 1, $rows );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery
