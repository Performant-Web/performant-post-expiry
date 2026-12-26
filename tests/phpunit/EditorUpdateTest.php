<?php
/**
 * Tests for an expired post left open in the classic editor and then updated (SPEC §15 item 7, F1, F3).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Editor\BlockPanel;
use Performant\PostExpiry\Editor\ClassicMetaBox;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\Expirer;
use WP_UnitTestCase;

// The test posts the classic form's fields directly, as the browser does.
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride

/**
 * Measured: the classic form carries the status it was loaded with, so Update republishes. The notice says so.
 */
class EditorUpdateTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		set_current_screen( 'post' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_POST = array();
		delete_option( History::OPTION );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/** A published post with a date a minute ago, expired by the runner while the form is "open". */
	private function expired_post(): int {
		$id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Open in editor' ) );
		update_post_meta( $id, '_perfexpiry_at', time() - 60 );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		$this->assertSame( 'expired', Expirer::expire( $id, 'cron', time() ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		return $id;
	}

	/**
	 * Submit the classic form as it was loaded while the post was still published.
	 *
	 * @param int $id Post id.
	 */
	private function submit_stale_form( int $id ): void {
		$_POST = array(
			'post_ID'              => $id,
			'post_type'            => 'post',
			'post_title'           => 'Open in editor',
			'content'              => 'Edited text',
			'post_status'          => 'publish',
			'original_post_status' => 'publish',
			'visibility'           => 'public',
			'original_publish'     => 'Update',
			'save'                 => 'Update',
		);
		edit_post();
	}

	private function notices_html(): string {
		ob_start();
		do_action( 'admin_notices' );
		return (string) ob_get_clean();
	}

	public function test_classic_update_after_expiry_republishes() {
		$id = $this->expired_post();
		$this->submit_stale_form( $id );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_notice_prints_on_that_posts_edit_screen_only() {
		ClassicMetaBox::init();
		$id    = $this->expired_post();
		$other = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->submit_stale_form( $id );

		$GLOBALS['post'] = get_post( $id );
		$html            = $this->notices_html();
		$this->assertStringContainsString( 'was published again when it was updated', $html );
		$this->assertStringContainsString( 'To take it off again, set a new date.', $html );

		$GLOBALS['post'] = get_post( $other );
		$this->assertStringNotContainsString( 'published again', $this->notices_html() );
	}

	public function test_no_notice_for_a_post_that_never_expired_or_is_still_expired() {
		$never = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertSame( '', Expirer::republished_notice( get_post( $never ) ) );

		$id = $this->expired_post();
		$this->assertSame( '', Expirer::republished_notice( get_post( $id ) ) );
	}

	public function test_block_panel_data_carries_the_same_notice() {
		$id = $this->expired_post();
		$this->assertSame( '', BlockPanel::data( get_post( $id ) )['republished'] );
		$this->submit_stale_form( $id );
		$this->assertStringContainsString( 'was published again when it was updated', BlockPanel::data( get_post( $id ) )['republished'] );
	}
}
