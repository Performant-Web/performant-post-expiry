<?php
/**
 * The per-request due check (SPEC §9 component 7, F4, §6 Must never 6).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Run;

use Performant\PostExpiry\Schedule\NextDue;
use Throwable;

/**
 * Covers late cron: the first request after the due time runs the batch after the response.
 * When nothing is due this is one autoloaded option read and no query.
 */
final class RequestCheck {

	/**
	 * Hooks the check on init, after post types and WooCommerce.
	 */
	public static function init(): void {
		add_action( 'init', array( self::class, 'check' ), 99 );
	}

	/**
	 * Hooks the batch to run after the response when something is due.
	 */
	public static function check(): void {
		$due = (int) get_option( NextDue::OPTION, 0 );
		if ( 0 === $due || $due > time() ) {
			return;
		}
		// The cron callback runs the batch on a cron request.
		if ( wp_doing_cron() ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			add_action( 'shutdown', array( self::class, 'finish_then_run' ), 0 );
		} else {
			add_action( 'shutdown', array( self::class, 'run' ), 999 );
		}
	}

	/**
	 * Sends the response to the visitor, then runs the batch.
	 */
	public static function finish_then_run(): void {
		fastcgi_finish_request();
		self::run();
	}

	/**
	 * Runs the batch; an error is logged, never shown.
	 */
	public static function run(): void {
		ignore_user_abort( true );
		try {
			BatchRunner::run( 'request' );
		} catch ( Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The only place to report an error after the response.
			error_log( 'Performant Post Expiry: ' . $e->getMessage() );
		}
	}
}
