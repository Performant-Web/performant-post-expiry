<?php
/**
 * Tests for Admin\BulkEdit: set, clear and no change over ticked items (SPEC §9 component 20, F11).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Admin\BulkEdit;
use Performant\PostExpiry\Admin\BulkEditReport;
use Performant\PostExpiry\Schedule\NextDue;
use WP_UnitTestCase;

// The test posts form fields directly, as core's bulk edit does.
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

/**
 * Covers the choices, the skips and their report, refused times, the nonce and the single recompute.
 */
class BulkEditTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'perfexpiry_post_types', array( 'post' ) );
		set_current_screen( 'dashboard' );
		BulkEdit::init();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}

	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		BulkEdit::reset();
		delete_option( 'page_on_front' );
		delete_option( 'show_on_front' );
		delete_option( 'perfexpiry_post_types' );
		unregister_post_type( 'product', array( 'public' => true ) );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function fields( array $extra = array() ): array {
		return $extra + array(
			'perfexpiry_bulk_nonce' => wp_create_nonce( 'perfexpiry_bulk' ),
			'perfexpiry_bulk'       => 'set',
			'perfexpiry_date'       => '2037-06-15',
			'perfexpiry_time'       => '09:00',
			'perfexpiry_action'     => '',
		);
	}

	/**
	 * Save each id as core's bulk edit does and return the redirect it ends in.
	 *
	 * @param int[] $ids Ticked post ids.
	 * @param array $fields Posted fields.
	 */
	private function bulk( array $ids, array $fields ): string {
		$_POST    = $fields;
		$_REQUEST = array( 'bulk_edit' => 'Update' ) + $fields;
		foreach ( $ids as $id ) {
			wp_update_post( array( 'ID' => $id, 'post_title' => 'Bulk ' . $id ) );
		}
		$_POST    = array();
		$_REQUEST = array();
		return (string) apply_filters( 'wp_redirect', 'http://example.org/wp-admin/edit.php', 302 );
	}

	private function notice_for( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		set_current_screen( 'edit-post' );
		ob_start();
		BulkEditReport::notice();
		$out  = (string) ob_get_clean();
		$_GET = array();
		return trim( wp_strip_all_tags( $out ) );
	}

	public function test_no_change_touches_nothing() {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_perfexpiry_at', 2100000000 );
		$this->bulk( array( $id ), $this->fields( array( 'perfexpiry_bulk' => '' ) ) );
		$this->assertSame( '2100000000', get_post_meta( $id, '_perfexpiry_at', true ) );
	}

	public function test_set_reports_what_was_set_and_skipped() {
		$ids   = self::factory()->post->create_many( 3 );
		$front = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'perfexpiry_post_types', array( 'post', 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$url = $this->bulk( array_merge( $ids, array( $front, $draft ) ), $this->fields() );

		foreach ( $ids as $id ) {
			$this->assertSame( gmmktime( 9, 0, 0, 6, 15, 2037 ), (int) get_post_meta( $id, '_perfexpiry_at', true ) );
			$this->assertSame( 'draft', get_post_meta( $id, '_perfexpiry_action', true ) );
		}
		$this->assertSame( '', (string) get_post_meta( $front, '_perfexpiry_at', true ) );
		$this->assertSame( '', (string) get_post_meta( $draft, '_perfexpiry_at', true ) );
		$this->assertSame( 'Expiry set on 3 items. Skipped 2: 1 is the front page (set it in the editor), 1 is not published.', $this->notice_for( $url ) );
		$this->assertSame( 'draft', get_post_status( $draft ) );
	}

	public function test_a_product_gets_private_by_default() {
		register_post_type( 'product', array( 'public' => true ) );
		update_option( 'perfexpiry_post_types', array( 'post', 'product' ) );
		$product = self::factory()->post->create( array( 'post_type' => 'product' ) );
		$post    = self::factory()->post->create();
		$this->bulk( array( $product, $post ), $this->fields() );
		$this->assertSame( 'private', get_post_meta( $product, '_perfexpiry_action', true ) );
		$this->assertSame( 'draft', get_post_meta( $post, '_perfexpiry_action', true ) );
	}

	public function test_a_past_time_sets_nothing() {
		$id  = self::factory()->post->create();
		$url = $this->bulk( array( $id ), $this->fields( array( 'perfexpiry_date' => '2001-01-01' ) ) );
		$this->assertSame( '', (string) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( 'Choose a time in the future.', $this->notice_for( $url ) );
	}

	public function test_a_skipped_hour_sets_nothing() {
		update_option( 'timezone_string', 'Europe/Paris' );
		$id  = self::factory()->post->create();
		$url = $this->bulk( array( $id ), $this->fields( array( 'perfexpiry_date' => '2037-03-29', 'perfexpiry_time' => '02:30' ) ) );
		delete_option( 'timezone_string' );
		$this->assertSame( '', (string) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertStringContainsString( 'The nearest valid time is 03:30.', $this->notice_for( $url ) );
	}

	public function test_no_capability_is_skipped_and_counted() {
		$page   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$mine   = self::factory()->post->create();
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$theirs = self::factory()->post->create( array( 'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ) ) );
		wp_set_current_user( $author );
		wp_update_post( array( 'ID' => $mine, 'post_author' => $author ) );
		$url = $this->bulk( array( $page, $theirs, $mine ), $this->fields() );
		$this->assertSame( '', (string) get_post_meta( $theirs, '_perfexpiry_at', true ) );
		$this->assertSame( '', (string) get_post_meta( $page, '_perfexpiry_at', true ) );
		$this->assertNotSame( '', (string) get_post_meta( $mine, '_perfexpiry_at', true ) );
		$this->assertSame( 'Expiry set on 1 item. Skipped 2: 2 you cannot edit.', $this->notice_for( $url ) );
	}

	public function test_an_editable_item_of_an_unticked_type_is_counted_under_the_type_reason() {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$url  = $this->bulk( array( $page ), $this->fields() );
		$this->assertSame( '', (string) get_post_meta( $page, '_perfexpiry_at', true ) );
		$this->assertSame( 'Expiry set on 0 items. Skipped 1: 1 is a type without expiry dates.', $this->notice_for( $url ) );
	}

	public function test_clear_removes_the_four_keys_and_reports_the_count() {
		$ids = self::factory()->post->create_many( 3 );
		foreach ( array_slice( $ids, 0, 2 ) as $id ) {
			update_post_meta( $id, '_perfexpiry_at', 2100000000 );
			update_post_meta( $id, '_perfexpiry_action', 'draft' );
			update_post_meta( $id, '_perfexpiry_set_by', 1 );
			update_post_meta( $id, '_perfexpiry_confirmed', 1 );
		}
		$url = $this->bulk( $ids, $this->fields( array( 'perfexpiry_bulk' => 'clear' ) ) );
		foreach ( $ids as $id ) {
			$this->assertSame( array(), array_values( array_filter( array_keys( get_post_meta( $id ) ), static fn( $k ) => 0 === strpos( $k, '_perfexpiry_' ) ) ) );
		}
		$this->assertSame( 'Expiry cleared on 2 items.', $this->notice_for( $url ) );
	}

	public function test_a_missing_or_wrong_nonce_writes_nothing_and_adds_no_redirect_args() {
		$id   = self::factory()->post->create();
		$base = 'http://example.org/wp-admin/edit.php';
		$one  = $this->bulk( array( $id ), $this->fields( array( 'perfexpiry_bulk_nonce' => 'bad' ) ) );
		$two  = $this->bulk( array( $id ), array_diff_key( $this->fields(), array( 'perfexpiry_bulk_nonce' => 1 ) ) );
		$this->assertSame( '', (string) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( $base, $one );
		$this->assertSame( $base, $two );
	}

	private function other_meta( int $id ): array {
		$meta = array_filter( get_post_meta( $id ), static fn( $k ) => 0 !== strpos( $k, '_perfexpiry_' ), ARRAY_FILTER_USE_KEY );
		ksort( $meta );
		return $meta;
	}

	private function post_columns( int $id ): array {
		return array_diff_key( (array) get_post( $id, ARRAY_A ), array( 'post_title' => 1, 'post_modified' => 1, 'post_modified_gmt' => 1 ) );
	}

	public function test_set_changes_only_perfexpiry_meta_and_modified_dates() {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'other_key', 'keep' );
		update_post_meta( $id, '_thumbnail_id', 7 );
		$meta_before = $this->other_meta( $id );
		$cols_before = $this->post_columns( $id );
		$this->bulk( array( $id ), $this->fields() );
		// The simulated save changes the title it is given, as the test's stand-in for core's re-save; it is left out.
		$this->assertNotSame( '', (string) get_post_meta( $id, '_perfexpiry_at', true ) );
		$this->assertSame( $meta_before, $this->other_meta( $id ) );
		$this->assertSame( $cols_before, $this->post_columns( $id ) );
	}

	public function test_next_due_is_the_earliest_and_recomputed_once() {
		$later = self::factory()->post->create();
		update_post_meta( $later, '_perfexpiry_at', gmmktime( 9, 0, 0, 6, 15, 2040 ) );
		$ids = self::factory()->post->create_many( 3 );
		update_post_meta( $ids[0], '_perfexpiry_at', gmmktime( 9, 0, 0, 6, 15, 2039 ) );
		NextDue::run_queued();

		$mins  = 0;
		$count = static function ( $query ) use ( &$mins ) {
			if ( false !== strpos( (string) $query, 'SELECT MIN( CAST' ) ) {
				++$mins;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$this->bulk( $ids, $this->fields() );
		$this->assertSame( 0, $mins, 'Nothing recomputes while the items are saved.' );
		NextDue::run_queued();
		remove_filter( 'query', $count );

		$this->assertSame( 1, $mins );
		$this->assertSame( gmmktime( 9, 0, 0, 6, 15, 2037 ), (int) get_option( 'perfexpiry_next_due' ) );
		foreach ( $ids as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ) );
		}
	}

	public function test_a_post_saved_twice_in_one_request_is_counted_once() {
		$id  = self::factory()->post->create();
		$url = $this->bulk( array( $id, $id ), $this->fields() );
		$this->assertSame( 'Expiry set on 1 item.', $this->notice_for( $url ) );
	}
}
