const { test, expect } = require( '@playwright/test' );
const { PHP_PROBLEM } = require( './helpers' );

// M8: announcements by audience, notifications, the bell in the player portal, and email that is logged and never sent
// in demo mode. Time is the demo clock (cgc_demo_now): "now" is 1 May 2027 09:00. The tests run in order and share one
// seeded set of teams (tests/e2e/m8-probe.php.txt).
test.describe.configure( { mode: 'serial' } );

const S = { pages: {} };
const PASSWORD = 'M8pass!12345';
const ANNOUNCEMENTS = '/wp-admin/admin.php?page=cgc-announcements';

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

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
	const query = new URLSearchParams( { cgc_test_m8: mode, ...params } );
	const response = await S.admin.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

const userIds = ( team ) => [ team.users.captain, team.users.player2 ];

async function stateOf( users ) {
	return probe( 'state', { users: users.join( ',' ) } );
}

async function portalAs( browser, baseURL, team, role = 'captain' ) {
	const context = await browser.newContext( { baseURL } );
	const page = await context.newPage();
	await login( page, team.logins[ role ], PASSWORD );
	await page.goto( S.portal );
	// The bell opens the list of notifications.
	await page.locator( '[data-cgc-bell]' ).click();
	await page.waitForURL( /cgc_tab=alerts/ );
	await noPhpProblems( page );
	return page;
}

test.beforeAll( async ( { browser, baseURL } ) => {
	test.setTimeout( 300000 );
	const context = await browser.newContext( { baseURL } );
	S.admin = await context.newPage();
	await login( S.admin, process.env.WP_ADMIN_USER || 'admin', process.env.WP_ADMIN_PASS || 'admin' );
	const nonce = await ( await S.admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	const res = await S.admin.request.post( '/wp-json/wp/v2/pages', {
		headers: { 'X-WP-Nonce': nonce },
		data: { title: 'M8 comms ' + Date.now(), status: 'publish', content: '<!-- wp:cgc/player-portal /-->' },
	} );
	expect( res.ok() ).toBe( true );
	S.portal = ( await res.json() ).link;
	await probe( 'clock', { now: '2027-05-01 09:00:00' } );
	S.seed = await probe( 'seed' );
	await probe( 'clock', { now: '2027-05-01 09:00:00' } );
	S.t = S.seed.teams;
	S.all = Object.values( S.t ).flatMap( userIds );
} );

test.afterAll( async () => {
	if ( S.admin ) {
		await probe( 'clean' );
	}
} );

async function chooseAudience( page, fn ) {
	await page.goto( ANNOUNCEMENTS );
	await noPhpProblems( page );
	await fn( page );
	await page.getByRole( 'button', { name: 'Check who this reaches' } ).click();
	await expect( page.locator( '[data-cgc-audience-count]' ) ).toBeVisible();
}

async function send( page, subject, body ) {
	await page.fill( '#cgc-ann-subject', subject );
	await page.fill( '#cgc-ann-body', body );
	await page.getByRole( 'button', { name: 'Send announcement' } ).click();
	await noPhpProblems( page );
}

test( 'an announcement to SW groups, unplayed with under 72 hours to go, captains only, reaches only those captains', async () => {
	const sw = S.seed.regions.sw;
	await chooseAudience( S.admin, async ( page ) => {
		await page.locator( `input[name="regions[]"][value="${ sw }"]` ).check();
		await page.locator( 'input[name="unplayed"]' ).check();
		await page.fill( '#cgc-aud-hours', '72' );
		await page.locator( 'input[name="captains_only"]' ).check();
	} );
	// Only the two captains of the SW match that is due within 72 hours.
	await expect( S.admin.locator( '[data-cgc-audience-count]' ) ).toHaveAttribute( 'data-cgc-audience-count', '2' );
	await expect( S.admin.locator( '[data-cgc-audience-count]' ) ).toContainText( 'reaches 2 people on 2 teams' );
	await send( S.admin, 'M8 Deadline close', 'Your match is due within three days. Please agree a date.' );
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Announcement sent to 2 people' );

	const state = await stateOf( S.all );
	const reached = Object.entries( state.notifications )
		.filter( ( [ , rows ] ) => rows.some( ( row ) => row.type === 'announcement' ) )
		.map( ( [ id ] ) => Number( id ) )
		.sort();
	expect( reached ).toEqual( [ S.t.sw_soon_a.users.captain, S.t.sw_soon_b.users.captain ].sort() );
	for ( const id of reached ) {
		expect( state.notifications[ id ] ).toHaveLength( 1 );
		expect( state.notifications[ id ][ 0 ].emailed ).toBe( true );
	}
} );

test( 'demo mode logs the announcement emails and sends no real email', async () => {
	const state = await stateOf( S.all );
	const logged = state.email_log.filter( ( row ) => row.template === 'announcement' );
	expect( logged ).toHaveLength( 2 );
	for ( const row of logged ) {
		expect( row.status ).toBe( 'logged' );
		expect( String( row.is_demo ) ).toBe( '1' );
	}
	expect( state.sent_rows ).toBe( 0 );
	expect( state.mail_calls ).toBe( 0 );
	expect( state.announcements ).toHaveLength( 1 );
	expect( state.announcements[ 0 ].channels ).toBe( 'in_app,email' );

	await S.admin.goto( '/wp-admin/admin.php?page=cgc-emails' );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-email-template]', { hasText: 'announcement' } ).first() ).toBeVisible();
	await expect( S.admin.locator( '[data-email-body]', { hasText: 'agree a date' } ).first() ).toBeVisible();
} );

