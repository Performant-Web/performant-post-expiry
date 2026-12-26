<?php
/**
 * Tests for Privacy\Handlers: the personal-data exporter, eraser and policy text for the stored setter id (SPEC §13).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Privacy\Handlers;
use Performant\PostExpiry\Run\Expirer;
use WP_UnitTestCase;

/**
 * User A sets two expiries (one already expired into the history), user B one.
 */
class PrivacyTest extends WP_UnitTestCase {

	/**
	 * User A's id.
	 *
	 * @var int
	 */
	private int $user_a;

	/**
	 * User B's id.
	 *
	 * @var int
	 */
	private int $user_b;

	/**
	 * User A's waiting post.
	 *
	 * @var int
	 */
	private int $waiting_a;

	/**
	 * User B's waiting post.
	 *
	 * @var int
	 */
	private int $waiting_b;

	/**
	 * Outside requests seen during a test.
	 *
	 * @var array<int, string>
	 */
	private array $requests = array();

	public function set_up() {
		parent::set_up();

		$this->user_a = self::factory()->user->create( array( 'user_email' => 'a@example.org' ) );
		$this->user_b = self::factory()->user->create( array( 'user_email' => 'b@example.org' ) );

		$expired = $this->set_expiry( 'Sale A', $this->user_a, time() - 60 );
		Expirer::expire( $expired, 'cron', time() );

		$this->waiting_a = $this->set_expiry( 'Notice A', $this->user_a, time() + DAY_IN_SECONDS );
		$this->waiting_b = $this->set_expiry( 'Notice B', $this->user_b, time() + DAY_IN_SECONDS );
		History::add(
			array(
				'post_id' => 999,
				'title'   => 'Old B',
				'due'     => 1000,
				'ran'     => 1010,
				'how'     => 'cron',
				'set_by'  => $this->user_b,
				'result'  => 'expired',
			)
		);

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = $url;
				return $pre;
			},
			10,
			3
		);
	}

	public function tear_down() {
		delete_option( History::OPTION );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function set_expiry( string $title, int $user_id, int $at ): int {
		$id = self::factory()->post->create( array( 'post_title' => $title ) );
		update_post_meta( $id, MetaFields::AT, $at );
		update_post_meta( $id, MetaFields::ACTION, 'draft' );
		update_post_meta( $id, MetaFields::SET_BY, $user_id );
		return $id;
	}

	/**
	 * Every value in an export, flattened to one string for searching.
	 *
	 * @param array<string, mixed> $export Exporter result.
	 */
	private function values( array $export ): string {
		$out = array();
		foreach ( $export['data'] as $item ) {
			foreach ( $item['data'] as $field ) {
				$out[] = $field['value'];
			}
		}
		return implode( '|', $out );
	}

	public function test_handlers_are_registered_under_the_plugin_id() {
		$this->assertArrayHasKey( 'performant-post-expiry', apply_filters( 'wp_privacy_personal_data_exporters', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$this->assertArrayHasKey( 'performant-post-expiry', apply_filters( 'wp_privacy_personal_data_erasers', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
	}

	public function test_export_returns_only_that_users_rows_and_posts() {
		$export = Handlers::export( 'a@example.org', 1 );
		$values = $this->values( $export );

		$this->assertTrue( $export['done'] );
		$this->assertCount( 2, $export['data'] );
		$this->assertStringContainsString( 'Sale A', $values );
		$this->assertStringContainsString( 'expired', $values );
		$this->assertStringContainsString( 'Notice A', $values );
		$this->assertStringNotContainsString( 'Notice B', $values );
		$this->assertStringNotContainsString( 'Old B', $values );
		$this->assertSame( 'perfexpiry-history', $export['data'][0]['group_id'] );
		$this->assertSame( 'perfexpiry-set', $export['data'][1]['group_id'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_export_of_an_unknown_email_is_empty_and_done() {
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			Handlers::export( 'nobody@example.org', 1 )
		);
	}

	public function test_export_pages_history_rows_fifty_at_a_time_oldest_first() {
		for ( $i = 0; $i < 60; $i++ ) {
			History::add(
				array(
					'post_id' => 1,
					'title'   => "Row {$i}",
					'set_by'  => $this->user_a,
					'result'  => 'expired',
				)
			);
		}

		$first  = Handlers::export( 'a@example.org', 1 );
		$second = Handlers::export( 'a@example.org', 2 );

		$this->assertFalse( $first['done'] );
		$this->assertCount( 50, $first['data'] );
		$this->assertSame( 'Sale A', $first['data'][0]['data'][0]['value'] );
		$this->assertTrue( $second['done'] );
		// 11 remaining history rows, then the one waiting post.
		$this->assertCount( 12, $second['data'] );
		$this->assertSame( 'Notice A', $second['data'][11]['data'][0]['value'] );
	}

	public function test_erase_clears_only_that_users_id_and_keeps_the_expiry() {
		$result = Handlers::erase( 'a@example.org' );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertTrue( $result['done'] );

		foreach ( History::page( 1, History::CAP )['rows'] as $row ) {
			$this->assertNotSame( $this->user_a, (int) $row['set_by'] );
			if ( 'Old B' === $row['title'] ) {
				$this->assertSame( $this->user_b, (int) $row['set_by'] );
			}
		}
		$this->assertSame( '', get_post_meta( $this->waiting_a, MetaFields::SET_BY, true ) );
		$this->assertGreaterThan( 0, (int) get_post_meta( $this->waiting_a, MetaFields::AT, true ) );
		$this->assertSame( $this->user_b, (int) get_post_meta( $this->waiting_b, MetaFields::SET_BY, true ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_second_erase_removes_nothing() {
		Handlers::erase( 'a@example.org' );

		$this->assertFalse( Handlers::erase( 'a@example.org' )['items_removed'] );
		$this->assertFalse( Handlers::erase( 'nobody@example.org' )['items_removed'] );
	}

	public function test_policy_text_is_registered() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );
		remove_all_actions( 'admin_init' );
		add_action( 'admin_init', array( Handlers::class, 'add_policy_text' ) );
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.

		$policies = \WP_Privacy_Policy_Content::get_suggested_policy_text();
		$names    = wp_list_pluck( $policies, 'plugin_name' );

		$this->assertContains( 'Performant Post Expiry', $names );
		$policy = $policies[ array_search( 'Performant Post Expiry', $names, true ) ];
		$this->assertStringContainsString( 'It sends nothing off the site.', $policy['policy_text'] );
	}
}
