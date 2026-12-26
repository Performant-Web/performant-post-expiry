<?php
/**
 * Site time to UTC and back: the dates an owner types, and the timestamps the plugin stores.
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Time;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

/**
 * Times are stored as UTC Unix timestamps and read in the site zone. A wall-clock time that the clocks skip
 * is refused, and one that happens twice takes its first occurrence, so the date means what the owner typed.
 */
final class SiteTime {

	/**
	 * Converts a site-time date and time to a UTC timestamp.
	 *
	 * @param string $date Y-m-d, read in the site zone.
	 * @param string $time H:i, read in the site zone.
	 * @return int|WP_Error UTC Unix timestamp, or an error when the input is invalid or the time does not exist.
	 */
	public static function to_utc( string $date, string $time ): int|WP_Error {
		if ( ! self::is_valid_input( $date, $time ) ) {
			return new WP_Error( 'perfexpiry_time_invalid', __( 'Enter a date and a time.', 'performant-post-expiry' ), array( 'status' => 400 ) );
		}

		$zone     = wp_timezone();
		$wall     = self::wall_clock_as_utc( $date, $time );
		$instants = array();
		foreach ( self::offsets_near( $zone, $wall ) as $offset ) {
			$instant = $wall - $offset;
			if ( self::offset_at( $zone, $instant ) === $offset ) {
				$instants[] = $instant;
			}
		}

		if ( array() === $instants ) {
			// The clocks skip this time. PHP moves it forward past the gap, which is the nearest valid time.
			$moved = ( new DateTimeImmutable( "$date $time", $zone ) )->format( 'H:i' );
			return new WP_Error(
				'perfexpiry_time_skipped',
				sprintf(
					/* translators: %s: the nearest valid time, H:i. */
					__( "That time does not exist on this date in the site's time zone (the clocks go forward). The nearest valid time is %s.", 'performant-post-expiry' ),
					$moved
				),
				array( 'status' => 400 )
			);
		}

		// Two instants mean the hour repeats; the first one is the earlier UTC time.
		return min( $instants );
	}

	/**
	 * Formats a UTC timestamp for display in the site zone, with the offset in force at that moment.
	 *
	 * @param int $utc UTC Unix timestamp.
	 * @return string For example "3 Jan 2027, 09:00 (UTC+1)".
	 */
	public static function format( int $utc ): string {
		return wp_date( 'j M Y, H:i', $utc ) . ' (' . self::offset_label( self::offset_at( wp_timezone(), $utc ) ) . ')';
	}

	/**
	 * Splits a UTC timestamp into the site-zone date and time, for filling the editor fields.
	 *
	 * @param int $utc UTC Unix timestamp.
	 * @return array{date: string, time: string} Y-m-d and H:i in the site zone.
	 */
	public static function to_local( int $utc ): array {
		$local = ( new DateTimeImmutable( '@' . $utc ) )->setTimezone( wp_timezone() );
		return array(
			'date' => $local->format( 'Y-m-d' ),
			'time' => $local->format( 'H:i' ),
		);
	}

	/**
	 * Checks the shape and the calendar, so the parsing below cannot roll a bad date over.
	 *
	 * @param string $date Y-m-d.
	 * @param string $time H:i.
	 * @return bool True when both parts are a real date and time.
	 */
	private static function is_valid_input( string $date, string $time ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d ) || ! preg_match( '/^(\d{2}):(\d{2})$/', $time, $t ) ) {
			return false;
		}
		return checkdate( (int) $d[2], (int) $d[3], (int) $d[1] ) && (int) $t[1] < 24 && (int) $t[2] < 60;
	}

	/**
	 * The wall-clock time read as if it were UTC: the starting point for finding the real instant.
	 *
	 * @param string $date Y-m-d, already validated.
	 * @param string $time H:i, already validated.
	 * @return int
	 */
	private static function wall_clock_as_utc( string $date, string $time ): int {
		return (int) strtotime( "$date $time UTC" );
	}

	/**
	 * The offsets in force a day either side of the wall-clock time, which cover any clock change nearby.
	 *
	 * @param DateTimeZone $zone The site zone.
	 * @param int          $wall The wall-clock time read as UTC.
	 * @return int[]
	 */
	private static function offsets_near( DateTimeZone $zone, int $wall ): array {
		return array_values(
			array_unique(
				array(
					self::offset_at( $zone, $wall - DAY_IN_SECONDS ),
					self::offset_at( $zone, $wall + DAY_IN_SECONDS ),
				)
			)
		);
	}

	/**
	 * The zone's offset from UTC at an instant, in seconds.
	 *
	 * @param DateTimeZone $zone    The zone.
	 * @param int          $instant UTC Unix timestamp.
	 * @return int
	 */
	private static function offset_at( DateTimeZone $zone, int $instant ): int {
		return $zone->getOffset( new DateTimeImmutable( '@' . $instant ) );
	}

	/**
	 * "UTC" for zero, otherwise "UTC+1", "UTC-5" or "UTC+5:30" (minutes only when they are not zero).
	 *
	 * @param int $seconds Offset from UTC in seconds.
	 * @return string
	 */
	private static function offset_label( int $seconds ): string {
		if ( 0 === $seconds ) {
			return 'UTC';
		}
		$abs     = abs( $seconds );
		$minutes = intdiv( $abs % 3600, 60 );
		return sprintf(
			'UTC%s%d%s',
			$seconds < 0 ? '-' : '+',
			intdiv( $abs, 3600 ),
			0 === $minutes ? '' : sprintf( ':%02d', $minutes )
		);
	}
}
