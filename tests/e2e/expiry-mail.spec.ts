import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { caughtMails, mailCatcher, wpCli } from './utils/debug-log';

// The expiry email's main flow (SPEC §12 expiry-mail, F12): tick the box, save, let an item expire, catch the one mail.
const SCREEN = '/wp-admin/tools.php?page=performant-post-expiry';
const HISTORY = '/wp-admin/tools.php?page=performant-post-expiry&tab=history';
const ADDRESS = 'owner@example.com';

test.describe( 'Expiry email', () => {
	test.afterAll( () => {
		// Untick and forget the settings, so the default is left behind; the catcher goes first so nothing is sent.
		mailCatcher( 'off' );
		wpCli( 'option delete perfexpiry_notify' );
		wpCli( 'option delete perfexpiry_notify_address' );
	} );

	test( 'a bad address shows its error at the Send it to field and saves nothing', async ( { page } ) => {
		await page.goto( SCREEN );
		const before = wpCli( 'option get perfexpiry_notify_address' ).trim();
		const address = page.getByLabel( 'Send it to' );
		const error = page.locator( '#perfexpiry-notify-address-error' );

		await address.fill( 'not-an-address' );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();

		// The message sits beside the field it is about, and the field is marked and focused.
		await expect( error ).toHaveText( 'Enter a valid email address.' );
		await expect( error ).toBeVisible();
		await expect( address ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( address ).toHaveAttribute( 'aria-describedby', /perfexpiry-notify-address-error/ );
		await expect( address ).toHaveAttribute( 'aria-describedby', /perfexpiry-notify-address-help/ );
		await expect( address ).toBeFocused();
		await expect( page.locator( '#perfexpiry-notices' ) ).toBeEmpty();
		expect( wpCli( 'option get perfexpiry_notify_address' ).trim() ).toBe( before );

		// The next Save with a valid address clears the error before it sends.
		await address.fill( ADDRESS );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '#perfexpiry-notices' ) ).toContainText( 'Saved.' );
		await expect( error ).toHaveCount( 0 );
		await expect( address ).not.toHaveAttribute( 'aria-invalid', 'true' );
		await expect( address ).not.toHaveAttribute( 'aria-describedby', /error/ );
	} );

	test( 'mails one message when an item expires, and the item leaves the Waiting list', async ( { page } ) => {
		const stamp = Date.now();
		const title = `Mail expired ${ stamp }`;
		mailCatcher( 'on' );

		// Tick the box, type the address and save. The saved state must survive a reload.
		await page.goto( SCREEN );
		await page.getByRole( 'checkbox', { name: 'Email me when an item expires or is refused' } ).check();
		await page.getByLabel( 'Send it to' ).fill( ADDRESS );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '#perfexpiry-notices' ) ).toContainText( 'Saved.' );

		await page.reload();
		await expect( page.getByRole( 'checkbox', { name: 'Email me when an item expires or is refused' } ) ).toBeChecked();
		await expect( page.getByLabel( 'Send it to' ) ).toHaveValue( ADDRESS );

		// The item is overdue only now, so no visit runs the batch before the cron run below.
		const id = Number( wpCli( `post create --post_status=publish --post_title='${ title }' --porcelain` ).trim() );
		wpCli( `post meta update ${ id } _perfexpiry_action draft` );
		wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) - 60 }` );
		wpCli( 'cron event run perfexpiry_run' );
		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'draft' );

		// One batch, one mail, to the stored address, naming the item and its change.
		const mails = caughtMails();
		expect( mails ).toHaveLength( 1 );
		expect( mails[ 0 ].to ).toBe( ADDRESS );
		expect( mails[ 0 ].message ).toContain( title );
		expect( mails[ 0 ].message ).toContain( 'Published → Draft' );
		expect( mails[ 0 ].message ).toContain( 'tab=history' );

		// The Waiting list no longer shows the item, and the History tab has it as Expired.
		await page.goto( SCREEN );
		await expect( page.getByRole( 'row', { name: new RegExp( title ) } ) ).toHaveCount( 0 );
		await page.goto( HISTORY );
		await expect( page.getByRole( 'row', { name: new RegExp( title ) } ) ).toContainText( 'Expired' );

		// Last, untick the box and save through the screen, so the default is left behind.
		await page.goto( SCREEN );
		await page.getByRole( 'checkbox', { name: 'Email me when an item expires or is refused' } ).uncheck();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '#perfexpiry-notices' ) ).toContainText( 'Saved.' );
		await page.reload();
		await expect( page.getByRole( 'checkbox', { name: 'Email me when an item expires or is refused' } ) ).not.toBeChecked();
		expect( wpCli( 'option get perfexpiry_notify' ).trim() ).toBe( 'off' );
	} );
} );