test( 'an announcement to a region reaches everyone on its teams, by email only the captain and second player', async () => {
	const nw = S.seed.regions.nw;
	await chooseAudience( S.admin, async ( page ) => {
		await page.locator( `input[name="regions[]"][value="${ nw }"]` ).check();
	} );
	await expect( S.admin.locator( '[data-cgc-audience-count]' ) ).toHaveAttribute( 'data-cgc-audience-count', '4' );
	await send( S.admin, 'M8 North west news', 'The north west draw is published.' );
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Announcement sent to 4 people' );
	const state = await stateOf( S.all );
	const got = ( team ) => userIds( team ).map( ( id ) => state.notifications[ id ].filter( ( row ) => row.type === 'announcement' ).length );
	expect( got( S.t.nw_soon_a ) ).toEqual( [ 1, 1 ] );
	expect( got( S.t.nw_soon_b ) ).toEqual( [ 1, 1 ] );
	expect( got( S.t.sw_far_a ) ).toEqual( [ 0, 0 ] );
} );

test( 'an audience that reaches nobody sends nothing and says so', async () => {
	await chooseAudience( S.admin, async ( page ) => {
		await page.locator( `input[name="regions[]"][value="${ S.seed.regions.nw }"]` ).check();
		await page.locator( 'input[name="rounds[]"][value="6"]' ).check();
	} );
	await expect( S.admin.locator( '[data-cgc-audience-count]' ) ).toHaveAttribute( 'data-cgc-audience-count', '0' );
	await send( S.admin, 'M8 Nobody', 'This reaches nobody.' );
	await expect( S.admin.locator( '.bw-notice--danger' ) ).toContainText( 'reaches nobody' );
	const state = await stateOf( [] );
	expect( state.announcements ).toHaveLength( 2 );
} );

test( 'the player portal shows the bell with the unread count and the list, and a player marks a notification read', async ( { browser, baseURL } ) => {
	const page = await portalAs( browser, baseURL, S.t.nw_soon_a );
	const bell = page.locator( '[data-cgc-bell]' );
	await expect( bell ).toHaveAttribute( 'data-unread', '1' );
	await expect( page.locator( '[data-cgc-bell-count]' ) ).toHaveText( '1' );
	const item = page.locator( '[data-cgc-notification][data-cgc-type="announcement"]' );
	await expect( item ).toContainText( 'M8 North west news' );
	await expect( item ).toContainText( 'The north west draw is published.' );
	await item.getByRole( 'button', { name: 'Mark as read' } ).click();
	await expect( page.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Marked as read' );
	await noPhpProblems( page );
	await expect( page.locator( '[data-cgc-bell]' ) ).toHaveAttribute( 'data-unread', '0' );
	await expect( page.locator( '[data-cgc-bell-count]' ) ).toHaveCount( 0 );
	await expect( page.locator( '[data-cgc-notification][data-cgc-type="announcement"]' ) ).toHaveAttribute( 'data-read', '1' );
	await page.context().close();
} );

test( 'mark all as read clears the bell', async ( { browser, baseURL } ) => {
	const page = await portalAs( browser, baseURL, S.t.nw_soon_b, 'player2' );
	await expect( page.locator( '[data-cgc-bell]' ) ).toHaveAttribute( 'data-unread', '1' );
	await page.locator( '[data-cgc-read-all]' ).click();
	await expect( page.locator( '.cgc-portal__notice--success' ) ).toContainText( 'marked as read' );
	await expect( page.locator( '[data-cgc-bell]' ) ).toHaveAttribute( 'data-unread', '0' );
	await page.context().close();
} );

test( 'a player cannot mark another player notification as read', async ( { browser, baseURL } ) => {
	const before = await stateOf( userIds( S.t.nw_soon_b ) );
	const target = before.notifications[ S.t.nw_soon_b.users.captain ].find( ( row ) => ! row.read );
	expect( target ).toBeTruthy();
	// Another player (with an unread notification of their own, so a real form and nonce) posts the target's id.
	const page = await portalAs( browser, baseURL, S.t.nw_soon_a, 'player2' );
	const nonce = await page.locator( '[data-cgc-notification] form input[name="_cgc_nonce"]' ).first().inputValue();
	const forged = await page.request.post( '/wp-admin/admin-post.php', {
		form: { action: 'cgc_notification_read', _cgc_nonce: nonce, notification_id: String( target.id ) },
		maxRedirects: 0,
	} );
	expect( forged.status() ).toBeLessThan( 400 );
	const after = await stateOf( userIds( S.t.nw_soon_b ) );
	expect( after.notifications[ S.t.nw_soon_b.users.captain ].find( ( row ) => row.id === target.id ).read ).toBe( false );
	await page.context().close();
} );

test( 'the read receipts show who has read an announcement', async () => {
	await S.admin.goto( ANNOUNCEMENTS );
	await noPhpProblems( S.admin );
	const row = S.admin.locator( '[data-cgc-announcements] tbody tr', { hasText: 'M8 North west news' } );
	await expect( row ).toContainText( '2 of 4' );
	await row.getByRole( 'link', { name: 'Read receipts' } ).click();
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-cgc-receipt-summary]' ) ).toContainText( '2 of 4 have read it' );
	await expect( S.admin.locator( '[data-cgc-receipts] tbody tr' ) ).toHaveCount( 4 );
	await expect( S.admin.locator( '[data-cgc-receipts] tbody tr', { hasText: 'Not read' } ) ).toHaveCount( 2 );
} );

