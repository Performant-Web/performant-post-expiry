<?php
/**
 * Tests for the WooCommerce compatibility declarations: HPOS and cart/checkout blocks (SPEC §11, CORE C1).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Plugin;
use WP_UnitTestCase;

/**
 * Covers the before_woocommerce_init hook and what the declaration records.
 */
class HposTest extends WP_UnitTestCase {

	public function test_the_declaration_is_hooked_on_before_woocommerce_init() {
		$this->assertIsInt(
			has_action( 'before_woocommerce_init', array( Plugin::class, 'declare_compat' ) ),
			'before_woocommerce_init should call Plugin::declare_compat().'
		);
	}

	public function test_without_woocommerce_the_callback_raises_no_error() {
		if ( class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			$this->markTestSkipped( 'WooCommerce is loaded; this checks the case where it is absent.' );
		}

		Plugin::declare_compat();

		$this->assertTrue( true );
	}

	public function test_with_woocommerce_the_plugin_is_declared_compatible_with_hpos_and_blocks() {
		if ( ! class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded on this stack (bin/dev up with WOOCOMMERCE=on).' );
		}

		Plugin::declare_compat();

		$plugin = plugin_basename( PERFEXPIRY_FILE );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$compatible = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins( $feature );
			$this->assertContains( $plugin, $compatible['compatible'], "Not declared compatible with {$feature}." );
		}
	}
}
