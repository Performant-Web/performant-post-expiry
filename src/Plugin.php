<?php
/**
 * Plugin entry point.
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Expiry\MetaFields::init();
		Schedule\NextDue::init();
		Run\Expirer::init();
		Run\BatchRunner::init();
		Run\RequestCheck::init();
		Editor\ClassicMetaBox::init();
		Admin\QuickEdit::init();
		Admin\BulkEdit::init();
		Editor\BlockPanel::init();
		Rest\Routes::init();
		Admin\ExpiryScreen::init();
		Admin\Diagnostics::init();
		Privacy\Handlers::init();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfexpiry_loaded' );
	}

	/**
	 * Declare HPOS and cart/checkout-block compatibility to WooCommerce (SPEC §11, CORE C1).
	 *
	 * Hooked on before_woocommerce_init, which only fires when WooCommerce is active, so the class_exists
	 * check is for a WooCommerce too old to have FeaturesUtil. The plugin changes product status only, so both
	 * declarations are true.
	 */
	public static function declare_compat(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			FeaturesUtil::declare_compatibility( $feature, PERFEXPIRY_FILE, true );
		}
	}

	/**
	 * Activation: on a network activation, every site (SPEC §11 Multisite, §14).
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( bool $network_wide = false ): void {
		self::for_each_site( $network_wide, array( Schedule\NextDue::class, 'activate_site' ) );
	}

	/**
	 * Deactivation: the cron event goes, nothing else (F9).
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		self::for_each_site( $network_wide, array( Schedule\NextDue::class, 'deactivate_site' ) );
	}

	/**
	 * Run a callback on this site, or on each site of the network, 100 at a time.
	 *
	 * @param bool     $network_wide Whether to walk the network.
	 * @param callable $callback     Run with each site switched to.
	 */
	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$callback();
			return;
		}
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				$callback();
				restore_current_blog();
			}
			$offset += 100;
			$more    = 100 === count( $ids );
		} while ( $more );
	}
}
