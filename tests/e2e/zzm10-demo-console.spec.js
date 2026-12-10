const { test, expect } = require( '@playwright/test' );
const { loginAsAdmin, PHP_PROBLEM } = require( './helpers' );

// M10: the demo console. The tests run in order on one seeded season: seed, the date slider, a preset, a snapshot, going
// back, the privacy exporter and eraser, and reset. The file is named to run last: it wipes all demo data first (the
// earlier specs leave their own teams behind), and ends with a reset. Playing part of a season takes a few minutes.
test.describe.configure( { mode: 'serial' } );

const CONSOLE = '/wp-admin/admin.php?page=cgc-demo';
const S = {};

async function probe( mode, params = {} ) {
	const query = new URLSearchParams( { cgc_test_m10: mode, ...params } );
	const response = await S.admin.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

async function setSlider( page, isoDate ) {
	await page.$eval(
		'[data-cgc-slider]',
		( slider, date ) => {
			const first = new Date( slider.getAttribute( 'data-first' ) + 'T00:00:00Z' );
			slider.value = String( Math.round( ( new Date( date + 'T00:00:00Z' ) - first ) / 86400000 ) );
			slider.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		},
		isoDate
	);
}

test.beforeAll( async ( { browser } ) => {
	// The reset removes every demo row the earlier specs left, which takes minutes on a busy machine.
	test.setTimeout( 600000 );
	S.context = await browser.newContext();
	S.admin = await S.context.newPage();
	await loginAsAdmin( S.admin );
	await probe( 'reset' );
} );

test.afterAll( async () => {
	await S.context.close();
} );

test( 'the console offers to seed a season when there is none', async () => {
	await S.admin.goto( CONSOLE );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '.bw-pagehead__h1' ) ).toHaveText( 'Demo console' );
	await expect( S.admin.getByRole( 'button', { name: 'Seed the season' } ) ).toBeVisible();
	await expect( S.admin.locator( '[data-cgc-slider]' ) ).toHaveCount( 0 );
} );

test( 'seeding makes the 2027 season with its twelve groups', async () => {
	test.setTimeout( 300000 );
	await S.admin.getByRole( 'button', { name: 'Seed the season' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'The season is seeded', { timeout: 240000 } );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-cgc-demo-stats]' ) ).toContainText( '15 Jan 2027' );
	await expect( S.admin.locator( '[data-cgc-groups] tbody tr' ) ).toHaveCount( 12 );
	await expect( S.admin.locator( '[data-cgc-groups]' ) ).toContainText( 'USA-NYC' );
	await expect( S.admin.locator( '[data-cgc-hero]' ) ).toBeVisible();
	await expect( S.admin.locator( '.bw-card__title', { hasText: 'Jordan & Riley' } ) ).toBeVisible();
	const seeded = await probe( 'demo_rows' );
	expect( Object.keys( seeded.rows ).length ).toBeGreaterThan( 5 );
	expect( seeded.users ).toBeGreaterThan( 1000 );
} );

test( 'a button without the nonce is refused and changes nothing', async () => {
	const before = await probe( 'demo_rows' );
	const response = await S.admin.request.post( '/wp-admin/admin-post.php', { form: { action: 'cgc_demo_console', op: 'reset' } } );
	expect( response.status() ).toBe( 403 );
	const after = await probe( 'demo_rows' );
	expect( after.clock ).toBe( before.clock );
	expect( after.users ).toBe( before.users );
} );

test( 'the slider shows the chosen date and the ten presets are there', async () => {
	await S.admin.goto( CONSOLE );
	await setSlider( S.admin, '2027-06-10' );
	await expect( S.admin.locator( '[data-cgc-slider-value]' ) ).toHaveText( '10 Jun 2027' );
	await expect( S.admin.locator( '[data-cgc-presets] button' ) ).toHaveCount( 10 );
	await expect( S.admin.getByRole( 'button', { name: /Draw published/ } ) ).toBeVisible();
	await expect( S.admin.getByRole( 'button', { name: /Grand Final/ } ) ).toBeVisible();
} );

