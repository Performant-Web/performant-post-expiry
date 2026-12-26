<?php
/**
 * The Expiry document panel in the block editor, loaded without a build step (SPEC §9 component 13, F1, F2).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Editor;

use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Expiry\SpecialPages;
use Performant\PostExpiry\Expiry\Validator;
use Performant\PostExpiry\Run\Expirer;

/**
 * Enqueues assets/js/editor.js on the edit screen of an offered type. The meta already travels in the post's REST
 * response, so the panel costs no query of its own (§10).
 */
final class BlockPanel {

	public const HANDLE = 'perfexpiry-editor';

	/**
	 * Hook the enqueue, in admin only.
	 */
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
	}

	/**
	 * Load the panel for an offered type, for someone who can edit the item.
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || ! PostTypes::is_offered( (string) $screen->post_type ) ) {
			return;
		}
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/editor.js', PERFEXPIRY_FILE ),
			array( 'wp-plugins', 'wp-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-date', 'wp-i18n' ),
			PERFEXPIRY_VERSION,
			true
		);
		wp_set_script_translations( self::HANDLE, 'performant-post-expiry' );
		wp_add_inline_script( self::HANDLE, 'window.perfexpiryEditor = ' . wp_json_encode( self::data( $post ) ) . ';', 'before' );
	}

	/**
	 * What the script needs from the server, read once.
	 *
	 * @param \WP_Post $post The post being edited.
	 * @return array<string,mixed>
	 */
	public static function data( \WP_Post $post ): array {
		$role = SpecialPages::role_of( (int) $post->ID );
		$data = array(
			'defaultAction' => Validator::default_action( $post->post_type ),
			'publishGmt'    => 'future' === $post->post_status ? (int) strtotime( $post->post_date_gmt . ' UTC' ) : 0,
			'role'          => $role,
			'notice'        => null === $role ? '' : SpecialPages::notice( $role ),
			'confirmLabel'  => null === $role ? '' : SpecialPages::confirm_label( $role ),
			'productText'   => '',
			'republished'   => Expirer::republished_notice( $post ),
		);
		if ( 'product' === $post->post_type ) {
			$data['productText'] = __( "Draft: the product page returns 'not found' and search engines drop it. Private: hidden from the shop, kept for logged-in staff.", 'performant-post-expiry' );
		}
		return $data;
	}
}
