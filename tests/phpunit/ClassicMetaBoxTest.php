<?php
/**
 * Tests for Editor\ClassicMetaBox: the field, the save, the refusals shown inside the box (SPEC §9 component 14, F1, F2).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Editor\ClassicMetaBox;
use WP_UnitTestCase;

// The test posts form fields directly, as the classic editor does.
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

/**
 * Covers storing, refusal with the post still saving, permissions, unticking, special pages, products, unoffered types.
 */
class ClassicMetaBoxTest extends WP_UnitTestCase {

	public function tear_down() {
		$_POST = array();
		$_GET  = array();
		delete_option( 'page_on_front' );
		delete_option( 'show_on_front' );
		delete_option( 'timezone_string' );
		delete_option( 'perfexpiry_post_types' );
		unregister_post_type( 'product' );
		remove_all_filters( 'redirect_post_location' );
		parent::tear_down();
	}

	private function as_role( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	private function save( int $id, array $fields, bool $nonce = true ): void {
		$_POST = $fields + ( $nonce ? array( 'perfexpiry_box' => wp_create_nonce( 'perfexpiry_box' ) ) : array() );
		ClassicMetaBox::save( $id, get_post( $id ) );
	}

	private function render( int $id ): string {
		ob_start();
		ClassicMetaBox::render( get_post( $id ) );
		return (string) ob_get_clean();
	}

	private function future_fields( array $extra = array() ): array {
		return $extra + array(
			'perfexpiry_on'     => '1',
			'perfexpiry_date'   => '2037-06-15',
			'perfexpiry_time'   => '09:00',
			'perfexpiry_action' => 'draft',
		);
	}

	public function test_a_date_in_paris_is_stored_in_utc_and_shown_back() {
		update_option( 'timezone_string', 'Europe/Paris' );
		$user = $this->as_role( 'editor' );
		$id   = self::factory()->post->create();

		$this->save( $id, array( 'perfexpiry_on' => '1', 'perfexpiry_date' => '2037-01-03', 'perfexpiry_time' => '09:00', 'perfexpiry_action' => 'draft' ) );

		$this->assertSame( gmmktime( 8, 0, 0, 1, 3, 2037 ), (int) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'draft', get_post_meta( $id, '_perfexpiry_action', true ) );
		$this->assertSame( $user, (int) get_post_meta( $id, '_perfexpiry_set_by', true ) );
		$this->assertStringContainsString( 'Goes to draft on 3 Jan 2037, 09:00 (UTC+1)', $this->render( $id ) );
	}

	public function test_a_past_time_stores_nothing_and_the_redirect_carries_the_error() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();

		$this->save( $id, array( 'perfexpiry_on' => '1', 'perfexpiry_date' => '2001-01-03', 'perfexpiry_time' => '09:00', 'perfexpiry_action' => 'draft' ) );
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Changed' ) );

		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'Changed', get_post( $id )->post_title );
		$location = apply_filters( 'redirect_post_location', 'http://example.org/wp-admin/post.php?post=1' );
		$this->assertStringContainsString( 'perfexpiry_error=perfexpiry_past', $location );

