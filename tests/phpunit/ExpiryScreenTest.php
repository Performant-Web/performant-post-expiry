<?php
/**
 * Tests for Admin\ExpiryScreen: the menu, the Waiting tab, the cron note and the assets (SPEC §9 component 15, F4, F5, §10).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Admin\ExpiryScreen;
use Performant\PostExpiry\Expiry\MetaFields;
use WP_UnitTestCase;

/**
 * Renders the tab to a string and reads it.
 */
class ExpiryScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// The test stack runs with DISABLE_WP_CRON; each test says which note it expects.
		add_filter( 'perfexpiry_cron_disabled', '__return_false' );
	}

	public function tear_down() {
		remove_all_filters( 'perfexpiry_cron_disabled' );
		unset( $GLOBALS['submenu']['tools.php'], $_GET['tab'], $_GET['paged'] );
		wp_dequeue_script( ExpiryScreen::HANDLE );
		parent::tear_down();
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function waiting( string $title, int $at ): int {
		$id = self::factory()->post->create( array( 'post_title' => $title ) );
		update_post_meta( $id, MetaFields::AT, $at );
		update_post_meta( $id, MetaFields::ACTION, 'draft' );
		return $id;
	}

	private function render(): string {
		ob_start();
		ExpiryScreen::render();
		return (string) ob_get_clean();
	}

	private function menu_slugs(): array {
		global $submenu;
		unset( $submenu['tools.php'] );
		ExpiryScreen::add_menu();
		return array_column( (array) ( $submenu['tools.php'] ?? array() ), 2 );
	}

	public function test_the_menu_is_there_for_an_editor_and_not_for_an_author() {
		global $menu;
		$menu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->as_role( 'editor' );
		$this->assertContains( ExpiryScreen::SLUG, $this->menu_slugs() );

		$this->as_role( 'author' );
		$this->assertNotContains( ExpiryScreen::SLUG, $this->menu_slugs() );
	}

	public function test_three_items_print_in_date_order_with_the_overdue_one_marked() {
		$this->as_role( 'editor' );
		$this->waiting( 'Later item', time() + 7200 );
		$this->waiting( 'Late item', time() - 3600 );
		$this->waiting( 'Soon item', time() + 3600 );

		$html = $this->render();

		$this->assertLessThan( strpos( $html, 'Soon item' ), strpos( $html, 'Late item' ) );
		$this->assertLessThan( strpos( $html, 'Later item' ), strpos( $html, 'Soon item' ) );
		$this->assertSame( 1, substr_count( $html, 'Overdue: runs on the next visit' ) );
		$this->assertStringContainsString( 'Run overdue now', $html );
		$this->assertStringContainsString( 'Items expire at their time when WordPress', $html );
		$this->assertStringContainsString( 'https://developer.wordpress.org/plugins/cron/', $html );
	}

	public function test_run_now_is_absent_when_nothing_is_overdue() {
		$this->as_role( 'editor' );
		$this->waiting( 'Future item', time() + 3600 );

		$this->assertStringNotContainsString( 'Run overdue now', $this->render() );
	}

	public function test_with_none_waiting_it_prints_the_empty_sentence_and_no_table() {
		$this->as_role( 'editor' );

		$html = $this->render();

		$this->assertStringContainsString( 'Nothing is waiting. Set a date from the editor of a post, page or product.', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function test_scheduled_tasks_turned_off_print_the_f4_sentence_instead() {
		$this->as_role( 'editor' );
		remove_all_filters( 'perfexpiry_cron_disabled' );
		add_filter( 'perfexpiry_cron_disabled', '__return_true' );

		$html = $this->render();

		$this->assertStringContainsString( 'scheduled tasks are turned off on this site.', $html );
		$this->assertStringNotContainsString( 'Items expire at their time when WordPress', $html );
	}

	public function test_an_author_is_refused() {
		$this->as_role( 'author' );
		add_filter( 'wp_die_handler', fn() => fn() => throw new \RuntimeException( 'refused' ) );
		$level = ob_get_level();
		$this->expectException( \RuntimeException::class );
		try {
			$this->render();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	public function test_ten_thousand_waiting_items_render_in_at_most_eight_queries() {
		global $wpdb;
		$this->as_role( 'editor' );
		$first = self::factory()->post->create();
		// Bulk insert: 10,000 posts and their date meta in two statements, not 20,000 factory calls.
		$now  = current_time( 'mysql' );
		$gmt  = current_time( 'mysql', true );
		$at   = time() + 3600;
		$rows = array();
		for ( $i = 0; $i < 10000; $i++ ) {
			$rows[] = $wpdb->prepare( '(1, %s, %s, %s, %s, %s, %s, %s)', $now, $gmt, "Bulk $i", 'publish', 'post', "bulk-$i", '' );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_title, post_status, post_type, post_name, post_content) VALUES " . implode( ',', $rows ) );
		$like = $wpdb->esc_like( 'bulk-' ) . '%';
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT ID, %s, %d + ID FROM {$wpdb->posts} WHERE post_name LIKE %s", MetaFields::AT, $at, $like ) );
		// phpcs:enable
		update_post_meta( $first, MetaFields::AT, time() + 60 );
		// Activation creates this autoloaded option; the test site never activated.
		add_option( 'perfexpiry_next_due', 0, '', true );
		wp_cache_flush();
		// A real request has loaded its user before the screen prints.
		get_userdata( get_current_user_id() );
		is_super_admin();

		$count  = 0;
		$filter = function ( $sql ) use ( &$count ) {
			++$count;
			return $sql;
		};
		add_filter( 'query', $filter );
		$html = $this->render();
		remove_filter( 'query', $filter );

		// Multisite reads the network's plugin and theme options in one more query (SPEC §10).
		$this->assertLessThanOrEqual( is_multisite() ? 9 : 8, $count );
		$this->assertStringContainsString( 'perfexpiry-waiting', $html );
		$this->assertStringContainsString( 'paged=201', $html );
	}

	public function test_the_script_loads_on_this_screen_only() {
		$this->as_role( 'editor' );
		ExpiryScreen::add_menu();
		$hook = get_plugin_page_hookname( ExpiryScreen::SLUG, 'tools.php' );

		ExpiryScreen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( ExpiryScreen::HANDLE, 'enqueued' ) );

		ExpiryScreen::enqueue( $hook );
		$this->assertTrue( wp_script_is( ExpiryScreen::HANDLE, 'enqueued' ) );
	}
}
