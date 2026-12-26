import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// The Waiting tab's main flow (SPEC §12 waiting-list, F5): overdue mark, run now, cancel, author refused.
const SCREEN = '/wp-admin/tools.php?page=performant-post-expiry';

function newPost( title: string ): number {
	const id = Number( wpCli( `post create --post_status=publish --post_title='${ title }' --porcelain` ).trim() );
	wpCli( `post meta update ${ id } _perfexpiry_action draft` );
	return id;
}

// Any request after an overdue date is set would run the batch and expire the item, so the overdue date is
// the last thing set: the next request is the page under test, which renders before the batch runs.
function setDate( id: number, offsetSeconds: number ) {
	wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) + offsetSeconds }` );
}

test.describe( 'Waiting list', () => {
	test( 'shows both items, runs the overdue one, cancels the future one', async ( { page } ) => {
		const stamp = Date.now();
		const overdue = newPost( `Waiting overdue ${ stamp }` );
		const future = newPost( `Waiting future ${ stamp }` );
		setDate( future, 86400 );
		setDate( overdue, -3600 );

		// The visit itself would expire the overdue item after the response; a held run lock keeps it waiting
		// until the button is pressed.
		wpCli( `option add perfexpiry_lock ${ Math.floor( Date.now() / 1000 ) } --autoload=no` );
		await page.goto( SCREEN );
		const overdueRow = page.getByRole( 'row', { name: new RegExp( `Waiting overdue ${ stamp }` ) } );
		await expect( overdueRow ).toContainText( 'Overdue: runs on the next visit' );
		await expect( page.getByRole( 'row', { name: new RegExp( `Waiting future ${ stamp }` ) } ) ).toBeVisible();

		// Not WP-CLI's own option command: its request would run the batch at shutdown, with the lock gone.
		wpCli( "db query \"DELETE FROM wp_options WHERE option_name='perfexpiry_lock'\"" );
		await page.getByRole( 'button', { name: 'Run overdue now' } ).click();
		await expect( page.getByRole( 'status' ) ).toContainText( 'Expired 1.' );
		expect( wpCli( `post get ${ overdue } --field=post_status` ).trim() ).toBe( 'draft' );

		await page.getByRole( 'row', { name: new RegExp( `Waiting future ${ stamp }` ) } ).getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( page.getByRole( 'row', { name: new RegExp( `Waiting future ${ stamp }` ) } ) ).toHaveCount( 0 );
		expect( wpCli( `post get ${ future } --field=post_status` ).trim() ).toBe( 'publish' );
	} );

	// A failed action's message must not stay on screen while a later attempt is still in flight (#50).
	test( 'a failed Cancel message clears when the next attempt starts', async ( { page } ) => {
		const stamp = Date.now();
		const future = newPost( `Waiting retry ${ stamp }` );
		setDate( future, 86400 );

		let attempts = 0;
		let release!: () => void;
		const gate = new Promise< void >( ( resolve ) => {
			release = resolve;
		} );
		await page.route( /\/items\/\d+\/cancel/, async ( route ) => {
			attempts++;
			if ( attempts === 1 ) {
				await route.fulfill( {
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify( { code: 'boom', message: 'Cancel failed for the test.' } ),
				} );
				return;
			}
			await gate;
			await route.continue();
		} );

		await page.goto( SCREEN );
		const row = page.getByRole( 'row', { name: new RegExp( `Waiting retry ${ stamp }` ) } );
		const notices = page.locator( '#perfexpiry-notices' );

		await row.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( notices ).toContainText( 'Cancel failed for the test.' );

		await row.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( notices ).not.toContainText( 'Cancel failed for the test.' );
		expect( attempts ).toBe( 2 );

		release();
		await expect( row ).toHaveCount( 0 );
		expect( wpCli( `post get ${ future } --field=post_status` ).trim() ).toBe( 'publish' );
	} );

	test( 'an author opening the screen is refused', async ( { browser } ) => {
		wpCli( 'user create waitauthor waitauthor@example.com --role=author --user_pass=password || true' );
		const context = await browser.newContext( { baseURL: 'http://localhost:8888' } );
		const page = await context.newPage();
		await submitLoginForm( page, 'waitauthor', 'password' );
		await page.goto( SCREEN );
		await expect( page.locator( 'body' ) ).toContainText( 'Sorry, you are not allowed' );
		await context.close();
	} );
} );
