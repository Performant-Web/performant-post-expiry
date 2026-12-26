<?php
/**
 * The expiry field for the classic editor, with its nonce and its refusals shown inside the box (SPEC §9 component 14, F1, F2).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Editor;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Expiry\SpecialPages;
use Performant\PostExpiry\Expiry\Validator;
use Performant\PostExpiry\Run\Expirer;
use Performant\PostExpiry\Time\SiteTime;

/**
 * Native markup only: no script, no stylesheet. A refused date never blocks the post's own save; the error code
 * travels in the redirect and the box prints the matching message from a fixed list.
 */
final class ClassicMetaBox {

	private const NONCE = 'perfexpiry_box';

	private const CODES = array(
		'perfexpiry_past',
		'perfexpiry_before_publish',
		'perfexpiry_confirm_needed',
		'perfexpiry_bad_action',
		'perfexpiry_type_not_offered',
		'perfexpiry_time_invalid',
		'perfexpiry_time_skipped',
	);

	/**
	 * The refusal of the save in progress, as query args for the redirect.
	 *
	 * @var array<string,string>
	 */
	private static array $refusal = array();

	/**
	 * Hook the box and the save, in admin only.
	 */
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'add_meta_boxes', array( self::class, 'add' ), 10, 2 );
		add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
		add_action( 'admin_notices', array( self::class, 'republished_notice' ) );
	}

	/**
	 * Add the box for an offered type, for someone who can edit the item.
	 *
	 * @param string        $post_type Post type being edited.
	 * @param \WP_Post|null $post      The post.
	 */
	public static function add( $post_type, $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! PostTypes::is_offered( (string) $post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		add_meta_box(
			'perfexpiry',
			__( 'Expiry', 'performant-post-expiry' ),
			array( self::class, 'render' ),
			$post_type,
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Warn on this post's own edit screen that it was published again after it expired (SPEC §15 item 7).
	 */
	public static function republished_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || ! $post instanceof \WP_Post || ! PostTypes::is_offered( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$text = Expirer::republished_notice( $post );
		if ( '' !== $text ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $text ) );
		}
	}

	/**
	 * Save the fields; a refusal stores no expiry but lets the post save.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    The post.
	 */
	public static function save( $post_id, $post ): void {
		self::$refusal = array();
		$post_id       = (int) $post_id;
		$nonce         = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || $post_id < 1 || ! wp_verify_nonce( $nonce, self::NONCE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( empty( $_POST['perfexpiry_on'] ) ) {
			foreach ( array( MetaFields::AT, MetaFields::ACTION, MetaFields::CONFIRMED, MetaFields::SET_BY ) as $key ) {
				delete_post_meta( $post_id, $key );
			}
			return;
		}

		$date   = self::posted( 'perfexpiry_date' );
		$time   = self::posted( 'perfexpiry_time' );
		$action = self::posted( 'perfexpiry_action' );
		$role   = SpecialPages::role_of( (int) $post_id );
		$ticked = null !== $role && ! empty( $_POST['perfexpiry_confirm'] );
		$at     = SiteTime::to_utc( $date, $time );
		$result = is_wp_error( $at ) ? $at : Validator::check( $post, $at, $action, $ticked ? $role : '', time() );

		if ( is_wp_error( $result ) ) {
			self::refuse( (string) $result->get_error_code(), $date, $time, $action, $at );
			return;
		}

		update_post_meta( $post_id, MetaFields::AT, $at );
		update_post_meta( $post_id, MetaFields::ACTION, '' === $action ? Validator::default_action( $post->post_type ) : $action );
		update_post_meta( $post_id, MetaFields::SET_BY, get_current_user_id() );
		if ( $ticked ) {
			update_post_meta( $post_id, MetaFields::CONFIRMED, $role );
		} else {
			delete_post_meta( $post_id, MetaFields::CONFIRMED );
		}
	}

	/**
	 * Carry the refusal and the typed values in the redirect.
	 *
	 * @param string        $code   Error code.
	 * @param string        $date   Date as typed.
	 * @param string        $time   Time as typed.
	 * @param string        $action Action as chosen.
	 * @param int|\WP_Error $at     The conversion result; its message carries the nearest valid time.
	 */
	private static function refuse( string $code, string $date, string $time, string $action, $at ): void {
		self::$refusal = array(
			'perfexpiry_error'  => $code,
			'perfexpiry_date'   => $date,
			'perfexpiry_time'   => $time,
			'perfexpiry_action' => $action,
		);
		if ( 'perfexpiry_time_skipped' === $code && is_wp_error( $at ) && preg_match( '/(\d{2}:\d{2})\.$/', $at->get_error_message(), $m ) ) {
			self::$refusal['perfexpiry_near'] = $m[1];
		}
		add_filter( 'redirect_post_location', array( self::class, 'redirect' ) );
	}

	/**
	 * Add the refusal to the redirect after the save.
	 *
	 * @param string $location Redirect URL.
	 */
	public static function redirect( $location ): string {
		remove_filter( 'redirect_post_location', array( self::class, 'redirect' ) );
		return add_query_arg( array_map( 'rawurlencode', self::$refusal ), (string) $location );
	}

	/**
	 * Print the box.
	 *
	 * @param \WP_Post $post The post being edited.
	 */
	public static function render( $post ): void {
		$id      = (int) $post->ID;
		$stored  = (int) get_post_meta( $id, MetaFields::AT, true );
		$action  = (string) get_post_meta( $id, MetaFields::ACTION, true );
		$local   = $stored > 0 ? SiteTime::to_local( $stored ) : array(
			'date' => '',
			'time' => '',
		);
		$kept    = '' === $action ? Validator::default_action( $post->post_type ) : $action; // The stored action, before a typed one overrides it.
		$error   = self::query_code();
		$role    = SpecialPages::role_of( $id );
		$on      = $stored > 0;
		$confirm = null !== $role && get_post_meta( $id, MetaFields::CONFIRMED, true ) === $role;

		if ( '' !== $error ) {
			$on     = true;
			$local  = array(
				'date' => self::query_value( 'perfexpiry_date', '/^\d{4}-\d{2}-\d{2}$/' ),
				'time' => self::query_value( 'perfexpiry_time', '/^\d{2}:\d{2}$/' ),
			);
			$typed  = self::query_value( 'perfexpiry_action', '/^(draft|private)$/' );
			$action = '' === $typed ? $action : $typed;
		}
		$action = '' === $action ? Validator::default_action( $post->post_type ) : $action;

		wp_nonce_field( self::NONCE, self::NONCE );
		if ( '' !== $error ) {
			$text = self::message( $error, $role );
			if ( '' !== $text ) {
				echo '<p class="notice notice-error inline">' . esc_html( $text ) . '</p>';
			}
		}
		echo '<p><label><input type="checkbox" name="perfexpiry_on" value="1"' . checked( $on, true, false ) . '> ' . esc_html__( 'Unpublish on a date', 'performant-post-expiry' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Date', 'performant-post-expiry' ) . '<br><input type="date" name="perfexpiry_date" value="' . esc_attr( $local['date'] ) . '"></label></p>';
		echo '<p><label>' . esc_html( sprintf( /* translators: %s: UTC offset of the site, such as UTC+1. */ __( 'Time (%s)', 'performant-post-expiry' ), self::offset() ) ) . '<br><input type="time" name="perfexpiry_time" value="' . esc_attr( $local['time'] ) . '"></label></p>';
		echo '<p><label><input type="radio" name="perfexpiry_action" value="draft"' . checked( $action, 'draft', false ) . '> ' . esc_html__( 'Draft', 'performant-post-expiry' ) . '</label><br>';
		echo '<label><input type="radio" name="perfexpiry_action" value="private"' . checked( $action, 'private', false ) . '> ' . esc_html__( 'Private', 'performant-post-expiry' ) . '</label></p>';
		if ( 'product' === $post->post_type ) {
			echo '<p>' . esc_html__( "Draft: the product page returns 'not found' and search engines drop it. Private: hidden from the shop, kept for logged-in staff.", 'performant-post-expiry' ) . '</p>';
		}
		if ( null !== $role ) {
			echo '<p>' . esc_html( SpecialPages::notice( $role ) ) . '</p>';
			echo '<p><label><input type="checkbox" name="perfexpiry_confirm" value="1"' . checked( $confirm, true, false ) . '> ' . esc_html( SpecialPages::confirm_label( $role ) ) . '</label></p>';
		}
		if ( $stored > 0 ) {
			$line = 'private' === $kept
				/* translators: %s: date and time with the UTC offset. */
				? __( 'Goes to private on %s', 'performant-post-expiry' )
				/* translators: %s: date and time with the UTC offset. */
				: __( 'Goes to draft on %s', 'performant-post-expiry' );
			echo '<p>' . esc_html( sprintf( $line, SiteTime::format( $stored ) ) ) . '</p>';
		}
	}

	/**
	 * The refusal text for a code from the fixed list.
	 *
	 * @param string      $code Error code.
	 * @param string|null $role Special-page role of the item, if any.
	 */
	private static function message( string $code, ?string $role ): string {
		switch ( $code ) {
			case 'perfexpiry_past':
				return __( 'Choose a time in the future.', 'performant-post-expiry' );
			case 'perfexpiry_before_publish':
				return __( 'The expiry must be after the publish date.', 'performant-post-expiry' );
			case 'perfexpiry_bad_action':
				return __( 'Choose Draft or Private.', 'performant-post-expiry' );
			case 'perfexpiry_type_not_offered':
				return __( 'Expiry is not offered for this post type.', 'performant-post-expiry' );
			case 'perfexpiry_time_skipped':
				$near = self::query_value( 'perfexpiry_near', '/^\d{2}:\d{2}$/' );
				return sprintf(
					/* translators: %s: the nearest valid time, H:i. */
					__( "That time does not exist on this date in the site's time zone (the clocks go forward). The nearest valid time is %s.", 'performant-post-expiry' ),
					$near
				);
			case 'perfexpiry_confirm_needed':
				return null === $role ? '' : sprintf(
					/* translators: 1: warning about the special page, 2: label of the tick box. */
					__( '%1$s Tick "%2$s" to set this date.', 'performant-post-expiry' ),
					SpecialPages::notice( $role ),
					SpecialPages::confirm_label( $role )
				);
			default:
				return __( 'Enter a date and a time.', 'performant-post-expiry' );
		}
	}

	/**
	 * The error code in the URL, only if it is on the fixed list.
	 */
	private static function query_code(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, checked against a fixed list.
		$code = isset( $_GET['perfexpiry_error'] ) ? sanitize_key( wp_unslash( $_GET['perfexpiry_error'] ) ) : '';
		return in_array( $code, self::CODES, true ) ? $code : '';
	}

	/**
	 * A URL value that matches a strict pattern, else an empty string.
	 *
	 * @param string $key     Query arg.
	 * @param string $pattern Pattern the value must match.
	 */
	private static function query_value( string $key, string $pattern ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, matched against a strict pattern.
		$value = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		return preg_match( $pattern, $value ) ? $value : '';
	}

	/**
	 * A posted value, unslashed and cleaned.
	 *
	 * @param string $key Field name.
	 */
	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save() verifies the nonce first.
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * The site's UTC offset now, such as UTC+1.
	 */
	private static function offset(): string {
		return preg_match( '/\((UTC[^)]*)\)$/', SiteTime::format( time() ), $m ) ? $m[1] : 'UTC';
	}
}
