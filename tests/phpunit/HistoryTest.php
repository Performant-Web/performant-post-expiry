<?php
/**
 * Tests for Log\History: the run history kept in one non-autoloaded option (SPEC §9 component 11, F3, F6).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use WP_UnitTestCase;

/**
 * Covers F3 (a row per expiry), F6 (200 rows, oldest dropped) and the storage rules in SPEC §9.
 */
class HistoryTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( History::OPTION );
		parent::tear_down();
	}

	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'post_id' => 7,
				'title'   => 'Spring sale',
				'from'    => 'publish',
				'to'      => 'draft',
				'due'     => 1900000000,
				'ran'     => 1900000005,
				'how'     => 'cron',
				'set_by'  => 0,
				'result'  => 'expired',
				'reason'  => '',
			),
			$overrides
		);
	}

	public function test_ids_count_up_and_the_newest_row_is_listed_first() {
		$this->assertSame( 1, History::add( $this->row( array( 'post_id' => 1 ) ) ) );
		$this->assertSame( 2, History::add( $this->row( array( 'post_id' => 2 ) ) ) );

		$page = History::page( 1 );

		$this->assertSame( 2, $page['total'] );
		$this->assertSame( 2, $page['rows'][0]['id'] );
		$this->assertSame( 2, $page['rows'][0]['post_id'] );
	}

	public function test_find_returns_the_stored_row_with_its_id() {
		History::add( $this->row( array( 'title' => 'First' ) ) );

		$found = History::find( 1 );

		$this->assertSame( 1, $found['id'] );
		$this->assertSame( 'First', $found['title'] );
		$this->assertSame( 'cron', $found['how'] );
		$this->assertNull( History::find( 99 ) );
	}

	public function test_set_result_changes_only_that_row() {
		History::add( $this->row( array( 'post_id' => 1 ) ) );
		History::add( $this->row( array( 'post_id' => 2 ) ) );

		$this->assertTrue( History::set_result( 1, 'undone' ) );

		$this->assertSame( 'undone', History::find( 1 )['result'] );
		$this->assertSame( 'expired', History::find( 2 )['result'] );
		$this->assertSame( 1, History::find( 1 )['post_id'] );
		$this->assertSame( 2, History::find( 2 )['post_id'] );
	}

	public function test_set_result_refuses_an_unknown_result_and_a_missing_row() {
		History::add( $this->row() );

		$this->assertFalse( History::set_result( 1, 'deleted' ) );
		$this->assertFalse( History::set_result( 42, 'undone' ) );
		$this->assertSame( 'expired', History::find( 1 )['result'] );
	}

	public function test_the_history_keeps_200_rows_and_drops_the_oldest() {
		for ( $i = 0; $i < 200; $i++ ) {
			History::add( $this->row( array( 'post_id' => $i + 1 ) ) );
		}
		$this->assertNotNull( History::find( 1 ) );

		$new_id = History::add( $this->row( array( 'post_id' => 500 ) ) );

		$page = History::page( 1, 200 );
		$this->assertSame( 200, $page['total'] );
		$this->assertSame( 201, $new_id );
		$this->assertSame( 201, $page['rows'][0]['id'] );
		$this->assertNull( History::find( 1 ) );
		$this->assertNotNull( History::find( 2 ) );
	}

	public function test_the_option_is_stored_without_autoload() {
		global $wpdb;
		History::add( $this->row() );

		// get_option() does not expose the autoload flag, so the test reads the column itself.
		$autoload = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", History::OPTION )
		);

		// WordPress writes "no" or "off" depending on version; both mean not autoloaded.
		$this->assertTrue( in_array( $autoload, array( 'no', 'off' ), true ), "autoload is {$autoload}" );
	}

	public function test_a_missing_option_gives_an_empty_page() {
		$page = History::page( 1 );

		$this->assertSame( array(), $page['rows'] );
		$this->assertSame( 0, $page['total'] );
		$this->assertSame( 1, History::add( $this->row() ) );
	}
}
