<?php
/**
 * The expiry email leaves only through wp_mail(), to the one stored address, with no HTTP request (SPEC §8 F12, §13, §12 expiry-mail-no-outside).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Rest\Routes;
use Performant\PostExpiry\Run\BatchRunner;
use WP_UnitTestCase;

/**
 * Proves the boundary: one mail, to the stored address only, no Cc or Bcc, and no HTTP request during the batch or the send.
 */
class ExpiryMailNoOutsideTest extends WP_UnitTestCase {

	private const STORED = 'notices@example.com';
	private const ALICE  = 'alice-author@example.test';
	private const BOB    = 'bob-author@example.test';

	/**
	 * Mails caught by pre_wp_mail, each the wp_mail() attributes.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * How many HTTP requests were attempted.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		wp_clear_scheduled_hook( 'perfexpiry_run' );
		$this->mails      = array();
		$this->http_calls = 0;
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_calls;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
		update_option( 'blogname', 'Tom & Jerry' );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		delete_option( History::OPTION );
		delete_option( Routes::NOTIFY );
		delete_option( Routes::NOTIFY_ADDRESS );
		delete_option( 'show_on_front' );
		delete_option( 'page_on_front' );
		wp_clear_scheduled_hook( 'perfexpiry_run' );
		parent::tear_down();
	}

	/**
	 * The pre_wp_mail filter: records the mail and short-circuits it, so nothing leaves the test.
	 *
	 * @param null|bool            $short Short-circuit value.
	 * @param array<string, mixed> $atts  The mail.
	 * @return bool
	 */
	public function catch_mail( $short, $atts ) {
		$this->mails[] = $atts;
		return true;
	}

	/**
	 * A published post or page, due in the past, by the given author.
	 *
	 * @param string $title     Title.
	 * @param int    $author_id Author user id.
	 * @param string $type      Post type.
	 */
	private function due_post( string $title, int $author_id, string $type = 'post' ): int {
		$id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => $title,
				'post_type'   => $type,
				'post_author' => $author_id,
			)
		);
		update_post_meta( $id, '_perfexpiry_at', time() - 1000 );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		return $id;
	}

	/**
	 * Two authors, each with an email address that must never appear in the mail.
	 *
	 * @return int[] Alice's and Bob's user ids.
	 */
	private function two_authors(): array {
		$alice = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => self::ALICE,
			)
		);
		$bob   = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => self::BOB,
			)
		);
		return array( $alice, $bob );
	}

	/**
	 * Two posts by different authors expire and the front page is refused: the batch that sends the mail.
	 */
	private function mixed_batch(): void {
		list( $alice, $bob ) = $this->two_authors();
		$this->due_post( 'Alice post', $alice );
		$this->due_post( 'Bob post', $bob );
		$front = $this->due_post( 'Home', $alice, 'page' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
	}

	/**
	 * Headers as wp_mail() takes them (a string or an array) must carry no Cc or Bcc line.
	 *
	 * @param string|string[] $headers The mail's headers.
	 */
	private function assert_no_copies( $headers ): void {
		$this->assertDoesNotMatchRegularExpression( '/^\s*(cc|bcc)\s*:/im', implode( "\n", (array) $headers ) );
	}

	public function test_the_mail_goes_only_to_the_stored_address_with_no_http_request() {
		update_option( Routes::NOTIFY, 'on', false );
		update_option( Routes::NOTIFY_ADDRESS, self::STORED, false );
		$this->mixed_batch();

		$out = BatchRunner::run( 'cron' );

		$this->assertSame( 2, $out['expired'] );
		$this->assertSame( 1, $out['refused'] );
		$this->assertSame( 0, $this->http_calls );
		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( array( self::STORED ), (array) $mail['to'] );
		$this->assert_no_copies( $mail['headers'] );
		$text = $mail['subject'] . "\n" . $mail['message'];
		$this->assertStringNotContainsString( self::ALICE, $text );
		$this->assertStringNotContainsString( self::BOB, $text );
	}

	public function test_with_no_address_stored_the_mail_goes_only_to_the_admin_email() {
		update_option( Routes::NOTIFY, 'on', false );
		delete_option( Routes::NOTIFY_ADDRESS );
		$this->mixed_batch();

		BatchRunner::run( 'cron' );

		$this->assertSame( 0, $this->http_calls );
		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( array( get_option( 'admin_email' ) ), (array) $mail['to'] );
		$this->assert_no_copies( $mail['headers'] );
		$text = $mail['subject'] . "\n" . $mail['message'];
		$this->assertStringNotContainsString( self::ALICE, $text );
		$this->assertStringNotContainsString( self::BOB, $text );
	}
}
