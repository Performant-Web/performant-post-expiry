<?php
/**
 * Plugin Name:       Performant Post Expiry
 * Description:       Set a date on a post, page or product and it goes back to draft or private on that date. Never deletes, and undo is one click.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-post-expiry
 *
 * @package Performant\PostExpiry
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFEXPIRY_VERSION', '0.1.0' );
define( 'PERFEXPIRY_FILE', __FILE__ );
define( 'PERFEXPIRY_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\PostExpiry\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\PostExpiry\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\PostExpiry\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\PostExpiry\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\PostExpiry\Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Performant\PostExpiry\Plugin::class, 'boot' ) );
add_action( 'before_woocommerce_init', array( Performant\PostExpiry\Plugin::class, 'declare_compat' ) );
