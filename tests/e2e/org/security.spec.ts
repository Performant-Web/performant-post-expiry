import { request } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// The first route is core's index of our namespace: read only, public by design, and it lists route names.
// The other six are the Rest\Routes ones (SPEC §9 #16); GUARDED has them with a method and a path that exists.
const REST: string[] = [
	'/performant-post-expiry/v1',
	'/performant-post-expiry/v1/waiting',
	'/performant-post-expiry/v1/history',
	'/performant-post-expiry/v1/items/(?P<id>\\d+)/cancel',
	'/performant-post-expiry/v1/run',
	'/performant-post-expiry/v1/history/(?P<row>\\d+)/undo',
	'/performant-post-expiry/v1/settings',
];
const GUARDED: { method: 'GET' | 'POST'; path: string }[] = [
	{ method: 'GET', path: '/performant-post-expiry/v1/waiting' },
	{ method: 'GET', path: '/performant-post-expiry/v1/history' },
	{ method: 'POST', path: '/performant-post-expiry/v1/items/1/cancel' },
	{ method: 'POST', path: '/performant-post-expiry/v1/run' },
	{ method: 'POST', path: '/performant-post-expiry/v1/history/1/undo' },
	{ method: 'POST', path: '/performant-post-expiry/v1/settings' },
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	// Anonymous, a subscriber with a valid nonce of their own, and the administrator with a missing or a wrong nonce:
	// every route answers with a refusal, before its handler runs.
	test( 'refuse anonymous users, subscribers and a missing or wrong nonce', async ( { page, browser, requestUtils } ) => {
		const base = ( test.info().project.use.baseURL ?? 'http://localhost:8888' ).replace( /\/$/, '' );
		const url = ( path: string ) => `${ base }/?rest_route=${ path }`;

		const anonymous = await request.newContext( { storageState: { cookies: [], origins: [] } } );
		for ( const { method, path } of GUARDED ) {
			const response = await anonymous.fetch( url( path ), { method } );
			expect( response.status(), `anonymous ${ method } ${ path }` ).toBe( 401 );
		}
		await anonymous.dispose();

		for ( const { method, path } of GUARDED ) {
			const missing = await page.request.fetch( url( path ), { method } );
			expect( missing.status(), `administrator without a nonce, ${ method } ${ path }` ).toBe( 401 );
			const wrong = await page.request.fetch( url( path ), { method, headers: { 'X-WP-Nonce': 'abcdef1234' } } );
			expect( wrong.status(), `administrator with a wrong nonce, ${ method } ${ path }` ).toBe( 403 );
		}

		const subscriber = await requestUtils.createUser( {
			username: 'perfexpiry_sub',
			email: 'perfexpiry_sub@example.com',
			password: 'password-for-the-subscriber',
			roles: [ 'subscriber' ],
		} );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			const subPage = await context.newPage();
			await submitLoginForm( subPage, 'perfexpiry_sub', 'password-for-the-subscriber' );
			const probe = await subPage.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
			const { nonce } = ( await probe.json() ) as Probe;
			expect( nonce, 'the subscriber has a nonce of their own' ).not.toBe( '' );
			for ( const { method, path } of GUARDED ) {
				const response = await subPage.request.fetch( url( path ), { method, headers: { 'X-WP-Nonce': nonce } } );
				expect( response.status(), `subscriber with a valid nonce, ${ method } ${ path }` ).toBe( 403 );
			}
		} finally {
			await context.close();
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ subscriber.id }`, params: { force: true, reassign: 1 } } );
		}
	} );
} );
