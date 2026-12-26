<?php
/**
 * Tests for Time\SiteTime: site time to UTC, skipped and repeated hours, the offset label (SPEC §12 time-zones).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Time\SiteTime;
use WP_UnitTestCase;

/**
 * Covers F1 (skipped and repeated hours, UTC-offset zones) and F8 (zone change).
 */
class TimeZonesTest extends WP_UnitTestCase {

	private function use_zone( string $timezone_string, float $gmt_offset = 0 ): void {
		update_option( 'timezone_string', $timezone_string );
		update_option( 'gmt_offset', $gmt_offset );
	}

	public function test_a_site_time_converts_to_utc_and_formats_with_its_offset() {
		$this->use_zone( 'Europe/Berlin' );

		$utc = SiteTime::to_utc( '2027-01-03', '09:00' );

		$this->assertSame( gmmktime( 8, 0, 0, 1, 3, 2027 ), $utc );
		$this->assertSame( '3 Jan 2027, 09:00 (UTC+1)', SiteTime::format( $utc ) );
	}

	public function test_a_skipped_hour_is_refused_with_the_nearest_valid_time() {
		$this->use_zone( 'Europe/Berlin' );

		$result = SiteTime::to_utc( '2027-03-28', '02:30' );

		$this->assertWPError( $result );
		$this->assertSame( 'perfexpiry_time_skipped', $result->get_error_code() );
		$this->assertStringContainsString( '03:30', $result->get_error_message() );
	}

	public function test_a_repeated_hour_uses_the_first_occurrence_and_shows_the_offset() {
		$this->use_zone( 'Europe/Berlin' );

		$utc = SiteTime::to_utc( '2027-10-31', '02:30' );

		$this->assertSame( gmmktime( 0, 30, 0, 10, 31, 2027 ), $utc );
		$this->assertSame( '31 Oct 2027, 02:30 (UTC+2)', SiteTime::format( $utc ) );
	}

	public function test_a_half_hour_offset_zone_converts_and_labels_the_minutes() {
		$this->use_zone( '', 5.5 );

		$utc = SiteTime::to_utc( '2027-01-03', '09:00' );

		$this->assertSame( gmmktime( 3, 30, 0, 1, 3, 2027 ), $utc );
		$this->assertStringEndsWith( '(UTC+5:30)', SiteTime::format( $utc ) );
	}

	public function test_a_site_in_utc_has_no_offset_in_its_label() {
		$this->use_zone( 'UTC' );

		$utc = SiteTime::to_utc( '2027-01-03', '09:00' );

		$this->assertSame( gmmktime( 9, 0, 0, 1, 3, 2027 ), $utc );
		$this->assertSame( '3 Jan 2027, 09:00 (UTC)', SiteTime::format( $utc ) );
	}

	public function test_a_stored_timestamp_shows_in_the_new_zone_after_a_zone_change() {
		$this->use_zone( 'Europe/Berlin' );
		$utc = SiteTime::to_utc( '2027-01-03', '09:00' );

		$this->use_zone( 'America/New_York' );

		$this->assertSame( gmmktime( 8, 0, 0, 1, 3, 2027 ), $utc, 'The stored UTC time does not change.' );
		$this->assertSame( '3 Jan 2027, 03:00 (UTC-5)', SiteTime::format( $utc ) );
	}

	public function test_a_timestamp_converts_back_to_the_site_date_and_time_for_the_editor() {
		$this->use_zone( 'Europe/Berlin' );

		$local = SiteTime::to_local( gmmktime( 8, 0, 0, 1, 3, 2027 ) );

		$this->assertSame(
			array(
				'date' => '2027-01-03',
				'time' => '09:00',
			),
			$local
		);
	}

	public function test_a_date_or_time_that_does_not_parse_is_refused() {
		$this->use_zone( 'Europe/Berlin' );

		$inputs = array(
			array( 'not-a-date', '09:00' ),
			array( '2027-01-03', 'noon' ),
			array( '2027-02-30', '09:00' ),
		);
		foreach ( $inputs as $input ) {
			$result = SiteTime::to_utc( $input[0], $input[1] );
			$this->assertWPError( $result );
			$this->assertSame( 'perfexpiry_time_invalid', $result->get_error_code() );
		}
	}
}
