<?php
/**
 * Tools → Post Expiry: the menu, the tabs, the assets and the cron note (SPEC §9 component 15, F4, F5).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

use Performant\PostExpiry\Rest\Routes;
use Performant\PostExpiry\Rest\WaitingQuery;

/**
 * Renders in PHP so the list reads without JS; admin.js only adds the buttons' behaviour, on this screen only (§10).
 */
final class ExpiryScreen {

	public const SLUG      = 'performant-post-expiry';
	public const HANDLE    = 'perfexpiry-admin';
	public const CRON_DOCS = 'https://developer.wordpress.org/plugins/cron/';

	/**
	 * The hook suffix of the screen, set when the menu is added.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the menu and the assets, in admin only.
	 */
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add the submenu under Tools.
	 */
	public static function add_menu(): void {
		self::$hook = (string) add_management_page(
			__( 'Post Expiry', 'performant-post-expiry' ),
			__( 'Post Expiry', 'performant-post-expiry' ),
			'edit_others_posts',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Load the script on this screen only.
	 *
	 * @param string $hook_suffix The admin page being loaded.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/admin.js', PERFEXPIRY_FILE ),
			array( 'wp-api-fetch', 'wp-i18n' ),
			PERFEXPIRY_VERSION,
			true
		);
		wp_set_script_translations( self::HANDLE, 'performant-post-expiry' );
		wp_add_inline_script(
			self::HANDLE,
			'window.perfexpiryAdmin = ' . wp_json_encode( array( 'namespace' => Routes::NAMESPACE ) ) . ';',
			'before'
		);
	}

	/**
	 * Whether WordPress's own scheduled tasks are off. The filter is the test seam and a site's escape hatch.
	 */
	public static function cron_disabled(): bool {
		return (bool) apply_filters( 'perfexpiry_cron_disabled', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
	}

	/**
	 * The current tab: waiting or history.
	 */
	private static function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only tab switch.
		return isset( $_GET['tab'] ) && 'history' === $_GET['tab'] ? 'history' : 'waiting';
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-post-expiry' ), '', array( 'response' => 403 ) );
		}
		$tab = self::tab();

		echo '<div class="wrap"><h1>' . esc_html__( 'Post Expiry', 'performant-post-expiry' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Post Expiry sections', 'performant-post-expiry' ) . '">';
		foreach ( array(
			'waiting' => __( 'Waiting', 'performant-post-expiry' ),
			'history' => __( 'History', 'performant-post-expiry' ),
		) as $slug => $label ) {
			$url = add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => $slug,
				),
				admin_url( 'tools.php' )
			);
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( $url ),
				$slug === $tab ? ' nav-tab-active' : '',
				$slug === $tab ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		if ( 'waiting' === $tab ) {
			self::render_waiting();
		} else {
			self::render_history();
		}
		echo '</div>';
	}

	/**
	 * The Waiting tab: notices, the cron note, the list.
	 */
	private static function render_waiting(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pagination only.
		$page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$data = WaitingQuery::page( $page, time() );

		echo '<div id="perfexpiry-notices" aria-live="polite"></div>';
		self::render_cron_note();
		WaitingTable::render( $data, $page );
		SettingsSection::render();
		Diagnostics::render();
	}

	/**
	 * The History tab: notices and the table.
	 */
	private static function render_history(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pagination only.
		$page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;

		echo '<div id="perfexpiry-notices" aria-live="polite"></div>';
		HistoryTable::render( $page );
	}

	/**
	 * The note above the list: F4's sentence when scheduled tasks are off, else the general one.
	 */
	private static function render_cron_note(): void {
		$text = self::cron_disabled()
			? __( "WordPress's scheduled tasks are turned off on this site. Items expire on the next visit after their time, or set up a real cron job", 'performant-post-expiry' )
			: __( "Items expire at their time when WordPress's scheduled tasks run, which needs a visit to the site. On a quiet site that can be late; we also check on every visit. For exact times, set up a real cron job.", 'performant-post-expiry' );
		// The link is a constant: the zip audit reads a literal inside an esc_url call as a remote stylesheet address.
		printf(
			'<p class="perfexpiry-cron-note">%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
			esc_html( $text ),
			esc_url( self::CRON_DOCS ),
			esc_html__( 'Learn more', 'performant-post-expiry' )
		);
	}
}
