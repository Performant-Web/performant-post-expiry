import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §12 F11, Playwright bulk-edit: Bulk Edit on the Posts list sets a date on ticked items, the report says
// how many, the Waiting tab shows them; Clear removes them. Pages: the front page is skipped and counted.
const WAITING = '/wp-admin/tools.php?page=performant-post-expiry';
const POSTS = '/wp-admin/edit.php';
const PAGES = '/wp-admin/edit.php?post_type=page';

const created: number[] = [];
let previous = { showOnFront: '', pageOnFront: '' };

function newPost( title: string, type = 'post' ): number {
	const id = Number( wpCli( `post create --post_type=${ type } --post_status=publish --post_title='${ title }' --post_content='Bulk text.' --porcelain` ).trim() );
	created.push( id );
	return id;
}

/** A date three days ahead and a time of 09:00, as the Bulk Edit fields take them. */
function futureDate(): { date: string } {
	return { date: new Date( Date.now() + 3 * 86400000 ).toISOString().slice( 0, 10 ) };
}

/** Open a list filtered to this run's titles, so the ticked rows are ours and nothing else is on the screen. */
async function openList( page: Page, path: string, stamp: number ) {
	await page.goto( `${ path }${ path.includes( '?' ) ? '&' : '?' }s=${ stamp }` );
}

/** Tick the rows whose titles are given, then Bulk actions → Edit → Apply. */
async function bulkEditRows( page: Page, titles: string[] ) {
	for ( const title of titles ) {
		await page.getByRole( 'row', { name: new RegExp( title ) } ).getByRole( 'checkbox' ).check();
	}
	await page.locator( '#bulk-action-selector-top' ).selectOption( 'edit' );
	await page.getByRole( 'button', { name: 'Apply' } ).first().click();
	await expect( page.locator( '#bulk-edit' ) ).toBeVisible();
}

test.describe( 'Bulk edit of the expiry', () => {
	test.beforeAll( () => {
		previous = {
			showOnFront: wpCli( 'option get show_on_front' ).trim(),
			pageOnFront: wpCli( 'option get page_on_front' ).trim(),
		};
	} );

	test.afterAll( () => {
		// Put the front page back as it was, then remove what this file made.
		wpCli( `option update show_on_front ${ previous.showOnFront }` );
		wpCli( `option update page_on_front ${ previous.pageOnFront }` );
		for ( const id of created ) {
			wpCli( `post delete ${ id } --force` );
		}
	} );

	test( 'set a date on three posts, see them waiting, clear them', async ( { page } ) => {
		const stamp = Date.now();
		const titles = [ `Bulk ${ stamp } one`, `Bulk ${ stamp } two`, `Bulk ${ stamp } three` ];
		const ids = titles.map( ( title ) => newPost( title ) );
		const when = futureDate();

		await openList( page, POSTS, stamp );
		await bulkEditRows( page, titles );
		const panel = page.locator( '#bulk-edit' );
		await panel.getByLabel( 'Post Expiry' ).selectOption( 'set' );
		await panel.getByLabel( 'Date', { exact: true } ).fill( when.date );
		await panel.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		await panel.getByRole( 'button', { name: 'Update' } ).click();

		await expect( page.getByText( 'Expiry set on 3 items.', { exact: true } ) ).toBeVisible();
		for ( const id of ids ) {
			expect( Number( wpCli( `post meta get ${ id } _perfexpiry_at` ).trim() ) ).toBeGreaterThan( Math.floor( Date.now() / 1000 ) );
		}

		await page.goto( WAITING );
		for ( const title of titles ) {
			await expect( page.getByRole( 'row', { name: new RegExp( title ) } ) ).toBeVisible();
		}

		await openList( page, POSTS, stamp );
		await bulkEditRows( page, titles );
		const clearPanel = page.locator( '#bulk-edit' );
		await clearPanel.getByLabel( 'Post Expiry' ).selectOption( 'clear' );
		await clearPanel.getByRole( 'button', { name: 'Update' } ).click();

		await expect( page.getByText( 'Expiry cleared on 3 items.', { exact: true } ) ).toBeVisible();
		await page.goto( WAITING );
		for ( const title of titles ) {
			await expect( page.getByRole( 'row', { name: new RegExp( title ) } ) ).toHaveCount( 0 );
		}
	} );

	test( 'the front page is skipped and counted, the other page is set', async ( { page } ) => {
		const stamp = Date.now();
		const front = newPost( `Bulk ${ stamp } front`, 'page' );
		const other = newPost( `Bulk ${ stamp } other`, 'page' );
		wpCli( 'option update show_on_front page' );
		wpCli( `option update page_on_front ${ front }` );

		await openList( page, PAGES, stamp );
		await bulkEditRows( page, [ `Bulk ${ stamp } front`, `Bulk ${ stamp } other` ] );
		const panel = page.locator( '#bulk-edit' );
		await panel.getByLabel( 'Post Expiry' ).selectOption( 'set' );
		await panel.getByLabel( 'Date', { exact: true } ).fill( futureDate().date );
		await panel.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		await panel.getByRole( 'button', { name: 'Update' } ).click();

		await expect(
			page.getByText( 'Expiry set on 1 item. Skipped 1: 1 is the front page (set it in the editor).', { exact: true } )
		).toBeVisible();
		expect( wpCli( `post meta get ${ front } _perfexpiry_at` ).trim() ).toBe( '' );
		expect( Number( wpCli( `post meta get ${ other } _perfexpiry_at` ).trim() ) ).toBeGreaterThan( Math.floor( Date.now() / 1000 ) );
		expect( wpCli( `post get ${ front } --field=post_status` ).trim() ).toBe( 'publish' );
	} );
} );
