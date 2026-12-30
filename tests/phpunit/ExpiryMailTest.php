<?php
/**
 * Tests for Notify\ExpiryMail: one email per batch, sent after the lock (SPEC §9 component 21, F12, §12 expiry-mail).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Rest\Routes;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\Lock;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Catches mail with pre_wp_mail, so nothing leaves the test.
 */
class ExpiryMailTest extends WP_UnitTestCase {

	/**
	 * Mails caught, each the wp_mail() attributes.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * What pre_wp_mail returns: true is a sent mail, false a failed one.
	 *
	 * @var bool
	 */
	private bool $send_result = true;

	/**
	 * Whether the lock option existed when a mail was sent.
	 *
	 * @var bool[]
	 */
	private array $lock_seen = array();

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		wp_clear_scheduled_hook( 'perfexpiry_run' );
		$this->mails       = array();
		$this->lock_seen   = array();
		$this->send_result = true;
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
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
	 * The pre_wp_mail filter.
	 *
	 * @param null|bool            $short Short-circuit value.
	 * @param array<string, mixed> $atts  The mail.
	 * @return bool
	 */
	public function catch_mail( $short, $atts ) {
		global $wpdb;
		$this->mails[]     = $atts;
		$this->lock_seen[] = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Lock::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row as stored.
		return $this->send_result;
	}

	private function due_post( string $title, string $type = 'post' ): int {
		$id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => $title,
				'post_type'   => $type,
			)
		);
		update_post_meta( $id, '_perfexpiry_at', time() - 1000 );
		update_post_meta( $id, '_perfexpiry_action', 'draft' );
		return $id;
	}

	private function notify_on( string $address = 'notices@example.com' ): void {
		update_option( Routes::NOTIFY, 'on', false );
		if ( '' !== $address ) {
			update_option( Routes::NOTIFY_ADDRESS, $address, false );
		}
	}

	private function history_rows(): array {
		return History::page( 1, History::CAP )['rows'];
	}

	public function test_nothing_is_sent_with_the_box_missing_or_off() {
		$this->due_post( 'One' );
		BatchRunner::run( 'cron' );
		$this->assertCount( 0, $this->mails );

		update_option( Routes::NOTIFY, 'off', false );
		update_option( Routes::NOTIFY_ADDRESS, 'notices@example.com', false );
		BatchRunner::reset_request_count();
		$this->due_post( 'Two' );
		BatchRunner::run( 'cron' );
		$this->assertCount( 0, $this->mails );
	}

	public function test_one_mail_lists_expired_and_refused_items_with_the_history_link() {
		$this->notify_on();
		$this->due_post( 'Spring sale & more' );
		$this->due_post( 'Second post' );
		$front = $this->due_post( 'Home', 'page' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		$out = BatchRunner::run( 'cron' );

		$this->assertSame( 2, $out['expired'] );
		$this->assertSame( 1, $out['refused'] );
		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( 'notices@example.com', $mail['to'] );
		$this->assertSame( '[Tom & Jerry] Post Expiry: 2 items expired, 1 needs attention', $mail['subject'] );
		$this->assertEmpty( $mail['headers'] );
		$body = $mail['message'];
		$this->assertStringContainsString( 'These items expired on Tom & Jerry:', $body );
		$this->assertStringContainsString( '- Spring sale & more: Published → Draft', $body );
		$this->assertStringContainsString( '- Second post: Published → Draft', $body );
		$this->assertStringContainsString( 'These items were due but not changed:', $body );
		$this->assertMatchesRegularExpression( '/- Home: \S/', $body );
		$this->assertLessThan( strpos( $body, 'Second post' ), strpos( $body, 'Spring sale' ) );
		$this->assertLessThan( strpos( $body, 'These items were due' ), strpos( $body, 'Second post' ) );
		$this->assertStringContainsString( 'See the history: ' . admin_url( 'tools.php?page=performant-post-expiry&tab=history' ), $body );
		$this->assertStringNotContainsString( '&amp;', $body );
	}

	public function test_only_refusals_say_needs_attention() {
		$this->notify_on();
		$front = $this->due_post( 'Home', 'page' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		BatchRunner::run( 'cron' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( '[Tom & Jerry] Post Expiry: 1 item needs attention', $this->mails[0]['subject'] );
		$this->assertStringNotContainsString( 'These items expired', $this->mails[0]['message'] );
	}

	public function test_with_no_address_stored_it_goes_to_the_admin_email() {
		$this->notify_on( '' );
		$this->due_post( 'One' );

		BatchRunner::run( 'cron' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( get_option( 'admin_email' ), $this->mails[0]['to'] );
		$this->assertSame( '[Tom & Jerry] Post Expiry: 1 item expired', $this->mails[0]['subject'] );
	}

	public function test_45_due_items_send_three_mails_of_20_20_and_5() {
		$this->notify_on();
		for ( $i = 0; $i < 45; $i++ ) {
			$this->due_post( 'Item ' . $i );
		}

		BatchRunner::run( 'cron' );
		BatchRunner::reset_request_count();
		BatchRunner::run( 'cron' );
		BatchRunner::reset_request_count();
		BatchRunner::run( 'cron' );
		BatchRunner::reset_request_count();
		BatchRunner::run( 'cron' );

		$this->assertCount( 3, $this->mails );
		$this->assertSame( array( 20, 20, 5 ), array_map( static fn( $m ) => substr_count( $m['message'], "\n- " ), $this->mails ) );
	}

	public function test_a_batch_of_only_skipped_items_sends_nothing() {
		$this->notify_on();
		$id = $this->due_post( 'Draft already' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);

		$out = BatchRunner::run( 'cron' );

		$this->assertTrue( $out['ran'] );
		$this->assertSame( 0, $out['expired'] + $out['refused'] );
		$this->assertCount( 0, $this->mails );
	}

	public function test_a_failed_send_is_one_history_row_and_never_retried() {
		$this->notify_on();
		$this->send_result = false;
		$a                 = $this->due_post( 'One' );
		$b                 = $this->due_post( 'Two' );

		BatchRunner::run( 'cron' );
		BatchRunner::reset_request_count();
		BatchRunner::run( 'cron' );

		$this->assertSame( 'draft', get_post_status( $a ) );
		$this->assertSame( 'draft', get_post_status( $b ) );
		$this->assertCount( 1, $this->mails );
		$failed = array_values( array_filter( $this->history_rows(), static fn( $r ) => 'mail_failed' === $r['result'] ) );
		$this->assertCount( 1, $failed );
		$this->assertSame( 0, $failed[0]['post_id'] );
		$this->assertSame( '', $failed[0]['title'] );
		$this->assertSame( 'cron', $failed[0]['how'] );
		$this->assertSame( "The expiry email could not be sent. Check the site's email setup.", $failed[0]['reason'] );
		$this->assertStringNotContainsString( 'notices@example.com', (string) wp_json_encode( $this->history_rows() ) );
	}

	public function test_the_mail_is_sent_after_the_lock_is_released() {
		$this->notify_on();
		$this->due_post( 'One' );

		BatchRunner::run( 'cron' );

		$this->assertSame( array( false ), $this->lock_seen );
	}

	public function test_an_invalid_address_is_refused_by_the_settings_route() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . Routes::NAMESPACE . '/settings' );
		$request->set_param( 'notify_address', 'not an address' );

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( get_option( Routes::NOTIFY_ADDRESS ) );
	}
}
