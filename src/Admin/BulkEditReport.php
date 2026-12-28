<?php
/**
 * The result of a bulk edit: counts carried on the redirect, and the notice on the list (SPEC §9 component 20, F11).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

/**
 * Counts what BulkEdit set, cleared and skipped, puts them in the redirect back to the list and words them; nothing is stored.
 */
final class BulkEditReport {

	private const REASONS = array( 'front', 'posts', 'shop', 'cap', 'type', 'status' );

	/**
	 * Counts of this request: set, cleared and one per skip reason.
	 *
	 * @var array<string,int>
	 */
	private static array $counts = array();

	/**
	 * The refusal code of the posted time, and the nearest valid time.
	 *
	 * @var string
	 */
	private static string $error = '';

	/**
	 * The nearest valid time, H:i, when the posted one was skipped.
	 *
	 * @var string
	 */
	private static string $near = '';

	/**
	 * Add one to a count.
	 *
	 * @param string $key Count name.
	 */
	public static function count( string $key ): void {
		self::$counts[ $key ] = ( self::$counts[ $key ] ?? 0 ) + 1;
		self::carry();
	}

	/**
	 * Record that the posted time was refused.
	 *
	 * @param string $error Error code.
	 * @param string $near  Nearest valid time, H:i, or empty.
	 */
	public static function refuse( string $error, string $near ): void {
		self::$error           = $error;
		self::$near            = $near;
		self::$counts['error'] = 1;
		self::$counts['near']  = 0;
		self::carry();
	}

	/**
	 * Put the report on the redirect, when there is something to report.
	 */
	public static function carry(): void {
		if ( array() !== self::$counts && ! has_filter( 'wp_redirect', array( self::class, 'redirect' ) ) ) {
			add_filter( 'wp_redirect', array( self::class, 'redirect' ) );
		}
	}

	/**
	 * Forget the counts. Tests only.
	 */
	public static function reset(): void {
		self::$counts = array();
		self::$error  = '';
		self::$near   = '';
		remove_filter( 'wp_redirect', array( self::class, 'redirect' ) );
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
				$args['perfexpiry_bulk_error'] = self::$error;
			} elseif ( 'near' === $key ) {
				$args['perfexpiry_near'] = self::$near;
			} elseif ( 'set' === $key || 'cleared' === $key ) {
				$args[ 'perfexpiry_' . $key ] = $count;
			} else {
				$args[ 'perfexpiry_skip_' . $key ] = $count;
			}
		}
		BulkEdit::reset();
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
}
