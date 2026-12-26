<?php
/**
 * Edge cases from SPEC §12: saved twice, cancelled mid-batch, password, sticky, children, copies, WooCommerce off,
 * custom types, and no outside calls (SPEC §6 Must never 1, 4 and 9).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\Expirer;
use Performant\PostExpiry\Undo\Restorer;
use WP_UnitTestCase;

/**
 * Each test goes through the real BatchRunner or Expirer. Fixed times are used where the Expirer is called directly.
 */
class EdgeCasesTest extends WP_UnitTestCase {

	private const NOW = 1900000000;

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		delete_option( History::OPTION );
	}

	public function tear_down() {
		delete_option( History::OPTION );
		delete_option( 'sticky_posts' );
		delete_option( 'perfexpiry_post_types' );
		unregister_post_type( 'book' );
		unregister_post_type( 'product' );
		parent::tear_down();
	}

	/**
	 * A published item of a type with an expiry date.
	 *
	 * @param int                  $due  Due time.
	 * @param array<string, mixed> $args Extra post fields.
	 */
	private function due( int $due, array $args = array() ): int {
		$id = self::factory()->post->create( array_merge( array( 'post_status' => 'publish' ), $args ) );
		update_post_meta( $id, '_perfexpiry_at', $due );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		return $id;
	}

	/**
	 * History rows for one post.
	 *
	 * @param int $id Post id.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_for( int $id ): array {
		return array_values(
			array_filter(
				History::page( 1, History::CAP )['rows'],
				static fn( $row ) => (int) $row['post_id'] === $id
			)
		);
	}

	public function test_saved_twice_gives_one_date_and_one_history_row() {
		$due = self::NOW + 60;
		$id  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		update_post_meta( $id, '_perfexpiry_at', $due );
		update_post_meta( $id, '_perfexpiry_at', $due );
		wp_update_post( array( 'ID' => $id ) );

		$this->assertCount( 1, get_post_meta( $id, '_perfexpiry_at', false ) );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', $due + 1 ) );
		$this->assertSame( 'gone', Expirer::expire( $id, 'cron', $due + 2 ) );
		$this->assertCount( 1, $this->rows_for( $id ) );
	}

	public function test_cancelled_after_the_batch_chose_it_is_not_changed() {
		$first  = $this->due( time() - 200 );
		$second = $this->due( time() - 100 );
		// The second item is cancelled while the first one is being expired, after the batch picked both ids.
		$cancel = static function () use ( $second ) {
			delete_post_meta( $second, '_perfexpiry_at' );
		};
		add_action( 'perfexpiry_expired', $cancel );

		$result = BatchRunner::run( 'cron' );
		remove_action( 'perfexpiry_expired', $cancel );

		$this->assertSame( 1, $result['expired'] );
		$this->assertSame( 'draft', get_post_status( $first ) );
		$this->assertSame( 'publish', get_post_status( $second ) );
		$this->assertSame( array(), $this->rows_for( $second ) );
	}

	public function test_a_password_protected_post_keeps_its_password() {
		$id = $this->due( self::NOW - 1, array( 'post_password' => 'secret' ) );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );

		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 'secret', get_post( $id )->post_password );
	}

	public function test_a_sticky_post_stays_sticky() {
		$id = $this->due( self::NOW - 1 );
		stick_post( $id );

		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', self::NOW ) );

		$this->assertContains( $id, get_option( 'sticky_posts' ) );
	}

	public function test_child_pages_of_an_expired_parent_are_unchanged() {
		$parent = $this->due( self::NOW - 1, array( 'post_type' => 'page' ) );
		$child  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_parent' => $parent,
			)
		);

		$this->assertSame( 'expired', Expirer::expire( $parent, 'cron', self::NOW ) );

		$this->assertSame( 'publish', get_post_status( $child ) );
		$this->assertSame( $parent, (int) get_post( $child )->post_parent );
	}

	public function test_copies_with_the_expiry_meta_each_expire_once_on_their_own_date() {
		$original = $this->due( self::NOW - 1 );
		$copy     = $this->due( self::NOW + 100 );

		$this->assertSame( 'expired', Expirer::expire( $original, 'cron', self::NOW ) );
		$this->assertSame( 'gone', Expirer::expire( $copy, 'cron', self::NOW ) );
		$this->assertSame( 'publish', get_post_status( $copy ) );

		$this->assertSame( 'expired', Expirer::expire( $copy, 'cron', self::NOW + 200 ) );
		$this->assertSame( 'gone', Expirer::expire( $original, 'cron', self::NOW + 200 ) );
		$this->assertSame( 'gone', Expirer::expire( $copy, 'cron', self::NOW + 300 ) );
		$this->assertCount( 1, $this->rows_for( $original ) );
		$this->assertCount( 1, $this->rows_for( $copy ) );
	}

	public function test_without_woocommerce_products_and_a_confirmed_shop_page_still_expire() {
		register_post_type( 'product', array( 'public' => true ) );
		$product = $this->due( time() - 100, array( 'post_type' => 'product' ) );
		$shop    = $this->due( time() - 50, array( 'post_type' => 'page' ) );
		update_post_meta( $shop, '_perfexpiry_confirmed', 'shop' );
		// The page options WooCommerce leaves behind; they must not matter while it is off.
		update_option( 'woocommerce_shop_page_id', $shop );

		$result = BatchRunner::run( 'cron' );
		delete_option( 'woocommerce_shop_page_id' );

		$this->assertSame( 2, $result['expired'] );
		$this->assertSame( 'draft', get_post_status( $product ) );
		$this->assertSame( 'draft', get_post_status( $shop ) );
	}

	public function test_a_custom_type_expires_and_keeps_running_after_it_is_unticked() {
		register_post_type( 'book', array( 'public' => true ) );
		PostTypes::save( array( 'post', 'book' ) );
		$first = $this->due( time() - 100, array( 'post_type' => 'book' ) );
		$this->assertSame( 1, BatchRunner::run( 'cron' )['expired'] );
		$this->assertSame( 'draft', get_post_status( $first ) );

		$later = $this->due( time() - 100, array( 'post_type' => 'book' ) );
		PostTypes::save( array( 'post' ) );
		$this->assertFalse( PostTypes::is_offered( 'book' ) );

		$this->assertSame( 1, BatchRunner::run( 'cron' )['expired'] );
		$this->assertSame( 'draft', get_post_status( $later ) );
	}

	public function test_no_outside_request_is_made_to_set_expire_or_undo() {
		$calls = 0;
		$count = static function ( $pre ) use ( &$calls ) {
			++$calls;
			return $pre;
		};
		add_filter( 'pre_http_request', $count );

		foreach ( array( 'cron', 'request', 'button' ) as $how ) {
			BatchRunner::reset_request_count();
			$id = $this->due( time() - 100 );
			$this->assertSame( 1, BatchRunner::run( $how )['expired'], $how );
			$this->assertSame( 'draft', get_post_status( $id ), $how );
		}
		$this->assertTrue( Restorer::undo( History::page( 1 )['rows'][0]['id'] ) );

		remove_filter( 'pre_http_request', $count );
		$this->assertSame( 0, $calls );
	}
}
