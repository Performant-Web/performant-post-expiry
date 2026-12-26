<?php
/**
 * Tests for Run\BatchRunner: the 20-item cap, order, next run, waiting items (SPEC §9 component 9, §12 batch-cap).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\BatchRunner;
use WP_UnitTestCase;

/**
 * Covers the cap, the order, the rescheduling and no outside calls.
 */
class BatchCapTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		wp_clear_scheduled_hook( 'perfexpiry_run' );
	}

	public function tear_down() {
		delete_option( History::OPTION );
		wp_clear_scheduled_hook( 'perfexpiry_run' );
		parent::tear_down();
	}

	/**
	 * Creates published posts due in the past; the due time rises with the index.
	 *
	 * @param int $count How many.
	 * @return int[]
	 */
	private function due_posts( int $count ): array {
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			update_post_meta( $id, '_perfexpiry_at', time() - 10000 + $i );
			update_post_meta( $id, '_perfexpiry_action', 'draft' );
			$ids[] = $id;
		}
		return $ids;
	}

	public function test_45_due_items_run_as_20_20_5_earliest_first() {
		$ids = $this->due_posts( 45 );

		$first = BatchRunner::run( 'cron' );
		$this->assertSame( 20, $first['expired'] );
		$this->assertSame( 25, $first['left'] );
		foreach ( $ids as $n => $id ) {
			$this->assertSame( $n < 20 ? 'draft' : 'publish', get_post_status( $id ) );
		}
		$this->assertLessThanOrEqual( time(), (int) get_option( 'perfexpiry_next_due' ) );
		$this->assertNotFalse( wp_next_scheduled( 'perfexpiry_run' ) );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( 'perfexpiry_run' ) );

		BatchRunner::reset_request_count();
		$this->assertSame( 20, BatchRunner::run( 'cron' )['expired'] );
		BatchRunner::reset_request_count();
		$third = BatchRunner::run( 'cron' );
		$this->assertSame( 5, $third['expired'] );
		$this->assertSame( 0, $third['left'] );

		$this->assertSame( 0, (int) get_option( 'perfexpiry_next_due' ) );
		$this->assertFalse( wp_next_scheduled( 'perfexpiry_run' ) );
	}

	public function test_two_runs_in_one_request_expire_20_in_total() {
		$this->due_posts( 30 );

		$a = BatchRunner::run( 'cron' );
		$b = BatchRunner::run( 'request' );

		$this->assertSame( 20, $a['expired'] + $b['expired'] );
	}

	public function test_an_item_being_edited_waits_and_the_next_run_is_a_minute_away() {
		$ids = $this->due_posts( 1 );
		update_post_meta( $ids[0], '_edit_lock', time() . ':1' );

		$result = BatchRunner::run( 'cron' );

		$this->assertSame( 1, $result['waiting'] );
		$this->assertSame( 0, $result['expired'] );
		$this->assertEqualsWithDelta( time() + 60, (int) get_option( 'perfexpiry_next_due' ), 2 );
		$this->assertEqualsWithDelta( time() + 60, wp_next_scheduled( 'perfexpiry_run' ), 2 );
	}

	public function test_a_run_makes_no_outside_request() {
		$calls = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$calls ) {
				++$calls;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
		$this->due_posts( 3 );

		BatchRunner::run( 'cron' );

		$this->assertSame( 0, $calls );
	}
}