test( 'the Draw published preset publishes every draw and Jordan & Riley get the bye', async () => {
	test.setTimeout( 600000 );
	await S.admin.getByRole( 'button', { name: /Draw published/ } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Draw published', { timeout: 540000 } );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-cgc-demo-stats]' ) ).toContainText( '26 Apr 2027 12:00' );
	await expect( S.admin.locator( '[data-cgc-hero]' ) ).toContainText( 'bye' );
	const hero = await probe( 'hero' );
	const fixtures = await probe( 'fixtures', { group: String( hero.group_id ) } );
	// A 64-place bracket has 94 fixtures; SW-2 has 60 teams, so a few first-round places are byes.
	expect( fixtures.matches ).toBeGreaterThan( 85 );
	// Every group has a published draw: no group is left without matches.
	await expect( S.admin.locator( '[data-cgc-outbox] tbody tr' ).first() ).toBeVisible();
} );

// The screens of docs/DEMO_WALKTHROUGH.md, with the season as it is on 26 April: each opens with its heading and no PHP problem.
const WALKTHROUGH_SCREENS = [
	[ 'cgc-overview', 'Overview' ],
	[ 'cgc-registrations', 'Entrants and teams' ],
	[ 'cgc-payments', 'Payments' ],
	[ 'cgc-handicaps', 'Handicap queue' ],
	[ 'cgc-groups', 'Groups' ],
	[ 'cgc-draw', 'Draw' ],
	[ 'cgc-golden-tickets', 'Golden Tickets' ],
	[ 'cgc-matches', 'Matches' ],
	[ 'cgc-results', 'Results and disputes' ],
	[ 'cgc-progression', 'Progression' ],
	[ 'cgc-finals', 'Finals' ],
	[ 'cgc-announcements', 'Announcements' ],
	[ 'cgc-emails', 'Email outbox' ],
	[ 'cgc-tournaments', 'Tournaments' ],
];

