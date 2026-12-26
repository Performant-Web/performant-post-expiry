import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §11, §15 item 5: a page built with Elementor expires like any other, and its Elementor data is untouched.
const HOST = 'downloads.wordpress.org';
const DATA = JSON.stringify( [ { id: 'a1b2c3d', elType: 'container', settings: [], elements: [ { id: 'e4f5a6b', elType: 'widget', widgetType: 'heading', settings: { title: 'Built with Elementor' }, elements: [] } ] } ] );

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
		test.skip( ! available, `Elementor could not be installed (it needs ${ HOST }).` );

		const id = Number( wpCli( `post create --post_type=page --post_status=publish --post_title='Builder ${ Date.now() }' --porcelain` ).trim() );
		wpCli( `post meta update ${ id } _elementor_edit_mode builder` );
		wpCli( `post meta update ${ id } _elementor_data '${ DATA }'` );
		const before = wpCli( `post meta get ${ id } _elementor_data` );
		expect( before ).toContain( 'Built with Elementor' );

		wpCli( `post meta update ${ id } _perfexpiry_action draft` );
		wpCli( `post meta update ${ id } _perfexpiry_at ${ Math.floor( Date.now() / 1000 ) - 60 }` );
		const url = wpCli( `post get ${ id } --field=url` ).trim();
		wpCli( 'cron event run perfexpiry_run' );

		expect( wpCli( `post get ${ id } --field=post_status` ).trim() ).toBe( 'draft' );
		expect( wpCli( `post meta get ${ id } _elementor_data` ) ).toBe( before );
		expect( wpCli( `post meta get ${ id } _elementor_edit_mode` ).trim() ).toBe( 'builder' );

		// A draft is not shown to a visitor. Core may answer 404 or redirect to a canonical URL, so check the content is not served.
		const visitor = await page.context().browser()!.newContext();
		const visitorPage = await visitor.newPage();
		await visitorPage.goto( url );
		expect( await visitorPage.content() ).not.toContain( 'Built with Elementor' );
		await visitor.close();
	} );
} );
