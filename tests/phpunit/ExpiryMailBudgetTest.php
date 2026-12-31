<?php
/**
 * The F12 budget for the expiry email with 45 due items, box on and off (SPEC §10, §8 F12).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Log\History;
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
	 * Runs one request's batch cold, and counts the email's queries and mails made inside that run.
	 *
	 * The cache of the email's options is dropped first, as on a fresh request, so the read is the real first one.
	 * The email is sent by BatchRunner::run() itself, once per batch, so nothing is called a second time here.
	 *
	 * @return array{queries: int, mails: int} Queries naming the email's options, and mails sent in the run.
	 */
	private function run_batch_cold(): array {
		wp_cache_delete( Routes::NOTIFY, 'options' );
		wp_cache_delete( Routes::NOTIFY_ADDRESS, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$email_queries = 0;
		$count         = static function ( $sql ) use ( &$email_queries ) {
			if ( false !== strpos( $sql, 'perfexpiry_notify' ) ) {
				++$email_queries;
			}
			return $sql;
		};

		$mails_before = count( $this->mails );
		add_filter( 'query', $count );
		try {
			BatchRunner::run( 'request' );
		} finally {
			remove_filter( 'query', $count );
		}

		return array(
			'queries' => $email_queries,
			'mails'   => count( $this->mails ) - $mails_before,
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
			$cost = $this->run_batch_cold();

			$this->assertSame( 1, $cost['queries'], "the email must make exactly one query of ours (the prime) in batch {$run}" );
			$this->assertSame( 1, $cost['mails'], "the email must send one mail for batch {$run}" );
		}
	}

	public function test_45_due_items_with_the_box_off_send_no_mail_and_cost_at_most_one_query_per_batch() {
		$this->box( false );
		$this->due_posts( 45 );

		for ( $run = 1; $run <= 3; $run++ ) {
			BatchRunner::reset_request_count();
			$cost = $this->run_batch_cold();

			$this->assertLessThanOrEqual( 1, $cost['queries'], "the email makes more than one query of ours in batch {$run} with the box off" );
			$this->assertSame( 0, $cost['mails'] );
		}

		$this->assertCount( 0, $this->mails );
	}
}
