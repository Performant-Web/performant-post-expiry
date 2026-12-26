<?php
/**
 * Tests for Run\Expirer: previous status first, only published, edit lock, special pages (SPEC §9 component 10, F2, F3).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\Expirer;
use WP_UnitTestCase;

/**
 * Covers prev-status-first, only-published, edit-lock and the run-time special-page refusal.
 */
class ExpirerTest extends WP_UnitTestCase {

	private const NOW = 1900000000;

	public function tear_down() {
		delete_option( History::OPTION );
		delete_option( 'show_on_front' );
		delete_option( 'page_on_front' );
		parent::tear_down();
	}

	private function due_post( array $args = array() ): int {
		$id = self::factory()->post->create( $args + array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_perfexpiry_at', self::NOW - 10 );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		update_post_meta( $id, '_perfexpiry_set_by', 7 );
		return $id;
	}

	public function test_previous_status_is_stored_and_date_removed_before_the_status_write() {
		$id   = $this->due_post();
		$seen = array();
		add_action(
			'save_post',
			function ( $post_id ) use ( $id, &$seen ) {
				if ( $post_id === $id ) {
					$seen = array(
						get_post_meta( $id, '_perfexpiry_prev_status', true ),
						get_post_meta( $id, '_perfexpiry_at', true ),
					);
				}
			}
		);

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );
		$this->assertSame( array( 'publish', '' ), $seen );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_the_action_fires_after_the_transition_and_one_row_is_written() {
		$id    = $this->due_post();
		$order = array();
		$args  = array();
		add_action(
			'transition_post_status',
			function ( $to, $from ) use ( &$order ) {
				if ( 'draft' === $to && 'publish' === $from ) {
					$order[] = 'transition';
				}
			},
			10,
			2
		);
		add_action(
			'perfexpiry_expired',
			function ( ...$a ) use ( &$order, &$args ) {
				$order[] = 'expired';
				$args    = $a;
			},
			10,
			3
		);

		Expirer::expire( $id, 'request', self::NOW );

		$this->assertSame( array( 'transition', 'expired' ), $order );
		$this->assertSame( array( $id, 'publish', 'draft' ), $args );
		$page = History::page( 1 );
		$this->assertSame( 1, $page['total'] );
		$this->assertSame( 'expired', $page['rows'][0]['result'] );
		$this->assertSame( 'request', $page['rows'][0]['how'] );
		$this->assertSame( 7, $page['rows'][0]['set_by'] );
		$this->assertSame( 'publish', get_post_meta( $id, '_perfexpiry_prev_status', true ) );
	}

	public function test_a_draft_and_a_trashed_item_are_skipped() {
		foreach ( array( 'draft', 'trash' ) as $status ) {
			$id = $this->due_post( array( 'post_status' => $status ) );

			$this->assertSame( 'skipped', Expirer::expire( $id, 'cron', self::NOW ) );
			$this->assertSame( $status, get_post_status( $id ) );
			$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		}
		$rows = History::page( 1 )['rows'];
		$this->assertSame( 'skipped', $rows[0]['result'] );
		$this->assertSame( 'Not published at the due time', $rows[0]['reason'] );
	}

	public function test_a_fresh_edit_lock_waits_and_an_old_one_does_not() {
		$id = $this->due_post();
		update_post_meta( $id, '_edit_lock', ( self::NOW - 10 ) . ':1' );

		$this->assertSame( 'waiting', Expirer::expire( $id, 'cron', self::NOW ) );
		$this->assertSame( 0, History::page( 1 )['total'] );
		$this->assertSame( 'publish', get_post_status( $id ) );

		update_post_meta( $id, '_edit_lock', ( self::NOW - 200 ) . ':1' );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );
	}

	public function test_the_front_page_is_refused_without_confirmation_and_expires_with_it() {
		$id = $this->due_post( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );

		$this->assertSame( 'refused', Expirer::expire( $id, 'cron', self::NOW ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( self::NOW - 10, (int) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'front', get_post_meta( $id, '_perfexpiry_refused', true ) );

		update_post_meta( $id, '_perfexpiry_at', self::NOW + 500 );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_refused', true ) );
		update_post_meta( $id, '_perfexpiry_confirmed', 'front' );
		update_post_meta( $id, '_perfexpiry_at', self::NOW - 10 );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );
	}

	public function test_a_site_filter_can_block_an_expiry() {
		$id = $this->due_post();
		add_filter( 'perfexpiry_can_expire', '__return_false' );

		$this->assertSame( 'refused', Expirer::expire( $id, 'cron', self::NOW ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
	}

	public function test_running_twice_expires_once() {
		$id = $this->due_post();

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );
		$this->assertSame( 'gone', Expirer::expire( $id, 'cron', self::NOW ) );
		$this->assertSame( 1, History::page( 1 )['total'] );
	}

	public function test_an_expiry_not_yet_due_is_gone() {
		$id = $this->due_post();

		$this->assertSame( 'gone', Expirer::expire( $id, 'cron', self::NOW - 100 ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}
}
