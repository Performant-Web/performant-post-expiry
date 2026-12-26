<?php
/**
 * Tests for Schedule\NextDue: the autoloaded next-due time and the single cron event (SPEC §9 #6, §14, F9).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Plugin;
use Performant\PostExpiry\Schedule\NextDue;
use WP_UnitTestCase;

/**
 * Covers recompute(), the cron step, activation and deactivation.
 */
class NextDueTest extends WP_UnitTestCase {

	private const T = 4000000000;

	public function set_up() {
		parent::set_up();
		delete_option( NextDue::OPTION );
		wp_clear_scheduled_hook( NextDue::HOOK );
	}

	private function post_at( int $at ): int {
		$id = self::factory()->post->create();
		add_post_meta( $id, '_perfexpiry_at', $at, true );
		return $id;
	}

	private function events(): array {
		$found = array();
		foreach ( _get_cron_array() as $ts => $hooks ) {
			if ( isset( $hooks[ NextDue::HOOK ] ) ) {
				$found[] = $ts;
			}
		}
		return $found;
	}

	private function autoloaded(): bool {
		global $wpdb;
		return in_array( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", NextDue::OPTION ) ), array( 'yes', 'on' ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_earliest_time_is_stored_autoloaded_with_one_event() {
		$this->post_at( self::T + 300 );
		$first = $this->post_at( self::T + 100 );
		$this->post_at( self::T + 200 );

		$this->assertSame( self::T + 100, NextDue::recompute() );
		$this->assertSame( self::T + 100, (int) get_option( NextDue::OPTION ) );
		$this->assertTrue( $this->autoloaded() );
		$this->assertSame( array( self::T + 100 ), $this->events() );

		delete_post_meta( $first, '_perfexpiry_at' );
		$this->assertSame( self::T + 200, NextDue::recompute() );
		$this->assertSame( self::T + 200, (int) get_option( NextDue::OPTION ) );
	}

	public function test_no_expiries_gives_zero() {
		$id = $this->post_at( self::T + 100 );
		NextDue::recompute();
		delete_post_meta( $id, '_perfexpiry_at' );
		$this->assertSame( 0, NextDue::recompute() );
		$this->assertSame( 0, (int) get_option( NextDue::OPTION ) );
	}

	public function test_held_items_do_not_count() {
		$id = $this->post_at( self::T + 100 );
		add_post_meta( $id, NextDue::REFUSED, 1 );
		$this->assertSame( 0, NextDue::recompute() );
	}

	public function test_a_save_costs_at_most_three_queries() {
		global $wpdb;
		NextDue::activate_site();
		$id = self::factory()->post->create();
		update_post_meta( $id, '_perfexpiry_at', self::T + 100 );

		$before = $wpdb->num_queries;
		NextDue::recompute();
		$this->assertLessThanOrEqual( 3, $wpdb->num_queries - $before );
	}

	public function test_activate_creates_the_option_and_picks_up_overdue_items() {
		Plugin::activate();
		$this->assertSame( 0, (int) get_option( NextDue::OPTION ) );
		$this->assertTrue( $this->autoloaded() );

		delete_option( NextDue::OPTION );
		$this->post_at( 1000000000 );
		Plugin::activate();
		$this->assertSame( 1000000000, (int) get_option( NextDue::OPTION ) );
		$this->assertNotEmpty( $this->events() );
	}

	public function test_deactivate_removes_the_event_and_keeps_data() {
		$id = $this->post_at( self::T + 100 );
		NextDue::recompute();
		$this->assertNotEmpty( $this->events() );

		Plugin::deactivate();
		$this->assertSame( array(), $this->events() );
		$this->assertSame( self::T + 100, (int) get_option( NextDue::OPTION ) );
		$this->assertSame( self::T + 100, (int) get_post_meta( $id, '_perfexpiry_at', true ) );
	}

	public function test_network_activation_creates_the_option_on_each_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$ids = array( self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			delete_option( NextDue::OPTION );
			restore_current_blog();
		}

		Plugin::activate( true );

		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			$this->assertSame( 0, get_option( NextDue::OPTION ) );
			restore_current_blog();
		}
	}
}
