<?php
/**
 * Which pages hold the site up (front, posts, and WooCommerce's shop, cart, checkout, my-account) and the wording for each.
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Expiry;

/**
 * Read-only lookups. The options read here are autoloaded, so checking a page costs no query on a front-end request.
 */
final class SpecialPages {

	/**
	 * Says which special role a post id holds, or null for an ordinary page. The first match wins.
	 *
	 * @param int $post_id Post id.
	 * @return string|null One of front, posts, shop, cart, checkout, myaccount; null when the page holds none of them.
	 */
	public static function role_of( int $post_id ): ?string {
		// get_option() defaults page_on_front to 0; an id of 0 must never match that default.
		if ( $post_id < 1 ) {
			return null;
		}

		if ( 'page' === get_option( 'show_on_front' ) ) {
			if ( (int) get_option( 'page_on_front' ) === $post_id ) {
				return 'front';
			}
			if ( (int) get_option( 'page_for_posts' ) === $post_id ) {
				return 'posts';
			}
		}

		return self::woocommerce_role( $post_id );
	}

	/**
	 * The editor panel text for a role, shown to people editing the page; never shown to visitors.
	 *
	 * @param string $role A role from role_of().
	 * @throws \InvalidArgumentException When the role is unknown.
	 */
	public static function notice( string $role ): string {
		return match ( $role ) {
			'front'     => __( 'This is your front page. Visitors to your home page will see your latest posts or an error after this date.', 'performant-post-expiry' ),
			'posts'     => __( 'This is your posts page. Visitors will not find your list of posts after this date.', 'performant-post-expiry' ),
			'shop'      => __( 'This is your shop page. Visitors will not find your list of products after this date.', 'performant-post-expiry' ),
			'cart'      => __( 'This is your cart page. Customers cannot see their cart after this date.', 'performant-post-expiry' ),
			'checkout'  => __( 'This is your checkout page. Customers cannot place orders after this date.', 'performant-post-expiry' ),
			'myaccount' => __( 'This is your account page. Customers cannot sign in or see their orders after this date.', 'performant-post-expiry' ),
			default     => throw new \InvalidArgumentException( 'Unknown special page role.' ),
		};
	}

	/**
	 * The label of the required tick box that confirms the expiry of a special page.
	 *
	 * @param string $role A role from role_of().
	 * @throws \InvalidArgumentException When the role is unknown.
	 */
	public static function confirm_label( string $role ): string {
		return match ( $role ) {
			'front'     => __( 'Yes, take my front page off on this date', 'performant-post-expiry' ),
			'posts'     => __( 'Yes, take my posts page off on this date', 'performant-post-expiry' ),
			'shop'      => __( 'Yes, take my shop page off on this date', 'performant-post-expiry' ),
			'cart'      => __( 'Yes, take my cart page off on this date', 'performant-post-expiry' ),
			'checkout'  => __( 'Yes, take my checkout page off on this date', 'performant-post-expiry' ),
			'myaccount' => __( 'Yes, take my account page off on this date', 'performant-post-expiry' ),
			default     => throw new \InvalidArgumentException( 'Unknown special page role.' ),
		};
	}

	/**
	 * The message stored in history when a due expiry is refused because the page became special without a confirmation.
	 *
	 * @param string $role A role from role_of().
	 * @throws \InvalidArgumentException When the role is unknown.
	 */
	public static function refusal( string $role ): string {
		return match ( $role ) {
			'front'     => __( 'This is now your front page; confirm in the editor', 'performant-post-expiry' ),
			'posts'     => __( 'This is now your posts page; confirm in the editor', 'performant-post-expiry' ),
			'shop'      => __( 'This is now your shop page; confirm in the editor', 'performant-post-expiry' ),
			'cart'      => __( 'This is now your cart page; confirm in the editor', 'performant-post-expiry' ),
			'checkout'  => __( 'This is now your checkout page; confirm in the editor', 'performant-post-expiry' ),
			'myaccount' => __( 'This is now your account page; confirm in the editor', 'performant-post-expiry' ),
			default     => throw new \InvalidArgumentException( 'Unknown special page role.' ),
		};
	}

	/**
	 * The WooCommerce role of a post id. Only checked when WooCommerce is active; without it the stored confirmation
	 * is the only guard, as SPEC §12 allows.
	 *
	 * @param int $post_id Post id.
	 */
	private static function woocommerce_role( int $post_id ): ?string {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return null;
		}

		foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $role ) {
			if ( (int) wc_get_page_id( $role ) === $post_id ) {
				return $role;
			}
		}

		return null;
	}
}
