<?php
/**
 * Which post types the expiry is offered on: the stored choice, its default, and the public types that can be ticked.
 *
 * @package Performant\PostExpiry
 */

namespace Performant\PostExpiry\Expiry;

/**
 * Attachments are never offered, and a filter cannot add them or a non-public type: offered() is always
 * intersected with choices(). Reading the choice never writes the option; the install write is install(), run on activation.
 */
final class PostTypes {

	private const OPTION = 'perfexpiry_post_types';

	private const DEFAULT_TYPES = array( 'post', 'page', 'product' );

	/**
	 * The public post types that can be ticked, as slug => label, ordered by slug. Attachments are excluded.
	 *
	 * @return array<string,string>
	 */
	public static function choices(): array {
		$choices = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $slug => $type ) {
			if ( 'attachment' === $slug ) {
				continue;
			}
			$choices[ $slug ] = $type->labels->singular_name;
		}
		ksort( $choices );

		return $choices;
	}

	/**
	 * The slugs the expiry is offered on now: the stored (or default) choice, passed through the
	 * perfexpiry_post_types filter, then limited to choices() so an absent type such as WooCommerce's product drops out.
	 *
	 * @return string[]
	 */
	public static function offered(): array {
		$stored = get_option( self::OPTION, self::DEFAULT_TYPES );
		$slugs  = is_array( $stored ) ? $stored : self::DEFAULT_TYPES;

		/**
		 * Filters the post types the expiry is offered on. The result is still limited to public types, never attachments.
		 *
		 * @param string[] $slugs Post type slugs.
		 */
		$slugs = apply_filters( 'perfexpiry_post_types', $slugs );

		return array_values( array_unique( array_intersect( (array) $slugs, array_keys( self::choices() ) ) ) );
	}

	/**
	 * Whether the expiry is offered on one post type right now.
	 *
	 * @param string $type Post type slug.
	 */
	public static function is_offered( string $type ): bool {
		return in_array( $type, self::offered(), true );
	}

	/**
	 * Stores the ticked types. Unknown, duplicate and attachment slugs are dropped; an empty list is allowed.
	 *
	 * @param string[] $slugs Ticked post type slugs.
	 * @return string[] The slugs stored.
	 */
	public static function save( array $slugs ): array {
		$stored = array_values( array_intersect( array_unique( $slugs ), array_keys( self::choices() ) ) );

		// Autoloaded (a few bytes): the post list's Quick and Bulk Edit read it, and SPEC §10 allows that screen no query.
		update_option( self::OPTION, $stored, true );

		return $stored;
	}

	/**
	 * Store the default choice, autoloaded, unless a choice is already stored. Activation calls this, so reading the
	 * option on the post list finds it in the autoloaded set and costs no query (SPEC §10), not even a miss.
	 */
	public static function install(): void {
		add_option( self::OPTION, self::DEFAULT_TYPES, '', true );
	}
}
