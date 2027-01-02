<?php
/**
 * Multisite: each site runs its own expiries with its own lock, options and cron event (SPEC §11, §12, F9).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Plugin;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\Lock;
use Performant\PostExpiry\Schedule\NextDue;
use WP_UnitTestCase;

/**
 * Every test skips on a single site; bin/check runs this suite again with WP_MULTISITE=1.
 */
class MultisiteTest extends WP_UnitTestCase {

	private const DUE   = 1700000000; // In the past: due at any run time.
	private const LATER = 4000000000; // Far future: never due during a test.

	/**
	 * Sites this test created; their real tables are dropped in tear_down().
	 *
	 * @var int[]
	 */
	private array $sites = array();

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		// The test base turns CREATE TABLE into CREATE TEMPORARY TABLE. A new site's tables are created inside the
		// test, and MySQL (unlike MariaDB) can't use a temporary table twice in one query, so they must be real.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down() {
		foreach ( $this->sites as $site ) {
			wp_delete_site( $site );
		}
		$this->sites = array();
		parent::tear_down();
	}

	/**
	 * A new site, remembered so tear_down() drops its real tables.
	 */
	private function new_site(): int {
		$site          = self::factory()->blog->create();
		$this->sites[] = $site;
		return $site;
	}

	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	/**
	 * Runs a callback with one site switched to, then switches back.
	 *
	 * @param int      $site     Blog id.
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	private function on_site( int $site, callable $callback ) {
		switch_to_blog( $site );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * A published item with an expiry time, on the current site, with the site's next-due option recomputed.
	 *
	 * @param int $at Expiry time.
	 */
	private function scheduled_post( int $at ): int {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		add_post_meta( $id, MetaFields::AT, $at, true );
		NextDue::recompute();
		return $id;
	}

	/**
	 * A new site with one item due now. Returns the blog id and the item id.
	 */
	private function site_with_one_due_item(): array {
		$site = $this->new_site();
		$post = $this->on_site( $site, fn() => $this->scheduled_post( self::DUE ) );
		return array( $site, $post );
	}

	/**
	 * Times of this site's cron events for the plugin hook.
	 *
	 * @return int[]
	 */
	private function cron_times(): array {
		$found = array();
		foreach ( _get_cron_array() as $ts => $hooks ) {
			if ( isset( $hooks[ NextDue::HOOK ] ) ) {
				$found[] = (int) $ts;
			}
		}
		return $found;
	}

	/**
	 * Everything one site keeps for an item, read on the current site.
	 *
	 * @param int $post Item id.
	 */
	private function snapshot( int $post ): array {
		return array(
			'status'  => get_post_status( $post ),
			'at'      => get_post_meta( $post, MetaFields::AT, true ),
			'next'    => get_option( NextDue::OPTION ),
			'history' => get_option( History::OPTION, array() ),
			'cron'    => $this->cron_times(),
		);
	}

	public function test_a_batch_on_one_site_expires_only_that_sites_item() {
		$this->require_multisite();
		[ $a, $item_a ] = $this->site_with_one_due_item();
		[ $b, $item_b ] = $this->site_with_one_due_item();
		$b_before       = $this->on_site( $b, fn() => $this->snapshot( $item_b ) );

		$run = $this->on_site( $a, fn() => BatchRunner::run( 'request' ) );

		$this->assertTrue( $run['ran'] );
		$this->assertSame( 1, $run['expired'] );
		$this->assertSame( 'draft', $this->on_site( $a, fn() => get_post_status( $item_a ) ) );
		$this->assertSame( $b_before, $this->on_site( $b, fn() => $this->snapshot( $item_b ) ) );

		$this->on_site( $b, fn() => BatchRunner::run( 'request' ) );
		$this->assertSame( 'draft', $this->on_site( $b, fn() => get_post_status( $item_b ) ) );
	}

	public function test_each_site_has_its_own_lock() {
		$this->require_multisite();
		[ $a, $item_a ] = $this->site_with_one_due_item();
		[ $b, $item_b ] = $this->site_with_one_due_item();

		// A's runner is mid-run and holds A's lock.
		$this->assertTrue( $this->on_site( $a, fn() => Lock::acquire( time() ) ) );

		$run_b = $this->on_site( $b, fn() => BatchRunner::run( 'request' ) );
		$this->assertTrue( $run_b['ran'] );
		$this->assertSame( 1, $run_b['expired'] );
		$this->assertSame( 'draft', $this->on_site( $b, fn() => get_post_status( $item_b ) ) );

		$run_a = $this->on_site( $a, fn() => BatchRunner::run( 'request' ) );
		$this->assertFalse( $run_a['ran'] );
		$this->assertSame( 'publish', $this->on_site( $a, fn() => get_post_status( $item_a ) ) );

		$this->on_site( $a, fn() => Lock::release() );
	}

	public function test_a_site_created_after_network_activation_starts_clean_and_schedules_its_own_event() {
		$this->require_multisite();
		$previous = get_site_option( 'active_sitewide_plugins', array() );
		update_site_option( 'active_sitewide_plugins', array_merge( $previous, array( plugin_basename( PERFEXPIRY_FILE ) => 1700000000 ) ) );

		try {
			$site = $this->new_site();

			$this->on_site(
				$site,
				function () {
					$this->assertNotFalse( get_option( NextDue::OPTION ) );
					$this->assertSame( 0, (int) get_option( NextDue::OPTION ) );
					$this->assertContains( 'post', PostTypes::offered() );
					$this->assertContains( 'page', PostTypes::offered() );

					$this->scheduled_post( self::DUE );
					$this->scheduled_post( self::LATER );

					$run = BatchRunner::run( 'request' );
					$this->assertSame( 1, $run['expired'] );
					$this->assertSame( self::LATER, (int) get_option( NextDue::OPTION ) );
					$this->assertSame( self::LATER, wp_next_scheduled( NextDue::HOOK ) );
				}
			);
		} finally {
			update_site_option( 'active_sitewide_plugins', $previous );
		}
	}

	public function test_network_deactivation_removes_every_sites_event_and_keeps_their_data() {
		$this->require_multisite();
		$sites = array( $this->new_site(), $this->new_site() );
		$items = array();
		foreach ( $sites as $site ) {
			$items[] = $this->on_site( $site, fn() => $this->scheduled_post( self::LATER ) );
		}
		foreach ( $sites as $site ) {
			$this->assertSame( self::LATER, $this->on_site( $site, fn() => wp_next_scheduled( NextDue::HOOK ) ) );
		}

		Plugin::deactivate( true );

		foreach ( $sites as $i => $site ) {
			$this->on_site(
				$site,
				function () use ( $items, $i ) {
					$this->assertFalse( wp_next_scheduled( NextDue::HOOK ) );
					$this->assertSame( self::LATER, (int) get_option( NextDue::OPTION ) );
					$this->assertSame( self::LATER, (int) get_post_meta( $items[ $i ], MetaFields::AT, true ) );
					$this->assertSame( 'publish', get_post_status( $items[ $i ] ) );
				}
			);
		}
	}
}
