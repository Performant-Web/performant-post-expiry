<?php
/**
 * Copy diagnostics: the support block on the Waiting tab and the Site Health → Info section (SPEC §9 component 15, CORE C8).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Log\History;
use Performant\PostExpiry\Rest\Routes;
use Performant\PostExpiry\Run\Lock;
use Performant\PostExpiry\Schedule\NextDue;

/**
 * Reads only, and makes no outside request: the user pastes the text into a support message (SPEC §13).
 * No titles, no user ids, no URL path.
 */
final class Diagnostics {

	private const HISTORY_ROWS = 20;

	/**
	 * Label ⇒ value for every field except the history rows.
	 *
	 * @return array<string, string>
	 */
	public static function fields(): array {
		global $wpdb, $wp_version;

		if ( is_multisite() ) {
			wp_prime_site_option_caches( array( 'active_sitewide_plugins', '_site_transient_theme_roots', '_site_transient_timeout_theme_roots' ) );
		}

		// One query for the options read below, with the ones wp_get_theme() reads, to stay inside the Waiting screen's query budget (SPEC §10).
		wp_prime_option_caches(
			array(
				Routes::KEEP_DATA,
				'perfexpiry_post_types',
				'stylesheet_root',
				'template_root',
				'_site_transient_theme_roots',
				'_site_transient_timeout_theme_roots',
			)
		);
		$now    = time();
		$counts = self::counts( $now );
		$next   = (int) get_option( NextDue::OPTION, 0 );
		$event  = wp_next_scheduled( NextDue::HOOK );
		$lock   = null === $counts['lock'] ? null : max( 0, $now - $counts['lock'] );

		return array(
			'WordPress'          => (string) $wp_version,
			'PHP'                => PHP_VERSION,
			'Database'           => (string) $wpdb->db_version(),
			'Web server'         => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown',
			'Plugin version'     => PERFEXPIRY_VERSION,
			'Multisite'          => self::yes_no( is_multisite() ),
			'Post types offered' => implode( ', ', PostTypes::offered() ),
			'Keep data'          => self::yes_no( (bool) get_option( Routes::KEEP_DATA, 0 ) ),
			'DISABLE_WP_CRON'    => self::yes_no( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			'ALTERNATE_WP_CRON'  => self::yes_no( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ),
			'Next due'           => self::time( $next ),
			'Cron event'         => self::time( (int) $event ),
			'Event agrees'       => self::yes_no( $next === (int) $event ),
			'Waiting'            => (string) $counts['total'],
			'Overdue'            => (string) $counts['overdue'],
			'Oldest overdue'     => self::time( $counts['oldest'] ),
			'Lock held'          => self::yes_no( null !== $lock ),
			'Lock age (seconds)' => null === $lock ? '-' : (string) $lock,
			'Active plugins'     => self::plugins(),
			'Theme'              => wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' ),
			'Home URL'           => self::home(),
		);
	}

	/**
	 * The whole block as plain text, fields then the last history rows.
	 */
	public static function text(): string {
		$lines = array();
		foreach ( self::fields() as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$lines[] = '';
		$lines[] = 'History (last ' . self::HISTORY_ROWS . '): due -> ran, how, result, reason, post id';
		foreach ( History::page( 1, self::HISTORY_ROWS )['rows'] as $row ) {
			$lines[] = self::time( (int) $row['due'] ) . ' -> ' . self::time( (int) $row['ran'] ) . ', ' . $row['how'] . ', ' . $row['result'] . ', ' . $row['reason'] . ', #' . (int) $row['post_id'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Hook the Site Health section.
	 */
	public static function init(): void {
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * Add the section: the fields, no history rows.
	 *
	 * @param array<string, mixed> $info Site Health info.
	 * @return array<string, mixed>
	 */
	public static function debug_information( array $info ): array {
		$fields = array();
		foreach ( self::fields() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['performant-post-expiry'] = array(
			'label'  => __( 'Performant Post Expiry', 'performant-post-expiry' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Print the closed details with the textarea; the Copy button is shown by admin.js.
	 */
	public static function render(): void {
		echo '<details class="perfexpiry-diagnostics"><summary>' . esc_html__( 'Copy diagnostics', 'performant-post-expiry' ) . '</summary>';
		echo '<p><label for="perfexpiry-diagnostics-text">' . esc_html__( 'Paste this into your support message.', 'performant-post-expiry' ) . '</label></p>';
		printf(
			'<p><textarea id="perfexpiry-diagnostics-text" class="large-text code" rows="12" readonly>%s</textarea></p>',
			esc_textarea( self::text() )
		);
		printf(
			'<p><button type="button" class="button" id="perfexpiry-diagnostics-copy" hidden>%s</button> <span id="perfexpiry-diagnostics-status" role="status"></span></p>',
			esc_html__( 'Copy', 'performant-post-expiry' )
		);
		echo '</details>';
	}

	/**
	 * Waiting, overdue, the oldest overdue time and the lock's take time, in one query (the lock is read from the table, as Lock does).
	 *
	 * @param int $now Unix time now.
	 * @return array{total: int, overdue: int, oldest: int, lock: int|null}
	 */
	private static function counts( int $now ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A live count; only table names are interpolated.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, COALESCE( SUM( CAST( m.meta_value AS UNSIGNED ) <= %d ), 0 ) AS overdue, MIN( CASE WHEN CAST( m.meta_value AS UNSIGNED ) <= %d THEN CAST( m.meta_value AS UNSIGNED ) END ) AS oldest, ( SELECT option_value FROM {$wpdb->options} WHERE option_name = %s ) AS lock_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status NOT IN ( 'trash', 'auto-draft' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$now,
				$now,
				Lock::OPTION,
				MetaFields::AT
			),
			ARRAY_A
		);
		return array(
			'total'   => (int) ( $row['total'] ?? 0 ),
			'overdue' => (int) ( $row['overdue'] ?? 0 ),
			'oldest'  => (int) ( $row['oldest'] ?? 0 ),
			'lock'    => isset( $row['lock_value'] ) ? (int) $row['lock_value'] : null,
		);
	}

	/**
	 * Active plugins and their versions, names only.
	 */
	private static function plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$out = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$out[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * The home URL as scheme and host only.
	 */
	private static function home(): string {
		$parts = wp_parse_url( home_url() );
		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
	}

	/**
	 * A UTC ISO 8601 time, or a dash for 0.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function time( int $timestamp ): string {
		return $timestamp > 0 ? gmdate( 'c', $timestamp ) : '-';
	}

	/**
	 * Yes or no.
	 *
	 * @param bool $value The value.
	 */
	private static function yes_no( bool $value ): string {
		return $value ? 'yes' : 'no';
	}
}
