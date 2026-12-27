<?php
/**
 * The v0.2 query budgets, measured: the post list (SPEC §10) and a 100-item bulk edit (SPEC §10, F11).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Admin\BulkEdit;
use Performant\PostExpiry\Admin\QuickEdit;
use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Schedule\NextDue;
use WP_UnitTestCase;

// The test posts form fields directly, as core's bulk edit does; the list is rendered as edit.php renders it.
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

/**
 * Covers +0 queries for the hidden row values, no script or values on an unticked list, and the 100-item bulk edit.
 */
class ListScreenBudgetTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-posts-list-table.php';
		update_option( 'perfexpiry_post_types', array( 'post' ) );
		set_current_screen( 'dashboard' );
		BulkEdit::init();
		QuickEdit::init();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// The list shows 20 rows by default; 50 are needed to measure 50 rows.
		update_user_meta( get_current_user_id(), 'edit_post_per_page', 50 );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		BulkEdit::redirect( '' );
		// Put back what a test took out; add_action() ignores a callback that is already there.
		add_action( 'add_inline_data', array( QuickEdit::class, 'inline_data' ) );
		delete_option( 'perfexpiry_post_types' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Render the rows of one type's list, as edit.php does, and return their HTML.
	 *
	 * @param string $type Post type.
	 */
	private function render_list( string $type ): string {
		set_current_screen( 'edit-' . $type );
		$GLOBALS['post_type'] = $type;
		$table                = new \WP_Posts_List_Table( array( 'screen' => 'edit-' . $type ) );
		$table->prepare_items();
		ob_start();
		$table->display_rows();
		return (string) ob_get_clean();
	}

	public function test_fifty_rows_with_an_expiry_add_no_queries_for_the_hidden_values() {
		global $wpdb;
		foreach ( self::factory()->post->create_many( 50 ) as $id ) {
			update_post_meta( $id, MetaFields::AT, time() + 30 * DAY_IN_SECONDS );
			update_post_meta( $id, MetaFields::ACTION, 'draft' );
		}
		// Warm the one non-autoloaded read of the ticked types, as the editor and the list share it.
		PostTypes::is_offered( 'post' );
		$this->render_list( 'post' );

		$before = $wpdb->num_queries;
		$with   = $this->render_list( 'post' );
		$on     = $wpdb->num_queries - $before;

		remove_action( 'add_inline_data', array( QuickEdit::class, 'inline_data' ) );
		$before  = $wpdb->num_queries;
		$without = $this->render_list( 'post' );
		$off     = $wpdb->num_queries - $before;

		$this->assertSame( $off, $on, 'our hidden values add queries to the post list' );
		$this->assertSame( 50, substr_count( $with, 'class="perfexpiry_date"' ) );
		$this->assertSame( 0, substr_count( $without, 'class="perfexpiry_date"' ) );
	}

	public function test_an_unticked_type_gets_no_script_and_no_hidden_values() {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $page, MetaFields::AT, time() + DAY_IN_SECONDS );

		set_current_screen( 'edit-post' );
		QuickEdit::enqueue( 'edit.php' );
		$this->assertTrue( wp_script_is( 'perfexpiry-list-edit', 'enqueued' ), 'the script must load on a ticked type' );

		wp_dequeue_script( 'perfexpiry-list-edit' );
		set_current_screen( 'edit-page' );
		QuickEdit::enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( 'perfexpiry-list-edit', 'enqueued' ), 'the script must not load on an unticked type' );

		ob_start();
		QuickEdit::template();
		$this->assertSame( '', (string) ob_get_clean(), 'the fieldset must not be printed for an unticked type' );

		$html = $this->render_list( 'page' );
		$this->assertStringNotContainsString( 'perfexpiry_date', $html );
		$this->assertStringNotContainsString( 'perfexpiry_action', $html );
	}

	/**
	 * Post the bulk edit for these ids, run the recompute the request would end in, and return the queries it took.
	 *
	 * @param int[] $ids    Ticked post ids.
	 * @param array $fields Posted fields.
	 */
	private function bulk_queries( array $ids, array $fields ): int {
		global $wpdb;
		$_POST    = $fields;
		$_REQUEST = array( 'bulk_edit' => 'Update' ) + $fields;
		$before   = $wpdb->num_queries;
		foreach ( $ids as $id ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Bulk ' . $id,
				)
			);
		}
		NextDue::run_queued();
		$used     = $wpdb->num_queries - $before;
		$_POST    = array();
		$_REQUEST = array();
		BulkEdit::redirect( '' );
		return $used;
	}

	private function bulk_fields( array $extra = array() ): array {
		return $extra + array(
			'perfexpiry_bulk_nonce' => wp_create_nonce( 'perfexpiry_bulk' ),
			'perfexpiry_bulk'       => 'set',
			'perfexpiry_date'       => '2037-06-15',
			'perfexpiry_time'       => '09:00',
			'perfexpiry_action'     => '',
		);
	}

	public function test_a_bulk_set_of_one_hundred_items_stays_within_budget() {
		$ids = self::factory()->post->create_many( 100 );

		$baseline = $this->bulk_queries( $ids, $this->bulk_fields( array( 'perfexpiry_bulk' => '' ) ) );
		$set      = $this->bulk_queries( $ids, $this->bulk_fields() );

		$this->assertSame( gmmktime( 9, 0, 0, 6, 15, 2037 ), (int) get_post_meta( $ids[99], MetaFields::AT, true ) );
		// Ours: at most 3 per item, plus one MIN and one cron update for the whole batch (SPEC §10).
		$this->assertLessThanOrEqual( 3 * 100 + 2, $set - $baseline, 'the bulk set costs more than the budget' );

		$clear = $this->bulk_queries( $ids, $this->bulk_fields( array( 'perfexpiry_bulk' => 'clear' ) ) );
		$this->assertSame( '', (string) get_post_meta( $ids[99], MetaFields::AT, true ) );
		$this->assertLessThanOrEqual( 3 * 100 + 2, $clear - $baseline, 'the bulk clear costs more than the budget' );
	}
}
