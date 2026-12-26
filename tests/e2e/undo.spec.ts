import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// The History tab's main flow (SPEC §12 undo, F6): expire, Undo and confirm; then a changed status refuses.
const HISTORY = '/wp-admin/tools.php?page=performant-post-expiry&tab=history';

function expiredPost( title: string ): number {
	const id = Number( wpCli( `post create --post_status=publish --post_title='${ title }' --porcelain` ).trim() );
	wpCli( `post meta update ${ id } _perfexpiry_action draft` );
	wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) - 60 }` );
	wpCli( 'cron event run perfexpiry_run' );
	expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'draft' );
	return id;
}

test.describe( 'Undo', () => {
	test( 'puts a post back, and refuses when the status changed', async ( { page } ) => {
		const stamp = Date.now();
		const first = expiredPost( `Undo first ${ stamp }` );
		const second = expiredPost( `Undo second ${ stamp }` );

		page.on( 'dialog', ( dialog ) => dialog.accept() );
		await page.goto( HISTORY );

		const row = page.getByRole( 'row', { name: new RegExp( `Undo first ${ stamp }` ) } );
		await row.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( row ).toContainText( 'Undone' );
		await expect( row.getByRole( 'button', { name: 'Undo' } ) ).toHaveCount( 0 );
		expect( wpCli( `post get ${ first } --field=post_status` ).trim() ).toBe( 'publish' );

		wpCli( `post update ${ second } --post_status=pending` );
		const other = page.getByRole( 'row', { name: new RegExp( `Undo second ${ stamp }` ) } );
		await other.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( other ).toContainText( 'The status changed since (now Pending).' );
		expect( wpCli( `post get ${ second } --field=post_status` ).trim() ).toBe( 'pending' );
	} );
} );
