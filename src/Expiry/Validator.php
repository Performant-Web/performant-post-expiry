<?php
/**
 * Says whether an expiry may be stored on a post, with the exact refusal messages (SPEC §9 component 3, F1, F2).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Expiry;

/**
 * Writes nothing and checks no capability: callers (REST, meta box) own both.
 */
final class Validator {

	/**
	 * The action used when none is given: Private for products (hidden from the shop but kept), else Draft.
	 *
	 * @param string $post_type Post type slug.
	 */
	public static function default_action( string $post_type ): string {
		return 'product' === $post_type ? 'private' : 'draft';
	}

	/**
	 * Checks an expiry. Returns the first failure, in the order of the SPEC.
	 *
	 * @param \WP_Post $post      The post.
	 * @param int      $at        Expiry time, Unix UTC.
	 * @param string   $action    draft or private; empty means the post type's default.
	 * @param string   $confirmed The special-page role the person confirmed, or an empty string.
	 * @param int      $now       Current Unix time.
	 * @return true|\WP_Error
	 */
	public static function check( \WP_Post $post, int $at, string $action, string $confirmed, int $now ) {
		if ( '' === $action ) {
			$action = self::default_action( $post->post_type );
		}

		if ( ! PostTypes::is_offered( $post->post_type ) ) {
			return self::error( 'perfexpiry_type_not_offered', __( 'Expiry is not offered for this post type.', 'performant-post-expiry' ) );
		}

		if ( ! in_array( $action, array( 'draft', 'private' ), true ) ) {
			return self::error( 'perfexpiry_bad_action', __( 'Choose Draft or Private.', 'performant-post-expiry' ) );
		}

		if ( $at <= $now ) {
			return self::error( 'perfexpiry_past', __( 'Choose a time in the future.', 'performant-post-expiry' ) );
		}

		if ( 'future' === $post->post_status && $at <= (int) strtotime( $post->post_date_gmt . ' UTC' ) ) {
			return self::error( 'perfexpiry_before_publish', __( 'The expiry must be after the publish date.', 'performant-post-expiry' ) );
		}

		$role = SpecialPages::role_of( (int) $post->ID );
		if ( null !== $role && $confirmed !== $role ) {
			$message = sprintf(
				/* translators: 1: warning about the special page, 2: label of the tick box. */
				__( '%1$s Tick "%2$s" to set this date.', 'performant-post-expiry' ),
				SpecialPages::notice( $role ),
				SpecialPages::confirm_label( $role )
			);
			return self::error( 'perfexpiry_confirm_needed', $message );
		}

		return true;
	}

	/**
	 * A refusal with the 400 status the REST path returns.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message shown to the person.
	 */
	private static function error( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
