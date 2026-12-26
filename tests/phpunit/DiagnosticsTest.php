<?php
/**
 * Tests for Admin\Diagnostics: the fields, what they leave out, the Site Health section and the escaped textarea (SPEC §9 component 15, CORE C8).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Admin\Diagnostics;
use Performant\PostExpiry\Admin\ExpiryScreen;
use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Log\History;
use WP_UnitTestCase;

/**
 * Builds the text and reads it.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'home_url' );
		parent::tear_down();
	}

	private function waiting( int $at ): int {
		$id = self::factory()->post->create();
		update_post_meta( $id, MetaFields::AT, $at );
		return $id;
	}

	public function test_text_holds_versions_counts_and_the_next_due_time() {
		$soon = time() + DAY_IN_SECONDS;
		$this->waiting( time() - 3600 );
		$this->waiting( $soon );
		update_option( 'perfexpiry_next_due', $soon );

		$text = Diagnostics::text();

		$this->assertStringContainsString( 'WordPress: ' . get_bloginfo( 'version' ), $text );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION, $text );
		$this->assertStringContainsString( 'Plugin version: ' . PERFEXPIRY_VERSION, $text );
		$this->assertStringContainsString( 'Waiting: 2', $text );
		$this->assertStringContainsString( 'Overdue: 1', $text );
		$this->assertStringContainsString( 'Next due: ' . gmdate( 'c', $soon ), $text );
	}

	public function test_text_leaves_out_titles_and_the_url_path() {
		History::add(
			array(
				'post_id' => 5,
				'title'   => 'secret-title',
				'due'     => 1000,
				'ran'     => 1010,
				'how'     => 'cron',
				'result'  => 'expired',
			)
		);
		add_filter(
			'home_url',
			static function () {
				return 'https://example.org/private-path';
			}
		);

		$text = Diagnostics::text();

		$this->assertStringContainsString( '#5', $text );
		$this->assertStringContainsString( 'https://example.org', $text );
		$this->assertStringNotContainsString( 'secret-title', $text );
		$this->assertStringNotContainsString( 'private-path', $text );
	}

	public function test_site_health_has_the_section_without_history_rows() {
		History::add(
			array(
				'post_id' => 5,
				'due'     => 1000,
				'reason'  => 'row-marker',
			)
		);

		$info = Diagnostics::debug_information( array() );

		$section = $info['performant-post-expiry'];
		$this->assertSame( 'Performant Post Expiry', $section['label'] );
		$this->assertNotEmpty( $section['fields'] );
		foreach ( $section['fields'] as $field ) {
			$this->assertArrayHasKey( 'label', $field );
			$this->assertArrayHasKey( 'value', $field );
			$this->assertStringNotContainsString( 'row-marker', $field['value'] );
		}
	}

	public function test_building_the_text_makes_no_http_request() {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);

		Diagnostics::text();
		Diagnostics::debug_information( array() );

		$this->assertSame( 0, $calls );
	}

	public function test_the_screen_prints_the_textarea_escaped() {
		History::add( array( 'reason' => '</textarea><script>' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		ExpiryScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '&lt;/textarea&gt;', $html );
		$this->assertStringNotContainsString( '</textarea><script>', $html );
	}
}
