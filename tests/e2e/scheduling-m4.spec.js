const { test, expect } = require( '@playwright/test' );
const { PHP_PROBLEM } = require( './helpers' );

// M4: match scheduling, the deadline forfeit policy, the late-cancellation flag, the lineup and the match chat,
// on a real WordPress site. Time is the demo clock (cgc_demo_now), so every date below is a fixed 2027 date.
// The tests run in order and share one seeded group.
test.describe.configure( { mode: 'serial' } );

const S = { pages: {} };
const PASSWORD = 'M4pass!12345';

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
	const query = new URLSearchParams( { cgc_test_m4: mode, ...params } );
	const response = await S.admin.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

async function clock( now ) {
	return probe( 'clock', { now } );
}

async function state( id ) {
	return probe( 'state', { id: String( id ) } );
}

function matchUrl( id ) {
	return S.portal + ( S.portal.includes( '?' ) ? '&' : '?' ) + 'cgc_match=' + id;
}

async function openMatch( page, id ) {
	await page.goto( matchUrl( id ) );
	await noPhpProblems( page );
	await expect( page.locator( '#cgc-match' ) ).toBeVisible();
}

async function sendDates( page, dates, course ) {
	const form = page.locator( '[data-cgc-form="cgc_match_propose"]' );
	for ( let i = 0; i < dates.length; i++ ) {
		await form.locator( 'input[name="slots[]"]' ).nth( i ).fill( dates[ i ] );
	}
	if ( course ) {
		await form.locator( 'select[name=course_id]' ).selectOption( { label: course } );
	}
	await form.locator( 'button[type=submit]' ).click();
	await noPhpProblems( page );
}

test.beforeAll( async ( { browser, baseURL } ) => {
	test.setTimeout( 300000 );
	const context = await browser.newContext( { baseURL } );
	S.admin = await context.newPage();
	await login( S.admin, process.env.WP_ADMIN_USER || 'admin', process.env.WP_ADMIN_PASS || 'admin' );
	const nonce = await ( await S.admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	const res = await S.admin.request.post( '/wp-json/wp/v2/pages', {
		headers: { 'X-WP-Nonce': nonce },
		data: { title: 'M4 matches ' + Date.now(), status: 'publish', content: '<!-- wp:cgc/player-portal /-->' },
	} );
	expect( res.ok() ).toBe( true );
	S.portal = ( await res.json() ).link;
	await clock( '2027-04-26 08:00:00' );
	S.seed = await probe( 'seed' );
	await clock( '2027-04-26 08:00:00' );
	S.m = S.seed.matches;
	S.t = S.seed.teams;
} );

test.afterAll( async () => {
	if ( S.admin ) {
		await probe( 'clean' );
	}
} );

test( 'the round opening job activates every open fixture once and tells both teams', async () => {
	// Dates cannot be proposed before the round opens (the day before here).
	await clock( '2027-04-25 12:00:00' );
	const early = await probe( 'propose', { id: String( S.m.m10 ), user: String( S.t[ 13 ].users.captain ), slots: '2027-05-01 10:00,2027-05-08 10:00,2027-05-05 10:00', course: String( S.seed.course ) } );
	expect( early.code ).toBe( 'cgc_round_not_open' );
	await clock( '2027-04-26 08:00:00' );
	// A team that proposes before the opening job has run activates the match itself, once.
	const eager = await probe( 'propose', { id: String( S.m.m7 ), user: String( S.t[ 9 ].users.captain ), slots: '2027-05-01 10:00,2027-05-08 10:00,2027-05-05 10:00', course: String( S.seed.course ) } );
	expect( eager.code ).toBe( 'ok' );
	const first = await probe( 'sweep' );
	// The sweep is site-wide: other specs' published groups may open too. This group has 8 open fixtures and the early
	// proposal above already activated one of them, so the sweep opens at least the other 7.
	expect( first.rounds ).toBeGreaterThanOrEqual( 7 );
	const second = await probe( 'sweep' );
	expect( second.rounds ).toBe( 0 );
	const m7 = await state( S.m.m7 );
	expect( m7.events.filter( ( kind ) => kind === 'activated' ) ).toHaveLength( 1 );
	expect( m7.match.status ).toBe( 'proposing' );
	const m1 = await state( S.m.m1 );
	expect( m1.events ).toEqual( [ 'activated' ] );
	expect( JSON.parse( m1.event_data[ 0 ].payload_json ).at ).toBe( '2027-04-26 00:00:00' );
	expect( m1.messages.join( ' ' ) ).toContain( 'Propose at least 3 dates' );
} );

test( 'silence escalates at 48 hours by the clock: reminder, then call or text with the phone number, then the admin queue', async () => {
	const id = S.m.m10;
	await clock( '2027-04-27 23:59:00' );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [] );

	await clock( '2027-04-28 00:00:00' );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [ 1 ] );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [] );

	await clock( '2027-04-30 00:00:00' );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [ 2 ] );
	const after2 = await state( id );
	expect( after2.messages.join( ' ' ) ).toMatch( /call or text .*07700 900/ );

	await clock( '2027-05-02 00:00:00' );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [ 3 ] );

	await S.admin.goto( '/wp-admin/admin.php?page=cgc-matches' );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-cgc-queue] tr[data-match="' + id + '"]' ) ).toContainText( 'has not answered the reminders' );
} );

