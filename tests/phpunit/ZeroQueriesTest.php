<?php
/**
 * Tests that a request with nothing due costs nothing (SPEC §12 zero-queries).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Run\RequestCheck;
use WP_UnitTestCase;

/**
 * The due check adds no query and loads no other file.
 */
class ZeroQueriesTest extends WP_UnitTestCase {

	public function test_check_with_nothing_due_runs_no_query_and_loads_no_file() {
		global $wpdb;
		update_option( 'perfexpiry_next_due', 0 );
		get_option( 'perfexpiry_next_due' );
		class_exists( RequestCheck::class );

		$files   = get_included_files();
		$queries = $wpdb->num_queries;

		RequestCheck::check();

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( array(), array_diff( get_included_files(), $files ) );
	}
}
