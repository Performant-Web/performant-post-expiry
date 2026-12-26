<?php
/**
 * Tests for Run\RequestCheck: late cron (SPEC §12 late-run).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\RequestCheck;
use WP_UnitTestCase;

/**
 * The first request after the due time expires the item after the response.
 */
class LateRunTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		wp_clear_scheduled_hook( 'perfexpiry_run' );
		remove_all_actions( 'shutdown' );
	}

	public function tear_down() {
		delete_option( History::OPTION );
		wp_clear_scheduled_hook( 'perfexpiry_run' );
		parent::tear_down();
	}

	public function test_a_request_after_the_due_time_expires_the_item() {
		$due = time() - 60;
		$id  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_perfexpiry_at', $due );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		update_option( 'perfexpiry_next_due', $due );

		RequestCheck::check();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook.
		do_action( 'shutdown' );

		$this->assertSame( 'draft', get_post_status( $id ) );
		$row = History::page( 1 )['rows'][0];
		$this->assertSame( 'request', $row['how'] );
		$this->assertSame( $due, (int) $row['due'] );
		$this->assertGreaterThanOrEqual( $due, (int) $row['ran'] );
	}

	public function test_nothing_is_hooked_when_the_next_due_time_is_in_the_future() {
		update_option( 'perfexpiry_next_due', time() + 3600 );

		RequestCheck::check();

		$this->assertFalse( has_action( 'shutdown', array( RequestCheck::class, 'run' ) ) );
		$this->assertFalse( has_action( 'shutdown', array( RequestCheck::class, 'finish_then_run' ) ) );
	}
}
