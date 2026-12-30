<?php
/**
 * Tests for Admin\SettingsSection: the post types box, the keep-data box and who sees them (SPEC §9 component 15, F7, F9, §13).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Admin\ExpiryScreen;
use Performant\PostExpiry\Admin\SettingsSection;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Rest\Routes;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Renders the section to a string and reads it.
 */
class SettingsSectionTest extends WP_UnitTestCase {

	// checked() prints single quotes.
	private const TICKED = "checked='checked'";

	public function set_up() {
		parent::set_up();
		add_filter( 'perfexpiry_cron_disabled', '__return_false' );
	}

	public function tear_down() {
		remove_all_filters( 'perfexpiry_cron_disabled' );
		delete_option( 'perfexpiry_post_types' );
		delete_option( Routes::KEEP_DATA );
		delete_option( Routes::NOTIFY );
		delete_option( Routes::NOTIFY_ADDRESS );
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function render_section(): string {
		ob_start();
		SettingsSection::render();
		return (string) ob_get_clean();
	}

	/**
	 * The input tag of one checkbox, found by its name and value.
	 *
	 * @param string $html  The rendered section.
	 * @param string $name  The checkbox name.
	 * @param string $value The checkbox value; empty to match on the name alone.
	 */
	private function input_tag( string $html, string $name, string $value = '' ): string {
		$pattern = '/<input[^>]*name="' . preg_quote( $name, '/' ) . '"[^>]*>/';
		if ( '' !== $value ) {
			$pattern = '/<input[^>]*name="' . preg_quote( $name, '/' ) . '"[^>]*value="' . preg_quote( $value, '/' ) . '"[^>]*>/';
		}
		$this->assertSame( 1, preg_match( $pattern, $html, $match ), "No input named $name $value" );
		return $match[0];
	}

	public function test_an_administrator_sees_one_box_per_public_type_with_posts_and_pages_ticked() {
		$this->as_role( 'administrator' );

		$html = $this->render_section();

		$this->assertSame( count( PostTypes::choices() ), substr_count( $html, 'name="perfexpiry_post_types[]"' ) );
		$this->assertStringContainsString( self::TICKED, $this->input_tag( $html, 'perfexpiry_post_types[]', 'post' ) );
		$this->assertStringContainsString( self::TICKED, $this->input_tag( $html, 'perfexpiry_post_types[]', 'page' ) );
		$this->assertStringNotContainsString( 'value="attachment"', $html );
	}

	public function test_a_type_left_out_of_the_stored_choice_is_unticked() {
		$this->as_role( 'administrator' );
		update_option( 'perfexpiry_post_types', array( 'post' ), false );

		$html = $this->render_section();

		$this->assertStringContainsString( self::TICKED, $this->input_tag( $html, 'perfexpiry_post_types[]', 'post' ) );
		$this->assertStringNotContainsString( 'checked', $this->input_tag( $html, 'perfexpiry_post_types[]', 'page' ) );
	}

	public function test_the_keep_data_box_is_unticked_by_default() {
		$this->as_role( 'administrator' );

		$html = $this->render_section();

		$this->assertStringNotContainsString( 'checked', $this->input_tag( $html, 'perfexpiry_keep_data' ) );
		$this->assertStringContainsString( 'Keep expiry dates and history when the plugin is deleted', $html );
	}

	public function test_saving_through_the_settings_route_is_shown_back_on_reload() {
		$this->as_role( 'administrator' );

		$request = new WP_REST_Request( 'POST', '/performant-post-expiry/v1/settings' );
		$request->set_param( 'post_types', array( 'post' ) );
		$request->set_param( 'keep_data', true );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$html = $this->render_section();

		$this->assertStringContainsString( self::TICKED, $this->input_tag( $html, 'perfexpiry_post_types[]', 'post' ) );
		$this->assertStringNotContainsString( 'checked', $this->input_tag( $html, 'perfexpiry_post_types[]', 'page' ) );
		$this->assertStringContainsString( self::TICKED, $this->input_tag( $html, 'perfexpiry_keep_data' ) );
	}

	public function test_the_keep_data_box_is_ticked_when_the_option_is_true() {
		$this->as_role( 'administrator' );
		update_option( Routes::KEEP_DATA, 1, false );

		$tag = $this->input_tag( $this->render_section(), 'perfexpiry_keep_data' );

		$this->assertStringContainsString( self::TICKED, $tag );
	}

	public function test_the_f7_sentence_prints() {
		$this->as_role( 'administrator' );

		$this->assertStringContainsString(
			'Unticking a type hides the field. Dates already set on it still run; cancel them on the list above.',
			$this->render_section()
		);
	}

	public function test_an_editor_gets_no_section() {
		$this->as_role( 'editor' );

		$this->assertSame( '', $this->render_section() );
	}

	public function test_the_waiting_tab_shows_the_section_to_an_administrator_only() {
		$this->as_role( 'editor' );
		ob_start();
		ExpiryScreen::render();
		$editor_html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'perfexpiry_keep_data', $editor_html );

		$this->as_role( 'administrator' );
		ob_start();
		ExpiryScreen::render();
		$admin_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'perfexpiry_keep_data', $admin_html );
	}

	public function test_the_email_box_is_unticked_on_a_fresh_install_with_the_admin_email_placeholder() {
		$this->as_role( 'administrator' );
		$html = $this->render_section();

		$this->assertStringContainsString( 'Email me when an item expires or is refused', $html );
		$this->assertStringNotContainsString( 'checked', $this->input_tag( $html, 'perfexpiry_notify' ) );
		$address = $this->input_tag( $html, 'perfexpiry_notify_address' );
		$this->assertStringContainsString( 'placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '"', $address );
		$this->assertStringContainsString( 'type="email"', $address );
		$this->assertStringContainsString( 'disabled', $address );
		$this->assertStringContainsString( 'Send it to', $html );
	}

	public function test_the_email_box_shows_what_is_stored() {
		$this->as_role( 'administrator' );
		update_option( Routes::NOTIFY, 'on', false );
		update_option( Routes::NOTIFY_ADDRESS, 'me@example.com', false );
		$html = $this->render_section();

		$this->assertStringContainsString( self::TICKED, $this->input_tag( $html, 'perfexpiry_notify' ) );
		$this->assertStringContainsString( 'value="me@example.com"', $this->input_tag( $html, 'perfexpiry_notify_address' ) );
	}

	public function test_an_editor_sees_no_email_box() {
		$this->as_role( 'editor' );
		$this->assertStringNotContainsString( 'perfexpiry_notify', $this->render_section() );
	}
}
