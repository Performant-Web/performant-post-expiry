import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// The block editor's Expiry panel (SPEC §9 component 13, F1). The product flow needs WooCommerce, which the
// dev stack turns on with WOOCOMMERCE=on; without it the product test skips and says so.
const woocommerceActive = (): boolean => wpCli( 'plugin is-active woocommerce && echo yes' ).trim() === 'yes';

/** Open the post's editor, close the welcome guide and open the Settings sidebar on the Expiry panel. */
async function openPanel( page: Page, admin: { editPost: ( id: number ) => Promise< void > }, id: number ) {
	await admin.editPost( id );
	await page.evaluate( () => {
		// @ts-expect-error wp is a browser global.
		window.wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'welcomeGuide', false );
	} );
	const settings = page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: 'Settings', exact: true } );
	if ( ( await settings.getAttribute( 'aria-pressed' ) ) !== 'true' ) {
		await settings.click();
	}
	const panel = page.getByRole( 'button', { name: 'Expiry', exact: true } );
	if ( ( await panel.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await panel.click();
	}
}

/** Site-time date and time fields for a moment `minutes` from now, as the panel's inputs take them. */
async function siteTimeIn( page: Page, minutes: number ) {
	return page.evaluate( ( offset ) => {
		// @ts-expect-error wp is a browser global.
		const stamp: string = window.wp.date.dateI18n( 'Y-m-d\\TH:i', new Date( Date.now() + offset * 60000 ) );
		const [ date, time ] = stamp.split( 'T' );
		return { date, time };
	}, minutes );
}

async function save( page: Page ) {
	await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
	await expect( page.locator( '.components-snackbar', { hasText: /updated\./ } ) ).toBeVisible();
}

test.describe( 'Expiry panel', () => {
	test( 'a product set to expire goes private on the batch, with stock and price untouched', async ( { page, admin } ) => {
		test.skip( ! woocommerceActive(), 'WooCommerce is not active on this stack (WOOCOMMERCE=off): the product flow did not run.' );

		const id = Number( wpCli( "post create --post_type=product --post_status=publish --post_title='Expiry product' --porcelain" ).trim() );
		wpCli( `post meta update ${ id } _regular_price 12.50` );
		wpCli( `post meta update ${ id } _price 12.50` );
		wpCli( `post meta update ${ id } _manage_stock yes` );
		wpCli( `post meta update ${ id } _stock 7` );

		await openPanel( page, admin, id );
		await page.getByLabel( 'Unpublish on a date' ).check();
		const when = await siteTimeIn( page, 2 );
		await page.getByLabel( 'Date', { exact: true } ).fill( when.date );
		await page.getByLabel( /^Time/ ).fill( when.time );

		await expect( page.getByLabel( 'Private' ) ).toBeChecked();
		await expect( page.getByText( "Draft: the product page returns 'not found' and search engines drop it. Private: hidden from the shop, kept for logged-in staff." ) ).toBeVisible();

		await save( page );
		await expect( page.getByText( /^Goes to private on / ) ).toBeVisible();

		// Do not sleep: move the time to a minute ago, then run the batch.
		wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) - 60 }` );
		wpCli( 'cron event run perfexpiry_run' );

		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'private' );
		expect( wpCli( `post meta get ${ id } _stock` ).trim() ).toBe( '7' );
		expect( wpCli( `post meta get ${ id } _price` ).trim() ).toBe( '12.50' );
	} );

	test( 'a past time is refused in the panel and the title change still saves', async ( { page, admin } ) => {
		const id = Number( wpCli( "post create --post_type=post --post_status=publish --post_title='Before' --porcelain" ).trim() );

		await openPanel( page, admin, id );
		await page.getByLabel( 'Unpublish on a date' ).check();
		const past = await siteTimeIn( page, -60 );
		await page.getByLabel( 'Date', { exact: true } ).fill( past.date );
		await page.getByLabel( /^Time/ ).fill( past.time );
		await expect( page.locator( '.components-notice__content', { hasText: 'Choose a time in the future.' } ) ).toBeVisible();

		await page.evaluate( () => {
			// @ts-expect-error wp is a browser global.
			window.wp.data.dispatch( 'core/editor' ).editPost( { title: 'After' } );
		} );
		await save( page );

		expect( wpCli( `post get ${ id } --field=post_title` ).trim() ).toBe( 'After' );
		expect( wpCli( `post meta get ${ id } _perfexpiry_at` ).trim() ).toBe( '' );
	} );
} );
