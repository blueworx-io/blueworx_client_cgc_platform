const { test, expect } = require( '@playwright/test' );
const { loginAsAdmin, PHP_PROBLEM } = require( './helpers' );

// The Demo mode switch on CGC > Settings. The test site's mu-plugin (tests/e2e/global-setup.js) normally sets
// CGC_DEMO_MODE to true, like wp-config.php on the demo site. Here it is taken away (no_constant) to try the
// switch, then put back at the end so the other specs still run in demo mode.
test.describe.configure( { mode: 'serial' } );

const SETTINGS = '/wp-admin/admin.php?page=cgc-settings';
const BANNER = 'Demo mode: emails are not sent and the clock can be moved.';

async function siteSays( page, mode ) {
	const response = await page.request.get( '/wp-admin/?cgc_test_demo=' + mode );
	expect( response.ok() ).toBeTruthy();
	return response.json();
}

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

// One browser session for the whole file: signing in again before every test is slow on the test site.
let page;
let earlier = 0; // demo mode audit rows from before this run (the log is never cleared)

async function newAuditRows() {
	return ( await siteSays( page, 'audit' ) ).slice( earlier );
}

test.beforeAll( async ( { browser, baseURL } ) => {
	page = await browser.newPage( { baseURL } );
	await loginAsAdmin( page );
	earlier = ( await siteSays( page, 'audit' ) ).length;
} );

test.afterAll( async () => {
	await siteSays( page, 'constant' );
	await page.close();
} );

test( 'a site without a wp-config value starts with demo mode off and the switch free', async () => {
	await siteSays( page, 'no_constant' );
	await page.goto( SETTINGS );
	await noPhpProblems( page );
	const toggle = page.locator( '#cgc-demo-mode' );
	await expect( toggle ).toBeEnabled();
	await expect( toggle ).not.toBeChecked();
	await expect( page.locator( '[data-cgc-demo-note]' ) ).toHaveCount( 0 );
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 0 );
	const outbox = await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	expect( outbox.status() ).toBe( 403 );
	await page.goto( '/wp-admin/admin.php?page=cgc-results' );
	await expect( page.locator( '[data-cgc-simulate]' ) ).toHaveCount( 0 );
	await expect( page.getByText( 'No match is ready for a simulated result.' ) ).toHaveCount( 0 );
} );

test( 'an admin turns demo mode on: banner, Email outbox and the Wedge simulator appear, and it is audited', async () => {
	await page.goto( SETTINGS );
	await page.locator( '#cgc-demo-mode' ).check( { force: true } );
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Saved.' );
	await expect( page.locator( '#cgc-demo-mode' ) ).toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toContainText( BANNER );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 1 );

	await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	await expect( page.getByRole( 'heading', { name: 'Email outbox' } ) ).toBeVisible();
	await noPhpProblems( page );

	await page.goto( '/wp-admin/admin.php?page=cgc-results' );
	await noPhpProblems( page );
	// With a match ready the Simulate Wedge result button is there; with none, the screen says so.
	const simulator = page.locator( '[data-cgc-simulate]' ).or( page.getByText( 'No match is ready for a simulated result.' ) );
	await expect( simulator.first() ).toBeVisible();

	// The banner also shows on the other admin screens, such as the dashboard.
	await page.goto( '/wp-admin/index.php' );
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toContainText( BANNER );

	const rows = await newAuditRows();
	expect( rows.map( ( row ) => row.action ) ).toEqual( [ 'demo_mode.on' ] );
	expect( Number( rows[ 0 ].actor_user_id ) ).toBeGreaterThan( 0 );
	expect( rows[ 0 ].reason ).toContain( 'switched on by' );
} );

test( 'turning it off hides the banner, the Email outbox and the simulator, and is audited', async () => {
	await page.goto( SETTINGS );
	await page.locator( '#cgc-demo-mode' ).uncheck( { force: true } );
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Saved.' );
	await expect( page.locator( '#cgc-demo-mode' ) ).not.toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 0 );
	const outbox = await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	expect( outbox.status() ).toBe( 403 );
	await page.goto( '/wp-admin/admin.php?page=cgc-results' );
	await expect( page.locator( '[data-cgc-simulate]' ) ).toHaveCount( 0 );
	await expect( page.getByText( 'No match is ready for a simulated result.' ) ).toHaveCount( 0 );

	const rows = await newAuditRows();
	expect( rows.map( ( row ) => row.action ) ).toEqual( [ 'demo_mode.on', 'demo_mode.off' ] );
} );

test( 'on a site that does not allow demo mode the switch is locked, and a forged request does nothing', async () => {
	await siteSays( page, 'blocked' );
	await page.goto( SETTINGS );
	await expect( page.locator( '#cgc-demo-mode' ) ).toBeDisabled();
	await expect( page.locator( '[data-cgc-demo-note="not-allowed"]' ) ).toContainText( 'not set up for demo mode' );
	const nonce = await page.locator( '[data-cgc-demo-form] input[name="_cgc_nonce"]' ).inputValue();
	const forged = await page.request.post( '/wp-admin/admin-post.php', { form: { action: 'cgc_demo_mode', _cgc_nonce: nonce, demo_mode: '1' } } );
	expect( forged.ok() ).toBeTruthy();
	await page.goto( SETTINGS );
	await expect( page.locator( '#cgc-demo-mode' ) ).not.toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	const rows = await newAuditRows();
	expect( rows ).toHaveLength( 2 );
} );

test( 'a saved "on" on a site that does not allow it can be cleared, so it does not come back later', async () => {
	await siteSays( page, 'blocked&stale=1' );
	await page.goto( SETTINGS );
	await expect( page.locator( '#cgc-demo-mode' ) ).toBeDisabled();
	await expect( page.locator( '#cgc-demo-mode' ) ).not.toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	await expect( page.locator( '[data-cgc-demo-note="stale"]' ) ).toBeVisible();
	await page.locator( '[data-cgc-demo-clear]' ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Saved.' );
	await expect( page.locator( '[data-cgc-demo-note="stale"]' ) ).toHaveCount( 0 );
	await expect( page.locator( '[data-cgc-demo-clear]' ) ).toHaveCount( 0 );
	const rows = await newAuditRows();
	expect( rows.map( ( row ) => row.action ) ).toEqual( [ 'demo_mode.on', 'demo_mode.off', 'demo_mode.off' ] );
} );

test( 'a wp-config value wins: the switch is locked with a note and demo mode follows wp-config', async () => {
	await siteSays( page, 'constant' );
	await page.goto( SETTINGS );
	await expect( page.locator( '#cgc-demo-mode' ) ).toBeDisabled();
	await expect( page.locator( '#cgc-demo-mode' ) ).toBeChecked();
	await expect( page.locator( '[data-cgc-demo-note="locked"]' ) ).toContainText( 'set to on in wp-config.php' );
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toContainText( BANNER );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 1 );

	const nonce = await page.locator( '[data-cgc-demo-form] input[name="_cgc_nonce"]' ).inputValue();
	await page.request.post( '/wp-admin/admin-post.php', { form: { action: 'cgc_demo_mode', _cgc_nonce: nonce } } );
	await page.goto( SETTINGS );
	await expect( page.locator( '#cgc-demo-mode' ) ).toBeChecked();
	const rows = await newAuditRows();
	expect( rows ).toHaveLength( 3 );
} );
