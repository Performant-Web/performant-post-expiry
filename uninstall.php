<?php
/**
 * Uninstall: hands over to Lifecycle\Uninstaller, which holds the registry of what the plugin stored (SPEC §14).
 *
 * @package Performant\PostExpiry
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.0', '>=' ) ) {
	require_once __DIR__ . '/src/Autoloader.php';
	\Performant\PostExpiry\Autoloader::register( __DIR__ . '/src' );
	\Performant\PostExpiry\Lifecycle\Uninstaller::run();
}
