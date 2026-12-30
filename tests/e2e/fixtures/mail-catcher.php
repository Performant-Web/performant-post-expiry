<?php
/**
 * Test-only mail catcher (tests/e2e/expiry-mail.spec.ts, F12). tests/ never ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it afterwards.
 * On `pre_wp_mail` it appends the message's `to`, `subject` and `message` as one JSON line to
 * wp-content/perfexpiry-mail.jsonl and returns true, so wp_mail() reports success and nothing is
 * sent: no mail leaves the container.
 *
 * @package Performant\PostExpiry
 */

add_filter(
	'pre_wp_mail',
	static function ( $preempt, $atts ) {
		$line = array(
			'to'      => is_array( $atts['to'] ?? null ) ? implode( ', ', $atts['to'] ) : (string) ( $atts['to'] ?? '' ),
			'subject' => (string) ( $atts['subject'] ?? '' ),
			'message' => (string) ( $atts['message'] ?? '' ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perfexpiry-mail.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		return true;
	},
	PHP_INT_MAX,
	2
);
