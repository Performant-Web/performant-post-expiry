import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §12 F10, Playwright quick-edit: Quick Edit shows a stored expiry in site time, a save stores a new date and
// the Waiting tab shows it; a draft has no expiry field. Times are set and read through WP-CLI, not this machine's clock.
const WAITING = '/wp-admin/tools.php?page=performant-post-expiry';
const POSTS = '/wp-admin/edit.php';

const created: number[] = [];

function newPost( title: string, status: string ): number {
	const id = Number( wpCli( `post create --post_status=${ status } --post_title='${ title }' --porcelain` ).trim() );
	created.push( id );
	return id;
}

/** Site-time date (Y-m-d) and time (H:i) of a UTC timestamp, as the plugin shows them. */
function localParts( at: number ): { date: string; time: string } {
	const out = wpCli( `eval 'echo wp_date( "Y-m-d H:i", ${ at } );'` ).trim();
	const [ date, time ] = out.split( ' ' );
	return { date, time };
}

/** The Waiting tab's text for a timestamp, such as "3 Jan 2027, 09:00 (UTC+1)". */
function waitingText( at: number ): string {
	return wpCli( `eval 'echo Performant\\PostExpiry\\Time\\SiteTime::format( ${ at } );'` ).trim();
}

test.describe( 'Quick edit of the expiry', () => {
	test.afterAll( () => {
		for ( const id of created ) {
			wpCli( `post delete ${ id } --force` );
		}
	} );

	test( 'shows the stored date, saves a later one, and the Waiting tab shows it', async ( { page } ) => {
		const stamp = Date.now();
		const title = `Quick ${ stamp } edit`;
		const id = newPost( title, 'publish' );
		const first = Number( wpCli( "eval 'echo time();'" ).trim() ) + 3 * 86400;
		wpCli( `post meta update ${ id } _perfexpiry_action draft` );
		wpCli( `post meta update ${ id } _perfexpiry_at ${ first }` );
		const shown = localParts( first );

		await page.goto( `${ POSTS }?s=${ stamp }` );
		const row = page.getByRole( 'row', { name: new RegExp( title ) } );
		await row.hover();
		await row.getByRole( 'button', { name: /Quick edit/i } ).click();

		const edit = page.locator( `#edit-${ id }` );
		await expect( edit.getByLabel( 'Unpublish on a date' ) ).toBeChecked();
		await expect( edit.getByLabel( 'Date', { exact: true } ) ).toHaveValue( shown.date );
		await expect( edit.getByLabel( /^Time/ ) ).toHaveValue( shown.time );

		const later = first + 2 * 86400;
		const next = localParts( later );
		await edit.getByLabel( 'Date', { exact: true } ).fill( next.date );
		await edit.getByLabel( /^Time/ ).fill( next.time );
		await edit.getByRole( 'button', { name: 'Update' } ).click();
		await expect( page.locator( `#edit-${ id }` ) ).toHaveCount( 0 );

		expect( Number( wpCli( `post meta get ${ id } _perfexpiry_at` ).trim() ) ).toBe( Math.floor( later / 60 ) * 60 );

		await page.goto( WAITING );
		await expect( page.getByRole( 'row', { name: new RegExp( title ) } ) ).toContainText( waitingText( Math.floor( later / 60 ) * 60 ) );
	} );

	test( 'a draft has no expiry field', async ( { page } ) => {
		const stamp = Date.now();
		const title = `Quick ${ stamp } draft`;
		const id = newPost( title, 'draft' );

		await page.goto( `${ POSTS }?s=${ stamp }&post_status=draft` );
		const row = page.getByRole( 'row', { name: new RegExp( title ) } );
		await row.hover();
		await row.getByRole( 'button', { name: /Quick edit/i } ).click();

		const edit = page.locator( `#edit-${ id }` );
		await expect( edit.getByRole( 'button', { name: 'Update' } ) ).toBeVisible();
		await expect( edit.getByLabel( 'Unpublish on a date' ) ).toHaveCount( 0 );
	} );
} );
