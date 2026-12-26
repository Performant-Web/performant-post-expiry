<?php
/**
 * Tests for Editor\BlockPanel: when the editor script loads, and what it costs (SPEC §9 component 13, §10).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Editor\BlockPanel;
use Performant\PostExpiry\Expiry\PostTypes;
use WP_UnitTestCase;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

/**
 * Covers the screens and users the panel loads for, and the zero-query enqueue.
 */
class BlockPanelTest extends WP_UnitTestCase {

	public function tear_down() {
		wp_dequeue_script( BlockPanel::HANDLE );
		wp_deregister_script( BlockPanel::HANDLE );
		delete_option( 'perfexpiry_post_types' );
		unset( $GLOBALS['post'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function edit_screen( string $type = 'post', string $role = 'administrator' ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$id              = self::factory()->post->create( array( 'post_type' => $type ) );
		$GLOBALS['post'] = get_post( $id );
		set_current_screen( $type );
		get_current_screen()->base = 'post';
	}

	public function test_loads_on_the_edit_screen_of_an_offered_type() {
		$this->edit_screen();
		BlockPanel::enqueue();
		$this->assertTrue( wp_script_is( BlockPanel::HANDLE, 'enqueued' ) );
		$this->assertStringContainsString( 'defaultAction', implode( '', (array) wp_scripts()->get_data( BlockPanel::HANDLE, 'before' ) ) );
	}

	public function test_not_loaded_for_an_unticked_type() {
		update_option( 'perfexpiry_post_types', array( 'page' ) );
		$this->edit_screen();
		BlockPanel::enqueue();
		$this->assertFalse( wp_script_is( BlockPanel::HANDLE, 'enqueued' ) );
	}

	public function test_not_loaded_on_a_non_editor_screen() {
		$this->edit_screen();
		set_current_screen( 'dashboard' );
		BlockPanel::enqueue();
		$this->assertFalse( wp_script_is( BlockPanel::HANDLE, 'enqueued' ) );
	}

	public function test_not_loaded_without_edit_post() {
		$this->edit_screen( 'post', 'subscriber' );
		BlockPanel::enqueue();
		$this->assertFalse( wp_script_is( BlockPanel::HANDLE, 'enqueued' ) );
	}

	public function test_enqueue_runs_no_query() {
		global $wpdb;
		$this->edit_screen();
		// The offered types are one option read the screen makes anyway (meta registration); warm it.
		PostTypes::offered();
		BlockPanel::data( get_post() );
		wp_dequeue_script( BlockPanel::HANDLE );
		$queries = $wpdb->num_queries;
		$seen    = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$seen ) {
				$seen[] = $sql;
				return $sql;
			}
		);
		BlockPanel::enqueue();
		$this->assertSame( $queries, $wpdb->num_queries, implode( ' | ', $seen ) );
	}

	public function test_special_page_data_carries_notice_and_label() {
		$this->edit_screen( 'page' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', get_post()->ID );
		$data = BlockPanel::data( get_post() );
		$this->assertSame( 'front', $data['role'] );
		$this->assertNotSame( '', $data['notice'] );
		$this->assertNotSame( '', $data['confirmLabel'] );
		delete_option( 'show_on_front' );
		delete_option( 'page_on_front' );
	}
}
