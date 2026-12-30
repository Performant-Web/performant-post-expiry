<?php
/**
 * Tests for Rest\Routes: capabilities, the Waiting list, cancel, run now, undo and settings (SPEC §9 component 16, F5, F6, F7).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Rest\Routes;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\Lock;
use Performant\PostExpiry\Schedule\NextDue;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers each route over rest_do_request.
 */
class RestRoutesTest extends WP_UnitTestCase {

	private const BASE = '/performant-post-expiry/v1';

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	public function tear_down() {
		delete_option( History::OPTION );
		delete_option( 'perfexpiry_post_types' );
		delete_option( 'perfexpiry_keep_data' );
		delete_option( NextDue::OPTION );
		wp_clear_scheduled_hook( NextDue::HOOK );
		Lock::release();
		remove_all_filters( 'map_meta_cap' );
		parent::tear_down();
	}

	private function call( string $method, string $path, array $params = array() ) {
		$request = new WP_REST_Request( $method, self::BASE . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function as_role( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	private function waiting_post( int $at, string $status = 'publish' ): int {
		$id = self::factory()->post->create( array( 'post_status' => $status ) );
		update_post_meta( $id, '_perfexpiry_at', $at );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		return $id;
	}

	public function test_every_route_is_401_logged_out_and_403_for_an_author() {
		$routes = array(
			array( 'GET', '/waiting' ),
			array( 'GET', '/history' ),
			array( 'POST', '/items/1/cancel' ),
			array( 'POST', '/run' ),
			array( 'POST', '/history/1/undo' ),
			array( 'POST', '/settings' ),
		);
		wp_set_current_user( 0 );
		foreach ( $routes as $route ) {
			$this->assertSame( 401, $this->call( $route[0], $route[1] )->get_status(), $route[1] );
		}
		$this->as_role( 'author' );
		foreach ( $routes as $route ) {
			$this->assertSame( 403, $this->call( $route[0], $route[1] )->get_status(), $route[1] );
		}
	}

	public function test_an_editor_is_refused_settings_and_items_without_edit_post() {
		$this->as_role( 'editor' );
		$id  = $this->waiting_post( time() + 3600 );
		$row = History::add(
			array(
				'post_id' => $id,
				'result'  => 'expired',
			)
		);
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				return 'edit_post' === $cap ? array( 'do_not_allow' ) : $caps;
			},
			10,
			2
		);

		$this->assertSame( 403, $this->call( 'POST', "/items/{$id}/cancel" )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', "/history/{$row}/undo" )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/settings', array( 'keep_data' => true ) )->get_status() );
	}

	public function test_waiting_lists_by_time_then_id_and_flags_overdue() {
		$this->as_role( 'editor' );
		$later = $this->waiting_post( time() + 7200 );
		$soon  = $this->waiting_post( time() + 3600 );
		$past  = $this->waiting_post( time() - 60 );

		$data = $this->call( 'GET', '/waiting' )->get_data();

		$this->assertSame( array( $past, $soon, $later ), wp_list_pluck( $data['items'], 'id' ) );
		$this->assertTrue( $data['items'][0]['overdue'] );
		$this->assertSame( 'overdue', $data['items'][0]['state'] );
		$this->assertSame( 'waiting', $data['items'][1]['state'] );
		$this->assertSame( 3, $data['total'] );
		$this->assertSame( 1, $data['overdue_count'] );
	}

	public function test_waiting_with_nothing_waiting_is_empty() {
		$this->as_role( 'editor' );
		$data = $this->call( 'GET', '/waiting' )->get_data();

		$this->assertSame( array(), $data['items'] );
		$this->assertSame( 0, $data['total'] );
	}

