<?php
/**
 * The F12 budget for the expiry email with 45 due items, box on and off (SPEC §10, §8 F12).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Notify\ExpiryMail;
use Performant\PostExpiry\Rest\Routes;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Schedule\NextDue;
use WP_UnitTestCase;

/**
 * Covers at most one query of ours for the email per batch, box on or off, and one mail per batch with the box on.
 */
class ExpiryMailBudgetTest extends WP_UnitTestCase {

	/**
	 * Mails caught by pre_wp_mail, each the wp_mail() attributes.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	public function set_up() {
		parent::set_up();
		BatchRunner::reset_request_count();
		wp_clear_scheduled_hook( NextDue::HOOK );
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		delete_option( History::OPTION );
		delete_option( Routes::NOTIFY );
		delete_option( Routes::NOTIFY_ADDRESS );
		wp_clear_scheduled_hook( NextDue::HOOK );
		parent::tear_down();
	}

	/**
	 * Records the mail and sends nothing. It makes no query, so it adds none to the count under test.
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
	 * Creates published posts due in the past, earliest first.
	 *
	 * @param int $count How many.
	 */
	private function due_posts( int $count ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			update_post_meta( $id, MetaFields::AT, time() - 10000 + $i );
			update_post_meta( $id, MetaFields::ACTION, 'draft' );
		}
	}

	/**
	 * Sets the box and the stored address.
	 *
	 * @param bool $on Whether the box is on.
	 */
	private function box( bool $on ): void {
		update_option( Routes::NOTIFY, $on ? 'on' : 'off', false );
		update_option( Routes::NOTIFY_ADDRESS, 'notices@example.com', false );
	}

	/**
	 * Runs one request's batch, then counts the queries ExpiryMail::after_batch() makes on its own.
	 *
	 * @return array{queries: int, mails: int} Queries of the email call, and mails it sent.
	 */
	private function batch_then_email(): array {
		global $wpdb;

		$first = History::next_id();
		BatchRunner::run( 'request' );
		$mails_before_email = count( $this->mails );

		$queries_before = $wpdb->num_queries;
		ExpiryMail::after_batch( $first, 'request' );

		return array(
			'queries' => $wpdb->num_queries - $queries_before,
			'mails'   => count( $this->mails ) - $mails_before_email,
		);
	}

	public function test_45_due_items_with_the_box_on_send_three_mails_of_20_20_and_5_then_none() {
		$this->box( true );
		$this->due_posts( 45 );

		for ( $run = 0; $run < 3; $run++ ) {
			BatchRunner::reset_request_count();
			BatchRunner::run( 'request' );
		}

		$this->assertCount( 3, $this->mails );
		$this->assertSame( array( 20, 20, 5 ), array_map( static fn( $m ) => substr_count( $m['message'], "\n- " ), $this->mails ) );

		BatchRunner::reset_request_count();
		$out = BatchRunner::run( 'request' );

		$this->assertSame( 0, $out['expired'] + $out['refused'] );
		$this->assertCount( 3, $this->mails, 'a batch with nothing to report must send no mail' );
	}

	public function test_45_due_items_with_the_box_on_cost_at_most_one_query_per_batch() {
		$this->box( true );
		$this->due_posts( 45 );

		for ( $run = 1; $run <= 3; $run++ ) {
			BatchRunner::reset_request_count();
			$cost = $this->batch_then_email();

			$this->assertLessThanOrEqual( 1, $cost['queries'], "the email makes more than one query of ours in batch {$run}" );
			$this->assertSame( 1, $cost['mails'], "the email must send one mail for batch {$run}" );
		}
	}

	public function test_45_due_items_with_the_box_off_send_no_mail_and_cost_at_most_one_query_per_batch() {
		$this->box( false );
		$this->due_posts( 45 );

		for ( $run = 1; $run <= 3; $run++ ) {
			BatchRunner::reset_request_count();
			$cost = $this->batch_then_email();

			$this->assertLessThanOrEqual( 1, $cost['queries'], "the email makes more than one query of ours in batch {$run} with the box off" );
			$this->assertSame( 0, $cost['mails'] );
		}

		$this->assertCount( 0, $this->mails );
	}
}
