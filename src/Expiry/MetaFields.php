<?php
/**
 * The expiry post meta: registration for the offered types, REST validation, clearing and the set-by record (SPEC §9 component 2, F1).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Expiry;

/**
 * The date itself is written as post meta through the core posts routes. Capability checks are core's
 * (edit_post via auth_callback); this class adds the Validator rules and the bookkeeping keys.
 */
final class MetaFields {

	public const AT        = '_perfexpiry_at';
	public const ACTION    = '_perfexpiry_action';
	public const CONFIRMED = '_perfexpiry_confirmed';
	public const SET_BY    = '_perfexpiry_set_by';

	/**
	 * Hook the registration on rest_api_init, not init: reading the offered types costs a query, and the
	 * meta is only reached through REST, so a front-end request must not pay for it (SPEC §10).
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ), 5 );
	}

	/**
	 * Register the keys and the REST hooks for each offered type. A type that is not offered gets nothing,
	 * so a REST write of these keys to it stores nothing.
	 */
	public static function register(): void {
		$can_edit = static fn( $allowed, $meta_key, $post_id ) => current_user_can( 'edit_post', $post_id );
		$common   = array(
			'single'        => true,
			'auth_callback' => $can_edit,
		);
		$roles    = array( '', 'front', 'posts', 'shop', 'cart', 'checkout', 'myaccount' );

		foreach ( PostTypes::offered() as $type ) {
			register_post_meta(
				$type,
				self::AT,
				$common + array(
					'type'         => 'integer',
					'default'      => 0,
					'show_in_rest' => array( 'schema' => array( 'context' => array( 'edit' ) ) ),
				)
			);
			register_post_meta(
				$type,
				self::ACTION,
				$common + array(
					'type'         => 'string',
					'show_in_rest' => array(
						'schema' => array(
							'enum'    => array( 'draft', 'private' ),
							'context' => array( 'edit' ),
						),
					),
				)
			);
			register_post_meta(
				$type,
				self::CONFIRMED,
				$common + array(
					'type'         => 'string',
					'show_in_rest' => array(
						'schema' => array(
							'enum'    => $roles,
							'context' => array( 'edit' ),
						),
					),
				)
			);

			add_filter( "rest_pre_insert_{$type}", static fn( $prepared, $request ) => self::validate( $prepared, $request, $type ), 10, 2 );
			add_action( "rest_after_insert_{$type}", array( self::class, 'after_insert' ), 10, 2 );
		}
	}

	/**
	 * Refuses an invalid expiry before anything is written.
	 *
	 * @param \stdClass|\WP_Error $prepared The post as it will be saved.
	 * @param \WP_REST_Request    $request  The request.
	 * @param string              $type     The post type of the route.
	 * @return \stdClass|\WP_Error
	 */
	public static function validate( $prepared, $request, string $type ) {
		$meta = $request['meta'];
		if ( is_wp_error( $prepared ) || ! is_array( $meta ) || (int) ( $meta[ self::AT ] ?? 0 ) <= 0 ) {
			return $prepared;
		}

		$id   = (int) ( $prepared->ID ?? 0 );
		$post = $id ? get_post( $id ) : null;
		$post = $post ? clone $post : new \WP_Post( (object) array( 'post_type' => $type ) );

		foreach ( array( 'post_status', 'post_date_gmt' ) as $field ) {
			if ( isset( $prepared->$field ) ) {
				$post->$field = $prepared->$field;
			}
		}
		// Core turns a published post with a later date into a scheduled one on save.
		if ( 'publish' === $post->post_status && (int) strtotime( $post->post_date_gmt . ' UTC' ) > time() ) {
			$post->post_status = 'future';
		}

		$action    = (string) ( $meta[ self::ACTION ] ?? ( $id ? get_post_meta( $id, self::ACTION, true ) : '' ) );
		$confirmed = (string) ( $meta[ self::CONFIRMED ] ?? ( $id ? get_post_meta( $id, self::CONFIRMED, true ) : '' ) );

		$result = Validator::check( $post, (int) $meta[ self::AT ], $action, $confirmed, time() );

		return true === $result ? $prepared : $result;
	}

	/**
	 * After the save: unset clears every key; a set records who did it and fills in the default action.
	 *
	 * @param \WP_Post         $post    The saved post.
	 * @param \WP_REST_Request $request The request.
	 */
	public static function after_insert( $post, $request ): void {
		$id   = (int) $post->ID;
		$meta = $request['meta'];
		if ( $id < 1 || ! is_array( $meta ) || ! array_key_exists( self::AT, $meta ) ) {
			return;
		}

		if ( (int) $meta[ self::AT ] <= 0 ) {
			foreach ( array( self::AT, self::ACTION, self::CONFIRMED, self::SET_BY ) as $key ) {
				delete_post_meta( $id, $key );
			}
			return;
		}

		update_post_meta( $post->ID, self::SET_BY, get_current_user_id() );
		if ( '' === (string) get_post_meta( $post->ID, self::ACTION, true ) ) {
			update_post_meta( $post->ID, self::ACTION, Validator::default_action( $post->post_type ) );
		}
	}
}