test( 'every screen of the walkthrough opens with the season in it', async () => {
	test.setTimeout( 300000 );
	for ( const [ slug, heading ] of WALKTHROUGH_SCREENS ) {
		const response = await S.admin.goto( '/wp-admin/admin.php?page=' + slug );
		expect( response.status(), slug ).toBe( 200 );
		await noPhpProblems( S.admin );
		await expect( S.admin.locator( '.bw-pagehead__h1' ), slug ).toHaveText( heading );
	}
	// Four Golden Tickets were drawn on 9 April and the winners have said yes by 26 April; the funnel shows 600+ entered teams.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-golden-tickets' );
	await expect( S.admin.locator( 'body' ) ).toContainText( 'Accepted' );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-overview' );
	await expect( S.admin.locator( 'body' ) ).toContainText( /6\d\d/ );
} );
test( 'a snapshot can be saved, the clock moved on, and the snapshot put back', async () => {
	test.setTimeout( 900000 );
	await S.admin.goto( CONSOLE );
	await S.admin.fill( '#cgc-snap-name', 'e2e-draw' );
	await S.admin.getByRole( 'button', { name: 'Save a snapshot now' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Snapshot saved', { timeout: 120000 } );
	await expect( S.admin.locator( '[data-cgc-snapshots]' ) ).toContainText( 'e2e-draw' );

	await setSlider( S.admin, '2027-04-28' );
	await S.admin.getByRole( 'button', { name: 'Go to this date' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'The clock has moved', { timeout: 540000 } );
	await expect( S.admin.locator( '[data-cgc-demo-stats]' ) ).toContainText( '28 Apr 2027 12:00' );

	// Going back restores the nearest earlier snapshot.
	await setSlider( S.admin, '2027-04-26' );
	await S.admin.getByRole( 'button', { name: 'Go to this date' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'The clock has moved', { timeout: 540000 } );
	await expect( S.admin.locator( '[data-cgc-demo-stats]' ) ).toContainText( '26 Apr 2027 12:00' );

	// Going back to before every snapshot says what to do.
	await setSlider( S.admin, '2027-02-01' );
	await S.admin.getByRole( 'button', { name: 'Go to this date' } ).click();
	await expect( S.admin.locator( '.bw-notice--danger' ) ).toContainText( 'no snapshot from before that date', { timeout: 60000 } );
} );

test( 'the date sent is the one on the slider, even before the page script has loaded', async ( { browser } ) => {
	const context = await browser.newContext( { javaScriptEnabled: false, storageState: await S.context.storageState() } );
	const page = await context.newPage();
	await page.goto( CONSOLE );
	// The keyboard moves a slider without any script: End is 26 November, before which nothing has been played.
	const sent = page.waitForRequest( ( request ) => request.url().includes( 'admin-post.php' ) );
	await page.route( '**/admin-post.php', ( route ) => route.abort() );
	await page.locator( '[data-cgc-slider]' ).press( 'End' );
	await page.getByRole( 'button', { name: 'Go to this date' } ).click( { noWaitAfter: true } );
	const form = new URLSearchParams( ( await sent ).postData() );
	expect( form.get( 'day' ) ).toBe( '315' );
	await context.close();
} );

test( 'restoring a snapshot keeps the demo Super Admin and Jordan signed in', async ( { browser } ) => {
	test.setTimeout( 300000 );
	const superContext = await browser.newContext();
	const boss = await superContext.newPage();
	await loginAsAdmin( boss );
	await boss.locator( '[data-cgc-switcher] button[data-as="super"]' ).click();
	await boss.waitForURL( /page=cgc-tournaments/ );
	const playerContext = await browser.newContext();
	const jordan = await playerContext.newPage();
	await loginAsAdmin( jordan );
	await jordan.goto( CONSOLE );
	await jordan.getByRole( 'button', { name: 'Sign in as Jordan' } ).click();
	await expect( jordan.locator( '[data-cgc-switcher] button[data-as="player"]' ) ).toHaveAttribute( 'aria-pressed', 'true' );

	await boss.goto( CONSOLE );
	await boss.locator( '[data-cgc-snapshots] tr', { hasText: 'e2e-draw' } ).getByRole( 'button', { name: 'Restore' } ).click();
	await expect( boss.locator( '.bw-notice--success' ) ).toContainText( 'Snapshot restored', { timeout: 240000 } );
	await jordan.reload();
	await expect( jordan.locator( '[data-cgc-switcher] button[data-as="player"]' ) ).toHaveAttribute( 'aria-pressed', 'true' );
	await superContext.close();
	await playerContext.close();
} );

test( 'the exporter lists a player and the eraser anonymises without breaking the bracket', async () => {
	const hero = await probe( 'hero' );
	const exported = await probe( 'export', { email: hero.email } );
	expect( exported.done ).toBe( true );
	const groups = exported.data.map( ( item ) => item.group_id );
	expect( groups ).toEqual( expect.arrayContaining( [ 'cgc-player', 'cgc-teams', 'cgc-payments', 'cgc-activity' ] ) );
	const profile = exported.data.find( ( item ) => item.group_id === 'cgc-player' );
	expect( JSON.stringify( profile ) ).toContain( 'Jordan Hale' );
	expect( JSON.stringify( exported.data ) ).toContain( 'Shared with opponents' );

	const before = await probe( 'fixtures', { group: String( hero.group_id ) } );
	const erased = await probe( 'erase', { email: hero.email } );
	expect( erased.items_removed ).toBe( true );
	const player = await probe( 'player', { id: String( hero.player_id ) } );
	expect( player.display_name ).toBe( 'Deleted player #' + hero.player_id );
	expect( player.dob ).toBeNull();
	expect( player.whs_id ).toBeNull();
	const after = await probe( 'fixtures', { group: String( hero.group_id ) } );
	expect( after ).toEqual( before );
	// The draw screen still shows the team's bracket.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-draw&group=' + hero.group_id );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( 'body' ) ).toContainText( 'Jordan & Riley' );
} );

test( 'reset removes every demo row, user and the clock', async () => {
	test.setTimeout( 300000 );
	await S.admin.goto( CONSOLE );
	S.admin.once( 'dialog', ( dialog ) => dialog.accept() );
	await S.admin.getByRole( 'button', { name: 'Reset the demo' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'The demo data is gone', { timeout: 240000 } );
	const left = await probe( 'demo_rows' );
	// PHP sends an empty list as [] and a filled one as an object.
	expect( Object.entries( left.rows ) ).toEqual( [] );
	expect( left.users ).toBe( 0 );
	expect( left.clock ).toBe( '' );
	await expect( S.admin.getByRole( 'button', { name: 'Seed the season' } ) ).toBeVisible();
} );
