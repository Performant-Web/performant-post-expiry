<?php
/**
 * Tests that an expiry changes the status and nothing else (SPEC §6 Must never 1, §9 component 10).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Run\Expirer;
use WP_UnitTestCase;

// The test compares the raw table row: that is the thing being proven.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Runs with no current user, as cron and visitor requests do, so core's kses filters are active.
 */
class StatusOnlyTest extends WP_UnitTestCase {

	private const NOW = 1900000000;

	public function test_only_status_and_modified_dates_change() {
		global $wpdb;

		$content = '<p>Hi</p><iframe src="https://example.com/embed"></iframe>';
		$id      = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		// Stored as an editor would have saved it; an update without a user would have stripped the iframe.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		stick_post( $id );
		wp_set_object_terms( $id, array( 'one', 'two' ), 'post_tag' );
		update_post_meta( $id, 'other_meta', 'keep' );
		update_post_meta( $id, '_perfexpiry_at', self::NOW - 1 );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );

		wp_set_current_user( 0 );
		kses_init();
		$before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
		$terms  = wp_get_object_terms( $id, 'post_tag', array( 'fields' => 'ids' ) );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );

		$after = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
		$this->assertSame( 'draft', $after['post_status'] );
		foreach ( array( 'post_status', 'post_modified', 'post_modified_gmt' ) as $column ) {
			unset( $before[ $column ], $after[ $column ] );
		}
		$this->assertSame( $before, $after );
		$this->assertSame( $content, $after['post_content'] );
		$this->assertTrue( is_sticky( $id ) );
		$this->assertSame( 'keep', get_post_meta( $id, 'other_meta', true ) );
		$this->assertSame( $terms, wp_get_object_terms( $id, 'post_tag', array( 'fields' => 'ids' ) ) );
	}

	public function test_a_product_keeps_its_stock_and_prices() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_status( 'publish' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->set_regular_price( '20' );
		$product->set_sale_price( '15' );
		$id = $product->save();
		update_post_meta( $id, '_perfexpiry_at', self::NOW - 1 );
		update_post_meta( $id, '_perfexpiry_action', 'private' );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );

		$after = wc_get_product( $id );
		$this->assertSame( 'private', $after->get_status() );
		$this->assertSame( 5, $after->get_stock_quantity() );
		$this->assertSame( '20', $after->get_regular_price() );
		$this->assertSame( '15', $after->get_sale_price() );
	}
}
