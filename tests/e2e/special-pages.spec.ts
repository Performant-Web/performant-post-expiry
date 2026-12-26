import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §12 P6, F2: a front page cannot be given an expiry in the block editor until the confirmation box is ticked.
const FRONT_TEXT = 'This is your front page. Visitors to your home page will see your latest posts or an error after this date.';
const TICK = 'Yes, take my front page off on this date';
const REFUSAL = `${ FRONT_TEXT } Tick "${ TICK }" to set this date.`;

let previous = { showOnFront: '', pageOnFront: '' };
const created: number[] = [];

/** A published page made the static front page, as WP-CLI sets it. */
function makeFrontPage(): number {
	// Content keeps the block editor from opening its "Choose a pattern" dialog over the top bar.
	const id = Number( wpCli( `post create --post_type=page --post_status=publish --post_title='Front ${ Date.now() }' --post_content='Front page text.' --porcelain` ).trim() );
	created.push( id );
	wpCli( 'option update show_on_front page' );
	wpCli( `option update page_on_front ${ id }` );
	return id;
}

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

/** Turn on the expiry and enter a time a day ahead, the way a person would. */
async function enterFutureExpiry( page: Page ) {
	await page.getByLabel( 'Unpublish on a date' ).check();
	const when = await siteTimeIn( page, 24 * 60 );
	await page.getByLabel( 'Date', { exact: true } ).fill( when.date );
	await page.getByLabel( /^Time/ ).fill( when.time );
}

async function save( page: Page ) {
	await page.evaluate( () => {
		// @ts-expect-error wp is a browser global.
		window.wp.data.dispatch( 'core/editor' ).editPost( { title: 'Front page edited' } );
	} );
	await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
	await expect( page.locator( '.components-snackbar', { hasText: /updated\./ } ) ).toBeVisible();
}

test.describe( 'Front page expiry confirmation', () => {
	test.beforeAll( () => {
		previous = {
			showOnFront: wpCli( 'option get show_on_front' ).trim(),
			pageOnFront: wpCli( 'option get page_on_front' ).trim(),
		};
	} );

	test.afterAll( () => {
		// Put the site's front page back so later specs start clean, then remove the pages this file made.
		wpCli( `option update show_on_front ${ previous.showOnFront }` );
		wpCli( `option update page_on_front ${ previous.pageOnFront }` );
		for ( const id of created ) {
			wpCli( `post delete ${ id } --force` );
		}
	} );

	test( 'without the tick the expiry is refused, and the page still saves', async ( { page, admin } ) => {
		const id = makeFrontPage();

		await openPanel( page, admin, id );
		await enterFutureExpiry( page );

		await expect( page.locator( '.components-notice__content', { hasText: REFUSAL } ) ).toBeVisible();
		await expect( page.getByLabel( TICK ) ).not.toBeChecked();

		await save( page );

		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'publish' );
		expect( wpCli( `post meta get ${ id } _perfexpiry_at` ).trim() ).toBe( '' );
		expect( wpCli( `post meta get ${ id } _perfexpiry_confirmed` ).trim() ).toBe( '' );
	} );

	test( 'with the tick the expiry is saved and the front page is recorded as confirmed', async ( { page, admin } ) => {
		const id = makeFrontPage();

		await openPanel( page, admin, id );
		await enterFutureExpiry( page );
		await expect( page.locator( '.components-notice__content', { hasText: REFUSAL } ) ).toBeVisible();

		await page.getByLabel( TICK ).check();
		await expect( page.locator( '.components-notice__content', { hasText: REFUSAL } ) ).toHaveCount( 0 );
		await expect( page.getByText( /^Goes to \w+ on / ) ).toBeVisible();

		await save( page );

		expect( wpCli( `post meta get ${ id } _perfexpiry_confirmed` ).trim() ).toBe( 'front' );
		expect( Number( wpCli( `post meta get ${ id } _perfexpiry_at` ).trim() ) ).toBeGreaterThan( Math.floor( Date.now() / 1000 ) );
	} );
} );
