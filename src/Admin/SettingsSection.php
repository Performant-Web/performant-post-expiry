<?php
/**
 * The settings part of Tools → Post Expiry: which post types the expiry is offered on, and the keep-data box (SPEC §9 component 15, F7, F9).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Rest\Routes;

/**
 * Printed below the Waiting list for administrators only. The boxes render disabled and the Save button hidden;
 * admin.js enables them, because saving goes through POST /settings and nothing else on this screen works without JS either.
 */
final class SettingsSection {

	/**
	 * Print the section for a user who can change settings; print nothing for anyone else.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<section id="perfexpiry-settings" class="perfexpiry-settings" aria-labelledby="perfexpiry-settings-title">';
		echo '<h2 id="perfexpiry-settings-title">' . esc_html__( 'Offer the expiry on', 'performant-post-expiry' ) . '</h2>';
		self::render_post_types();
		self::render_notify();
		self::render_keep_data();
		printf(
			'<p><button type="button" class="button button-primary" id="perfexpiry-settings-save" hidden>%s</button></p>',
			esc_html__( 'Save', 'performant-post-expiry' )
		);
		echo '</section>';
	}

	/**
	 * One box per public type, ticked as the expiry is offered on it now, then F7's rule in a sentence.
	 */
	private static function render_post_types(): void {
		$offered = PostTypes::offered();

		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Offer the expiry on', 'performant-post-expiry' ) . '</legend>';
		foreach ( array_keys( PostTypes::choices() ) as $slug ) {
			$object = get_post_type_object( $slug );
			printf(
				'<p><label><input type="checkbox" name="perfexpiry_post_types[]" value="%s"%s disabled> %s</label></p>',
				esc_attr( $slug ),
				checked( in_array( $slug, $offered, true ), true, false ),
				esc_html( $object ? $object->labels->name : $slug )
			);
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Unticking a type hides the field. Dates already set on it still run; cancel them on the list above.', 'performant-post-expiry' ) . '</p>';
	}

	/**
	 * The expiry email box and address (F12). The address stays empty until saved; the admin email is the placeholder.
	 */
	private static function render_notify(): void {
		$admin = (string) get_option( 'admin_email', '' );

		echo '<fieldset><legend>' . esc_html__( 'Email', 'performant-post-expiry' ) . '</legend>';
		printf(
			'<p><label><input type="checkbox" name="perfexpiry_notify" value="1"%s disabled> %s</label></p>',
			checked( 'on' === get_option( Routes::NOTIFY, 'off' ), true, false ),
			esc_html__( 'Email me when an item expires or is refused', 'performant-post-expiry' )
		);
		printf(
			'<p><label for="perfexpiry-notify-address">%s</label> <input type="email" id="perfexpiry-notify-address" name="perfexpiry_notify_address" value="%s" placeholder="%s" class="regular-text" aria-describedby="perfexpiry-notify-address-help" disabled></p>',
			esc_html__( 'Send it to', 'performant-post-expiry' ),
			esc_attr( (string) get_option( Routes::NOTIFY_ADDRESS, '' ) ),
			esc_attr( $admin )
		);
		printf(
			'<p class="description" id="perfexpiry-notify-address-help">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: the site's admin email address. */
					__( "Leave empty to use the site's admin email (%s).", 'performant-post-expiry' ),
					$admin
				)
			)
		);
		echo '</fieldset>';
	}

	/**
	 * The keep-data box, unticked unless the site has chosen to keep its data.
	 */
	private static function render_keep_data(): void {
		printf(
			'<p><label><input type="checkbox" name="perfexpiry_keep_data" value="1"%s disabled> %s</label></p>',
			checked( (bool) get_option( Routes::KEEP_DATA, 0 ), true, false ),
			esc_html__( 'Keep expiry dates and history when the plugin is deleted', 'performant-post-expiry' )
		);
	}
}
