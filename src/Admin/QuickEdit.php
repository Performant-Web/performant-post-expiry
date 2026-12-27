<?php
/**
 * The expiry field in the post list's Quick Edit (SPEC §9 component 19, F10).
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Admin;

use Performant\PostExpiry\Expiry\MetaFields;
use Performant\PostExpiry\Expiry\PostTypes;
use Performant\PostExpiry\Expiry\SpecialPages;
use Performant\PostExpiry\Expiry\Validator;
use Performant\PostExpiry\Time\SiteTime;

/**
 * The row's values ride in core's hidden `inline_<id>` block; one template holds the fieldset and the script places
 * it in the Quick Edit row. A refusal stores nothing, lets the rest of the save through, and comes back in the row.
 */
final class QuickEdit {

	private const NONCE  = 'perfexpiry_quick';
	private const HANDLE = 'perfexpiry-list-edit';

	/**
	 * The refusal message of the save in progress, printed in the returned row.
	 *
	 * @var string
	 */
	private static string $refusal = '';

	/**
	 * Hook the field, the row values, the script and the save, in admin only.
	 */
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		// Before the footer scripts: list-edit.js looks for the template as it runs, so it must already be printed.
		add_action( 'admin_print_footer_scripts-edit.php', array( self::class, 'template' ) );
		add_action( 'add_inline_data', array( self::class, 'inline_data' ) );
		add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
	}

	/**
	 * Store an expiry, as the classic box does. BulkEdit reuses it.
	 *
	 * @param int    $post_id Post id.
	 * @param int    $at      UTC time.
	 * @param string $action  draft, private, or empty for the type's default.
	 */
	public static function store( int $post_id, int $at, string $action ): void {
		if ( $post_id < 1 ) {
			return;
		}
		$post = get_post( $post_id );
		if ( '' === $action && $post ) {
			$action = Validator::default_action( $post->post_type );
		}
		self::delete_rows( $post_id );
		// Three rows in one statement: the meta API costs a lookup and a write per key, over the Bulk Edit budget (SPEC §10).
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one statement is the point; the budget needs it.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES ( %d, %s, %s ), ( %d, %s, %s ), ( %d, %s, %s )",
				$post_id,
				MetaFields::AT,
				(string) $at,
				$post_id,
				MetaFields::ACTION,
				$action,
				$post_id,
				MetaFields::SET_BY,
				(string) get_current_user_id()
			)
		);
		self::fire_meta_hooks( $post_id, (string) $at );
	}

	/**
	 * Remove the expiry. BulkEdit reuses it.
	 *
	 * @param int $post_id Post id.
	 */
	public static function clear( int $post_id ): void {
		if ( $post_id < 1 ) {
			return;
		}
		self::delete_rows( $post_id );
		self::fire_meta_hooks( $post_id, '' );
	}

	/**
	 * Remove the expiry keys of one post in one statement.
	 *
	 * @param int $post_id Post id.
	 */
	private static function delete_rows( int $post_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one statement is the point; the budget needs it.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ( %s, %s, %s, %s )",
				$post_id,
				MetaFields::AT,
				MetaFields::ACTION,
				MetaFields::CONFIRMED,
				MetaFields::SET_BY
			)
		);
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * Fire the meta hooks the meta API would have fired, so NextDue recomputes and Expirer clears a refusal. The meta id
	 * is not used by those listeners, so 0 stands in for it.
	 *
	 * @param int    $post_id Post id.
	 * @param string $at      The stored time, or empty when the expiry was removed.
	 */
	private static function fire_meta_hooks( int $post_id, string $at ): void {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's meta hooks, fired so their listeners run.
		if ( '' !== $at ) {
			do_action( 'updated_post_meta', 0, $post_id, MetaFields::AT, $at );
		} else {
			do_action( 'deleted_post_meta', array(), $post_id, MetaFields::AT, '' );
		}
		// phpcs:enable
	}

	/**
	 * Load the script on the list of an offered type, nowhere else.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( 'edit.php' !== $hook || ! $screen || ! PostTypes::is_offered( (string) $screen->post_type ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/list-edit.js', PERFEXPIRY_FILE ), array( 'inline-edit-post', 'wp-a11y' ), PERFEXPIRY_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-post-expiry' );
	}

	/**
	 * Print the fieldset once; the script copies it into the Quick Edit row.
	 */
	public static function template(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! PostTypes::is_offered( (string) $screen->post_type ) ) {
			return;
		}
		echo '<template id="perfexpiry-quick-template"><fieldset class="inline-edit-col-right perfexpiry-quick"><div class="inline-edit-col">';
		wp_nonce_field( self::NONCE, 'perfexpiry_quick_nonce', false );
		echo '<label class="alignleft"><input type="checkbox" name="perfexpiry_on" value="1"> <span class="checkbox-title">' . esc_html__( 'Unpublish on a date', 'performant-post-expiry' ) . '</span></label><br class="clear">';
		echo '<label><span class="title">' . esc_html__( 'Date', 'performant-post-expiry' ) . '</span><input type="date" name="perfexpiry_date"></label>';
		echo '<label><span class="title">' . esc_html( sprintf( /* translators: %s: UTC offset of the site, such as UTC+1. */ __( 'Time (%s)', 'performant-post-expiry' ), self::offset() ) ) . '</span><input type="time" name="perfexpiry_time"></label>';
		echo '<label><input type="radio" name="perfexpiry_action" value="draft"> ' . esc_html__( 'Draft', 'performant-post-expiry' ) . '</label> ';
		echo '<label><input type="radio" name="perfexpiry_action" value="private"> ' . esc_html__( 'Private', 'performant-post-expiry' ) . '</label>';
		echo '<p class="perfexpiry-special" hidden>' . esc_html__( 'This page needs a confirmation. Set its date in the editor.', 'performant-post-expiry' ) . '</p>';
		echo '</div></fieldset></template>';
	}

	/**
	 * Print the row's values in the hidden block, for a published item the user can edit.
	 *
	 * @param mixed $post The row's post.
	 */
	public static function inline_data( $post ): void {
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! PostTypes::is_offered( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$at    = (int) get_post_meta( $post->ID, MetaFields::AT, true );
		$local = $at > 0 ? SiteTime::to_local( $at ) : array(
			'date' => '',
			'time' => '',
		);
		$kept  = (string) get_post_meta( $post->ID, MetaFields::ACTION, true );
		$kept  = '' === $kept ? Validator::default_action( $post->post_type ) : $kept;
		$role  = SpecialPages::role_of( $post->ID );

		echo '<div class="perfexpiry_on">' . ( $at > 0 ? '1' : '' ) . '</div>';
		echo '<div class="perfexpiry_date">' . esc_html( $local['date'] ) . '</div>';
		echo '<div class="perfexpiry_time">' . esc_html( $local['time'] ) . '</div>';
		echo '<div class="perfexpiry_action">' . esc_html( $kept ) . '</div>';
		echo '<div class="perfexpiry_role">' . esc_html( (string) $role ) . '</div>';
		if ( '' !== self::$refusal ) {
			echo '<div class="perfexpiry_error">' . esc_html( self::$refusal ) . '</div>';
		}
	}

	/**
	 * Save from an `inline-save` request; a refusal stores nothing and the post still saves.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $post    The saved post.
	 */
	public static function save( $post_id, $post ): void {
		// A revision is saved in the same request; it must not wipe the refusal of the post itself.
		if ( wp_is_post_revision( (int) $post_id ) || wp_is_post_autosave( (int) $post_id ) ) {
			return;
		}
		self::$refusal = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified just below.
		$action  = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		$nonce   = isset( $_POST['perfexpiry_quick_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['perfexpiry_quick_nonce'] ) ) : '';
		$post_id = (int) $post_id;
		if ( 'inline-save' !== $action || ! $post instanceof \WP_Post || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		if ( 'publish' !== $post->post_status || ! PostTypes::is_offered( $post->post_type ) || ! current_user_can( 'edit_post', $post_id ) || null !== SpecialPages::role_of( $post_id ) ) {
			return;
		}

		if ( empty( $_POST['perfexpiry_on'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			self::clear( $post_id );
			return;
		}

		$date   = self::posted( 'perfexpiry_date' );
		$time   = self::posted( 'perfexpiry_time' );
		$choice = self::posted( 'perfexpiry_action' );
		$at     = SiteTime::to_utc( $date, $time );
		$result = is_wp_error( $at ) ? $at : Validator::check( $post, $at, $choice, '', time() );
		if ( is_wp_error( $result ) ) {
			self::$refusal = $result->get_error_message();
			return;
		}
		self::store( $post_id, $at, $choice );
	}

	/**
	 * A posted value, unslashed and cleaned.
	 *
	 * @param string $key Field name.
	 */
	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save() verifies the nonce first.
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * The site's UTC offset now, such as UTC+1.
	 */
	private static function offset(): string {
		return preg_match( '/\((UTC[^)]*)\)$/', SiteTime::format( time() ), $m ) ? $m[1] : 'UTC';
	}
}