test( 'a result moves the winner on and the loser to 2nd Chance, and each is told with its own email template', async () => {
	const win = S.t.win;
	const lose = S.t.lose;
	const res = await probe( 'advance', { id: String( S.seed.matches.play ), winner: String( win.team ) } );
	expect( res.ok ).toBe( true );
	const state = await stateOf( [ ...userIds( win ), ...userIds( lose ) ] );
	const typesOf = ( id ) => state.notifications[ id ].map( ( row ) => row.type );
	expect( typesOf( win.users.captain ) ).toEqual( expect.arrayContaining( [ 'match.regulation', 'match.advanced' ] ) );
	expect( typesOf( win.users.captain ) ).not.toContain( 'match.dropped_second_chance' );
	expect( typesOf( lose.users.captain ) ).toEqual( expect.arrayContaining( [ 'match.regulation', 'match.dropped_second_chance' ] ) );
	expect( typesOf( lose.users.captain ) ).not.toContain( 'match.advanced' );
	const templates = state.email_log.filter( ( row ) => row.to_email === 'm8_' + win.team + '_captain@example.test' ).map( ( row ) => row.template );
	expect( templates ).toEqual( expect.arrayContaining( [ 'match-result', 'advanced' ] ) );
	const loserTemplates = state.email_log.filter( ( row ) => row.to_email === 'm8_' + lose.team + '_captain@example.test' ).map( ( row ) => row.template );
	expect( loserTemplates ).toEqual( expect.arrayContaining( [ 'match-result', 'dropped-second-chance' ] ) );
	expect( state.sent_rows ).toBe( 0 );
} );

test( 'qualified, Golden Ticket and reserve player notifications are written and emailed with their own templates', async () => {
	const win = S.t.win;
	await probe( 'events', { team: String( win.team ) } );
	const state = await stateOf( userIds( win ) );
	const types = state.notifications[ win.users.captain ].map( ( row ) => row.type );
	for ( const type of [ 'team.qualified', 'golden_ticket.won', 'golden_ticket.reassigned', 'reserve.decided' ] ) {
		expect( types ).toContain( type );
	}
	expect( types.filter( ( type ) => type === 'reserve.decided' ) ).toHaveLength( 2 );
	// The Golden Ticket stays a backup and has a seven day reply window.
	const ticket = state.notifications[ win.users.captain ].find( ( row ) => row.type === 'golden_ticket.won' );
	expect( ticket.subject ).toContain( 'Golden Ticket' );
	const templates = state.email_log.map( ( row ) => row.template );
	for ( const template of [ 'qualified', 'golden-ticket', 'reserve-decided', 'reserve-requested' ] ) {
		expect( templates ).toContain( template );
	}
	expect( state.sent_rows ).toBe( 0 );
	expect( state.mail_calls ).toBe( 0 );

	await S.admin.goto( '/wp-admin/admin.php?page=cgc-emails' );
	await expect( S.admin.locator( '[data-email-body]', { hasText: '7 days' } ).first() ).toBeVisible();
} );
