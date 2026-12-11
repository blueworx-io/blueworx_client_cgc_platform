const { test, expect } = require( '@playwright/test' );
const { PHP_PROBLEM } = require( './helpers' );

// M9: the player, admin, Super Admin and public screens, the role switcher and paging, on a real WordPress site.
// Groups come from the M7 test probe (tests/e2e/m7-probe.php.txt), which builds small published groups with the real engines.
test.describe.configure( { mode: 'serial' } );

const S = { pages: {} };

async function login( page, user, pass ) {
	for ( let attempt = 1; attempt <= 3; attempt++ ) {
		await page.goto( '/wp-login.php' );
		await page.fill( '#user_login', user );
		await page.fill( '#user_pass', pass );
		await page.click( '#wp-submit' );
		try {
			await page.waitForURL( ( url ) => ! /wp-login/.test( url.pathname ), { timeout: 20000 } );
			return;
		} catch ( error ) {
			if ( attempt === 3 ) {
				throw error;
			}
		}
	}
}

async function probe( mode, params = {} ) {
	const query = new URLSearchParams( { cgc_test_m7: mode, ...params } );
	const response = await S.admin.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

// A page address with extra query arguments, whether or not the site has pretty permalinks.
function withArgs( link, args ) {
	const url = new URL( link );
	Object.entries( args ).forEach( ( [ key, value ] ) => url.searchParams.set( key, String( value ) ) );
	return url.toString();
}

async function makePage( title, block ) {
	const nonceResponse = await S.admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' );
	const nonce = await nonceResponse.text();
	const response = await S.admin.request.post( '/index.php?rest_route=/wp/v2/pages', {
		headers: { 'X-WP-Nonce': nonce },
		data: { title, status: 'publish', content: block },
	} );
	expect( response.ok() ).toBe( true );
	const body = await response.json();
	return { id: body.id, link: body.link };
}

// The switcher only signs in to accounts it made itself. A site that is reused may hold older accounts with these logins.
async function removeDemoUsers() {
	const nonceResponse = await S.admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' );
	const nonce = await nonceResponse.text();
	const found = await S.admin.request.get( '/index.php?rest_route=/wp/v2/users&search=cgc-demo&context=edit', { headers: { 'X-WP-Nonce': nonce } } );
	for ( const user of await found.json() ) {
		if ( /^cgc-demo-/.test( user.username ) ) {
			await S.admin.request.delete( '/index.php?rest_route=/wp/v2/users/' + user.id + '&force=true&reassign=1', { headers: { 'X-WP-Nonce': nonce } } );
		}
	}
}

async function adminPage( slug ) {
	const response = await S.admin.goto( '/wp-admin/admin.php?page=' + slug );
	expect( response.status() ).toBe( 200 );
	await noPhpProblems( S.admin );
}

test.beforeAll( async ( { browser, baseURL } ) => {
	test.setTimeout( 300000 );
	const context = await browser.newContext( { baseURL } );
	S.context = context;
	S.admin = await context.newPage();
	await login( S.admin, process.env.WP_ADMIN_USER || 'admin', process.env.WP_ADMIN_PASS || 'admin' );
	await removeDemoUsers();
	await probe( 'clean' );
	await probe( 'hide_others' );
	await probe( 'clock', { now: '2027-05-10 12:00:00' } );
	S.pages.portal = await makePage( 'M9 portal', '<!-- wp:cgc/player-portal /-->' );
	S.pages.landing = await makePage( 'M9 landing', '<!-- wp:cgc/public-site {"view":"landing"} /-->' );
	S.pages.brackets = await makePage( 'M9 brackets', '<!-- wp:cgc/public-site {"view":"brackets"} /-->' );
	S.pages.boards = await makePage( 'M9 boards', '<!-- wp:cgc/public-site {"view":"leaderboards"} /-->' );
	const seeded = await probe( 'seed', { tag: 'z', n: '4', region: 'South West' } );
	expect( seeded.ok ).toBe( true );
	S.group = seeded.group;
	const played = await probe( 'play', { group: String( seeded.group ) } );
	expect( played.error ).toBeUndefined();
} );

test.afterAll( async () => {
	await probe( 'clean' );
	await probe( 'restore_others' );
	// The pages this file made.
	const nonceResponse = await S.admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' );
	const nonce = await nonceResponse.text();
	for ( const page of Object.values( S.pages ) ) {
		await S.admin.request.delete( '/index.php?rest_route=/wp/v2/pages/' + page.id + '&force=true', { headers: { 'X-WP-Nonce': nonce } } );
	}
} );

test( 'the public landing page says "Enter your team" with the fee and links to the portal', async ( { browser, baseURL } ) => {
	const visitor = await ( await browser.newContext( { baseURL } ) ).newPage();
	await visitor.goto( S.pages.landing.link );
	await noPhpProblems( visitor );
	const cta = visitor.locator( '[data-cgc-enter]' );
	await expect( cta ).toHaveText( 'Enter your team — £150' );
	await expect( visitor.locator( '.cgc-public h1' ) ).toHaveCount( 0 );
	await expect( visitor.locator( '.cgc-public h2.cgc-public__title' ) ).toHaveCount( 1 );
	await expect( visitor.getByText( 'Powered by CGC Platform' ) ).toBeVisible();
	await expect( visitor.locator( '[data-cgc-groups] a' ).first() ).toBeVisible();
	const href = await cta.getAttribute( 'href' );
	expect( href ).toBe( S.pages.portal.link );
	S.visitor = visitor;
} );

test( 'a page with a CGC block is shown full screen: one heading, one main part and none of the theme around it', async () => {
	for ( const page of [ S.pages.landing, S.pages.brackets, S.pages.boards, S.pages.portal ] ) {
		await S.visitor.goto( page.link );
		await noPhpProblems( S.visitor );
		await expect( S.visitor.locator( 'body.cgc-app' ) ).toHaveCount( 1 );
		await expect( S.visitor.locator( 'h1' ) ).toHaveCount( 1 );
		await expect( S.visitor.locator( 'main' ) ).toHaveCount( 1 );
		await expect( S.visitor.locator( 'header.wp-block-template-part, footer.wp-block-template-part' ) ).toHaveCount( 0 );
	}
} );

test( 'a public bracket shows the Main draw and the 2nd Chance draw of a published group', async () => {
	await S.visitor.goto( withArgs( S.pages.brackets.link, { cgc_group: S.group } ) );
	await noPhpProblems( S.visitor );
	await expect( S.visitor.locator( '[data-cgc-bracket="main"]' ) ).toBeVisible();
	await expect( S.visitor.locator( '[data-cgc-bracket="second_chance"]' ) ).toBeVisible();
	await expect( S.visitor.locator( '[data-cgc-bracket="main"] .cgc-avatar' ).first() ).toBeVisible();
	await expect( S.visitor.locator( '[data-cgc-bracket="main"]' ).getByText( /M7 z T0\d/ ).first() ).toBeVisible();
	// The group list links to it.
	await S.visitor.goto( S.pages.brackets.link );
	await expect( S.visitor.locator( '[data-cgc-groups] a', { hasText: 'M7 z' } ) ).toBeVisible();
	// A made-up group shows nothing private.
	await S.visitor.goto( withArgs( S.pages.brackets.link, { cgc_group: 999999 } ) );
	await expect( S.visitor.getByText( 'That group has no published draw.' ) ).toBeVisible();
} );

test( 'the public leaderboards page lists the Regional Final and the Grand Final', async () => {
	await S.visitor.goto( S.pages.boards.link );
	await noPhpProblems( S.visitor );
	await expect( S.visitor.locator( '[data-cgc-events] a' ).first() ).toBeVisible();
	await expect( S.visitor.locator( '.cgc-public h1' ) ).toHaveCount( 0 );
} );

test( 'the admin screens of the control room and the Super Admin all open with live data', async () => {
	for ( const slug of [ 'cgc-overview', 'cgc-registrations', 'cgc-payments', 'cgc-announcements', 'cgc-venues', 'cgc-tournaments', 'cgc-users', 'cgc-billing', 'cgc-platform' ] ) {
		await adminPage( slug );
		await expect( S.admin.locator( 'h1.bw-pagehead__h1' ) ).toBeVisible();
	}
	await adminPage( 'cgc-overview' );
	await expect( S.admin.locator( '[data-kpi="played"]' ) ).toContainText( '/' );
	await expect( S.admin.locator( '[data-cgc-progress]' ) ).toContainText( 'M7 z' );
	await adminPage( 'cgc-payments' );
	await expect( S.admin.locator( '[data-cgc-funnel]' ) ).toBeVisible();
	await adminPage( 'cgc-venues' );
	await expect( S.admin.locator( '[data-cgc-venues] tbody tr' ).first() ).toBeVisible();
	await adminPage( 'cgc-tournaments' );
	await expect( S.admin.locator( '[data-cgc-tournaments] tbody tr' ).first() ).toBeVisible();
	await adminPage( 'cgc-billing' );
	await expect( S.admin.locator( '[data-kpi="fee"]' ) ).toBeVisible();
} );

test( 'entrants and teams: search, region picker, CSV and paging', async () => {
	await adminPage( 'cgc-registrations' );
	await S.admin.fill( '#cgc-ent-s', 'M7 z T02' );
	await S.admin.getByRole( 'button', { name: 'Filter' } ).click();
	const rows = S.admin.locator( '[data-cgc-entrants] tbody tr' );
	await expect( rows ).toHaveCount( 1 );
	await expect( rows.first() ).toContainText( 'M7 z T02' );

	// Set the region by hand and see it kept.
	const row = rows.first();
	await row.locator( 'select[name="region_id"]' ).selectOption( { label: 'Midlands' } );
	await row.getByRole( 'button', { name: 'Save' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toBeVisible();
	await expect( S.admin.locator( '[data-cgc-entrants] tbody tr select[name="region_id"] option:checked' ).first() ).toHaveText( 'Midlands' );

	// Put it back so the group keeps working.
	await S.admin.locator( '[data-cgc-entrants] tbody tr select[name="region_id"]' ).first().selectOption( { label: 'South West' } );
	await S.admin.locator( '[data-cgc-entrants] tbody tr' ).first().getByRole( 'button', { name: 'Save' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toBeVisible();

	const [ download ] = await Promise.all( [ S.admin.waitForEvent( 'download' ), S.admin.getByRole( 'button', { name: 'Export CSV' } ).click() ] );
	expect( download.suggestedFilename() ).toBe( 'cgc-teams.csv' );

	// 64 more teams: the list pages at 50 and page 2 has the rest.
	const big = await probe( 'seed', { tag: 'y', n: '64', region: 'Midlands' } );
	expect( big.ok ).toBe( true );
	await adminPage( 'cgc-registrations' );
	await expect( S.admin.locator( '[data-cgc-entrants] tbody tr' ) ).toHaveCount( 50 );
	await expect( S.admin.locator( '[data-cgc-pager]' ) ).toBeVisible();
	await S.admin.locator( '[data-cgc-pager] a', { hasText: '2' } ).first().click();
	await expect( S.admin.locator( '[data-cgc-pager] a[aria-current="page"]' ) ).toHaveText( '2' );
	await noPhpProblems( S.admin );
	expect( await S.admin.locator( '[data-cgc-entrants] tbody tr' ).count() ).toBeGreaterThan( 0 );
	expect( await S.admin.locator( '[data-cgc-entrants] tbody tr' ).count() ).toBeLessThanOrEqual( 50 );

	// Saving a region on page 2 comes back to page 2.
	await S.admin.locator( '[data-cgc-entrants] tbody tr' ).first().getByRole( 'button', { name: 'Save' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toBeVisible();
	await expect( S.admin ).toHaveURL( /[?&]paged=2/ );
	await expect( S.admin.locator( '[data-cgc-pager] a[aria-current="page"]' ) ).toHaveText( '2' );
} );

test( 'reserves: an organiser approves one and declines another with a reason, and the captain is told', async () => {
	const keep = await probe( 'reserve', { team: 'M7 z T03', name: 'Keep reserve' } );
	const drop = await probe( 'reserve', { team: 'M7 z T03', name: 'Drop reserve' } );
	// Work from a searched list: approving and declining come back to the same search.
	await adminPage( 'cgc-registrations&s=M7+z+T03' );
	const card = S.admin.locator( '[data-cgc-reserves]' );
	await expect( card.locator( `tr[data-reserve="${ keep.member }"]` ) ).toContainText( 'Keep reserve' );
	await card.locator( `tr[data-reserve="${ keep.member }"]` ).getByRole( 'button', { name: 'Approve reserve' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Reserve approved' );
	await expect( S.admin ).toHaveURL( /[?&]s=M7.{1,3}z.{1,3}T03/ );

	// A decline needs a reason; the browser asks for it, and the server refuses an empty one too.
	const row = S.admin.locator( `[data-cgc-reserves] tr[data-reserve="${ drop.member }"]` );
	await row.locator( 'input[name="reason"]' ).fill( 'Already plays for another club team this season.' );
	await row.getByRole( 'button', { name: 'Decline' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Reserve declined' );
	await expect( S.admin ).toHaveURL( /[?&]s=M7.{1,3}z.{1,3}T03/ );
	await expect( S.admin.locator( `tr[data-reserve="${ keep.member }"], tr[data-reserve="${ drop.member }"]` ) ).toHaveCount( 0 );

	const kept = await probe( 'member', { id: String( keep.member ) } );
	expect( kept.member.reserve_approved_at ).not.toBeNull();
	expect( kept.member.left_at ).toBeNull();
	const dropped = await probe( 'member', { id: String( drop.member ) } );
	expect( dropped.member.invite_status ).toBe( 'removed' );
	expect( dropped.member.left_at ).not.toBeNull();
	const told = dropped.captain.filter( ( row ) => row.type === 'reserve.decided' ).map( ( row ) => JSON.parse( row.payload_json ) );
	expect( told ).toHaveLength( 2 );
	expect( told[ 1 ].message ).toContain( 'Already plays for another club team' );
} );

test( 'an admin who looks after one region can only change teams in that region', async ( { browser, baseURL } ) => {
	const made = await probe( 'scoped_admin', { region: 'South West' } );
	expect( made.region ).toBeGreaterThan( 0 );
	const page = await ( await browser.newContext( { baseURL } ) ).newPage();
	await login( page, 'cgc-m9-region', 'm9-region-pass' );

	// A South West team: allowed.
	await page.goto( '/wp-admin/admin.php?page=cgc-registrations&s=M7+z+T02' );
	await page.locator( '[data-cgc-entrants] tbody tr' ).first().getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Region saved' );

	// A Midlands team: refused, and its region stays as it was.
	await page.goto( '/wp-admin/admin.php?page=cgc-registrations&s=M7+y+T01' );
	const row = page.locator( '[data-cgc-entrants] tbody tr' ).first();
	await row.locator( 'select[name="region_id"]' ).selectOption( { label: 'South West' } );
	const [ response ] = await Promise.all( [ page.waitForResponse( ( r ) => r.url().includes( 'admin-post.php' ) ), row.getByRole( 'button', { name: 'Save' } ).click() ] );
	expect( response.status() ).toBe( 403 );
	await expect( page.locator( 'body' ) ).toContainText( 'outside the region or tournament you look after' );
	await adminPage( 'cgc-registrations&s=M7+y+T01' );
	await expect( S.admin.locator( '[data-cgc-entrants] tbody tr select[name="region_id"] option:checked' ).first() ).toHaveText( 'Midlands' );
	await page.close();
} );

test( 'platform settings: the entry fee reaches the landing page, and a bad value saves nothing', async ( { baseURL } ) => {
	await adminPage( 'cgc-platform' );
	await S.admin.fill( '#cgc-ps-fee', '175' );
	await S.admin.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toBeVisible();
	const visitor = await ( await S.admin.context().browser().newContext( { baseURL } ) ).newPage();
	await visitor.goto( S.pages.landing.link );
	await expect( visitor.locator( '[data-cgc-enter]' ) ).toHaveText( 'Enter your team — £175' );

	await S.admin.fill( '#cgc-ps-pen', '9' );
	// The browser would stop a penalty above 5 itself: switch its check off to prove the server refuses it too.
	await S.admin.locator( 'form[action$="admin-post.php"]:has(#cgc-ps-pen)' ).evaluate( ( form ) => { form.noValidate = true; } );
	await S.admin.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( S.admin.locator( '.bw-notice--danger' ) ).toBeVisible();

	// Stripe and the mock handicap lookup cannot be chosen.
	await expect( S.admin.locator( 'input[name="payments_mode"][value="stripe"]' ) ).toBeDisabled();
	await expect( S.admin.locator( 'input[name="handicap_provider"][value="lookup"]' ) ).toBeDisabled();

	await S.admin.fill( '#cgc-ps-fee', '150' );
	await S.admin.fill( '#cgc-ps-pen', '1' );
	await S.admin.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toBeVisible();
	await visitor.goto( S.pages.landing.link );
	await expect( visitor.locator( '[data-cgc-enter]' ) ).toHaveText( 'Enter your team — £150' );

	// A bad Grand Final place is found before anything is saved: the new fee is not kept either.
	await adminPage( 'cgc-platform' );
	await S.admin.fill( '#cgc-ps-fee', '160' );
	await S.admin.locator( 'input[name^="places["]' ).first().fill( '0' );
	await S.admin.locator( 'form[action$="admin-post.php"]:has(#cgc-ps-pen)' ).evaluate( ( form ) => { form.noValidate = true; } );
	await S.admin.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( S.admin.locator( '.bw-notice--danger' ) ).toContainText( 'Nothing was saved' );
	await expect( S.admin.locator( '#cgc-ps-fee' ) ).toHaveValue( '150.00' );
	await visitor.goto( S.pages.landing.link );
	await expect( visitor.locator( '[data-cgc-enter]' ) ).toHaveText( 'Enter your team — £150' );
} );

test( 'communications on the control room opens the Announcements screen, which sends and lists', async () => {
	await adminPage( 'cgc-overview' );
	await S.admin.locator( '[data-cgc-shortcuts] a[data-cgc-shortcut="cgc-announcements"]' ).click();
	await expect( S.admin ).toHaveURL( /page=cgc-announcements/ );
	await noPhpProblems( S.admin );
	await S.admin.fill( '#cgc-ann-subject', 'Round one is open' );
	await S.admin.fill( '#cgc-ann-body', 'Please arrange your first match.' );
	await S.admin.getByRole( 'button', { name: 'Send announcement' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Announcement sent to' );
	await expect( S.admin.locator( '[data-cgc-announcements]' ) ).toContainText( 'Round one is open' );
	// The old M9 copy of this screen is gone.
	const old = await S.admin.goto( '/wp-admin/admin.php?page=cgc-comms' );
	expect( old.status() ).toBeGreaterThanOrEqual( 400 );
	await adminPage( 'cgc-overview' );
	await expect( S.admin.locator( '[data-cgc-shortcuts]' ) ).toContainText( 'Last sent: Round one is open' );
} );

test( 'venues: a date and capacity are saved', async () => {
	await adminPage( 'cgc-venues' );
	const row = S.admin.locator( '[data-cgc-venues] tbody tr' ).first();
	await row.locator( 'input[name="capacity"]' ).fill( '48' );
	await row.getByRole( 'button', { name: 'Save' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toBeVisible();
	await expect( S.admin.locator( '[data-cgc-venues] tbody tr' ).first().locator( 'input[name="capacity"]' ) ).toHaveValue( '48' );

	// A day that does not exist is refused, not rolled over to 2 March.
	const date = S.admin.locator( '[data-cgc-venues] tbody tr' ).first().locator( 'input[name="event_date"]' );
	const before = await date.inputValue();
	await date.evaluate( ( input ) => {
		input.type = 'text';
		input.value = '2027-02-30';
	} );
	await S.admin.locator( '[data-cgc-venues] tbody tr' ).first().getByRole( 'button', { name: 'Save' } ).click();
	await expect( S.admin.locator( '.bw-notice--danger' ) ).toContainText( 'real date' );
	await expect( S.admin.locator( '[data-cgc-venues] tbody tr' ).first().locator( 'input[name="event_date"]' ) ).toHaveValue( before );
} );

test( 'a tournament can be suspended and opened again from the Super Admin screen', async () => {
	await adminPage( 'cgc-tournaments' );
	const row = S.admin.locator( '[data-cgc-tournaments] tbody tr' ).first();
	await row.getByRole( 'button', { name: 'Suspend' } ).click();
	await expect( S.admin.locator( '[data-cgc-tournaments] tbody tr' ).first() ).toContainText( 'Suspended' );
	await S.admin.locator( '[data-cgc-tournaments] tbody tr' ).first().getByRole( 'button', { name: 'Open' } ).click();
	await expect( S.admin.locator( '[data-cgc-tournaments] tbody tr' ).first() ).toContainText( 'Registering' );
} );

test( 'the role switcher signs in as each seeded user and back to the public', async ( { browser, baseURL } ) => {
	const page = await ( await browser.newContext( { baseURL } ) ).newPage();
	await page.goto( S.pages.landing.link );
	const bar = page.locator( '[data-cgc-switcher]' );
	await expect( bar ).toBeVisible();
	await expect( bar.locator( 'button[data-as="public"]' ) ).toHaveAttribute( 'aria-pressed', 'true' );

	await bar.locator( 'button[data-as="admin"]' ).click();
	await expect( page ).toHaveURL( /page=cgc-overview/ );
	await noPhpProblems( page );
	await expect( page.locator( '[data-cgc-kpis]' ) ).toBeVisible();
	// A Tournament Admin cannot open the Super Admin screens.
	const forbidden = await page.goto( '/wp-admin/admin.php?page=cgc-platform' );
	expect( forbidden.status() ).toBe( 403 );

	await page.goto( '/wp-admin/admin.php?page=cgc-overview' );
	await page.locator( '[data-cgc-switcher] button[data-as="super"]' ).click();
	await expect( page ).toHaveURL( /page=cgc-tournaments/ );
	await expect( page.locator( 'h1.bw-pagehead__h1' ) ).toHaveText( 'Tournaments' );

	// The demo Super Admin cannot invite a real admin: the invite link would sit in the outbox for anyone to read.
	await page.goto( '/wp-admin/admin.php?page=cgc-users' );
	await expect( page.locator( '[data-cgc-invite] .bw-notice' ) ).toContainText( 'cannot be invited while demo mode is on' );
	await page.fill( '#cgc-iu-n', 'Real Person' );
	await page.fill( '#cgc-iu-e', 'real.person.m9@example.org' );
	const send = page.getByRole( 'button', { name: 'Send invite' } );
	await expect( send ).toBeDisabled();
	await send.evaluate( ( button ) => { button.disabled = false; } );
	await send.click();
	await expect( page.locator( '.bw-notice--danger' ) ).toContainText( 'cannot be invited while demo mode is on' );
	const nonce = await ( await S.admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	const found = await S.admin.request.get( '/index.php?rest_route=/wp/v2/users&search=real.person.m9&context=edit', { headers: { 'X-WP-Nonce': nonce } } );
	expect( await found.json() ).toHaveLength( 0 );

	await page.locator( '[data-cgc-switcher] button[data-as="player"]' ).click();
	await noPhpProblems( page );
	await expect( page.locator( '[data-cgc-dashboard]' ) ).toBeVisible();
	await expect( page.locator( '[data-cgc-next-match]' ) ).toBeVisible();
	await expect( page.locator( '[data-cgc-switcher] button[data-as="player"]' ) ).toHaveAttribute( 'aria-pressed', 'true' );

	S.player = page;
} );

test( 'the player screens open: next match, team, draws, leaderboards, messages, notifications', async () => {
	const tabs = [ 'match', 'team', 'draw', 'second', 'boards', 'messages', 'alerts', 'profile' ];
	for ( const tab of tabs ) {
		await S.player.goto( withArgs( S.pages.portal.link, { cgc_tab: tab } ) );
		await noPhpProblems( S.player );
		await expect( S.player.locator( '.cgc-tabs a[aria-current="page"]' ) ).toHaveAttribute( 'data-tab', tab );
	}
	await S.player.goto( withArgs( S.pages.portal.link, { cgc_tab: 'alerts' } ) );
	await expect( S.player.locator( '[data-cgc-empty]' ) ).toBeVisible();
} );

test( 'while a tournament is suspended a captain cannot pay, and opening it puts back the status it had', async () => {
	const tournament = await probe( 'tournament_status', { status: 'live' } );
	const row = () => S.admin.locator( `[data-cgc-tournaments] tr[data-tournament="${ tournament.id }"]` );
	// A reused test site can hold many tournaments: open the page this one is on.
	const listed = 'cgc-tournaments&paged=' + tournament.page;
	await adminPage( listed );
	await row().getByRole( 'button', { name: 'Suspend' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Tournament suspended' );
	await adminPage( listed );
	await expect( row() ).toContainText( 'Suspended' );

	// The demo captain's team is a draft: the Pay button is off until it has a second player, so switch it on to
	// prove the server refuses because of the suspension.
	await S.player.goto( withArgs( S.pages.portal.link, { cgc_tab: 'team' } ) );
	const pay = S.player.locator( 'form:has(input[name="action"][value="cgc_team_pay"]) button[type="submit"]' );
	await pay.evaluate( ( button ) => { button.disabled = false; } );
	await pay.click();
	await expect( S.player.locator( '.cgc-portal__notice--error' ).first() ).toContainText( 'suspended' );

	await adminPage( listed );
	await row().getByRole( 'button', { name: 'Open' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Tournament opened again' );
	await adminPage( listed );
	await expect( row() ).toContainText( 'Live' );
	await probe( 'tournament_status', { status: 'registering' } );
} );

test( 'the player dashboard fits a phone and has the landmarks a screen reader needs', async () => {
	await S.player.setViewportSize( { width: 375, height: 700 } );
	await S.player.goto( S.pages.portal.link );
	const overflow = await S.player.evaluate( () => document.documentElement.scrollWidth - window.innerWidth );
	expect( overflow ).toBeLessThanOrEqual( 1 );
	await expect( S.player.locator( 'nav[aria-label="Player sections"]' ) ).toBeVisible();
	await expect( S.player.locator( '[data-cgc-next-match][aria-labelledby]' ) ).toBeVisible();
	// Every tab link is a comfortable touch target.
	const heights = await S.player.locator( '.cgc-tabs a' ).evaluateAll( ( links ) => links.map( ( a ) => a.getBoundingClientRect().height ) );
	heights.forEach( ( h ) => expect( h ).toBeGreaterThanOrEqual( 44 ) );
	// Every button and field on the page has a name.
	const unnamed = await S.player.evaluate( () =>
		Array.from( document.querySelectorAll( '.cgc-portal button, .cgc-portal input:not([type="hidden"]), .cgc-portal select' ) )
			.filter( ( el ) => ! ( el.getAttribute( 'aria-label' ) || ( el.labels && el.labels.length ) || el.textContent.trim() || el.value ) )
			.length
	);
	expect( unnamed ).toBe( 0 );
	// And back to the public.
	await S.player.locator( '[data-cgc-switcher] button[data-as="public"]' ).click();
	await expect( S.player.locator( '[data-cgc-switcher] button[data-as="public"]' ) ).toHaveAttribute( 'aria-pressed', 'true' );
} );