		$_GET = array( 'perfexpiry_error' => 'perfexpiry_past', 'perfexpiry_date' => '2001-01-03', 'perfexpiry_time' => '09:00', 'perfexpiry_action' => 'draft' );
		$html = $this->render( $id );
		$this->assertStringContainsString( '<p class="notice notice-error inline">Choose a time in the future.</p>', $html );
		$this->assertStringContainsString( 'value="2001-01-03"', $html );
	}

	public function test_an_unknown_error_code_in_the_url_prints_nothing() {
		$this->as_role( 'editor' );
		$id   = self::factory()->post->create();
		$_GET = array( 'perfexpiry_error' => '<script>alert(1)</script>' );
		$this->assertStringNotContainsString( 'notice-error', $this->render( $id ) );
	}

	public function test_no_nonce_or_a_contributor_on_another_users_post_writes_nothing() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();
		$this->save( $id, $this->future_fields(), false );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );

		$this->as_role( 'contributor' );
		$this->save( $id, $this->future_fields() );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
	}

	public function test_unticking_removes_all_four_keys() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();
		$this->save( $id, $this->future_fields() );
		$this->assertNotSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );

		$this->save( $id, array() );

		foreach ( array( '_perfexpiry_at', '_perfexpiry_action', '_perfexpiry_confirmed', '_perfexpiry_set_by' ) as $key ) {
			$this->assertSame( '', get_post_meta( $id, $key, true ), $key );
		}
	}

	public function test_the_front_page_needs_the_tick() {
		$this->as_role( 'administrator' );
		$id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );

		$this->save( $id, $this->future_fields() );
		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertStringContainsString( 'perfexpiry_confirm_needed', apply_filters( 'redirect_post_location', '' ) );

		$this->save( $id, $this->future_fields( array( 'perfexpiry_confirm' => '1' ) ) );
		$this->assertSame( 'front', get_post_meta( $id, '_perfexpiry_confirmed', true ) );
		$this->assertStringContainsString( 'This is your front page.', $this->render( $id ) );
	}

	public function test_a_product_defaults_to_private_and_prints_the_wording() {
		register_post_type( 'product', array( 'public' => true ) );
		$this->as_role( 'administrator' );
		$id   = self::factory()->post->create( array( 'post_type' => 'product' ) );
		$html = $this->render( $id );

		$this->assertMatchesRegularExpression( '/value="private" checked/', $html );
		$this->assertStringContainsString( 'Private: hidden from the shop, kept for logged-in staff.', $html );
	}

	public function test_a_type_that_is_not_offered_gets_no_box() {
		global $wp_meta_boxes;
		$wp_meta_boxes = array();
		$this->as_role( 'administrator' );
		update_option( 'perfexpiry_post_types', array( 'page' ) );
		$id = self::factory()->post->create();

		ClassicMetaBox::add( 'post', get_post( $id ) );
		$this->assertArrayNotHasKey( 'perfexpiry', $wp_meta_boxes['post']['side']['default'] ?? array() );

		update_option( 'perfexpiry_post_types', array( 'post' ) );
		ClassicMetaBox::add( 'post', get_post( $id ) );
		$this->assertArrayHasKey( 'perfexpiry', $wp_meta_boxes['post']['side']['default'] );
	}

	private function refused_box( int $id, string $location ): string {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $_GET );
		return $this->render( $id );
	}

	public function test_a_refusal_keeps_showing_the_stored_expiry() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();
		$this->save( $id, $this->future_fields() );
		$stored = (int) get_post_meta( $id, '_perfexpiry_at', true );

		$this->save( $id, $this->future_fields( array( 'perfexpiry_date' => '2001-01-03', 'perfexpiry_action' => 'private' ) ) );
		$html = $this->refused_box( $id, apply_filters( 'redirect_post_location', 'http://example.org/wp-admin/post.php?post=1' ) );

		$this->assertSame( $stored, (int) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertStringContainsString( 'Choose a time in the future.', $html );
		$this->assertStringContainsString( 'value="2001-01-03"', $html );
		$this->assertStringContainsString( 'Goes to draft on 15 Jun 2037', $html );
	}

	public function test_a_role_less_confirm_code_prints_no_empty_paragraph() {
		$this->as_role( 'editor' );
		$id   = self::factory()->post->create();
		$_GET = array( 'perfexpiry_error' => 'perfexpiry_confirm_needed' );
		$this->assertStringNotContainsString( 'notice-error', $this->render( $id ) );
	}

	public function test_a_skipped_hour_carries_the_nearest_time_and_the_box_prints_it() {
		update_option( 'timezone_string', 'Europe/Paris' );
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();

		$this->save( $id, $this->future_fields( array( 'perfexpiry_date' => '2037-03-29', 'perfexpiry_time' => '02:30' ) ) );
		$location = apply_filters( 'redirect_post_location', 'http://example.org/wp-admin/post.php?post=1' );

		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertStringContainsString( 'perfexpiry_near=', $location );
		$html = $this->refused_box( $id, $location );
		$this->assertMatchesRegularExpression( '/The nearest valid time is \d{2}:\d{2}\./', $html );
		$this->assertStringContainsString( 'value="02:30"', $html );
	}

	public function test_the_redirect_does_not_double_encode_the_typed_time() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();
		$this->save( $id, $this->future_fields( array( 'perfexpiry_date' => '2001-01-03' ) ) );
		$location = apply_filters( 'redirect_post_location', 'http://example.org/wp-admin/post.php?post=1' );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
		$this->assertSame( '09:00', $args['perfexpiry_time'] );
	}

	public function test_a_date_before_the_publish_date_is_refused_with_its_message() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create( array( 'post_status' => 'future', 'post_date' => '2037-09-01 10:00:00', 'post_date_gmt' => '2037-09-01 10:00:00' ) );

		$this->save( $id, $this->future_fields() );
		$location = apply_filters( 'redirect_post_location', 'http://example.org/wp-admin/post.php?post=1' );

		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertStringContainsString( 'perfexpiry_error=perfexpiry_before_publish', $location );
		$this->assertStringContainsString( 'The expiry must be after the publish date.', $this->refused_box( $id, $location ) );
	}

	public function test_a_bad_action_is_refused_with_its_message() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();

		$this->save( $id, $this->future_fields( array( 'perfexpiry_action' => 'trash' ) ) );
		$location = apply_filters( 'redirect_post_location', 'http://example.org/wp-admin/post.php?post=1' );

		$this->assertSame( '', get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertStringContainsString( 'Choose Draft or Private.', $this->refused_box( $id, $location ) );
	}
}
