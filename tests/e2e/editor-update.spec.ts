import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §15 item 7: a published post is open in the block editor, expires, then Update is pressed.
test.describe( 'Update after expiry', () => {
	test( 'the block editor does not send the old status back', async ( { page, admin } ) => {
		const id = Number( wpCli( `post create --post_status=publish --post_title='Open ${ Date.now() }' --porcelain` ).trim() );
		wpCli( `post meta update ${ id } _perfexpiry_action draft` );

		await admin.editPost( id );
		await page.evaluate( () => {
			// @ts-expect-error wp is a browser global.
			window.wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'welcomeGuide', false );
		} );

		// Expire it from outside while the editor stays open. The editor's own edit lock would make the
		// run wait, so it is cleared the way it lapses when a tab is left alone.
		wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) - 60 }` );
		wpCli( `post meta delete ${ id } _edit_lock` );
		wpCli( 'cron event run perfexpiry_run' );
		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'draft' );

		await page.evaluate( () => {
			// @ts-expect-error wp is a browser global.
			window.wp.data.dispatch( 'core/editor' ).editPost( { title: 'Edited after expiry' } );
		} );
		await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
		await expect.poll( () => wpCli( `post get ${ id } --field=post_title` ).trim() ).toBe( 'Edited after expiry' );

		// Measured: the editor sends only what changed, so the status stays where the expiry put it.
		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'draft' );
	} );
} );
