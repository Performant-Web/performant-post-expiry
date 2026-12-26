<?php
/**
 * Tests for Expiry\MetaFields over the REST posts routes (SPEC §12 set-expiry, F1).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\MetaFields;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers F1 over REST: stored in UTC, refused past and before-publish times, unticked types, capabilities, unset.
 */
class SetExpiryRestTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'perfexpiry_post_types' );
		unregister_post_type( 'product' );
		parent::tear_down();
	}

	private function as_role( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	private function write( string $base, int $id, array $meta, array $extra = array(), string $context = 'edit' ) {
		MetaFields::register();
		$request = new WP_REST_Request( 'POST', "/wp/v2/{$base}/{$id}" );
		$request->set_body_params( array( 'meta' => $meta ) + $extra );
		$request->set_param( 'context', $context );
		return rest_do_request( $request );
	}

	public function test_an_editor_sets_an_expiry_and_it_shows_in_edit_context_only() {
		$editor = $this->as_role( 'editor' );
		$id     = self::factory()->post->create();
		$at     = time() + DAY_IN_SECONDS;

		$meta     = array(
			'_perfexpiry_at'     => $at,
			'_perfexpiry_action' => 'draft',
		);
		$response = $this->write( 'posts', $id, $meta );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $at, (int) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'draft', get_post_meta( $id, '_perfexpiry_action', true ) );
		$this->assertSame( $editor, (int) get_post_meta( $id, '_perfexpiry_set_by', true ) );
		$this->assertSame( $at, $response->get_data()['meta']['_perfexpiry_at'] );

		$view = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/posts/{$id}" ) )->get_data();
		$this->assertArrayNotHasKey( '_perfexpiry_at', $view['meta'] ?? array() );
		$this->assertArrayNotHasKey( '_perfexpiry_set_by', $response->get_data()['meta'] );
	}

	public function test_a_past_time_is_refused_and_nothing_is_stored() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();

		$response = $this->write( 'posts', $id, array( '_perfexpiry_at' => time() - 60 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Choose a time in the future.', $response->as_error()->get_error_message() );
		$this->assertFalse( metadata_exists( 'post', $id, '_perfexpiry_at' ) );
	}

	public function test_an_expiry_before_the_publish_date_of_a_scheduled_post_is_refused() {
		$this->as_role( 'editor' );
		$id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ),
			)
		);

		$response = $this->write( 'posts', $id, array( '_perfexpiry_at' => time() + DAY_IN_SECONDS ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'The expiry must be after the publish date.', $response->as_error()->get_error_message() );
	}

	public function test_a_product_with_no_action_gets_private() {
		register_post_type(
			'product',
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		rest_get_server();
		add_action( 'rest_api_init', static fn() => ( new \WP_REST_Posts_Controller( 'product' ) )->register_routes() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->as_role( 'administrator' );
		$id = self::factory()->post->create( array( 'post_type' => 'product' ) );

		$response = $this->write( 'product', $id, array( '_perfexpiry_at' => time() + DAY_IN_SECONDS ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'private', get_post_meta( $id, '_perfexpiry_action', true ) );
	}

	public function test_an_unticked_type_stores_nothing() {
		update_option( 'perfexpiry_post_types', array( 'page' ) );
		$this->as_role( 'editor' );
		$id = self::factory()->post->create();

		$this->write( 'posts', $id, array( '_perfexpiry_at' => time() + DAY_IN_SECONDS ) );

		$this->assertFalse( metadata_exists( 'post', $id, '_perfexpiry_at' ) );
	}

	public function test_a_contributor_cannot_write_to_another_authors_post() {
		$this->as_role( 'contributor' );
		$id = self::factory()->post->create( array( 'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ) ) );

		$response = $this->write( 'posts', $id, array( '_perfexpiry_at' => time() + DAY_IN_SECONDS ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( metadata_exists( 'post', $id, '_perfexpiry_at' ) );
	}

	public function test_writing_zero_removes_all_our_keys() {
		$this->as_role( 'editor' );
		$id   = self::factory()->post->create();
		$meta = array(
			'_perfexpiry_at'     => time() + DAY_IN_SECONDS,
			'_perfexpiry_action' => 'private',
		);
		$this->write( 'posts', $id, $meta );

		$this->write( 'posts', $id, array( '_perfexpiry_at' => 0 ) );

		foreach ( array( '_perfexpiry_at', '_perfexpiry_action', '_perfexpiry_confirmed', '_perfexpiry_set_by' ) as $key ) {
			$this->assertFalse( metadata_exists( 'post', $id, $key ), $key );
		}
	}
}
