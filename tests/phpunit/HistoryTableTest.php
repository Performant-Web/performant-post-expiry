<?php
/**
 * Tests for Admin\HistoryTable and the History tab (SPEC §9 component 15, F6).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Admin\ExpiryScreen;
use Performant\PostExpiry\Log\History;
use WP_UnitTestCase;

/**
 * Renders the tab to a string and reads it.
 */
class HistoryTableTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'perfexpiry_cron_disabled', '__return_false' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'history';
	}

	public function tear_down() {
		remove_all_filters( 'perfexpiry_cron_disabled' );
		delete_option( History::OPTION );
		unset( $_GET['tab'], $_GET['paged'] );
		parent::tear_down();
	}

	private function add_row( int $post_id, string $title, string $result = 'expired' ): int {
		return History::add(
			array(
				'post_id' => $post_id,
				'title'   => $title,
				'from'    => 'publish',
				'to'      => 'draft',
				'due'     => 1900000000,
				'ran'     => 1900000005,
				'how'     => 'cron',
				'set_by'  => 0,
				'result'  => $result,
				'reason'  => 'skipped' === $result ? 'Not published at the due time' : '',
			)
		);
	}

	private function render(): string {
		ob_start();
		ExpiryScreen::render();
		return (string) ob_get_clean();
	}

	public function test_rows_print_newest_first_with_the_title_escaped() {
		$a = self::factory()->post->create();
		$b = self::factory()->post->create();
		$this->add_row( $a, 'First one' );
		$this->add_row( $b, '<script>alert(1)</script>' );

		$html = $this->render();

		$this->assertLessThan( strpos( $html, 'First one' ), strpos( $html, '&lt;script&gt;' ) );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( 'Cron', $html );
		$this->assertStringContainsString( 'Unknown user', $html );
	}

	public function test_a_mail_failed_row_shows_expiry_email_and_no_undo() {
		History::add(
			array(
				'post_id' => 0,
				'title'   => '',
				'ran'     => 1900000005,
				'how'     => 'cron',
				'result'  => 'mail_failed',
				'reason'  => "The expiry email could not be sent. Check the site's email setup.",
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Expiry email', $html );
		$this->assertStringContainsString( 'Mail failed', $html );
		$this->assertStringContainsString( '<td>—</td>', $html );
		$this->assertStringNotContainsString( '(no title)', $html );
		$this->assertSame( 0, substr_count( $html, 'class="button perfexpiry-undo"' ) );
	}

	public function test_undo_appears_only_on_an_expired_row_whose_post_exists() {
		$id = self::factory()->post->create();
		$this->add_row( $id, 'Expired live', 'expired' );
		$this->add_row( $id, 'Skipped one', 'skipped' );
		$this->add_row( $id, 'Undone one', 'undone' );

		$html = $this->render();

		$this->assertSame( 1, substr_count( $html, 'class="button perfexpiry-undo"' ) );
		$this->assertStringContainsString( 'Skipped: Not published at the due time', $html );
	}

	public function test_a_deleted_post_shows_its_title_and_no_undo() {
		$id = self::factory()->post->create();
		$this->add_row( $id, 'Gone item' );
		wp_delete_post( $id, true );

		$html = $this->render();

		$this->assertStringContainsString( 'Gone item', $html );
		$this->assertStringNotContainsString( 'perfexpiry-undo', $html );
	}

	public function test_with_no_rows_the_empty_sentence_prints() {
		$this->assertStringContainsString( 'Nothing has expired yet.', $this->render() );
	}
}
