import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Org pain suite, no-nags (QUALITY §3): right after activation, the
// core screens (and WooCommerce's settings, when it is active) carry nothing of ours: no element
// with our prefix (our notices carry data-perfexpiry-notice), no notice that mentions the plugin, and
// no admin-bar node of ours. Our notices belong on our own screen only.
const PLUGIN = 'performant-post-expiry/performant-post-expiry';
const SCREENS = [ 'index.php', 'edit.php', 'edit.php?post_type=page', 'plugins.php', 'options-general.php', 'upload.php', 'users.php' ];
const WOOCOMMERCE_SCREEN = 'admin.php?page=wc-settings';
const MENTIONS = /post expiry|performant/i;
// v0.2 (SPEC F10, F11, §10): the post list of an offered type carries the Quick Edit and Bulk Edit fieldsets, their
// script and each row's hidden values. They are inert until Quick Edit or Bulk Edit is opened and print no notice, so
// they are the only elements of ours allowed outside our screen, and only on the post list.
const LIST_EDIT = /^(perfexpiry-list-edit-js|perfexpiry-quick-template|perfexpiry-bulk-template|perfexpiry_bulk_nonce)$/;
const LIST_EDIT_CLASS = /^perfexpiry_(on|date|time|action|role)$|(^|\s)perfexpiry-bulk(-fields)?(\s|$)/;

/** What of ours is on the current screen, one line each. */
async function oursOnScreen( page: Page ): Promise< string[] > {
	const onPostList = new URL( page.url() ).pathname.endsWith( '/edit.php' );
	return page.evaluate( ( { mentions, onPostList: list, listId, listClass } ) => {
		const found: string[] = [];
		const describe = ( el: Element ) => `<${ el.tagName.toLowerCase() } id="${ el.id }" class="${ el.getAttribute( 'class' ) ?? '' }">`;
		for ( const el of Array.from( document.querySelectorAll( '[data-perfexpiry-notice], [id*="perfexpiry"], [class*="perfexpiry"]' ) ) ) {
			const listEdit = new RegExp( listId ).test( el.id ) || new RegExp( listClass ).test( el.getAttribute( 'class' ) ?? '' );
			if ( list && listEdit && ! el.hasAttribute( 'data-perfexpiry-notice' ) ) {
				continue;
			}
			found.push( `element of ours: ${ describe( el ) }` );
		}
		// WordPress's own update notice in our Plugins row isn't ours.
		for ( const el of Array.from( document.querySelectorAll( '.notice, .updated, .error, .update-nag' ) ) ) {
			if ( ! el.closest( '.plugin-update-tr, #the-list' ) && new RegExp( mentions, 'i' ).test( el.textContent ?? '' ) ) {
				found.push( `notice mentioning us: ${ ( el.textContent ?? '' ).trim().slice( 0, 120 ) }` );
			}
		}
		// By node ID: the site's own name in the bar may well mention us.
		for ( const el of Array.from( document.querySelectorAll( '#wpadminbar li' ) ) ) {
			if ( /perfexpiry|performant/i.test( el.id ) ) {
				found.push( `admin-bar node of ours: #${ el.id }` );
			}
		}
		return found;
	}, { mentions: MENTIONS.source, onPostList, listId: LIST_EDIT.source, listClass: LIST_EDIT_CLASS.source } );
}

test.describe( 'Org pain suite: no nags', () => {
	test( 'after activation, no notice or admin-bar node of ours outside our screen', async ( { page, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'inactive' } } );
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );

		const screens = [ ...SCREENS ];
		await page.goto( '/wp-admin/index.php' );
		if ( await page.locator( '#toplevel_page_woocommerce' ).count() ) {
			screens.push( WOOCOMMERCE_SCREEN );
		}

		const found: Record< string, string[] > = {};
		for ( const screen of screens ) {
			await page.goto( `/wp-admin/${ screen }`, { waitUntil: 'load' } );
			const ours = await oursOnScreen( page );
			if ( ours.length ) {
				found[ screen ] = ours;
			}
		}
		expect( found, 'nothing of ours on screens other than our own' ).toEqual( {} );
	} );
} );