test( 'three dates on one weekend are rejected, and dates on two weekends are accepted', async ( { browser, baseURL } ) => {
	await clock( '2027-05-02 10:00:00' );
	const context = await browser.newContext( { baseURL } );
	S.pages.a = await context.newPage();
	await login( S.pages.a, S.seed.ui_a.logins.captain, PASSWORD );
	await openMatch( S.pages.a, S.m.m8 );
	await expect( S.pages.a.locator( '[data-cgc-form="cgc_match_propose"] select[name=course_id]' ) ).toBeVisible();

	// Saturday 8 May 10:00 and 14:00, and Sunday 9 May: all one weekend.
	await sendDates( S.pages.a, [ '2027-05-08T10:00', '2027-05-08T14:00', '2027-05-09T10:00' ], 'M4 Test Course' );
	await expect( S.pages.a.locator( '.cgc-portal__notice--error' ) ).toContainText( 'separate weekends' );
	expect( ( await state( S.m.m8 ) ).proposals ).toEqual( [] );

	await openMatch( S.pages.a, S.m.m8 );
	await sendDates( S.pages.a, [ '2027-05-08T10:00', '2027-05-12T17:00', '2027-05-15T10:00' ], 'M4 Test Course' );
	await expect( S.pages.a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Dates sent' );
	await expect( S.pages.a.locator( '[data-cgc-history] li' ) ).toHaveCount( 1 );
	expect( ( await state( S.m.m8 ) ).match.status ).toBe( 'proposing' );
} );

test( 'the other team can decline, counter, and the home team picks the course when it accepts', async ( { browser, baseURL } ) => {
	const context = await browser.newContext( { baseURL } );
	S.pages.b = await context.newPage();
	await login( S.pages.b, S.seed.ui_b.logins.captain, PASSWORD );
	await openMatch( S.pages.b, S.m.m8 );
	await expect( S.pages.b.locator( '[data-cgc-open-proposal]' ) ).toBeVisible();
	// The away team does not pick the course.
	await expect( S.pages.b.locator( '[data-cgc-form="cgc_match_propose"] select[name=course_id]' ) ).toHaveCount( 0 );

	await S.pages.b.locator( '[data-cgc-form="cgc_match_decline"] input[name=reason]' ).fill( 'We are away that week' );
	await S.pages.b.locator( '[data-cgc-form="cgc_match_decline"] button[type=submit]' ).click();
	await expect( S.pages.b.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Dates declined' );

	await sendDates( S.pages.b, [ '2027-05-15T09:00', '2027-05-16T09:00', '2027-05-22T09:00' ] );
	await expect( S.pages.b.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Dates sent' );

	await openMatch( S.pages.a, S.m.m8 );
	const accept = S.pages.a.locator( '[data-cgc-form="cgc_match_accept"]' );
	await accept.locator( 'input[name=slot][value="1"]' ).check();
	await accept.locator( 'select[name=course_id]' ).selectOption( { label: 'M4 Test Course' } );
	await accept.locator( 'button[type=submit]' ).click();
	await expect( S.pages.a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'The match is arranged' );

	const m8 = await state( S.m.m8 );
	expect( m8.match.status ).toBe( 'agreed' );
	expect( m8.match.scheduled_at ).toBe( '2027-05-16 09:00:00' );
	expect( m8.proposals ).toEqual( [ 'declined', 'accepted' ] );
	await expect( S.pages.a.locator( '[data-cgc-history] li' ) ).toHaveCount( 2 );
} );

test( 'a lineup without the captain or the second player is rejected', async () => {
	const a = S.seed.ui_a;
	const bad = await probe( 'lineup', { id: String( S.m.m8 ), user: String( a.users.captain ), players: a.players.reserve + ',' + a.players.reserve2 } );
	expect( bad.code ).toBe( 'cgc_bad_lineup' );
	expect( bad.message ).toContain( 'captain or the second player' );

	// The same through the screen.
	await openMatch( S.pages.a, S.m.m8 );
	const form = S.pages.a.locator( '[data-cgc-form="cgc_match_lineup"]' );
	await form.locator( 'input[value="' + a.players.reserve + '"]' ).check();
	await form.locator( 'input[value="' + a.players.reserve2 + '"]' ).check();
	await form.locator( 'button[type=submit]' ).click();
	await expect( S.pages.a.locator( '.cgc-portal__notice--error' ) ).toContainText( 'captain or the second player' );

	await openMatch( S.pages.a, S.m.m8 );
	await S.pages.a.locator( '[data-cgc-form="cgc_match_lineup"] input[value="' + a.players.captain + '"]' ).check();
	await S.pages.a.locator( '[data-cgc-form="cgc_match_lineup"] input[value="' + a.players.reserve + '"]' ).check();
	await S.pages.a.locator( '[data-cgc-form="cgc_match_lineup"] button[type=submit]' ).click();
	await expect( S.pages.a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Lineup saved' );
	const ok = await probe( 'lineup', { id: String( S.m.m8 ), user: String( a.users.player2 ), players: a.players.player2 + ',' + a.players.reserve2 } );
	expect( ok.code ).toBe( 'ok' );
} );

test( 'a match chat message is plain text, can be flagged by a player and hidden by an admin', async ( { browser, baseURL } ) => {
	await openMatch( S.pages.a, S.m.m8 );
	await S.pages.a.locator( '[data-cgc-form="cgc_chat_post"] textarea[name=body]' ).fill( 'Hello <b>team</b> & co <script>alert(1)</script>' );
	await S.pages.a.locator( '[data-cgc-form="cgc_chat_post"] button[type=submit]' ).click();
	await expect( S.pages.a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Message sent' );
	await expect( S.pages.a.locator( '.cgc-chat__message p' ) ).toHaveText( /Hello team & co/ );
	await expect( S.pages.a.locator( '.cgc-chat__message b' ) ).toHaveCount( 0 );

	await openMatch( S.pages.b, S.m.m8 );
	await expect( S.pages.b.locator( '.cgc-chat__message' ) ).toHaveCount( 1 );
	await S.pages.b.locator( '.cgc-chat__message button', { hasText: 'Flag' } ).click();
	await expect( S.pages.b.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Message flagged' );

	await S.admin.goto( '/wp-admin/admin.php?page=cgc-chat' );
	await noPhpProblems( S.admin );
	const row = S.admin.locator( '[data-cgc-flagged] tr[data-message]' ).first();
	await expect( row ).toContainText( 'Flagged' );
	await row.locator( 'input[name=reason]' ).fill( 'Off topic' );
	await row.locator( 'button[value=hide]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Moderation saved' );

	await openMatch( S.pages.b, S.m.m8 );
	await expect( S.pages.b.locator( '.cgc-chat__message p' ) ).toContainText( 'removed by an organiser' );
	const chat = await probe( 'chat_state', { id: String( S.m.m8 ) } );
	expect( chat.audit ).toEqual( [ 'chat.flag', 'chat.hide' ] );
	expect( chat.messages[ 0 ].hidden ).toBe( '1' );

	// The 30-second poll answers with the messages after the last one the page has.
	const nonce = await S.pages.b.locator( '[data-cgc-chat]' ).getAttribute( 'data-nonce' );
	const poll = await ( await S.pages.b.request.get( '/wp-admin/admin-ajax.php?action=cgc_chat_poll&match=' + S.m.m8 + '&after=0&nonce=' + nonce ) ).json();
	expect( poll.success ).toBe( true );
	expect( poll.data.html ).toContain( 'removed by an organiser' );
	// An outsider cannot read it.
	const outsider = await browser.newContext( { baseURL } );
	const nobody = await outsider.newPage();
	const denied = await nobody.request.get( '/wp-admin/admin-ajax.php?action=cgc_chat_poll&match=' + S.m.m8 + '&after=0&nonce=' + nonce );
	expect( denied.ok() ).toBe( false );
	await outsider.close();
} );

test( 'engagement before the deadline: proposals for the forfeit cases and a suspended match', async () => {
	const users = ( n ) => String( S.t[ n ].users.captain );
	const slots = '2027-05-08 10:00,2027-05-15 10:00,2027-05-12 17:00';
	const propose = async ( id, team ) => probe( 'propose', { id: String( id ), user: users( team ), slots, course: String( S.seed.course ) } );
	// M1: only t1. M4: t5 and t6. M5: only t7. M7: t9 and t10. M9: t11.
	for ( const [ match, team ] of [ [ S.m.m1, 1 ], [ S.m.m4, 5 ], [ S.m.m4, 6 ], [ S.m.m5, 7 ], [ S.m.m7, 9 ], [ S.m.m7, 10 ], [ S.m.m9, 11 ] ] ) {
		expect( ( await propose( match, team ) ).code ).toBe( 'ok' );
	}
	// A bad proposal is refused by the service as well (one weekend).
	const bad = await probe( 'propose', { id: String( S.m.m2 ), user: users( 3 ), slots: '2027-05-08 10:00,2027-05-08 14:00,2027-05-09 10:00', course: String( S.seed.course ) } );
	expect( bad.code ).toBe( 'cgc_bad_proposal' );

	// M9: t12 accepts the first date, then play is suspended on hole 12.
	const open = await probe( 'proposal_id', { id: String( S.m.m9 ) } );
	const accepted = await probe( 'svc', { call: 'accept', id: String( S.m.m9 ), user: users( 12 ), proposal: String( open.id ), slot: '0' } );
	expect( accepted.code ).toBe( 'ok' );
	expect( ( await state( S.m.m9 ) ).match.scheduled_at ).toBe( '2027-05-08 10:00:00' );
	// Play cannot be suspended before the tee time.
	const tooEarly = await probe( 'svc', { call: 'suspend', id: String( S.m.m9 ), user: users( 11 ), hole: '12', score: 'A 1 up' } );
	expect( tooEarly.code ).toBe( 'cgc_not_started' );
	await clock( '2027-05-08 14:00:00' );
	const suspended = await probe( 'svc', { call: 'suspend', id: String( S.m.m9 ), user: users( 11 ), hole: '12', score: 'A 1 up' } );
	expect( suspended.result.resume_by ).toBe( '2027-05-15 14:00:00' );
	expect( ( await state( S.m.m9 ) ).match.status ).toBe( 'suspended' );

	// M10: t13 proposed nothing and then left the championship; t14 must not lose a walkover to it, or draw a double forfeit.
	await probe( 'withdraw', { team: String( S.t[ 13 ].team ) } );
} );

test( 'the deadline reminders go out at 14 days, 72 hours and 24 hours, once each', async () => {
	const id = String( S.m.m7 );
	await clock( '2027-05-09 23:00:00' );
	expect( ( await probe( 'remind', { id } ) ).sent ).toEqual( [] );
	await clock( '2027-05-10 12:00:00' );
	expect( ( await probe( 'remind', { id } ) ).sent ).toEqual( [ '14d' ] );
	expect( ( await probe( 'remind', { id } ) ).sent ).toEqual( [] );
	await clock( '2027-05-21 00:00:00' );
	expect( ( await probe( 'remind', { id } ) ).sent ).toEqual( [ '72h' ] );
	await clock( '2027-05-23 00:00:00' );
	expect( ( await probe( 'remind', { id } ) ).sent ).toEqual( [ '24h' ] );
} );

test( 'cancelling an arranged match under 24 hours before the tee time is flagged, and the organiser can forfeit the team', async () => {
	await clock( '2027-05-15 20:00:00' );
	await openMatch( S.pages.a, S.m.m8 );
	const form = S.pages.a.locator( '[data-cgc-form="cgc_match_cancel"]' );
	await form.locator( 'input[name=reason]' ).fill( 'Car trouble' );
	await form.locator( 'button[type=submit]' ).click();
	await expect( S.pages.a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'less than 24 hours' );
	const flagged = await state( S.m.m8 );
	expect( flagged.match.status ).toBe( 'proposing' );
	expect( flagged.events ).toEqual( expect.arrayContaining( [ 'cancelled', 'late_cancel' ] ) );

	await S.admin.goto( '/wp-admin/admin.php?page=cgc-matches' );
	await noPhpProblems( S.admin );
	const row = S.admin.locator( '[data-cgc-queue] tr[data-match="' + S.m.m8 + '"]' );
	await expect( row ).toContainText( 'Late cancellation' );
	await row.locator( 'form[data-decision="late_cancel"] input[name=reason]' ).fill( 'No emergency given' );
	await row.locator( 'form[data-decision="late_cancel"] button[value=forfeit]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Decision saved' );

	const done = await state( S.m.m8 );
	expect( done.match.status ).toBe( 'completed' );
	expect( done.match.result_method ).toBe( 'walkover' );
	expect( done.match.winner_team_id ).toBe( String( S.seed.ui_b.team ) );
	expect( done.audit ).toEqual( expect.arrayContaining( [ 'match.late_cancel', 'match.walkover' ] ) );
} );

test( 'a suspended match that cannot resume in 7 days goes to the organiser, who can order a replay', async () => {
	const id = S.m.m9;
	// Resume window ended 15 May 14:00; the clock is 15 May 20:00.
	const late = await probe( 'svc', { call: 'resume', id: String( id ), user: String( S.t[ 11 ].users.captain ) } );
	expect( late.code ).toBe( 'cgc_resume_late' );
	// The ordinary coin toss is not the way out of a suspension: that needs the suspended-match decision (and a reason).
	expect( ( await probe( 'toss', { id: String( id ), roll: '0' } ) ).code ).toBe( 'cgc_not_in_queue' );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-matches' );
	const row = S.admin.locator( '[data-cgc-queue] tr[data-match="' + id + '"]' );
	await expect( row ).toContainText( 'suspended match was not resumed in time' );
	await row.locator( 'form[data-decision="suspended"] input[name=reason]' ).fill( 'Teams agreed to replay' );
	await row.locator( 'form[data-decision="suspended"] button[value=replay]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Decision saved' );
	const after = await state( id );
	expect( after.match.status ).toBe( 'proposing' );
	expect( after.events ).toContain( 'replay' );
	// The replay gets 14 days (two weekends) from the decision, because the old deadline was nearer than that.
	expect( after.match.deadline_at ).toBe( '2027-05-29 20:00:00' );
} );

test( 'the deadline applies the forfeit policy: walkover, double forfeit, and a coin toss when both engaged', async () => {
	await clock( '2027-05-24 00:00:00' );
	const swept = await probe( 'sweep' );
	expect( swept.deadlines ).toBeGreaterThanOrEqual( 6 );

	// Only one team proposed: walkover for it, and it moves on.
	const m1 = await state( S.m.m1 );
	expect( m1.match.status ).toBe( 'completed' );
	expect( m1.match.result_method ).toBe( 'walkover' );
	expect( m1.match.winner_team_id ).toBe( String( S.t[ 1 ].team ) );

	// Neither proposed: double forfeit, and the next opponent gets a walkover straight away.
	const m2 = await state( S.m.m2 );
	expect( m2.match.status ).toBe( 'completed' );
	expect( m2.match.result_method ).toBe( 'double_forfeit' );
	expect( m2.match.winner_team_id ).toBeNull();
	const m3 = await state( S.m.m3 );
	expect( m3.match.status ).toBe( 'completed' );
	expect( m3.match.result_method ).toBe( 'walkover' );
	expect( m3.match.winner_team_id ).toBe( String( S.t[ 1 ].team ) );

	// Both engaged: nothing decided, the organiser is asked to toss a coin.
	expect( ( await state( S.m.m4 ) ).match.status ).toBe( 'awaiting_admin' );
	expect( ( await state( S.m.m7 ) ).match.status ).toBe( 'awaiting_admin' );
	const m5 = await state( S.m.m5 );
	expect( m5.match.result_method ).toBe( 'walkover' );
	expect( m5.match.winner_team_id ).toBe( String( S.t[ 7 ].team ) );

	// One team left before the deadline: the other moves on by walkover, even though nobody engaged.
	const m10 = await state( S.m.m10 );
	expect( m10.match.result_method ).toBe( 'walkover' );
	expect( m10.match.winner_team_id ).toBe( String( S.t[ 14 ].team ) );

	// Running the sweep again changes nothing.
	const again = await probe( 'sweep' );
	expect( again.deadlines ).toBe( 0 );
	expect( ( await state( S.m.m1 ) ).audit.filter( ( action ) => action === 'match.walkover' ) ).toHaveLength( 1 );
} );

test( 'the organiser tosses a coin from the queue; the toss decides the winner (the default) and the winner moves on', async () => {
	await clock( '2027-05-24 06:00:00' );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-matches' );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '#cgc-coin-toss-mode' ) ).toHaveValue( 'winner' );
	const row = S.admin.locator( '[data-cgc-queue] tr[data-match="' + S.m.m4 + '"]' );
	await expect( row ).toContainText( 'toss a coin' );
	await row.locator( 'form[data-decision="coin_toss"] button[type=submit]', { hasText: 'Toss the coin' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Coin tossed' );

	const m4 = await state( S.m.m4 );
	expect( m4.match.status ).toBe( 'completed' );
	expect( m4.match.result_method ).toBe( 'coin_toss' );
	expect( [ String( S.t[ 5 ].team ), String( S.t[ 6 ].team ) ] ).toContain( m4.match.winner_team_id );
	expect( m4.audit ).toContain( 'match.coin_toss' );

	// Both feeders of the next fixture are in, so it opens; the team that finished first (t7, by walkover) is home.
	const m6 = await state( S.m.m6 );
	expect( m6.match.status ).toBe( 'open' );
	expect( m6.match.team_a_id ).toBe( m4.match.winner_team_id );
	expect( m6.match.team_b_id ).toBe( String( S.t[ 7 ].team ) );
	expect( m6.match.home_team_id ).toBe( String( S.t[ 7 ].team ) );
	expect( m6.events ).toContain( 'activated' );
} );

test( 'coin_toss_mode date makes the toss decide the date instead of the winner', async () => {
	expect( ( await probe( 'setting', { value: 'sometimes' } ) ).saved ).toBe( false );

	// Through the screen: the setting saves.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-matches' );
	await S.admin.selectOption( '#cgc-coin-toss-mode', 'date' );
	await S.admin.locator( '[data-cgc-setting] button[type=submit]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Saved' );
	expect( ( await probe( 'setting', { value: 'date' } ) ).now ).toBe( 'date' );

	// A Committee ruling on timing (Seb) tosses nothing and always needs the date from the organiser.
	expect( ( await probe( 'toss', { id: String( S.m.m7 ), toss_mode: 'ruling' } ) ).code ).toBe( 'cgc_ruling_date' );
	expect( ( await state( S.m.m7 ) ).match.status ).toBe( 'awaiting_admin' );

	// None of t10's dates is ahead any more, so the organiser has to say when to play.
	const none = await probe( 'toss', { id: String( S.m.m7 ), roll: '1' } );
	expect( none.code ).toBe( 'cgc_no_date_left' );
	const done = await probe( 'toss', { id: String( S.m.m7 ), roll: '1', play_on: '2027-05-30 10:00:00' } );
	expect( done.mode ).toBe( 'date' );
	expect( done.winner_team_id ).toBe( S.t[ 10 ].team );
	const m7 = await state( S.m.m7 );
	expect( m7.match.status ).toBe( 'agreed' );
	expect( m7.match.scheduled_at ).toBe( '2027-05-30 10:00:00' );
	expect( m7.match.deadline_at ).toBe( '2027-05-30 23:59:00' );
	await probe( 'setting', { value: 'winner' } );
} );

test( 'a match drawn before its round opens is not chased until 48 hours after the opening', async () => {
	await clock( '2027-05-10 12:00:00' );
	const { id } = await probe( 'early', { like: String( S.m.m8 ) } );
	const drawn = await state( id );
	expect( drawn.match.status ).toBe( 'open' );
	expect( drawn.messages.join( ' ' ) ).toContain( 'You can propose dates from' );

	// Nobody is able to propose yet, so nobody is told off for being silent, and the screen says when it opens.
	await clock( '2027-05-20 12:00:00' );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [] );
	await openMatch( S.pages.a, id );
	await expect( S.pages.a.locator( '[data-cgc-opens]' ) ).toContainText( 'You can propose dates from' );
	await expect( S.pages.a.locator( '[data-cgc-form="cgc_match_propose"]' ) ).toHaveCount( 0 );

	// The round opens on 24 May at 00:00.
	await clock( '2027-05-25 23:59:00' );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [] );
	await openMatch( S.pages.a, id );
	await expect( S.pages.a.locator( '[data-cgc-form="cgc_match_propose"]' ) ).toBeVisible();
	await clock( '2027-05-26 00:00:00' );
	expect( ( await probe( 'escalate', { id: String( id ) } ) ).steps ).toEqual( [ 1 ] );
} );
