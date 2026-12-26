<?php
/**
 * Tests for Expiry\Validator: the rules for setting an expiry (SPEC §12 set-expiry, F1, F2).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\Validator;
use WP_UnitTestCase;

/**
 * Covers F1 (time, action, type) and F2 (confirmation).
 */
class SetExpiryTest extends WP_UnitTestCase {

	private const NOW = 1800000000;

	public function tear_down() {
		delete_option( 'show_on_front' );
		delete_option( 'page_on_front' );
		parent::tear_down();
	}

	private function post( array $args = array() ): \WP_Post {
		return get_post( self::factory()->post->create( $args ) );
	}

	private function code( $result ): string {
		$this->assertWPError( $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		return $result->get_error_code();
	}

	public function test_a_future_time_on_a_published_post_is_allowed() {
		$this->assertTrue( Validator::check( $this->post(), self::NOW + 3600, 'draft', '', self::NOW ) );
	}

	public function test_a_past_time_is_refused_with_the_f1_wording() {
		$result = Validator::check( $this->post(), self::NOW - 1, 'draft', '', self::NOW );

		$this->assertSame( 'perfexpiry_past', $this->code( $result ) );
		$this->assertSame( 'Choose a time in the future.', $result->get_error_message() );
	}

	public function test_a_future_post_needs_an_expiry_after_its_publish_date() {
		$publish = self::NOW + 86400;
		$post    = $this->post(
			array(
				'post_status'   => 'future',
				'post_date'     => gmdate( 'Y-m-d H:i:s', $publish ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $publish ),
			)
		);

		$this->assertSame( 'perfexpiry_before_publish', $this->code( Validator::check( $post, $publish, 'draft', '', self::NOW ) ) );
		$this->assertTrue( Validator::check( $post, $publish + 60, 'draft', '', self::NOW ) );
	}

	public function test_a_type_that_is_not_offered_is_refused() {
		$post = $this->post( array( 'post_type' => 'nav_menu_item' ) );

		$this->assertSame( 'perfexpiry_type_not_offered', $this->code( Validator::check( $post, self::NOW + 60, 'draft', '', self::NOW ) ) );
	}

	public function test_an_action_other_than_draft_or_private_is_refused() {
		$this->assertSame( 'perfexpiry_bad_action', $this->code( Validator::check( $this->post(), self::NOW + 60, 'trash', '', self::NOW ) ) );
	}

	public function test_an_empty_action_takes_the_default() {
		$this->assertTrue( Validator::check( $this->post(), self::NOW + 60, '', '', self::NOW ) );
	}

	public function test_default_action_is_private_for_products_and_draft_otherwise() {
		$this->assertSame( 'private', Validator::default_action( 'product' ) );
		$this->assertSame( 'draft', Validator::default_action( 'page' ) );
	}

	public function test_the_front_page_needs_its_confirmation() {
		$post = $this->post( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $post->ID );

		$result = Validator::check( $post, self::NOW + 60, 'draft', '', self::NOW );

		$this->assertSame( 'perfexpiry_confirm_needed', $this->code( $result ) );
		$this->assertStringContainsString( 'This is your front page.', $result->get_error_message() );
		$this->assertStringContainsString( 'Tick "Yes, take my front page off on this date"', $result->get_error_message() );
		$this->assertSame( 'perfexpiry_confirm_needed', $this->code( Validator::check( $post, self::NOW + 60, 'draft', 'posts', self::NOW ) ) );
		$this->assertTrue( Validator::check( $post, self::NOW + 60, 'draft', 'front', self::NOW ) );
	}
}
