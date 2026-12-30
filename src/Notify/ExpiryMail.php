<?php
/**
 * The expiry email: one plain-text message per batch that expired or refused something (SPEC §9 component 21, F12).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Notify;

use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Rest\Routes;

/**
 * Builds the message from the batch's History rows and sends it with wp_mail() to the one stored address.
 * Called after the lock is released. A failed send is one History row and is never retried.
 */
final class ExpiryMail {

	/**
	 * Send the email for one batch, when the box is on.
	 *
	 * @param int    $first_row_id The History id the batch's first row got.
	 * @param string $how          How the batch started: cron, request or button.
	 */
	public static function after_batch( int $first_row_id, string $how ): void {
		// One query for both options (neither is autoloaded): the one read per batch SPEC §10 allows.
		wp_prime_option_caches( array( Routes::NOTIFY, Routes::NOTIFY_ADDRESS ) );
		if ( 'on' !== get_option( Routes::NOTIFY, 'off' ) ) {
			return;
		}

		$rows    = History::since( $first_row_id );
		$expired = array_values( array_filter( $rows, static fn( $row ) => 'expired' === $row['result'] ) );
		$refused = array_values( array_filter( $rows, static fn( $row ) => 'refused' === $row['result'] ) );
		if ( array() === $expired && array() === $refused ) {
			return;
		}

		$switched = switch_to_locale( get_locale() );
		$subject  = self::subject( count( $expired ), count( $refused ) );
		$message  = self::message( $expired, $refused );
		if ( $switched ) {
			restore_previous_locale();
		}

		if ( ! wp_mail( self::recipient(), $subject, $message ) ) {
			self::record_failure( $how );
		}
	}

	/**
	 * The stored address, or the site's admin email when none is stored. Never anyone else (§13).
	 */
	private static function recipient(): string {
		$address = (string) get_option( Routes::NOTIFY_ADDRESS, '' );

		return '' !== $address ? $address : (string) get_option( 'admin_email' );
	}

	/**
	 * The subject line, e.g. "[Site] Post Expiry: 3 items expired, 1 needs attention".
	 *
	 * @param int $expired How many expired.
	 * @param int $refused How many were refused.
	 */
	private static function subject( int $expired, int $refused ): string {
		if ( 0 === $expired ) {
			/* translators: %s: number of items. */
			$summary = sprintf( _n( '%s item needs attention', '%s items need attention', $refused, 'performant-post-expiry' ), number_format_i18n( $refused ) );
		} else {
			/* translators: %s: number of items. */
			$summary = sprintf( _n( '%s item expired', '%s items expired', $expired, 'performant-post-expiry' ), number_format_i18n( $expired ) );
			if ( $refused > 0 ) {
				$summary = sprintf(
					/* translators: 1: the number expired, 2: the number that need attention. */
					__( '%1$s, %2$s', 'performant-post-expiry' ),
					$summary,
					/* translators: %s: number of items. */
					sprintf( _n( '%s needs attention', '%s need attention', $refused, 'performant-post-expiry' ), number_format_i18n( $refused ) )
				);
			}
		}

		/* translators: 1: site name, 2: what the batch did. */
		return sprintf( __( '[%1$s] Post Expiry: %2$s', 'performant-post-expiry' ), self::site_name(), $summary );
	}

	/**
	 * The plain-text body: the expired items, the refused items, then the History link.
	 *
	 * @param array<int, array<string, mixed>> $expired Expired rows, oldest first.
	 * @param array<int, array<string, mixed>> $refused Refused rows, oldest first.
	 */
	private static function message( array $expired, array $refused ): string {
		$lines = array();
		if ( array() !== $expired ) {
			/* translators: %s: site name. */
			$lines[] = sprintf( __( 'These items expired on %s:', 'performant-post-expiry' ), self::site_name() );
			foreach ( $expired as $row ) {
				$lines[] = '- ' . self::title( $row ) . ': ' . self::status_label( (string) $row['from'] ) . ' → ' . self::status_label( (string) $row['to'] );
			}
			$lines[] = '';
		}
		if ( array() !== $refused ) {
			$lines[] = __( 'These items were due but not changed:', 'performant-post-expiry' );
			foreach ( $refused as $row ) {
				$lines[] = '- ' . self::title( $row ) . ': ' . (string) $row['reason'];
			}
			$lines[] = '';
		}
		$lines[] = __( 'See the history: ', 'performant-post-expiry' ) . admin_url( 'tools.php?page=performant-post-expiry&tab=history' );

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Record a failed send: no post, no address (§13), no retry.
	 *
	 * @param string $how How the batch started.
	 */
	private static function record_failure( string $how ): void {
		History::add(
			array(
				'post_id' => 0,
				'title'   => '',
				'from'    => '',
				'to'      => '',
				'due'     => 0,
				'ran'     => time(),
				'how'     => $how,
				'set_by'  => 0,
				'result'  => 'mail_failed',
				'reason'  => __( "The expiry email could not be sent. Check the site's email setup.", 'performant-post-expiry' ),
			)
		);
	}

	/**
	 * The site name as plain text.
	 */
	private static function site_name(): string {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}

	/**
	 * A row's saved title as plain text.
	 *
	 * @param array<string, mixed> $row History row.
	 */
	private static function title( array $row ): string {
		$title = (string) $row['title'];

		return '' === $title ? __( '(no title)', 'performant-post-expiry' ) : wp_specialchars_decode( $title, ENT_QUOTES );
	}

	/**
	 * A status's label, or the status itself when it is not registered.
	 *
	 * @param string $status Status name.
	 */
	private static function status_label( string $status ): string {
		$object = get_post_status_object( $status );

		return $object && is_string( $object->label ) ? $object->label : $status;
	}
}
