<?php
/**
 * Tests for Expiry\SpecialPages: which pages hold the site up and the wording for each (SPEC §9 component 4, F2).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\SpecialPages;
use WP_UnitTestCase;

/**
 * Covers F2: front and posts pages, WooCommerce's shop, cart, checkout and my-account pages, and their wording.
 */
class SpecialPagesTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'show_on_front' );
		delete_option( 'page_on_front' );
		delete_option( 'page_for_posts' );
		parent::tear_down();
	}

	public function test_with_a_static_front_page_that_id_is_the_front_role() {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );

		$this->assertSame( 'front', SpecialPages::role_of( $page_id ) );
	}

	public function test_with_a_static_front_page_the_posts_page_is_the_posts_role() {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $page_id );

		$this->assertSame( 'posts', SpecialPages::role_of( $page_id ) );
	}

	public function test_any_other_page_has_no_role() {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );

		$this->assertNull( SpecialPages::role_of( $page_id ) );
	}

	public function test_when_the_front_shows_latest_posts_neither_page_has_a_role() {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', $page_id );
		update_option( 'page_for_posts', $page_id );

		$this->assertNull( SpecialPages::role_of( $page_id ) );
	}

	public function test_woocommerce_pages_have_their_roles_when_woocommerce_is_active() {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$expected = array(
			'shop'      => 'shop',
			'cart'      => 'cart',
			'checkout'  => 'checkout',
			'myaccount' => 'myaccount',
		);
		foreach ( $expected as $role => $option_key ) {
			$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
			update_option( 'woocommerce_' . $option_key . '_page_id', $page_id );

			$this->assertSame( $role, SpecialPages::role_of( $page_id ), $role );
		}
	}

	public function test_every_role_has_non_empty_wording_and_the_front_texts_match_spec() {
		foreach ( array( 'front', 'posts', 'shop', 'cart', 'checkout', 'myaccount' ) as $role ) {
			$this->assertNotSame( '', SpecialPages::notice( $role ), $role );
			$this->assertNotSame( '', SpecialPages::confirm_label( $role ), $role );
			$this->assertNotSame( '', SpecialPages::refusal( $role ), $role );
		}

		$this->assertSame(
			'This is your front page. Visitors to your home page will see your latest posts or an error after this date.',
			SpecialPages::notice( 'front' )
		);
		$this->assertSame( 'Yes, take my front page off on this date', SpecialPages::confirm_label( 'front' ) );
		$this->assertSame( 'This is now your front page; confirm in the editor', SpecialPages::refusal( 'front' ) );
	}

	public function test_role_of_runs_no_database_query_once_the_options_are_loaded() {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );
		SpecialPages::role_of( $page_id ); // Loads the autoloaded options into the cache.

		global $wpdb;
		$before = $wpdb->num_queries;
		SpecialPages::role_of( $page_id );

		$this->assertSame( $before, $wpdb->num_queries );
	}
}
