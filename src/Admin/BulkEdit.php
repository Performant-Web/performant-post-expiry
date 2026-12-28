<?php
/**
 * The expiry choice in the post list's Bulk Edit (SPEC §9 component 20, F11).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Expiry\SpecialPages;
use Performant\PostExpiry\Expiry\Validator;
use Performant\PostExpiry\Time\SiteTime;

/**
 * Core's bulk edit saves each ticked item through save_post. We apply the choice per item there, count what was set
 * and skipped, and carry the counts on the redirect back to the list; nothing is stored for the report.
 */
final class BulkEdit {

	private const NONCE = 'perfexpiry_bulk';

	/**
	 * The time of this request, checked once: a UTC time, or a refusal code and the nearest valid time.
	 *
	 * @var array{at:int,error:string,near:string}|null
	 */
	private static ?array $plan = null;

	/**
	 * Ids handled in this request: save_post can fire twice for one post, and each item counts once.
	 *
	 * @var array<int,true>
	 */
	private static array $handled = array();

	/**
	 * Hook the fieldset, the save and the report, in admin only.
	 */
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		// Before the footer scripts: list-edit.js looks for the template as it runs, so it must already be printed.
		add_action( 'admin_print_footer_scripts-edit.php', array( self::class, 'template' ) );
		add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
		add_action( 'admin_notices', array( BulkEditReport::class, 'notice' ) );
	}

	/**
	 * Print the fieldset once; the script copies it into the Bulk Edit panel.
	 */
	public static function template(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! PostTypes::is_offered( (string) $screen->post_type ) ) {
			return;
		}
		echo '<template id="perfexpiry-bulk-template"><fieldset class="inline-edit-col-right perfexpiry-bulk"><div class="inline-edit-col">';
		wp_nonce_field( self::NONCE, 'perfexpiry_bulk_nonce', false );
		echo '<label><span class="title">' . esc_html__( 'Post Expiry', 'performant-post-expiry' ) . '</span><select name="perfexpiry_bulk">';
		echo '<option value="">' . esc_html__( '— No change —', 'performant-post-expiry' ) . '</option>';
		echo '<option value="set">' . esc_html__( 'Set a date', 'performant-post-expiry' ) . '</option>';
		echo '<option value="clear">' . esc_html__( 'Clear the date', 'performant-post-expiry' ) . '</option></select></label>';
		echo '<div class="perfexpiry-bulk-fields" hidden>';
		echo '<label><span class="title">' . esc_html__( 'Date', 'performant-post-expiry' ) . '</span><input type="date" name="perfexpiry_date"></label>';
		echo '<label><span class="title">' . esc_html__( 'Time', 'performant-post-expiry' ) . '</span><input type="time" name="perfexpiry_time"></label>';
		echo '<label><span class="title">' . esc_html__( 'Then', 'performant-post-expiry' ) . '</span><select name="perfexpiry_action">';
		echo '<option value="">' . esc_html__( "Each item's default (Private for products, Draft otherwise)", 'performant-post-expiry' ) . '</option>';
		echo '<option value="draft">' . esc_html__( 'Draft', 'performant-post-expiry' ) . '</option>';
		echo '<option value="private">' . esc_html__( 'Private', 'performant-post-expiry' ) . '</option></select></label>';
		echo '</div></div></fieldset></template>';
	}

	/**
	 * Apply the choice to one item of a bulk edit.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $post    The saved post.
	 */
	public static function save( $post_id, $post ): void {
		$post_id = (int) $post_id;
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! self::is_bulk_request() ) {
			return;
		}
		if ( isset( self::$handled[ $post_id ] ) ) {
			return;
		}
		$mode = self::posted( 'perfexpiry_bulk' );
		if ( '' !== $mode ) {
			self::$handled[ $post_id ] = true;
		}
		if ( 'clear' === $mode ) {
			self::clear_one( $post_id );
		} elseif ( 'set' === $mode ) {
			self::set_one( $post );
		}
		BulkEditReport::carry();
	}

	/**
	 * Forget the request's state. Tests only: a real request ends with the process.
	 */
	public static function reset(): void {
		self::$plan    = null;
		self::$handled = array();
		BulkEditReport::reset();
	}

	/**
	 * Whether this is core's bulk edit with a good nonce.
	 */
	private static function is_bulk_request(): bool {
		if ( empty( $_REQUEST['bulk_edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified just below.
			return false;
		}
		return (bool) wp_verify_nonce( self::posted( 'perfexpiry_bulk_nonce' ), self::NONCE );
	}

	/**
	 * Remove the expiry from an item that has one.
	 *
	 * @param int $post_id Post id.
	 */
	private static function clear_one( int $post_id ): void {
		if ( (int) get_post_meta( $post_id, MetaFields::AT, true ) < 1 || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		QuickEdit::clear( $post_id );
		BulkEditReport::count( 'cleared' );
	}

	/**
	 * Set the expiry on an item, or skip it with a reason.
	 *
	 * @param \WP_Post $post The item.
	 */
	private static function set_one( \WP_Post $post ): void {
		$plan = self::plan();
		if ( '' !== $plan['error'] ) {
			return;
		}
		$reason = self::skip_reason( $post );
		if ( '' !== $reason ) {
			BulkEditReport::count( $reason );
			return;
		}
		$action = self::posted( 'perfexpiry_action' );
		if ( is_wp_error( Validator::check( $post, $plan['at'], $action, '', time() ) ) ) {
			BulkEditReport::count( 'status' );
			return;
		}
		QuickEdit::store( (int) $post->ID, $plan['at'], $action );
		BulkEditReport::count( 'set' );
	}

	/**
	 * Why an item cannot be set, or an empty string.
	 *
	 * @param \WP_Post $post The item.
	 */
	private static function skip_reason( \WP_Post $post ): string {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return 'cap';
		}
		if ( ! PostTypes::is_offered( $post->post_type ) ) {
			return 'type';
		}
		$role = SpecialPages::role_of( (int) $post->ID );
		if ( null !== $role ) {
			return in_array( $role, array( 'front', 'posts' ), true ) ? $role : 'shop';
		}
		return 'publish' === $post->post_status ? '' : 'status';
	}

	/**
	 * The posted time, converted and checked once for the whole request.
	 *
	 * @return array{at:int,error:string,near:string}
	 */
	private static function plan(): array {
		if ( null !== self::$plan ) {
			return self::$plan;
		}
		$at   = SiteTime::to_utc( self::posted( 'perfexpiry_date' ), self::posted( 'perfexpiry_time' ) );
		$plan = array(
			'at'    => 0,
			'error' => '',
			'near'  => '',
		);
		if ( is_wp_error( $at ) ) {
			$plan['error'] = (string) $at->get_error_code();
			$plan['near']  = preg_match( '/(\d{2}:\d{2})\.$/', $at->get_error_message(), $m ) ? $m[1] : '';
		} elseif ( $at <= time() ) {
			$plan['error'] = 'perfexpiry_past';
		} else {
			$plan['at'] = $at;
		}
		if ( '' !== $plan['error'] ) {
			BulkEditReport::refuse( $plan['error'], $plan['near'] );
		}
		self::$plan = $plan;
		return $plan;
	}

	/**
	 * A submitted value of the bulk edit, unslashed and cleaned. Core submits the list's form by GET, so this reads the request.
	 *
	 * @param string $key Field name.
	 */
	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- is_bulk_request() verifies the nonce first.
		return isset( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
	}
}
