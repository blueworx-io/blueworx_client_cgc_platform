const { test, expect } = require( '@playwright/test' );
const { loginAsAdmin, PHP_PROBLEM } = require( './helpers' );

// The Demo mode switch on CGC > Settings. The test site's mu-plugin (tests/e2e/global-setup.js) normally sets
// CGC_DEMO_MODE to true, like wp-config.php on the demo site. Here it is taken away (no_constant) to try the
// switch, then put back at the end so the other specs still run in demo mode.
test.describe.configure( { mode: 'serial' } );

const SETTINGS = '/wp-admin/admin.php?page=cgc-settings';
const SAVED = 'Saved. The site is showing these changes now.';
const TOGGLE = '#demo_mode';
// A screen that is not in the menu: WordPress answers 403 up to 7.1 and 404 from 7.2.
const HIDDEN = [ 403, 404 ];

// The screen is built by the shared page editor: wait for its switch, then save with its own save bar.
async function openSettings() {
	await page.goto( SETTINGS );
	await expect( page.locator( TOGGLE ) ).toBeAttached();
	await noPhpProblems( page );
}

async function save() {
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
}

// A save sent straight to the editor's REST route, as a forged request would be.
async function forgedSave( on ) {
	const nonce = await page.evaluate( () => window.blueworxPageEditor.nonce );
	const response = await page.request.post( '/wp-json/blueworx-page-editor/v1/cgc-settings', {
		headers: { 'X-WP-Nonce': nonce },
		data: { values: { demo_mode: on } },
	} );
	return response.json();
}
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
	await openSettings();
	const toggle = page.locator( TOGGLE );
	await expect( toggle ).toBeEnabled();
	await expect( toggle ).not.toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 0 );
	const outbox = await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	expect( HIDDEN ).toContain( outbox.status() );
	await page.goto( '/wp-admin/admin.php?page=cgc-results' );
	await expect( page.locator( '[data-cgc-simulate]' ) ).toHaveCount( 0 );
	await expect( page.getByText( 'No match is ready for a simulated result.' ) ).toHaveCount( 0 );
} );

test( 'with demo mode off, the "Log only" email setting shows the Email outbox, where the kept emails are', async () => {
	// Pick an email mode on Platform settings and save the form as it is otherwise.
	async function emailMode( value ) {
		await page.goto( '/wp-admin/admin.php?page=cgc-platform' );
		await page.locator( `input[name="email_mode"][value="${ value }"]` ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.bw-notice--success' ) ).toBeVisible();
	}
	await emailMode( 'log' );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 1 );
	const open = await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	expect( open.status() ).toBe( 200 );
	await noPhpProblems( page );
	await expect( page.locator( 'h1.bw-pagehead__h1' ) ).toHaveText( 'Email outbox' );

	await emailMode( 'wp_mail' );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 0 );
	const closed = await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	expect( HIDDEN ).toContain( closed.status() );
} );

test( 'an admin turns demo mode on: banner, Email outbox and the Wedge simulator appear, and it is audited', async () => {
	await openSettings();
	await page.locator( TOGGLE ).check( { force: true } );
	await save();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( SAVED );
	await expect( page.locator( TOGGLE ) ).toBeChecked();
	await openSettings();
	await expect( page.locator( TOGGLE ) ).toBeChecked();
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
	await openSettings();
	await page.locator( TOGGLE ).uncheck( { force: true } );
	await save();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( SAVED );
	await openSettings();
	await expect( page.locator( TOGGLE ) ).not.toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 0 );
	const outbox = await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	expect( HIDDEN ).toContain( outbox.status() );
	await page.goto( '/wp-admin/admin.php?page=cgc-results' );
	await expect( page.locator( '[data-cgc-simulate]' ) ).toHaveCount( 0 );
	await expect( page.getByText( 'No match is ready for a simulated result.' ) ).toHaveCount( 0 );

	const rows = await newAuditRows();
	expect( rows.map( ( row ) => row.action ) ).toEqual( [ 'demo_mode.on', 'demo_mode.off' ] );
} );

test( 'on a site that does not allow demo mode it cannot be turned on, and a forged request says why and does nothing', async () => {
	await siteSays( page, 'blocked' );
	await openSettings();
	await expect( page.locator( '.bw-field__help' ) ).toContainText( 'not set up for demo mode' );
	// Nothing is saved as on and the site blocks it, so there is nothing to switch: the switch is disabled.
	await expect( page.locator( TOGGLE ) ).toBeDisabled();
	const forged = await forgedSave( true );
	expect( forged.ok ).toBe( false );
	expect( forged.errors._screen ).toContain( 'not set up for demo mode' );
	// A blank or null value is not an "off": nothing is read from it.
	for ( const blank of [ null, '', '0', 0 ] ) {
		const refused = await forgedSave( blank );
		expect( refused.ok ).toBe( false );
		expect( refused.errors._screen ).toContain( 'No on or off value' );
	}
	await openSettings();
	await expect( page.locator( TOGGLE ) ).not.toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	const rows = await newAuditRows();
	expect( rows ).toHaveLength( 2 );
} );

test( 'a saved "on" on a site that does not allow it can be turned off, so it does not come back later', async () => {
	await siteSays( page, 'blocked&stale=1' );
	await openSettings();
	await expect( page.locator( TOGGLE ) ).toBeEnabled();
	await expect( page.locator( TOGGLE ) ).toBeChecked();
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toHaveCount( 0 );
	await page.locator( TOGGLE ).uncheck( { force: true } );
	await save();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( SAVED );
	await openSettings();
	await expect( page.locator( TOGGLE ) ).not.toBeChecked();
	const rows = await newAuditRows();
	expect( rows.map( ( row ) => row.action ) ).toEqual( [ 'demo_mode.on', 'demo_mode.off', 'demo_mode.off' ] );
} );

test( 'a wp-config value wins: the switch is locked with a note and demo mode follows wp-config', async () => {
	await siteSays( page, 'constant' );
	await openSettings();
	await expect( page.locator( TOGGLE ) ).toBeDisabled();
	await expect( page.locator( TOGGLE ) ).toBeChecked();
	await expect( page.locator( '.bw-field__help' ) ).toContainText( 'set to on in wp-config.php' );
	await expect( page.locator( '[data-cgc-demo-banner]' ) ).toContainText( BANNER );
	await expect( page.locator( '#adminmenu a[href="admin.php?page=cgc-emails"]' ) ).toHaveCount( 1 );

	const forged = await forgedSave( false );
	expect( forged.ok ).toBe( false );
	expect( forged.errors._screen ).toContain( 'wp-config.php' );
	await openSettings();
	await expect( page.locator( TOGGLE ) ).toBeChecked();
	const rows = await newAuditRows();
	expect( rows ).toHaveLength( 3 );
} );
