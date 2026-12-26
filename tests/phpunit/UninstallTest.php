<?php
/**
 * Tests for Lifecycle\Uninstaller (SPEC §9 #17, F9, §14).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Tests;

use Performant\PostExpiry\Lifecycle\Uninstaller;
use WP_UnitTestCase;

/**
 * Covers removal with keep off and on, multisite, and the registry guard.
 */
class UninstallTest extends WP_UnitTestCase {

	private function populate(): int {
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		foreach ( Uninstaller::META_KEYS as $key ) {
			add_post_meta( $id, $key, 'x' );
		}
		foreach ( array_merge( Uninstaller::OPTIONS, Uninstaller::ALWAYS_OPTIONS ) as $option ) {
			update_option( $option, 'perfexpiry_keep_data' === $option ? 0 : 'x' );
		}
		wp_schedule_single_event( 4000000000, Uninstaller::EVENT );
		return $id;
	}

	private function leftovers( int $id ): array {
		$left = array();
		foreach ( Uninstaller::META_KEYS as $key ) {
			if ( metadata_exists( 'post', $id, $key ) ) {
				$left[] = $key;
			}
		}
		foreach ( array_merge( Uninstaller::OPTIONS, Uninstaller::ALWAYS_OPTIONS ) as $option ) {
			if ( false !== get_option( $option, false ) ) {
				$left[] = $option;
			}
		}
		if ( false !== wp_next_scheduled( Uninstaller::EVENT ) ) {
			$left[] = Uninstaller::EVENT;
		}
		return $left;
	}

	public function test_keep_off_removes_everything_and_leaves_status(): void {
		$id = $this->populate();
		Uninstaller::run();
		$this->assertSame( array(), $this->leftovers( $id ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_keep_on_keeps_data_but_drops_derived_state(): void {
		$id = $this->populate();
		update_option( 'perfexpiry_keep_data', 1 );
		Uninstaller::run();
		$left = $this->leftovers( $id );
		sort( $left );
		$expected = array_merge( Uninstaller::META_KEYS, Uninstaller::OPTIONS );
		sort( $expected );
		$this->assertSame( $expected, $left );
		$this->assertFalse( get_option( 'perfexpiry_next_due', false ) );
		$this->assertFalse( get_option( 'perfexpiry_lock', false ) );
	}

	public function test_multisite_applies_each_sites_keep_box(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; runs in the multisite PHPUnit pass.' );
		}
		$site1 = get_current_blog_id();
		$id1   = $this->populate();
		$site2 = self::factory()->blog->create();
		switch_to_blog( $site2 );
		$id2 = $this->populate();
		update_option( 'perfexpiry_keep_data', 1 );
		restore_current_blog();

		Uninstaller::run();

		$this->assertSame( array(), $this->leftovers( $id1 ) );
		switch_to_blog( $site2 );
		$this->assertContains( '_perfexpiry_at', $this->leftovers( $id2 ) );
		$this->assertSame( 1, (int) get_option( 'perfexpiry_keep_data' ) );
		$this->assertFalse( get_option( 'perfexpiry_next_due', false ) );
		restore_current_blog();
		$this->assertSame( $site1, get_current_blog_id() );
	}

	/**
	 * Every storage key named by a constant in src/ must be in the registry, so a new key can't be forgotten.
	 */
	public function test_every_key_in_src_is_registered(): void {
		$registry = array_merge( Uninstaller::META_KEYS, Uninstaller::OPTIONS, Uninstaller::ALWAYS_OPTIONS, array( Uninstaller::EVENT ) );
		$found    = array();
		$files    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src' ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() || 'Uninstaller.php' === $file->getFilename() ) {
				continue;
			}
			$code = implode( '', file( $file->getPathname() ) );
			// Constants hold keys; NONCE is a form nonce, not stored data.
			preg_match_all( "/const (?!NONCE\b)[A-Z_]+\s*=\s*'(_?perfexpiry_[a-z_]+)'/", $code, $m );
			$found = array_merge( $found, $m[1] );
		}
		$this->assertNotEmpty( $found );
		$this->assertSame( array(), array_values( array_diff( array_unique( $found ), $registry ) ) );
	}
}
