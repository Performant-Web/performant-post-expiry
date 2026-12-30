<?php
/**
 * The History tab as a native table (SPEC §9 component 15, F6).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Time\SiteTime;

/**
 * Prints the kept runs, newest first. The Undo buttons are hidden until admin.js shows them.
 */
final class HistoryTable {

	public const PER_PAGE = 50;

	/**
	 * Print the table, or the empty sentence.
	 *
	 * @param int $page The page number.
	 */
	public static function render( int $page ): void {
		$data = History::page( $page, self::PER_PAGE );
		if ( 0 === $data['total'] ) {
			echo '<p class="perfexpiry-empty">' . esc_html__( 'Nothing has expired yet.', 'performant-post-expiry' ) . '</p>';
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped perfexpiry-history"><thead><tr>';
		foreach ( array(
			__( 'Title', 'performant-post-expiry' ),
			__( 'From → To', 'performant-post-expiry' ),
			__( 'Due', 'performant-post-expiry' ),
			__( 'Ran', 'performant-post-expiry' ),
			__( 'How', 'performant-post-expiry' ),
			__( 'Who set it', 'performant-post-expiry' ),
			__( 'Result', 'performant-post-expiry' ),
			__( 'Undo', 'performant-post-expiry' ),
		) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['rows'] as $row ) {
			self::row( $row );
		}
		echo '</tbody></table>';

		self::pagination( (int) ceil( $data['total'] / self::PER_PAGE ), $data['total'], $page );
	}

	/**
	 * One row.
	 *
	 * @param array<string, mixed> $row A row from History.
	 */
	private static function row( array $row ): void {
		$post_id = (int) $row['post_id'];
		$mail    = 'mail_failed' === $row['result'];
		$exists  = ! $mail && null !== get_post( $post_id );
		$title   = '' === $row['title'] ? __( '(no title)', 'performant-post-expiry' ) : (string) $row['title'];
		$title   = $mail ? __( 'Expiry email', 'performant-post-expiry' ) : $title;
		$link    = $exists ? get_edit_post_link( $post_id, 'raw' ) : '';
		$can     = 'expired' === $row['result'] && $exists && current_user_can( 'edit_post', $post_id );

		echo '<tr data-row="' . (int) $row['id'] . '"><td>';
		if ( $link ) {
			echo '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>';
		} else {
			echo esc_html( $title );
		}
		echo '</td>';
		foreach ( array(
			$mail ? '—' : $row['from'] . ' → ' . $row['to'],
			$mail ? '—' : SiteTime::format( (int) $row['due'] ),
			SiteTime::format( (int) $row['ran'] ),
			self::how( (string) $row['how'] ),
			$mail ? '—' : self::who( (int) $row['set_by'] ),
		) as $text ) {
			echo '<td>' . esc_html( $text ) . '</td>';
		}
		echo '<td class="perfexpiry-result">' . esc_html( self::result( $row ) ) . '</td><td>';
		if ( $can ) {
			self::undo_button( $row, $title );
		}
		echo '</td></tr>';
	}

	/**
	 * Print the Undo button, carrying what the confirm question needs.
	 *
	 * @param array<string, mixed> $row   The row.
	 * @param string               $title The title to show.
	 */
	private static function undo_button( array $row, string $title ): void {
		printf(
			'<button type="button" class="button perfexpiry-undo" data-row="%d" data-title="%s" data-from="%s" hidden>%s</button><span class="perfexpiry-undo-note" aria-live="polite"></span>',
			(int) $row['id'],
			esc_attr( $title ),
			esc_attr( (string) $row['from'] ),
			esc_html__( 'Undo', 'performant-post-expiry' )
		);
	}

	/**
	 * The words for how a run started.
	 *
	 * @param string $how Stored value: cron, request or button.
	 */
	private static function how( string $how ): string {
		switch ( $how ) {
			case 'cron':
				return __( 'Cron', 'performant-post-expiry' );
			case 'request':
				return __( 'Visit', 'performant-post-expiry' );
			case 'button':
				return __( 'Button', 'performant-post-expiry' );
			default:
				return $how;
		}
	}

	/**
	 * The display name of who set the date, read now (SPEC §13).
	 *
	 * @param int $user_id Stored user id; 0 when none.
	 */
	private static function who( int $user_id ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		return $user ? $user->display_name : __( 'Unknown user', 'performant-post-expiry' );
	}

	/**
	 * Result word, with the reason after it.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private static function result( array $row ): string {
		$words = array(
			'expired'     => __( 'Expired', 'performant-post-expiry' ),
			'skipped'     => __( 'Skipped', 'performant-post-expiry' ),
			'refused'     => __( 'Refused', 'performant-post-expiry' ),
			'undone'      => __( 'Undone', 'performant-post-expiry' ),
			'mail_failed' => __( 'Mail failed', 'performant-post-expiry' ),
		);
		$word  = $words[ $row['result'] ] ?? (string) $row['result'];

		return '' === $row['reason'] ? $word : $word . ': ' . $row['reason'];
	}

	/**
	 * Core's pagination links.
	 *
	 * @param int $pages Number of pages.
	 * @param int $total Number of rows.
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
		/* translators: %s: number of runs. */
		echo esc_html( sprintf( _n( '%s run', '%s runs', $total, 'performant-post-expiry' ), number_format_i18n( $total ) ) );
		echo '</span> ' . wp_kses_post( (string) $links ) . '</div></div>';
	}
}
