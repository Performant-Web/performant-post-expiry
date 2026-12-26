<?php
/**
 * Tests for Expiry\PostTypes: which post types the expiry is offered on (SPEC §9 component 5, F7).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\PostTypes;
use WP_UnitTestCase;

/**
 * Covers F7: posts, pages and products by default, any public type, never attachments.
 */
class PostTypesTest extends WP_UnitTestCase {

	/**
	 * Whether this test registered a stand-in 'product' type, so tear_down removes only that one.
	 *
	 * @var bool
	 */
	private $registered_stub_product = false;

	public function tear_down() {
		delete_option( 'perfexpiry_post_types' );
		unregister_post_type( 'perfexpiry_book' );
		unregister_post_type( 'perfexpiry_hidden' );
		if ( $this->registered_stub_product ) {
			unregister_post_type( 'product' );
		}
		parent::tear_down();
	}

	public function test_with_no_stored_option_posts_and_pages_are_offered_by_default() {
		delete_option( 'perfexpiry_post_types' );

		$expected = class_exists( 'WooCommerce' ) ? array( 'page', 'post', 'product' ) : array( 'page', 'post' );

		$this->assertEqualsCanonicalizing( $expected, PostTypes::offered() );
	}

	public function test_with_no_stored_option_product_is_offered_when_a_public_product_type_is_registered() {
		if ( post_type_exists( 'product' ) ) {
			$this->markTestSkipped( 'WooCommerce already registers product; this stands in for it only when it is absent.' );
		}
		register_post_type(
			'product',
			array(
				'public' => true,
				'label'  => 'Products',
			)
		);
		$this->registered_stub_product = true;
		delete_option( 'perfexpiry_post_types' );

		$this->assertEqualsCanonicalizing( array( 'page', 'post', 'product' ), PostTypes::offered() );
	}

	public function test_save_turns_autoload_off_when_the_option_already_exists() {
		add_option( 'perfexpiry_post_types', array( 'post' ), '', true );

		PostTypes::save( array( 'page' ) );

		$this->assertSame( array( 'page' ), get_option( 'perfexpiry_post_types' ) );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfexpiry_post_types' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}

	public function test_reading_the_offered_types_does_not_write_the_option() {
		delete_option( 'perfexpiry_post_types' );

		PostTypes::offered();

		$this->assertFalse( get_option( 'perfexpiry_post_types' ) );
	}

	public function test_a_registered_public_custom_type_can_be_ticked() {
		register_post_type( 'perfexpiry_book', array( 'public' => true ) );

		$choices = PostTypes::choices();

		$this->assertArrayHasKey( 'perfexpiry_book', $choices );
	}

	public function test_attachments_and_non_public_types_are_never_offered_as_choices() {
		register_post_type( 'perfexpiry_hidden', array( 'public' => false ) );

		$choices = PostTypes::choices();

		$this->assertArrayNotHasKey( 'attachment', $choices );
		$this->assertArrayNotHasKey( 'perfexpiry_hidden', $choices );
	}

	public function test_save_keeps_only_offerable_slugs_without_duplicates_and_stores_without_autoload() {
		$stored = PostTypes::save( array( 'attachment', 'nope', 'page', 'page' ) );

		$this->assertSame( array( 'page' ), $stored );
		$this->assertSame( array( 'page' ), get_option( 'perfexpiry_post_types' ) );

		// Read the flag straight from the row: get_option() does not report it. WordPress 6.6+ stores 'off', older 'no'.
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfexpiry_post_types' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}

	public function test_saving_an_empty_list_is_allowed_and_offers_nothing() {
		PostTypes::save( array() );

		$this->assertSame( array(), PostTypes::offered() );
	}

	public function test_a_filter_cannot_add_attachments_to_the_offered_types() {
		add_filter(
			'perfexpiry_post_types',
			static function ( $slugs ) {
				return array_merge( $slugs, array( 'attachment' ) );
			}
		);

		$this->assertFalse( PostTypes::is_offered( 'attachment' ) );
		$this->assertNotContains( 'attachment', PostTypes::offered() );
	}

	public function test_a_filter_can_remove_a_type_from_the_offered_types() {
		add_filter(
			'perfexpiry_post_types',
			static function ( $slugs ) {
				return array_diff( $slugs, array( 'page' ) );
			}
		);

		$this->assertFalse( PostTypes::is_offered( 'page' ) );
	}
}
