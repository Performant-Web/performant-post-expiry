<?php
/**
 * The Waiting list as a native table (SPEC §9 component 15, F5).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

/**
 * Prints what Rest\WaitingQuery returns. The buttons are hidden until admin.js shows them, so the list reads without JS.
 */
final class WaitingTable {

	/**
	 * Print the table, or the empty sentence.
	 *
	 * @param array<string, mixed> $data One page from WaitingQuery::page().
	 * @param int                  $page The page number.
	 */
	public static function render( array $data, int $page ): void {
		if ( 0 === (int) $data['total'] ) {
			echo '<p class="perfexpiry-empty">' . esc_html__( 'Nothing is waiting. Set a date from the editor of a post, page or product.', 'performant-post-expiry' ) . '</p>';
			return;
		}

		if ( (int) $data['overdue_count'] > 0 ) {
			printf(
				'<p><button type="button" class="button button-primary" id="perfexpiry-run" hidden>%s</button></p>',
				esc_html__( 'Run overdue now', 'performant-post-expiry' )
			);
		}

		echo '<table class="wp-list-table widefat fixed striped perfexpiry-waiting"><thead><tr>';
		foreach ( array(
			__( 'Title', 'performant-post-expiry' ),
			__( 'Type', 'performant-post-expiry' ),
			__( 'Action', 'performant-post-expiry' ),
			__( 'Date', 'performant-post-expiry' ),
			__( 'State', 'performant-post-expiry' ),
			__( 'Cancel', 'performant-post-expiry' ),
		) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['items'] as $item ) {
			self::row( $item );
		}
		echo '</tbody></table>';

		self::pagination( (int) $data['pages'], (int) $data['total'], $page );
	}

	/**
	 * One row.
	 *
	 * @param array<string, mixed> $item An item from WaitingQuery.
	 */
	private static function row( array $item ): void {
		$title  = '' === $item['title'] ? __( '(no title)', 'performant-post-expiry' ) : $item['title'];
		$action = 'private' === $item['action'] ? __( 'Private', 'performant-post-expiry' ) : __( 'Draft', 'performant-post-expiry' );

		printf(
			'<tr data-id="%d"%s><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><button type="button" class="button perfexpiry-cancel" data-id="%d" hidden>%s</button></td></tr>',
			(int) $item['id'],
			$item['overdue'] ? ' class="perfexpiry-overdue"' : '',
			esc_url( (string) $item['edit_link'] ),
			esc_html( $title ),
			esc_html( (string) $item['type_label'] ),
			esc_html( $action ),
			esc_html( (string) $item['at_text'] ),
			esc_html( self::state_text( $item ) ),
			(int) $item['id'],
			esc_html__( 'Cancel', 'performant-post-expiry' )
		);
	}

	/**
	 * The words for an item's state; nothing for a plain waiting item.
	 *
	 * @param array<string, mixed> $item An item from WaitingQuery.
	 */
	private static function state_text( array $item ): string {
		switch ( $item['state'] ) {
			case 'overdue':
				return __( 'Overdue: runs on the next visit', 'performant-post-expiry' );
			case 'needs_confirmation':
				return __( 'Needs confirmation', 'performant-post-expiry' );
			case 'editing':
				/* translators: %s: the name of the user editing the item. */
				return sprintf( __( 'Waiting: being edited by %s', 'performant-post-expiry' ), $item['editor'] );
			default:
				return '';
		}
	}

	/**
	 * Core's pagination links.
	 *
	 * @param int $pages Number of pages.
	 * @param int $total Number of items.
	 * @param int $page  Current page.
	 */
	private static function pagination( int $pages, int $total, int $page ): void {
		if ( $pages < 2 ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'prev_text' => '‹',
				'next_text' => '›',
			)
		);
		echo '<div class="tablenav bottom"><div class="tablenav-pages"><span class="displaying-num">';
		/* translators: %s: number of items. */
		echo esc_html( sprintf( _n( '%s item', '%s items', $total, 'performant-post-expiry' ), number_format_i18n( $total ) ) );
		echo '</span> ' . wp_kses_post( (string) $links ) . '</div></div>';
	}
}
