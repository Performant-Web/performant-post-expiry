<?php
/**
 * The REST routes behind the Tools → Post Expiry screen (SPEC §9 component 16, F5, F6, F7, F9).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Rest;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Run\BatchRunner;
use Performant\PostExpiry\Run\Expirer;
use Performant\PostExpiry\Time\SiteTime;
use Performant\PostExpiry\Undo\Restorer;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Thin: each handler checks and calls one service. Cookie requests need core's wp_rest nonce, otherwise core treats them as logged out.
 */
final class Routes {

	public const NAMESPACE      = 'performant-post-expiry/v1';
	public const KEEP_DATA      = 'perfexpiry_keep_data';
	public const NOTIFY         = 'perfexpiry_notify';
	public const NOTIFY_ADDRESS = 'perfexpiry_notify_address';

	/**
	 * Hook the registration; the routes cost nothing outside REST requests.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ) );
	}

	/**
	 * Register the six routes.
	 */
	public static function register(): void {
		$page = array(
			'page' => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
		);
		self::route( '/waiting', 'GET', 'waiting', 'can_list', $page );
		self::route( '/history', 'GET', 'history', 'can_list', $page );
		self::route( '/items/(?P<id>\d+)/cancel', 'POST', 'cancel', 'can_cancel' );
		self::route( '/run', 'POST', 'run', 'can_list' );
		self::route( '/history/(?P<row>\d+)/undo', 'POST', 'undo', 'can_undo' );
		self::route(
			'/settings',
			'POST',
			'settings',
			'can_settings',
			array(
				'post_types'     => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'keep_data'      => array( 'type' => 'boolean' ),
				'notify'         => array( 'type' => 'boolean' ),
				'notify_address' => array( 'type' => 'string' ),
			)
		);
	}

	/**
	 * Register one route.
	 *
	 * @param non-falsy-string     $path       Route path.
	 * @param string               $method     HTTP method.
	 * @param string               $handler    Method of this class.
	 * @param string               $permission Permission method of this class.
	 * @param array<string, mixed> $args       Argument schema.
	 */
	private static function route( string $path, string $method, string $handler, string $permission, array $args = array() ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( self::class, $handler ),
				'permission_callback' => array( self::class, $permission ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Permission: list, history and run now.
	 */
	public static function can_list(): bool {
		return current_user_can( 'edit_others_posts' );
	}

	/**
	 * Permission: cancel, for the item in the path.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function can_cancel( WP_REST_Request $request ): bool {
		return current_user_can( 'edit_others_posts' ) && current_user_can( 'edit_post', (int) $request['id'] );
	}

	/**
	 * Permission: undo, for the post of the history row in the path. An unknown row passes; the handler answers 404.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function can_undo( WP_REST_Request $request ): bool {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return false;
		}
		$row = History::find( (int) $request['row'] );

		return null === $row || current_user_can( 'edit_post', (int) $row['post_id'] );
	}

	/**
	 * Permission: settings.
	 */
	public static function can_settings(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /waiting.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function waiting( WP_REST_Request $request ): WP_REST_Response {
		$data                  = WaitingQuery::page( (int) $request['page'], time() );
		$data['cron_disabled'] = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		return new WP_REST_Response( $data );
	}

	/**
	 * GET /history.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function history( WP_REST_Request $request ): WP_REST_Response {
		$page = History::page( (int) $request['page'], WaitingQuery::PER_PAGE );
		$rows = array();
		foreach ( $page['rows'] as $row ) {
			$row['due_text'] = SiteTime::format( (int) $row['due'] );
			$row['ran_text'] = SiteTime::format( (int) $row['ran'] );
			$row['can_undo'] = 'expired' === $row['result']
				&& null !== get_post( (int) $row['post_id'] )
				&& current_user_can( 'edit_post', (int) $row['post_id'] );
			$rows[]          = $row;
		}

		return new WP_REST_Response(
			array(
				'rows'  => $rows,
				'total' => $page['total'],
				'pages' => (int) ceil( $page['total'] / WaitingQuery::PER_PAGE ),
			)
		);
	}

	/**
	 * POST /items/<id>/cancel: the date and what goes with it, never the status (F5).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel( WP_REST_Request $request ) {
		$id = max( 1, (int) $request['id'] );
		if ( ! metadata_exists( 'post', $id, MetaFields::AT ) ) {
			return new WP_Error( 'perfexpiry_not_waiting', __( 'This item is not waiting to expire.', 'performant-post-expiry' ), array( 'status' => 404 ) );
		}
		foreach ( array( MetaFields::AT, MetaFields::ACTION, MetaFields::CONFIRMED, MetaFields::SET_BY, Expirer::REFUSED ) as $key ) {
			delete_post_meta( $id, $key );
		}

		return new WP_REST_Response( array( 'id' => $id ) );
	}

	/**
	 * POST /run: a batch now.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function run() {
		$out = BatchRunner::run( 'button' );
		if ( ! $out['ran'] ) {
			return new WP_Error( 'perfexpiry_busy', __( 'Another run is in progress. Try again in a minute.', 'performant-post-expiry' ), array( 'status' => 409 ) );
		}

		return new WP_REST_Response( $out );
	}

	/**
	 * POST /history/<row>/undo.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function undo( WP_REST_Request $request ) {
		$result = Restorer::undo( (int) $request['row'] );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'row' => (int) $request['row'] ) );
	}

	/**
	 * POST /settings: the ticked post types, the keep-data box and the expiry email box and address.
	 * The address is checked first, so a bad one saves nothing.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function settings( WP_REST_Request $request ) {
		$address = null;
		if ( null !== $request['notify_address'] ) {
			$address = sanitize_email( trim( (string) $request['notify_address'] ) );
			if ( '' !== trim( (string) $request['notify_address'] ) && ! is_email( $address ) ) {
				return new WP_Error( 'perfexpiry_bad_email', __( 'Enter a valid email address.', 'performant-post-expiry' ), array( 'status' => 400 ) );
			}
		}
		if ( is_array( $request['post_types'] ) ) {
			PostTypes::save( $request['post_types'] );
		}
		if ( null !== $request['keep_data'] ) {
			update_option( self::KEEP_DATA, $request['keep_data'] ? 1 : 0, false );
		}
		if ( null !== $request['notify'] ) {
			update_option( self::NOTIFY, $request['notify'] ? 'on' : 'off', false );
		}
		if ( '' === $address ) {
			delete_option( self::NOTIFY_ADDRESS );
		} elseif ( null !== $address ) {
			update_option( self::NOTIFY_ADDRESS, $address, false );
		}

		return new WP_REST_Response(
			array(
				'post_types'     => PostTypes::offered(),
				'keep_data'      => (bool) get_option( self::KEEP_DATA, 0 ),
				'notify'         => 'on' === get_option( self::NOTIFY, 'off' ),
				'notify_address' => (string) get_option( self::NOTIFY_ADDRESS, '' ),
			)
		);
	}
}
