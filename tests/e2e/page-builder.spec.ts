import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §11, §15 item 5: a page built with Elementor expires like any other, and its Elementor data is untouched.
const HOST = 'downloads.wordpress.org';
const DATA = JSON.stringify( [ { id: 'a1b2c3d', elType: 'container', settings: [], elements: [ { id: 'e4f5a6b', elType: 'widget', widgetType: 'heading', settings: { title: 'Built with Elementor' }, elements: [] } ] } ] );

// On CI a skip reads as a pass, so a missing Elementor fails the run there; locally it still skips.
const onCi = [ 'dev-check', 'dev-nightly' ].includes( process.env.GITHUB_WORKFLOW ?? '' );
const notInstalled = `Elementor could not be installed (it needs ${ HOST }).`;

let installedHere = false;
let available = false;

test.describe( 'Page builder (Elementor)', () => {
	test.beforeAll( () => {
		// wpCli ends in "|| true", so success is read back from the plugin list.
		const already = wpCli( 'plugin is-installed elementor && echo yes' ).includes( 'yes' );
		if ( ! already ) {
			wpCli( 'plugin install elementor --activate' );
			installedHere = true;
		} else {
			wpCli( 'plugin activate elementor' );
		}
		available = wpCli( 'plugin is-active elementor && echo yes' ).includes( 'yes' );
	} );

	test.afterAll( () => {
		if ( installedHere ) {
			wpCli( 'plugin deactivate elementor' );
			wpCli( 'plugin delete elementor' );
		}
	} );

	test( 'an Elementor page expires with its data unchanged', async ( { page } ) => {
		test.skip( ! available && ! onCi, notInstalled );
		expect( available, notInstalled ).toBe( true );

		const id = Number( wpCli( `post create --post_type=page --post_status=publish --post_title='Builder ${ Date.now() }' --porcelain` ).trim() );
		wpCli( `post meta update ${ id } _elementor_edit_mode builder` );
		wpCli( `post meta update ${ id } _elementor_data '${ DATA }'` );
		const before = wpCli( `post meta get ${ id } _elementor_data` );
		expect( before ).toContain( 'Built with Elementor' );

		wpCli( `post meta update ${ id } _perfexpiry_action draft` );

		// Control: the same cron run must leave a page that is not yet due alone, so the due step below
		// can only pass if expiry ran at the due time (QUALITY §8.1: a test that can fail).
		wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) + 3600 }` );
		wpCli( 'cron event run perfexpiry_run' );
		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'publish' );
		expect( wpCli( `post meta get ${ id } _elementor_data` ) ).toBe( before );

		wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) - 60 }` );
		const url = wpCli( `post get ${ id } --field=url` ).trim();
		wpCli( 'cron event run perfexpiry_run' );

		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'draft' );
		expect( wpCli( `post meta get ${ id } _elementor_data` ) ).toBe( before );
		expect( wpCli( `post meta get ${ id } _elementor_edit_mode` ).trim() ).toBe( 'builder' );

		// A logged-out visitor (an empty storage state; the default context is the admin) gets a 404 for a draft.
		const visitor = await page.context().browser()!.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitorPage = await visitor.newPage();
		const response = await visitorPage.goto( url );
		await visitor.close();
		expect( response?.status() ).toBe( 404 );
	} );
} );
