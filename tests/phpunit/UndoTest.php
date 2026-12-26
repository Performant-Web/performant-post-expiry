<?php
/**
 * Tests for Undo\Restorer: restore the previous status, refuse after a change, once only (SPEC §9 component 12, F6).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\Expirer;
use Performant\PostExpiry\Undo\Restorer;
use WP_Error;
use WP_UnitTestCase;

// The test compares the raw table row: that is the thing being proven.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Covers restore, refusal after a change, a deleted item, non-undoable rows and the iframe byte-identity.
 */
class UndoTest extends WP_UnitTestCase {

	private const NOW = 1900000000;

	public function tear_down() {
		delete_option( History::OPTION );
		parent::tear_down();
	}

	/**
	 * A published post that is due, expired by Expirer; returns [ post id, history row id ].
	 *
	 * @param string $content Post content.
	 * @return array{0: int, 1: int}
	 */
	private function expired_post( string $content = '<p>Hi</p>' ): array {
		global $wpdb;

		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		// Stored as an editor would have saved it; a save with no user would strip an iframe.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		update_post_meta( $id, '_perfexpiry_at', self::NOW - 10 );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		update_post_meta( $id, '_perfexpiry_set_by', 7 );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );

		return array( $id, History::page( 1 )['rows'][0]['id'] );
	}

	public function test_an_expired_post_is_restored_once_and_not_expired_again() {
		list( $id, $row ) = $this->expired_post();

		$this->assertTrue( Restorer::undo( $row ) );

		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 'undone', History::find( $row )['result'] );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );

		BatchRunner::run( 'cron' );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_a_second_undo_of_the_same_row_is_refused() {
		list( , $row ) = $this->expired_post();

		$this->assertTrue( Restorer::undo( $row ) );

		$again = Restorer::undo( $row );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'perfexpiry_not_undoable', $again->get_error_code() );
		$this->assertSame( 409, $again->get_error_data()['status'] );
	}

	public function test_a_status_changed_after_the_expiry_is_refused_and_nothing_is_written() {
		list( $id, $row ) = $this->expired_post();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'pending',
			)
		);

		$result = Restorer::undo( $row );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfexpiry_changed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'The status changed since (now Pending).', $result->get_error_message() );
		$this->assertSame( 'pending', get_post_status( $id ) );
		$this->assertSame( 'expired', History::find( $row )['result'] );
	}

	public function test_a_deleted_post_is_gone_and_its_row_is_kept() {
		list( $id, $row ) = $this->expired_post();
		wp_delete_post( $id, true );

		$result = Restorer::undo( $row );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfexpiry_gone', $result->get_error_code() );
		$this->assertSame( 410, $result->get_error_data()['status'] );
		$this->assertSame( 'expired', History::find( $row )['result'] );
	}

	public function test_a_skipped_row_is_not_undoable() {
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $id, '_perfexpiry_at', self::NOW - 10 );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		$this->assertSame( 'skipped', Expirer::expire( $id, 'cron', self::NOW ) );
		$row = History::page( 1 )['rows'][0]['id'];

		$result = Restorer::undo( $row );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfexpiry_not_undoable', $result->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_an_unknown_row_is_not_found() {
		$result = Restorer::undo( 999999 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfexpiry_no_row', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_without_the_stored_previous_status_the_rows_from_status_is_used() {
		list( $id, $row ) = $this->expired_post();
		delete_post_meta( $id, Expirer::PREV_STATUS );

		$this->assertTrue( Restorer::undo( $row ) );

		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( '', get_post_meta( $id, Expirer::PREV_STATUS, true ) );
	}

	public function test_content_with_an_iframe_is_byte_identical_after_undo_with_no_user() {
		$content = '<p>Hi</p><iframe src="https://example.com/embed"></iframe>';

		list( $id, $row ) = $this->expired_post( $content );

		wp_set_current_user( 0 );
		kses_init();
		$this->assertTrue( Restorer::undo( $row ) );

		$this->assertSame( $content, get_post( $id )->post_content );
	}
}