	public function test_cancel_removes_the_keys_and_keeps_the_status() {
		$this->as_role( 'editor' );
		$id = $this->waiting_post( time() + 3600 );
		update_post_meta( $id, '_perfexpiry_refused', 'front' );

		$this->assertSame( 200, $this->call( 'POST', "/items/{$id}/cancel" )->get_status() );

		foreach ( array( 'at', 'action', 'confirmed', 'set_by', 'refused' ) as $key ) {
			$this->assertFalse( metadata_exists( 'post', $id, "_perfexpiry_{$key}" ), $key );
		}
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 404, $this->call( 'POST', "/items/{$id}/cancel" )->get_status() );
	}

	public function test_cancelling_the_earliest_item_moves_next_due_to_the_next_one() {
		$this->as_role( 'editor' );
		$now   = time();
		$early = $this->waiting_post( $now + 3600 );
		$later = $this->waiting_post( $now + 7200 );
		NextDue::run_queued(); // The recompute that shutdown would run after the two saves.
		$this->assertSame( $now + 3600, (int) get_option( NextDue::OPTION ) );

		$this->assertSame( 200, $this->call( 'POST', "/items/{$early}/cancel" )->get_status() );
		$this->assertNotFalse( has_action( 'shutdown', array( NextDue::class, 'run_queued' ) ), 'cancel queues a recompute' );
		NextDue::run_queued();

		$this->assertSame( $now + 7200, (int) get_option( NextDue::OPTION ) );
		// The event may stay at the cancelled item's earlier time: ensure_event keeps an event that is already due by then, and the runner recomputes when it fires. It must never be later than the next due.
		$event = wp_next_scheduled( NextDue::HOOK );
		$this->assertNotFalse( $event );
		$this->assertLessThanOrEqual( $now + 7200, $event );
		$this->assertSame( 'waiting', $this->call( 'GET', '/waiting' )->get_data()['items'][0]['state'] );
		$this->assertSame( $later, $this->call( 'GET', '/waiting' )->get_data()['items'][0]['id'] );
	}

	public function test_run_expires_three_overdue_items_and_is_409_when_busy() {
		$this->as_role( 'editor' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->waiting_post( time() - 10 );
		}
		$data = $this->call( 'POST', '/run' )->get_data();
		$this->assertSame( 3, $data['expired'] );
		$this->assertSame( 0, $data['left'] );

		$this->assertTrue( Lock::acquire( time() ) );
		BatchRunner::reset_request_count();
		$response = $this->call( 'POST', '/run' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfexpiry_busy', $response->get_data()['code'] );
	}

	public function test_undo_restores_and_refuses_after_a_status_change() {
		$this->as_role( 'editor' );
		$one = $this->waiting_post( time() - 10 );
		$two = $this->waiting_post( time() - 10 );
		$this->call( 'POST', '/run' );
		$rows = array_column( History::page( 1 )['rows'], 'id', 'post_id' );

		$this->assertSame( 200, $this->call( 'POST', "/history/{$rows[ $one ]}/undo" )->get_status() );
		$this->assertSame( 'undone', History::find( $rows[ $one ] )['result'] );
		$this->assertSame( 'publish', get_post_status( $one ) );

		wp_update_post(
			array(
				'ID'          => $two,
				'post_status' => 'pending',
			)
		);
		$response = $this->call( 'POST', "/history/{$rows[ $two ]}/undo" );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'The status changed since (now Pending).', $response->get_data()['message'] );
	}

	public function test_settings_drops_attachment_and_stores_keep_data() {
		$this->as_role( 'administrator' );
		$data = $this->call(
			'POST',
			'/settings',
			array(
				'post_types' => array( 'page', 'attachment' ),
				'keep_data'  => true,
			)
		)->get_data();

		$this->assertSame( array( 'page' ), $data['post_types'] );
		$this->assertTrue( $data['keep_data'] );
		$this->assertSame( 400, $this->call( 'POST', '/settings', array( 'post_types' => array( array( 1 ) ) ) )->get_status() );
	}

	public function test_settings_stores_notify_and_address_without_autoload() {
		global $wpdb;
		$this->as_role( 'administrator' );
		$params = array(
			'notify'         => true,
			'notify_address' => ' me@example.com ',
		);
		$data   = $this->call( 'POST', '/settings', $params )->get_data();

		$this->assertTrue( $data['notify'] );
		$this->assertSame( 'me@example.com', $data['notify_address'] );
		$this->assertSame( 'on', get_option( Routes::NOTIFY ) );
		foreach ( array( Routes::NOTIFY, Routes::NOTIFY_ADDRESS ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- reads the autoload flag, which no API exposes.
			$this->assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ), array( 'no', 'off' ) );
		}
	}

	public function test_a_bad_address_is_refused_and_nothing_is_saved() {
		$this->as_role( 'administrator' );
		update_option( Routes::KEEP_DATA, 0 );
		$response = $this->call(
			'POST',
			'/settings',
			array(
				'post_types'     => array( 'page' ),
				'keep_data'      => true,
				'notify'         => true,
				'notify_address' => 'not-an-email',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfexpiry_bad_email', $response->get_data()['code'] );
		$this->assertSame( 'Enter a valid email address.', $response->get_data()['message'] );
		$this->assertSame( 0, (int) get_option( Routes::KEEP_DATA ) );
		$this->assertFalse( get_option( Routes::NOTIFY, false ) );
		$this->assertFalse( get_option( Routes::NOTIFY_ADDRESS, false ) );
		$this->assertFalse( get_option( 'perfexpiry_post_types', false ) );
	}

	public function test_an_empty_address_deletes_the_option() {
		$this->as_role( 'administrator' );
		update_option( Routes::NOTIFY_ADDRESS, 'me@example.com', false );
		$data = $this->call( 'POST', '/settings', array( 'notify_address' => '' ) )->get_data();

		$this->assertFalse( get_option( Routes::NOTIFY_ADDRESS, false ) );
		$this->assertSame( '', $data['notify_address'] );
		$this->assertFalse( $data['notify'] );
	}

	public function test_notify_settings_are_refused_without_manage_options() {
		$this->as_role( 'editor' );
		$params = array(
			'notify'         => true,
			'notify_address' => 'me@example.com',
		);
		$this->assertSame( 403, $this->call( 'POST', '/settings', $params )->get_status() );
		$this->assertFalse( get_option( Routes::NOTIFY, false ) );
		$this->assertFalse( get_option( Routes::NOTIFY_ADDRESS, false ) );
	}
}
