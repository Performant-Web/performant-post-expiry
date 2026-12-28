<?php
/**
 * Tests for Admin\QuickEdit: the Quick Edit save, the row's hidden values and the script (SPEC §9 component 19, F10).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Admin\QuickEdit;
use WP_UnitTestCase;

// The test posts form fields directly, as Quick Edit does.
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

/**
 * Covers storing, refusals, permissions, unticking, special pages, products, hidden values and the script.
 */
class QuickEditTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'perfexpiry_post_types', array( 'post' ) );
		set_current_screen( 'dashboard' );
		QuickEdit::init();
		$this->as_role( 'editor' );
	}

	public function tear_down() {
		$_POST = array();
		delete_option( 'page_on_front' );
		delete_option( 'show_on_front' );
		delete_option( 'timezone_string' );
		delete_option( 'perfexpiry_post_types' );
		unregister_post_type( 'product' );
		wp_dequeue_script( 'perfexpiry-list-edit' );
		wp_deregister_script( 'perfexpiry-list-edit' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function as_role( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	private function fields( array $extra = array() ): array {
		return $extra + array(
			'action'                 => 'inline-save',
			'perfexpiry_quick_nonce' => wp_create_nonce( 'perfexpiry_quick' ),
			'perfexpiry_on'          => '1',
			'perfexpiry_date'        => '2037-06-15',
			'perfexpiry_time'        => '09:00',
			'perfexpiry_action'      => 'draft',
		);
	}

	private function quick_save( int $id, array $fields, string $title = 'Changed' ): void {
		$_POST = $fields;
		wp_update_post( array( 'ID' => $id, 'post_title' => $title ) );
		$_POST = array();
	}

	private function row_values( int $id ): string {
		ob_start();
		QuickEdit::inline_data( get_post( $id ) );
		return (string) ob_get_clean();
	}

	public function test_a_future_date_is_stored_in_utc_with_the_setter() {
		update_option( 'timezone_string', 'Europe/Paris' );
		$user = get_current_user_id();
		$id   = self::factory()->post->create();
		$this->quick_save( $id, $this->fields( array( 'perfexpiry_date' => '2037-01-03' ) ) );

		$this->assertSame( gmmktime( 8, 0, 0, 1, 3, 2037 ), (int) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'draft', get_post_meta( $id, '_perfexpiry_action', true ) );
		$this->assertSame( $user, (int) get_post_meta( $id, '_perfexpiry_set_by', true ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_a_product_with_no_action_stores_private() {
		register_post_type( 'product', array( 'public' => true ) );
		update_option( 'perfexpiry_post_types', array( 'post', 'product' ) );
		$id = self::factory()->post->create( array( 'post_type' => 'product' ) );
		$this->quick_save( $id, $this->fields( array( 'perfexpiry_action' => '' ) ) );

		$this->assertSame( 'private', get_post_meta( $id, '_perfexpiry_action', true ) );
	}

	public function test_a_past_time_and_a_skipped_hour_store_nothing_and_the_title_saves() {
		update_option( 'timezone_string', 'Europe/Paris' );
		$id = self::factory()->post->create();
		$this->quick_save( $id, $this->fields( array( 'perfexpiry_date' => '2001-01-03' ) ) );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'Changed', get_post( $id )->post_title );
		$this->assertStringContainsString( 'perfexpiry_error', $this->row_values( $id ) );

		$this->quick_save( $id, $this->fields( array( 'perfexpiry_date' => '2037-03-29', 'perfexpiry_time' => '02:30' ) ), 'Again' );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'Again', get_post( $id )->post_title );
		$this->assertStringContainsString( 'nearest valid time', $this->row_values( $id ) );
	}

	public function test_the_front_page_and_posts_page_store_nothing_while_an_ordinary_page_stores() {
		update_option( 'perfexpiry_post_types', array( 'post', 'page' ) );
		update_option( 'show_on_front', 'page' );
		$front    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$posts    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$ordinary = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'page_on_front', $front );
		update_option( 'page_for_posts', $posts );

		// The same posted fields are used for all three, so only the special-page guard can make the difference.
		foreach ( array( $front, $posts ) as $id ) {
			$this->quick_save( $id, $this->fields() );
			$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
			$this->assertSame( '', get_post_meta( $id, '_perfexpiry_action', true ) );
			$this->assertSame( '', get_post_meta( $id, '_perfexpiry_set_by', true ) );
			$this->assertSame( '', get_post_meta( $id, '_perfexpiry_confirmed', true ) );
			// Validator would refuse these with a tick-box message; the special-page guard stops before it, so the row has none.
			$this->assertStringNotContainsString( 'to set this date', $this->row_values( $id ) );
		}
		$this->quick_save( $ordinary, $this->fields() );
		$this->assertNotSame( '', get_post_meta( $ordinary, '_perfexpiry_at', true ) );
		$this->assertSame( 'draft', get_post_meta( $ordinary, '_perfexpiry_action', true ) );
	}

	public function test_unticked_type_no_capability_bad_nonce_and_draft_store_nothing() {
		$id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->quick_save( $id, $this->fields() );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ), 'page is not offered by default' );

		$id = self::factory()->post->create();
		$this->quick_save( $id, $this->fields( array( 'perfexpiry_quick_nonce' => 'bad' ) ) );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->quick_save( $id, array_diff_key( $this->fields(), array( 'perfexpiry_quick_nonce' => 1 ) ) );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );

		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->quick_save( $draft, $this->fields() );
		$this->assertSame( '', get_post_meta( $draft, '_perfexpiry_at', true ) );

		$owner = self::factory()->post->create();
		$this->as_role( 'subscriber' );
		$this->quick_save( $owner, $this->fields() );
		$this->assertSame( '', get_post_meta( $owner, '_perfexpiry_at', true ) );
	}

	public function test_unticking_removes_the_keys_and_leaves_the_list() {
		$id = self::factory()->post->create();
		$this->quick_save( $id, $this->fields() );
		$this->assertNotSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->quick_save( $id, $this->fields( array( 'perfexpiry_on' => '' ) ) );
		foreach ( array( '_perfexpiry_at', '_perfexpiry_action', '_perfexpiry_confirmed', '_perfexpiry_set_by' ) as $key ) {
			$this->assertSame( array(), get_post_meta( $id, $key, false ) );
		}
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_hidden_values_carry_date_time_action_and_role_only_for_offered_types() {
		update_option( 'timezone_string', 'Europe/Paris' );
		$id = self::factory()->post->create();
		QuickEdit::store( $id, gmmktime( 8, 0, 0, 1, 3, 2037 ), 'private' );
		$html = $this->row_values( $id );
		$this->assertStringContainsString( '2037-01-03', $html );
		$this->assertStringContainsString( '09:00', $html );
		$this->assertStringContainsString( 'private', $html );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( '', $this->row_values( $page ) );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
		$this->assertStringContainsString( 'front', $this->row_values( $id ) );
	}

	public function test_the_script_loads_on_edit_php_of_an_offered_type_only() {
		QuickEdit::enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( 'perfexpiry-list-edit', 'enqueued' ), 'no screen' );

		set_current_screen( 'edit-post' );
		QuickEdit::enqueue( 'post.php' );
		$this->assertFalse( wp_script_is( 'perfexpiry-list-edit', 'enqueued' ) );
		QuickEdit::enqueue( 'edit.php' );
		$this->assertTrue( wp_script_is( 'perfexpiry-list-edit', 'enqueued' ) );

		wp_dequeue_script( 'perfexpiry-list-edit' );
		set_current_screen( 'edit-page' );
		QuickEdit::enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( 'perfexpiry-list-edit', 'enqueued' ) );
	}
}
