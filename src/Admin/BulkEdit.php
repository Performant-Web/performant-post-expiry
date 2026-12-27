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

	private const NONCE   = 'perfexpiry_bulk';
	private const REASONS = array( 'front', 'posts', 'shop', 'cap', 'type', 'status' );

	/**
	 * Counts of this request: set, cleared and one per skip reason.
	 *
	 * @var array<string,int>
	 */
	private static array $counts = array();

	/**
	 * The time of this request, checked once: a UTC time, or a refusal code and the nearest valid time.
	 *
	 * @var array{at:int,error:string,near:string}|null
	 */
	private static ?array $plan = null;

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
		add_action( 'admin_notices', array( self::class, 'notice' ) );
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
		$mode = self::posted( 'perfexpiry_bulk' );
		if ( 'clear' === $mode ) {
			self::clear_one( $post_id );
		} elseif ( 'set' === $mode ) {
			self::set_one( $post );
		}
		if ( array() !== self::$counts ) {
			add_filter( 'wp_redirect', array( self::class, 'redirect' ) );
		}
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
		self::count( 'cleared' );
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
			self::count( $reason );
			return;
		}
		$action = self::posted( 'perfexpiry_action' );
		if ( is_wp_error( Validator::check( $post, $plan['at'], $action, '', time() ) ) ) {
			self::count( 'status' );
			return;
		}
		QuickEdit::store( (int) $post->ID, $plan['at'], $action );
		self::count( 'set' );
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
			self::$counts['error'] = 1;
			self::$counts['near']  = 0;
		}
		self::$plan = $plan;
		return $plan;
	}

	/**
	 * Add one to a count.
	 *
	 * @param string $key Count name.
	 */
	private static function count( string $key ): void {
		self::$counts[ $key ] = ( self::$counts[ $key ] ?? 0 ) + 1;
	}

	/**
	 * Carry the counts, or the refusal, in the redirect back to the list; once.
	 *
	 * @param mixed $location Redirect URL.
	 */
	public static function redirect( $location ): string {
		remove_filter( 'wp_redirect', array( self::class, 'redirect' ) );
		$args = array();
		foreach ( self::$counts as $key => $count ) {
			if ( 'error' === $key ) {
				$args['perfexpiry_bulk_error'] = self::$plan['error'] ?? '';
			} elseif ( 'near' === $key ) {
				$args['perfexpiry_near'] = self::$plan['near'] ?? '';
			} elseif ( 'set' === $key || 'cleared' === $key ) {
				$args[ 'perfexpiry_' . $key ] = $count;
			} else {
				$args[ 'perfexpiry_skip_' . $key ] = $count;
			}
		}
		self::$counts = array();
		self::$plan   = null;
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', array_filter( $args, static fn( $v ) => '' !== $v ) ) ), (string) $location );
	}

	/**
	 * Show the result of this screen's own bulk edit, on the list only.
	 */
	public static function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'edit' !== $screen->base ) {
			return;
		}
		$error = self::query_text( 'perfexpiry_bulk_error' );
		if ( '' !== $error ) {
			wp_admin_notice( esc_html( self::error_message( $error ) ), array( 'type' => 'error' ) );
			return;
		}
		$parts = array();
		$set   = self::query_count( 'perfexpiry_set' );
		$clear = self::query_count( 'perfexpiry_cleared' );
		if ( $set > 0 || ( 0 === $clear && null !== self::skips() ) ) {
			/* translators: %d: number of items. */
			$parts[] = sprintf( _n( 'Expiry set on %d item.', 'Expiry set on %d items.', $set, 'performant-post-expiry' ), $set );
		}
		if ( $clear > 0 ) {
			/* translators: %d: number of items. */
			$parts[] = sprintf( _n( 'Expiry cleared on %d item.', 'Expiry cleared on %d items.', $clear, 'performant-post-expiry' ), $clear );
		}
		$skips = self::skips();
		if ( null !== $skips ) {
			$parts[] = $skips;
		}
		if ( array() !== $parts ) {
			wp_admin_notice( esc_html( implode( ' ', $parts ) ), array( 'type' => 'success' ) );
		}
	}

	/**
	 * The "Skipped N: …" sentence from the query, or null when nothing was skipped.
	 */
	private static function skips(): ?string {
		$total = 0;
		$bits  = array();
		foreach ( self::REASONS as $reason ) {
			$n = self::query_count( 'perfexpiry_skip_' . $reason );
			if ( $n > 0 ) {
				$total += $n;
				$bits[] = sprintf( self::reason_text( $reason, $n ), $n );
			}
		}
		if ( 0 === $total ) {
			return null;
		}
		/* translators: 1: number of items skipped, 2: the reasons, such as "1 is the front page (set it in the editor)". */
		return sprintf( __( 'Skipped %1$d: %2$s.', 'performant-post-expiry' ), $total, implode( ', ', $bits ) );
	}

	/**
	 * The reason's wording, with a %d for the count.
	 *
	 * @param string $reason Skip reason.
	 * @param int    $n      Count.
	 */
	private static function reason_text( string $reason, int $n ): string {
		switch ( $reason ) {
			case 'front':
				/* translators: %d: number of items. */
				return __( '%d is the front page (set it in the editor)', 'performant-post-expiry' );
			case 'posts':
				/* translators: %d: number of items. */
				return __( '%d is the posts page (set it in the editor)', 'performant-post-expiry' );
			case 'shop':
				/* translators: %d: number of items. */
				return _n( '%d is a shop page (set it in the editor)', '%d are shop pages (set them in the editor)', $n, 'performant-post-expiry' );
			case 'cap':
				/* translators: %d: number of items. */
				return _n( '%d you cannot edit', '%d you cannot edit', $n, 'performant-post-expiry' );
			case 'type':
				/* translators: %d: number of items. */
				return _n( '%d is a type without expiry dates', '%d are of a type without expiry dates', $n, 'performant-post-expiry' );
			default:
				/* translators: %d: number of items. */
				return _n( '%d is not published', '%d are not published', $n, 'performant-post-expiry' );
		}
	}

	/**
	 * The F1 message for a refused time.
	 *
	 * @param string $code Error code from the redirect.
	 */
	private static function error_message( string $code ): string {
		if ( 'perfexpiry_past' === $code ) {
			return __( 'Choose a time in the future.', 'performant-post-expiry' );
		}
		if ( 'perfexpiry_time_skipped' === $code ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, kept only if it is H:i.
			$near = isset( $_GET['perfexpiry_near'] ) ? sanitize_text_field( wp_unslash( $_GET['perfexpiry_near'] ) ) : '';
			return sprintf(
				/* translators: %s: the nearest valid time, H:i. */
				__( "That time does not exist on this date in the site's time zone (the clocks go forward). The nearest valid time is %s.", 'performant-post-expiry' ),
				preg_match( '/^\d{2}:\d{2}$/', $near ) ? $near : ''
			);
		}
		return __( 'Enter a date and a time.', 'performant-post-expiry' );
	}

	/**
	 * A count from the query, never negative.
	 *
	 * @param string $key Query arg.
	 */
	private static function query_count( string $key ): int {
		return absint( self::query_text( $key ) );
	}

	/**
	 * A query value, cleaned; display only.
	 *
	 * @param string $key Query arg.
	 */
	private static function query_text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, counts and fixed codes.
		return isset( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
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
