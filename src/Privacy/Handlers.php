<?php
/**
 * Personal-data exporter, eraser and suggested policy text for the stored setter user id and the expiry email
 * address (SPEC §9 component 18, §13, §15 item 9).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Privacy;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Rest\Routes;
use Performant\PostExpiry\Time\SiteTime;

/**
 * WordPress's privacy tools find data by email, so each call maps the email to a user id and then to the
 * history rows and posts that carry it. The expiries themselves stay: they belong to the content, not the person.
 * The expiry email address is a site setting that need not belong to a user, so it is matched on the email itself.
 */
final class Handlers {

	public const ID = 'performant-post-expiry';

	/** Items per exporter or eraser page. */
	public const PER_PAGE = 50;

	/**
	 * Hook the exporter, eraser and policy text. Adding the filters costs no query.
	 */
	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param array<string, mixed> $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Post expiry history', 'performant-post-expiry' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param array<string, mixed> $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Post expiry history', 'performant-post-expiry' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Suggested privacy-policy text, on admin_init as core requires.
	 */
	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = __( 'Performant Post Expiry stores the user ID of the person who sets an expiry date, with the post and in a history of the last 200 expiries. It sends nothing to its makers. If the site owner turns on the expiry email, it goes only to the address they set.', 'performant-post-expiry' );
		wp_add_privacy_policy_content( 'Performant Post Expiry', wp_kses_post( wpautop( $text, false ) ) );
	}

	/**
	 * One page of the data for an email: on page 1 the expiry email address when it is this one, then the
	 * user's history rows by id ascending, then the posts whose date they set. The address item is extra to the
	 * page size, so `done` depends on the user's items only.
	 *
	 * @param string $email Email address from the request.
	 * @param int    $page  Page from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$page  = max( 1, (int) $page );
		$items = self::user_items( self::user_id( (string) $email ), $page );
		$done  = count( $items ) < self::PER_PAGE;

		if ( 1 === $page && self::is_notify_address( (string) $email ) ) {
			array_unshift( $items, self::address_item() );
		}

		return array(
			'data' => $items,
			'done' => $done,
		);
	}

	/**
	 * One page of a user's history rows, then posts whose date they set.
	 *
	 * @param int $user_id User id, 0 for none.
	 * @param int $page    Page from 1.
	 * @return array<int, array<string, mixed>>
	 */
	private static function user_items( int $user_id, int $page ): array {
		if ( $user_id < 1 ) {
			return array();
		}

		$offset = ( $page - 1 ) * self::PER_PAGE;
		$rows   = History::by_setter( $user_id );
		$items  = array_map( array( self::class, 'history_item' ), array_slice( $rows, $offset, self::PER_PAGE ) );

		$room = self::PER_PAGE - count( $items );
		if ( $room > 0 ) {
			$post_ids = self::post_ids( $user_id, max( 0, $offset - count( $rows ) ), $room );
			$items    = array_merge( $items, array_map( array( self::class, 'post_item' ), $post_ids ) );
		}

		return $items;
	}

	/**
	 * Removes the user's id: set_by becomes 0 in their history rows and the set-by meta goes from their posts.
	 * When the email is the expiry email address, removes it and turns the email off, so mail never silently
	 * moves to another address.
	 *
	 * Core passes a page number too; it is not needed, since each call takes the first remaining posts and
	 * erased ones no longer match.
	 *
	 * @param string $email Email address from the request.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase( $email ): array {
		$user_id  = self::user_id( (string) $email );
		$removed  = false;
		$done     = true;
		$messages = array();

		if ( self::is_notify_address( (string) $email ) ) {
			delete_option( Routes::NOTIFY_ADDRESS );
			update_option( Routes::NOTIFY, 'off', false );
			$removed    = true;
			$messages[] = __( 'The expiry email address was removed and the expiry email turned off.', 'performant-post-expiry' );
		}

		if ( $user_id > 0 ) {
			$removed  = History::forget_setter( $user_id ) > 0;
			$post_ids = self::post_ids( $user_id, 0, self::PER_PAGE );
			foreach ( $post_ids as $post_id ) {
				$removed = delete_post_meta( max( 1, $post_id ), MetaFields::SET_BY ) || $removed;
			}
			$done = count( $post_ids ) < self::PER_PAGE;
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => $done,
		);
	}

	/**
	 * The user id for an email, 0 when no user has it.
	 *
	 * @param string $email Email address.
	 */
	private static function user_id( string $email ): int {
		$user = '' === $email ? false : get_user_by( 'email', $email );
		return $user ? (int) $user->ID : 0;
	}

	/**
	 * Whether an email is the stored expiry email address, ignoring case and surrounding space. False when none is
	 * stored: mail then goes to the admin email, which is not ours.
	 *
	 * @param string $email Email address.
	 */
	private static function is_notify_address( string $email ): bool {
		$stored = self::normalise( (string) get_option( Routes::NOTIFY_ADDRESS, '' ) );
		return '' !== $stored && self::normalise( $email ) === $stored;
	}

	/**
	 * An email in the form used to compare.
	 *
	 * @param string $email Email address.
	 */
	private static function normalise( string $email ): string {
		return strtolower( trim( $email ) );
	}

	/**
	 * The expiry email address and whether the email is on, as an export item.
	 *
	 * @return array<string, mixed>
	 */
	private static function address_item(): array {
		$on = 'on' === get_option( Routes::NOTIFY, 'off' );
		return array(
			'group_id'    => 'perfexpiry-email',
			'group_label' => __( 'Post expiry email', 'performant-post-expiry' ),
			'item_id'     => 'perfexpiry-email',
			'data'        => array(
				self::field( __( 'Expiry email address', 'performant-post-expiry' ), (string) get_option( Routes::NOTIFY_ADDRESS, '' ) ),
				self::field( __( 'Expiry email', 'performant-post-expiry' ), $on ? __( 'On', 'performant-post-expiry' ) : __( 'Off', 'performant-post-expiry' ) ),
			),
		);
	}

	/**
	 * Ids of the posts whose expiry the user set, by id ascending, in any type and status.
	 *
	 * @param int $user_id User id.
	 * @param int $offset  Posts to skip.
	 * @param int $limit   Posts to return.
	 * @return array<int, int>
	 */
	private static function post_ids( int $user_id, int $offset, int $limit ): array {
		$ids = get_posts(
			array(
				'post_type'      => array_values( get_post_types() ),
				'post_status'    => array_values( get_post_stati() ),
				'meta_key'       => MetaFields::SET_BY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'offset'         => $offset,
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * One history row as an export item.
	 *
	 * @param array<string, mixed> $row History row.
	 * @return array<string, mixed>
	 */
	private static function history_item( array $row ): array {
		return array(
			'group_id'    => 'perfexpiry-history',
			'group_label' => __( 'Post expiry history', 'performant-post-expiry' ),
			'item_id'     => 'perfexpiry-history-' . (int) $row['id'],
			'data'        => array(
				self::field( __( 'Post title (saved)', 'performant-post-expiry' ), (string) $row['title'] ),
				self::field( __( 'Due', 'performant-post-expiry' ), self::time( (int) $row['due'] ) ),
				self::field( __( 'Ran', 'performant-post-expiry' ), self::time( (int) $row['ran'] ) ),
				self::field( __( 'Result', 'performant-post-expiry' ), (string) $row['result'] ),
			),
		);
	}

	/**
	 * One post whose expiry the user set, as an export item.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>
	 */
	private static function post_item( int $post_id ): array {
		return array(
			'group_id'    => 'perfexpiry-set',
			'group_label' => __( 'Expiry set on', 'performant-post-expiry' ),
			'item_id'     => 'perfexpiry-set-' . $post_id,
			'data'        => array(
				self::field( __( 'Title', 'performant-post-expiry' ), get_the_title( $post_id ) ),
				self::field( __( 'Due', 'performant-post-expiry' ), self::time( (int) get_post_meta( $post_id, MetaFields::AT, true ) ) ),
			),
		);
	}

	/**
	 * One name/value pair.
	 *
	 * @param string $name  Field name.
	 * @param string $value Field value.
	 * @return array{name: string, value: string}
	 */
	private static function field( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}

	/**
	 * A stored time in site time, or empty when none.
	 *
	 * @param int $utc UTC Unix timestamp.
	 */
	private static function time( int $utc ): string {
		return $utc > 0 ? SiteTime::format( $utc ) : '';
	}
}
