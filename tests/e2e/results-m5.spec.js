const { test, expect, request } = require( '@playwright/test' );
const { PHP_PROBLEM } = require( './helpers' );

// M5: scorecards, confirmation, disputes, auto-confirm, putt-offs and the Wedge webhook, on a real WordPress site.
// Time is the demo clock (cgc_demo_now), so every date below is a fixed 2027 date. The tests run in order and
// share one seeded group (tests/e2e/m5-probe.php.txt).
test.describe.configure( { mode: 'serial' } );

const S = { pages: {} };
const PASSWORD = 'M5pass!12345';
const PARS = [ 4, 4, 3, 5, 4, 4, 3, 4, 5, 4, 4, 3, 5, 4, 4, 3, 4, 5 ];
const SIS = [ 7, 1, 15, 11, 3, 13, 17, 5, 9, 8, 2, 16, 12, 4, 14, 18, 6, 10 ];
const HOOK = '/wp-json/cgc/v1/wedge/webhook';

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
	const query = new URLSearchParams( { cgc_test_m5: mode, ...params } );
	const response = await S.admin.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

const clock = ( now ) => probe( 'clock', { now } );
const state = ( id ) => probe( 'state', { id: String( id ) } );
const sweep = () => probe( 'sweep' );

function strokesOn( strokes, si ) {
	if ( strokes >= 0 ) {
		return Math.floor( strokes / 18 ) + ( si <= strokes % 18 ? 1 : 0 );
	}
	const back = -strokes;
	return -( Math.floor( back / 18 ) + ( si > 18 - ( back % 18 ) ? 1 : 0 ) );
}

// Gross scores by player id and hole, worked back from the net score each player should have, so the strokes matter.
// Side A's two players are par and par+1 net; side B's are par (par+1 on the holes in "b_behind") and par+2.
function scorecard( sides, holes, { b_behind = [], a_behind = [] } = {} ) {
	const gross = {};
	const nets = [
		[ sides.a[ 0 ], ( h ) => ( a_behind.includes( h ) ? 1 : 0 ) ],
		[ sides.a[ 1 ], () => 1 ],
		[ sides.b[ 0 ], ( h ) => ( b_behind.includes( h ) ? 1 : 0 ) ],
		[ sides.b[ 1 ], () => 2 ],
	];
	for ( const [ player, extra ] of nets ) {
		gross[ player.player_id ] = {};
		for ( let hole = 1; hole <= holes; hole++ ) {
			gross[ player.player_id ][ hole ] = PARS[ ( hole - 1 ) % 18 ] + extra( hole ) + strokesOn( player.strokes, SIS[ ( hole - 1 ) % 18 ] );
		}
	}
	return gross;
}

// A (first) side wins 3&2: side B is a shot worse net on holes 1 to 3, every other hole is halved.
const a3and2 = ( sides, holes = 16 ) => scorecard( sides, holes, { b_behind: [ 1, 2, 3 ] } );
const b3and2 = ( sides, holes = 16 ) => scorecard( sides, holes, { a_behind: [ 1, 2, 3 ] } );

function payload( fixture, sides, teams, gross, extra = {} ) {
	const holes = Object.keys( Object.values( gross )[ 0 ] ).map( Number );
	return {
		event: 'match.completed',
		event_id: extra.event_id,
		sent_at: extra.sent_at ?? '2027-05-10T17:55:00Z',
		cgc_match_id: extra.code,
		wedge_round_id: 'rnd_test',
		teams: [
			{ cgc_team_id: teams.a, players: sides.a.map( ( p ) => ( { cgc_player_id: p.player_id, strokes: p.strokes } ) ) },
			{ cgc_team_id: teams.b, players: sides.b.map( ( p ) => ( { cgc_player_id: p.player_id, strokes: p.strokes } ) ) },
		],
		holes: holes.map( ( hole ) => ( {
			hole,
			par: PARS[ hole - 1 ],
			si: SIS[ hole - 1 ],
			gross: Object.fromEntries( Object.entries( gross ).map( ( [ id, scores ] ) => [ id, scores[ hole ] ] ) ),
		} ) ),
		result: { winner_team_id: extra.winner ?? teams.a, margin: extra.margin ?? '3&2', holes_played: holes.length, extra_holes: 0, tiebreak: null },
		signed_off_by: extra.signed ?? [],
	};
}

async function sign( body, params = {} ) {
	const query = new URLSearchParams( { cgc_test_m5: 'sign', ...params } );
	const response = await S.admin.request.post( '/wp-admin/?' + query.toString(), { form: { body } } );
	return response.json();
}

// Posts a body to the real route, without cookies, as Wedge would.
async function postWedge( body, params = {}, headers = null ) {
	const signed = headers ?? await sign( body, params );
	return S.anon.post( HOOK, {
		headers: { 'content-type': 'application/json', 'x-cgc-timestamp': signed.timestamp, 'x-cgc-signature': signed.signature },
		data: body,
	} );
}

async function fillScorecard( scope, gross ) {
	await scope.evaluate( ( form, scores ) => {
		for ( const [ id, holes ] of Object.entries( scores ) ) {
			for ( const [ hole, value ] of Object.entries( holes ) ) {
				const input = form.querySelector( `input[name="gross[${ id }][${ hole }]"]` );
				if ( input ) {
					input.value = String( value );
				}
			}
		}
	}, gross );
}

function matchUrl( id ) {
	return S.portal + ( S.portal.includes( '?' ) ? '&' : '?' ) + 'cgc_match=' + id;
}

async function openMatch( page, id ) {
	await page.goto( matchUrl( id ) );
	await noPhpProblems( page );
	await expect( page.locator( '#cgc-match' ) ).toBeVisible();
}

test.beforeAll( async ( { browser, baseURL } ) => {
	test.setTimeout( 300000 );
	const context = await browser.newContext( { baseURL } );
	S.admin = await context.newPage();
	await login( S.admin, process.env.WP_ADMIN_USER || 'admin', process.env.WP_ADMIN_PASS || 'admin' );
	const nonce = await ( await S.admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	const res = await S.admin.request.post( '/wp-json/wp/v2/pages', {
		headers: { 'X-WP-Nonce': nonce },
		data: { title: 'M5 results ' + Date.now(), status: 'publish', content: '<!-- wp:cgc/player-portal /-->' },
	} );
	expect( res.ok() ).toBe( true );
	S.portal = ( await res.json() ).link;
	S.anon = await request.newContext( { baseURL } );
	await clock( '2027-05-10 09:00:00' );
	S.seed = await probe( 'seed' );
	await clock( '2027-05-10 09:00:00' );
	S.m = S.seed.matches;
	S.t = S.seed.teams;
} );

test.afterAll( async () => {
	if ( S.admin ) {
		await probe( 'clean' );
	}
	if ( S.anon ) {
		await S.anon.dispose();
	}
} );

async function sidesOf( id ) {
	const sides = await probe( 'sides', { id: String( id ) } );
	expect( sides.code ).toBeUndefined();
	return sides;
}

test( 'a match with no scorecard 48 hours after its date is flagged once as one that may be forfeited', async () => {
	// The match was played on 8 May 10:00; the check is due on 10 May 10:00.
	await clock( '2027-05-10 15:59:00' );
	await sweep();
	expect( ( await state( S.m.late ) ).events ).not.toContain( 'result_overdue' );
	await clock( '2027-05-10 16:01:00' );
	await sweep();
	await sweep();
	const late = await state( S.m.late );
	expect( late.events.filter( ( kind ) => kind === 'result_overdue' ) ).toHaveLength( 1 );
	expect( late.match.status ).toBe( 'agreed' );
	expect( late.messages.join( ' ' ) ).toContain( '48 hours' );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-results' );
	await noPhpProblems( S.admin );
	const row = S.admin.locator( '[data-cgc-overdue] tr[data-match="' + S.m.late + '"]' );
	await expect( row ).toContainText( 'M5-LATE' );
	await expect( row ).toContainText( 'May forfeit' );
	// A suspended match is not flagged: play has not finished.
	expect( ( await state( S.m.susp ) ).events ).not.toContain( 'result_overdue' );
	// The other matches were played on 10 May and are not yet due.
	expect( ( await state( S.m.ui1 ) ).events ).not.toContain( 'result_overdue' );
} );

test( 'a valid signed Wedge payload creates a result, and a repeated event_id gives one result', async () => {
	await clock( '2027-05-10 18:00:00' );
	const id = S.m.wok;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 5 ].team, b: S.t[ 6 ].team };
	const captains = [ { cgc_player_id: S.t[ 5 ].players.captain }, { cgc_player_id: S.t[ 6 ].players.captain } ];
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_ok', code: 'M5-WOK', signed: captains } ) );

	const first = await postWedge( body );
	expect( first.status() ).toBe( 200 );
	const first_body = await first.json();
	expect( first_body.status ).toBe( 'confirmed' );

	const done = await state( id );
	expect( done.results ).toHaveLength( 1 );
	expect( done.results[ 0 ].status ).toBe( 'auto_confirmed' );
	expect( done.match.status ).toBe( 'completed' );
	expect( Number( done.match.winner_team_id ) ).toBe( teams.a );
	expect( done.match.margin_text ).toBe( '3&2' );
	expect( done.match.source ).toBe( 'wedge' );
	expect( done.match.result_method ).toBe( 'regulation' );
	expect( done.results[ 0 ].computed.players[ sides.b[ 1 ].player_id ].strokes ).toBe( sides.b[ 1 ].strokes );
	// The winner moved into the next fixture.
	expect( Number( ( await state( S.m.next2 ) ).match.team_a_id ) ).toBe( teams.a );

	// Same event_id again (a new timestamp and signature, same body): acknowledged, nothing new.
	const again = await postWedge( body );
	expect( again.status() ).toBe( 200 );
	expect( ( await again.json() ).status ).toBe( 'duplicate' );
	expect( ( await state( id ) ).results ).toHaveLength( 1 );
	const events = await probe( 'events', { prefix: 'evt_m5_ok' } );
	expect( events.rows ).toHaveLength( 1 );
	expect( events.rows[ 0 ].signature_valid ).toBe( '1' );
	expect( events.rows[ 0 ].processed_at ).not.toBeNull();
} );

test( 'a bad signature, a stale timestamp and missing headers all get 401 and create nothing', async () => {
	const id = S.m.wunsign;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 9 ].team, b: S.t[ 10 ].team };
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_unauth', code: 'M5-WUNSIGN' } ) );

	const bad = await postWedge( body, { bad: '1' } );
	expect( bad.status() ).toBe( 401 );
	const stale = await postWedge( body, { offset: '-301' } );
	expect( stale.status() ).toBe( 401 );
	const future = await postWedge( body, { offset: '301' } );
	expect( future.status() ).toBe( 401 );
	const bare = await S.anon.post( HOOK, { headers: { 'content-type': 'application/json' }, data: body } );
	expect( bare.status() ).toBe( 401 );
	// Signed over a different body: the signature does not cover what was sent.
	const other = await sign( body + ' ' );
	const tampered = await postWedge( body, {}, other );
	expect( tampered.status() ).toBe( 401 );

	// Exactly 300 seconds old is still inside the window.
	const edge = await postWedge( body, { offset: '-300' } );
	expect( edge.status() ).toBe( 200 );

	const made = await state( id );
	expect( made.results ).toHaveLength( 1 );
	expect( ( await probe( 'events', { prefix: 'evt_m5_unauth' } ) ).rows ).toHaveLength( 1 );
	// No captain of both teams signed off in Wedge, so the teams are asked to confirm.
	expect( made.match.status ).toBe( 'result_submitted' );
	expect( made.results[ 0 ].status ).toBe( 'submitted' );
	expect( made.results[ 0 ].submitted_by ).toBe( '0' );
} );

test( 'a Wedge result whose margin does not match the scores becomes a dispute in the queue', async () => {
	const id = S.m.wbad;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 7 ].team, b: S.t[ 8 ].team };
	const captains = [ { cgc_player_id: S.t[ 7 ].players.captain }, { cgc_player_id: S.t[ 8 ].players.captain } ];
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_bad', code: 'M5-WBAD', signed: captains, margin: '1 UP' } ) );

	const response = await postWedge( body );
	expect( response.status() ).toBe( 200 );
	expect( ( await response.json() ).status ).toBe( 'disputed' );
	const made = await state( id );
	expect( made.match.status ).toBe( 'disputed' );
	expect( made.results[ 0 ].status ).toBe( 'disputed' );
	expect( made.results[ 0 ].margin_text ).toBe( '3&2' );
	expect( made.disputes ).toHaveLength( 1 );
	expect( made.disputes[ 0 ].status ).toBe( 'open' );
	expect( made.disputes[ 0 ].sla_due_at ).toBeNull(); // There is no time limit: a simple example flow.
	expect( made.disputes[ 0 ].reason ).toContain( 'margin' );

	await S.admin.goto( '/wp-admin/admin.php?page=cgc-results' );
	await noPhpProblems( S.admin );
	const row = S.admin.locator( '[data-cgc-disputes] tr[data-dispute="' + made.disputes[ 0 ].id + '"]' );
	await expect( row ).toContainText( 'M5-WBAD' );
	await expect( row.locator( '[data-cgc-sla]' ) ).toHaveCount( 0 );
	await expect( S.admin.locator( '[data-cgc-dispute-help] [data-cgc-dispute-process]' ) ).toContainText( "CGC support's dispute process" );
	await expect( row.locator( '[data-result]' ) ).toHaveCount( 1 );
	await expect( S.admin.locator( '[data-cgc-wedge-events]' ) ).toContainText( 'evt_m5_bad' );
} );

test( 'the opponent confirms a result Wedge sent, and the winner moves on', async () => {
	const id = S.m.wunsign;
	const done = await probe( 'svc', { call: 'confirm', id: String( id ), user: String( S.t[ 10 ].users.captain ) } );
	expect( done.code ).toBe( 'ok' );
	const after = await state( id );
	expect( after.match.status ).toBe( 'completed' );
	expect( after.results[ 0 ].status ).toBe( 'confirmed' );
	expect( after.audit ).toContain( 'match.regulation' );
} );

test( 'a captain enters the scorecard in the portal and the engine works out the result', async ( { browser, baseURL } ) => {
	const id = S.m.ui1;
	const sides = await sidesOf( id );
	S.pages.a = await ( await browser.newContext( { baseURL } ) ).newPage();
	await login( S.pages.a, S.t.ui1.logins.captain, PASSWORD );
	await openMatch( S.pages.a, id );
	const form = S.pages.a.locator( '[data-cgc-form="cgc_result_submit"]' );
	await expect( form ).toBeVisible();
	// The strokes each player gets are shown beside the score boxes.
	await expect( form.locator( '.cgc-portal__stroke' ).first() ).toBeVisible();
	await expect( form.locator( 'input[name^="gross["]' ) ).toHaveCount( 4 * 36 );
	// More sudden-death holes can be added past hole 36.
	await form.locator( '[data-cgc-add-hole]' ).click();
	await expect( form.locator( 'input[name^="gross["]' ) ).toHaveCount( 4 * 37 );
	await expect( form.locator( 'input[name$="][37]"]' ) ).toHaveCount( 4 );
	// There is no box to type a winner or a margin.
	await expect( form.locator( 'input[name*="margin"], input[name*="winner"], select[name="winner"]' ) ).toHaveCount( 0 );
	await fillScorecard( form, a3and2( sides ) );
	await form.locator( 'button[type=submit]' ).click();
	await noPhpProblems( S.pages.a );
	await expect( S.pages.a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Scorecard sent (3&2)' );
	const made = await state( id );
	expect( made.match.status ).toBe( 'result_submitted' );
	expect( made.results[ 0 ].computed.winner_team_id ).toBe( S.t.ui1.team );
	expect( made.results[ 0 ].computed.holes_played ).toBe( 16 );
	// The submitting team cannot confirm its own scorecard.
	await expect( S.pages.a.locator( '[data-cgc-form="cgc_result_confirm"]' ) ).toHaveCount( 0 );
	await expect( S.pages.a.locator( '#cgc-match' ) ).toContainText( 'Waiting for the other team' );
	// Both teams confirm: sending the scorecard confirms it for the sender, and the other team has not yet.
	await expect( S.pages.a.locator( `[data-cgc-team-confirmed="${ S.t.ui1.team }"]` ) ).toContainText( 'confirmed (sent the scorecard)' );
	await expect( S.pages.a.locator( `[data-cgc-team-confirmed="${ S.t.ui2.team }"]` ) ).toContainText( 'has not confirmed yet' );
	const own = await probe( 'svc', { call: 'confirm', id: String( id ), user: String( S.t.ui1.users.captain ) } );
	expect( own.code ).toBe( 'cgc_own_result' );

	S.pages.b = await ( await browser.newContext( { baseURL } ) ).newPage();
	await login( S.pages.b, S.t.ui2.logins.captain, PASSWORD );
	await openMatch( S.pages.b, id );
	await expect( S.pages.b.locator( '[data-cgc-result="submitted"]' ) ).toContainText( 'won (3&2)' );
	await expect( S.pages.b.locator( '[data-cgc-confirm-by]' ) ).toContainText( '12 May 2027' );
	await S.pages.b.locator( '[data-cgc-form="cgc_result_confirm"] button[type=submit]' ).click();
	await expect( S.pages.b.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Result confirmed' );
	await expect( S.pages.b.locator( '[data-cgc-result="confirmed"]' ) ).toContainText( 'Confirmed by both teams' );
	await expect( S.pages.b.locator( `[data-cgc-team-confirmed="${ S.t.ui2.team }"]` ) ).toContainText( 'confirmed' );
	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( Number( done.match.winner_team_id ) ).toBe( S.t.ui1.team );
	expect( done.results[ 0 ].status ).toBe( 'confirmed' );
	expect( Number( ( await state( S.m.next1 ) ).match.team_a_id ) ).toBe( S.t.ui1.team );
} );

test( 'the other team disputes with its own scorecard and the organiser sees both, messages both teams and decides, and the decision is final', async ( { browser, baseURL } ) => {
	const id = S.m.ui2;
	const sides = await sidesOf( id );
	const a = await ( await browser.newContext( { baseURL } ) ).newPage();
	await login( a, S.t.ui3.logins.captain, PASSWORD );
	await openMatch( a, id );
	const submit = a.locator( '[data-cgc-form="cgc_result_submit"]' );
	await fillScorecard( submit, a3and2( sides ) );
	await submit.locator( 'button[type=submit]' ).click();
	await expect( a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Scorecard sent' );

	const b = await ( await browser.newContext( { baseURL } ) ).newPage();
	await login( b, S.t.ui4.logins.captain, PASSWORD );
	await openMatch( b, id );
	const dispute = b.locator( '[data-cgc-form="cgc_result_dispute"]' );
	await expect( dispute ).toBeVisible();
	await dispute.locator( 'textarea[name=reason]' ).fill( 'We won holes 1 to 3, not them.' );
	await fillScorecard( dispute, b3and2( sides ) );
	await dispute.locator( 'button[type=submit]' ).click();
	await noPhpProblems( b );
	await expect( b.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Dispute sent' );
	await expect( b.locator( '[data-cgc-disputed]' ) ).toBeVisible();

	const disputed = await state( id );
	expect( disputed.match.status ).toBe( 'disputed' );
	expect( disputed.results.map( ( r ) => r.status ) ).toEqual( [ 'disputed', 'disputed' ] );
	expect( disputed.disputes ).toHaveLength( 1 );
	expect( disputed.disputes[ 0 ].sla_due_at ).toBeNull();

	await S.admin.goto( '/wp-admin/admin.php?page=cgc-results' );
	await noPhpProblems( S.admin );
	const row = S.admin.locator( '[data-cgc-disputes] tr[data-dispute="' + disputed.disputes[ 0 ].id + '"]' );
	await expect( row ).toContainText( 'M5-UI2' );
	await expect( row ).toContainText( 'We won holes 1 to 3' );
	await expect( row.locator( '[data-cgc-sla]' ) ).toHaveCount( 0 );
	await expect( S.admin.locator( '[data-cgc-dispute-help] [data-cgc-dispute-process]' ) ).toContainText( "CGC support's dispute process" );
	await expect( row.locator( '[data-result]' ) ).toHaveCount( 2 );
	await row.locator( 'textarea[name=message]' ).fill( 'Please each send a photo of your card.' );
	await row.locator( '[data-decision=message] button[type=submit]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Message sent to both teams' );
	const after_message = await state( id );
	expect( after_message.messages.filter( ( text ) => text.includes( 'photo of your card' ) ).length ).toBeGreaterThanOrEqual( 2 );

	// Time passes: nothing times out, and nothing turns into an overdue warning.
	await clock( '2027-05-11 20:30:00' );
	await S.admin.reload();
	await expect( S.admin.locator( '[data-cgc-sla]' ) ).toHaveCount( 0 );

	const again = S.admin.locator( '[data-cgc-disputes] tr[data-dispute="' + disputed.disputes[ 0 ].id + '"]' );
	await again.locator( '[data-decision=resolve] input[value^="result:"]' ).nth( 1 ).check();
	await again.locator( 'textarea[name=ruling]' ).fill( 'Photo of the second card shows the first three holes went to the other team.' );
	await again.locator( '[data-decision=resolve] button[type=submit]' ).click();
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Ruling saved' );

	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( Number( done.match.winner_team_id ) ).toBe( S.t.ui4.team );
	expect( done.results.map( ( r ) => r.status ) ).toEqual( [ 'superseded', 'confirmed' ] );
	expect( done.disputes[ 0 ].status ).toBe( 'resolved' );
	expect( done.disputes[ 0 ].resolution ).toContain( 'Photo of the second card' );
	expect( done.audit ).toEqual( expect.arrayContaining( [ 'result.dispute', 'dispute.message', 'dispute.resolve' ] ) );
	await S.admin.reload();
	// The ruled dispute leaves the queue; the open Wedge dispute from earlier stays.
	await expect( S.admin.locator( '[data-cgc-disputes] tr[data-dispute="' + disputed.disputes[ 0 ].id + '"]' ) ).toHaveCount( 0 );
	await expect( S.admin.locator( '[data-cgc-disputes]' ) ).toContainText( 'M5-WBAD' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'silence for 48 hours confirms a submitted result, not a minute sooner', async () => {
	const id = S.m.auto;
	const sides = await sidesOf( id );
	await clock( '2027-05-10 18:00:00' );
	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user: String( S.t[ 1 ].users.captain ), gross: JSON.stringify( a3and2( sides ) ) } );
	expect( sent.code ).toBe( 'ok' );
	expect( ( await state( id ) ).match.status ).toBe( 'result_submitted' );

	await clock( '2027-05-12 17:59:00' );
	expect( ( await sweep() ).confirmed ).toBe( 0 );
	expect( ( await state( id ) ).match.status ).toBe( 'result_submitted' );

	await clock( '2027-05-12 18:00:00' );
	expect( ( await sweep() ).confirmed ).toBe( 1 );
	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( done.results[ 0 ].status ).toBe( 'auto_confirmed' );
	expect( Number( done.match.winner_team_id ) ).toBe( S.t[ 1 ].team );
	// Running it again changes nothing.
	expect( ( await sweep() ).confirmed ).toBe( 0 );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a level match needs a putt-off, which is stored as method putt_off with its detail', async () => {
	const id = S.m.putt;
	const sides = await sidesOf( id );
	const level = scorecard( sides, 18 );
	const captain_a = String( S.t[ 3 ].users.captain );

	const tied = await probe( 'svc', { call: 'submit', id: String( id ), user: captain_a, gross: JSON.stringify( level ) } );
	expect( tied.code ).toBe( 'cgc_tied' );
	const bare = await probe( 'svc', { call: 'submit', id: String( id ), user: captain_a, gross: JSON.stringify( level ), putt_winner: 'b' } );
	expect( bare.code ).toBe( 'cgc_bad_scorecard' );

	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user: captain_a, gross: JSON.stringify( level ), putt_winner: 'b', putt_detail: '7 ft: 2 holed against 1' } );
	expect( sent.code ).toBe( 'ok' );
	const confirmed = await probe( 'svc', { call: 'confirm', id: String( id ), user: String( S.t[ 4 ].users.captain ) } );
	expect( confirmed.code ).toBe( 'ok' );
	const done = await state( id );
	expect( done.match.result_method ).toBe( 'putt_off' );
	expect( Number( done.match.winner_team_id ) ).toBe( S.t[ 4 ].team );
	expect( done.match.margin_text ).toBe( 'Putt-off' );
	expect( done.results[ 0 ].computed.tiebreak ).toEqual( { method: 'putt_off', winner: 'b', detail: '7 ft: 2 holed against 1' } );
	expect( done.match.holes_played ).toBe( '18' );
} );

test( '"Simulate Wedge result" signs a realistic payload and sends it to the real route', async () => {
	await clock( '2027-05-10 18:00:00' );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-results' );
	await noPhpProblems( S.admin );
	const form = S.admin.locator( '[data-cgc-simulate]' );
	await form.locator( 'select[name=match_id]' ).selectOption( String( S.m.sim ) );
	await form.getByRole( 'button', { name: 'Simulate Wedge result', exact: true } ).click();
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Wedge result received and confirmed' );
	const done = await state( S.m.sim );
	expect( done.match.status ).toBe( 'completed' );
	expect( done.match.source ).toBe( 'wedge' );
	expect( done.results ).toHaveLength( 1 );
	expect( done.results[ 0 ].computed.wedge.event_id ).toMatch( /^evt_sim_/ );
	await expect( S.admin.locator( '[data-cgc-wedge-events]' ) ).toContainText( 'evt_sim_' );

	// The variant with a wrong margin goes to the dispute queue.
	await S.admin.locator( '[data-cgc-simulate] select[name=match_id]' ).selectOption( String( S.m.sim2 ) );
	await S.admin.getByRole( 'button', { name: 'Simulate a Wedge result with a wrong margin' } ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'did not match the scores' );
	const bad = await state( S.m.sim2 );
	expect( bad.match.status ).toBe( 'disputed' );
	await expect( S.admin.locator( '[data-cgc-disputes]' ) ).toContainText( 'M5-SIM2' );
} );

test( 'a scorecard with a blank score, or for a match that has not started, is refused and stores nothing', async () => {
	await clock( '2027-05-10 18:00:00' );
	const sides = await sidesOf( S.m.win );
	const gross = a3and2( sides );
	delete gross[ sides.b[ 1 ].player_id ][ 5 ];
	const blank = await probe( 'svc', { call: 'submit', id: String( S.m.win ), user: String( S.t[ 19 ].users.captain ), gross: JSON.stringify( gross ) } );
	expect( blank.code ).toBe( 'cgc_bad_scorecard' );
	expect( blank.message ).toContain( 'hole 5' );
	expect( ( await state( S.m.win ) ).results ).toHaveLength( 0 );

	// The agreed tee time of this match is 20 May.
	const early = await probe( 'svc', { call: 'submit', id: String( S.m.future ), user: String( S.t[ 21 ].users.captain ), gross: JSON.stringify( a3and2( await sidesOf( S.m.future ) ) ) } );
	expect( early.code ).toBe( 'cgc_not_started' );
	expect( ( await state( S.m.future ) ).results ).toHaveLength( 0 );
} );

test( 'the other team cannot dispute once the 48 hours have passed, even before the background job has run', async () => {
	const id = S.m.win;
	const sides = await sidesOf( id );
	await clock( '2027-05-10 18:00:00' );
	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user: String( S.t[ 19 ].users.captain ), gross: JSON.stringify( a3and2( sides ) ) } );
	expect( sent.code ).toBe( 'ok' );
	await clock( '2027-05-12 18:30:00' );
	const late = await probe( 'svc', { call: 'dispute', id: String( id ), user: String( S.t[ 20 ].users.captain ), reason: 'Too late.' } );
	expect( late.code ).toBe( 'cgc_window_closed' );
	expect( ( await state( id ) ).disputes ).toHaveLength( 0 );
	expect( ( await sweep() ).confirmed ).toBeGreaterThanOrEqual( 1 );
	expect( ( await state( id ) ).results[ 0 ].status ).toBe( 'auto_confirmed' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a Wedge winner that the scores recompute as level goes to the dispute queue, and a level card cannot be accepted as the result', async () => {
	const id = S.m.wtie;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 17 ].team, b: S.t[ 18 ].team };
	const captains = [ { cgc_player_id: S.t[ 17 ].players.captain }, { cgc_player_id: S.t[ 18 ].players.captain } ];
	const body = JSON.stringify( payload( null, sides, teams, scorecard( sides, 18 ), { event_id: 'evt_m5_tie', code: 'M5-WTIE', signed: captains, margin: '1 UP' } ) );
	const response = await postWedge( body );
	expect( response.status() ).toBe( 200 );
	expect( ( await response.json() ).status ).toBe( 'disputed' );
	const made = await state( id );
	expect( made.match.status ).toBe( 'disputed' );
	expect( made.disputes[ 0 ].reason ).toContain( 'level' );

	const accept = await probe( 'svc', { call: 'resolve', dispute: String( made.disputes[ 0 ].id ), choice: 'result:' + made.results[ 0 ].id } );
	expect( accept.code ).toBe( 'cgc_no_winner' );
	const ruled = await probe( 'svc', { call: 'resolve', dispute: String( made.disputes[ 0 ].id ), choice: 'rule', winner: String( teams.b ) } );
	expect( ruled.code ).toBe( 'ok' );
	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( Number( done.match.winner_team_id ) ).toBe( teams.b );
	expect( done.match.result_method ).toBe( 'admin_override' );
} );

test( 'a match played on the last day still has 48 hours for its scorecard before the deadline policy runs', async () => {
	const id = S.m.dl;
	const sides = await sidesOf( id );
	// Played 23 May 20:00, deadline 23:59. At 24 May 10:00 the deadline has passed but the 48 hours have not.
	await clock( '2027-05-24 10:00:00' );
	await sweep();
	expect( ( await state( id ) ).match.status ).toBe( 'agreed' );
	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user: String( S.t[ 25 ].users.captain ), gross: JSON.stringify( a3and2( sides ) ) } );
	expect( sent.code ).toBe( 'ok' );
	expect( ( await state( id ) ).match.status ).toBe( 'result_submitted' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a replay needs a new date before a scorecard is accepted', async () => {
	const early = await probe( 'svc', { call: 'submit', id: String( S.m.replay ), user: String( S.t[ 27 ].users.captain ), gross: JSON.stringify( a3and2( await sidesOf( S.m.replay ) ) ) } );
	expect( early.code ).toBe( 'cgc_replay_not_arranged' );
	expect( ( await state( S.m.replay ) ).results ).toHaveLength( 0 );
} );

test( 'a resumed match gets its 48 hours from the resume, not from the first tee time', async () => {
	// Teed off on 20 May 10:00, resumed on 24 May 12:00. Flagged only 48 hours after the resume.
	await clock( '2027-05-25 08:00:00' );
	await sweep();
	expect( ( await state( S.m.resume ) ).events ).not.toContain( 'result_overdue' );
	await clock( '2027-05-26 18:01:00' );
	await sweep();
	expect( ( await state( S.m.resume ) ).events ).toContain( 'result_overdue' );
	// Play resumes again: the old flag no longer stands.
	await probe( 'resumed', { id: String( S.m.resume ) } );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-results' );
	await expect( S.admin.locator( '[data-cgc-overdue] tr[data-match="' + S.m.resume + '"]' ) ).toHaveCount( 0 );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a Wedge event that was saved but never processed is finished by the sweeper, without Wedge sending it again', async () => {
	await clock( '2027-05-10 18:00:00' );
	const id = S.m.stuck;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 31 ].team, b: S.t[ 32 ].team };
	const captains = [ { cgc_player_id: S.t[ 31 ].players.captain }, { cgc_player_id: S.t[ 32 ].players.captain } ];
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_stuck', code: 'M5-STUCK', signed: captains } ) );
	const saved = await S.admin.request.post( '/wp-admin/?cgc_test_m5=stuck&event_id=evt_m5_stuck', { form: { body } } );
	expect( ( await saved.json() ).saved ).toBe( true );
	// Within a minute nothing is touched.
	await sweep();
	expect( ( await state( id ) ).results ).toHaveLength( 0 );
	await clock( '2027-05-10 18:02:00' );
	expect( ( await sweep() ).wedge ).toBeGreaterThanOrEqual( 1 );
	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( done.results ).toHaveLength( 1 );
	const events = await probe( 'events', { prefix: 'evt_m5_stuck' } );
	expect( events.rows[ 0 ].processed_at ).not.toBeNull();
	// The same event arriving now is only acknowledged and keeps its outcome.
	const again = await postWedge( body );
	expect( ( await again.json() ).status ).toBe( 'duplicate' );
	expect( ( await probe( 'events', { prefix: 'evt_m5_stuck' } ) ).rows[ 0 ].error ).toBe( '' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a loser that withdrew while its result waited does not take a place in the Second Chance bracket, and the opponent there gets a walkover', async () => {
	const id = S.m.sc;
	const sides = await sidesOf( id );
	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user: String( S.t[ 33 ].users.captain ), gross: JSON.stringify( a3and2( sides ) ) } );
	expect( sent.code ).toBe( 'ok' );
	const withdrawn = await S.admin.request.get( '/wp-admin/?cgc_test_m4=withdraw&team=' + S.t[ 34 ].team );
	expect( ( await withdrawn.json() ).withdrawn ).toBe( true );
	await clock( '2027-05-12 18:00:00' );
	await sweep();
	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( Number( done.match.winner_team_id ) ).toBe( S.t[ 33 ].team );
	const target = await state( S.m.sct );
	expect( target.match.status ).toBe( 'completed' );
	expect( Number( target.match.winner_team_id ) ).toBe( S.t[ 35 ].team );
	expect( target.match.result_method ).toBe( 'walkover' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'the team says when it finished, and that time (not the tee time or the upload) is kept as the finish', async () => {
	await clock( '2027-05-12 18:00:00' );
	const id = S.m.fin;
	const sides = await sidesOf( id );
	const user = String( S.t[ 36 ].users.captain );
	const gross = JSON.stringify( a3and2( sides ) );
	const future = await probe( 'svc', { call: 'submit', id: String( id ), user, gross, finished: '2027-05-13 10:00:00' } );
	expect( future.code ).toBe( 'cgc_bad_finish' );
	const before = await probe( 'svc', { call: 'submit', id: String( id ), user, gross, finished: '2027-05-09 10:00:00' } );
	expect( before.code ).toBe( 'cgc_bad_finish' );
	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user, gross, finished: '2027-05-11 15:00:00' } );
	expect( sent.code ).toBe( 'ok' );
	const made = await state( id );
	expect( made.match.played_at ).toBe( '2027-05-11 15:00:00' );
	expect( made.results[ 0 ].computed.played_at ).toBe( '2027-05-11 15:00:00' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a Wedge card for a match that is to be replayed is refused until a new date is agreed', async () => {
	const id = S.m.replay;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 27 ].team, b: S.t[ 28 ].team };
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_replay', code: 'M5-REPLAY' } ) );
	const response = await postWedge( body );
	expect( response.status() ).toBe( 409 );
	expect( ( await response.json() ).code ).toBe( 'cgc_replay_not_arranged' );
	expect( ( await state( id ) ).results ).toHaveLength( 0 );
} );

test( 'a saved Wedge card is not overtaken by the deadline forfeit, and a replay card must be sent after the replay started', async () => {
	// The deadline (5 June) has passed and so has the scorecard window; the card arrived a few seconds ago and is not processed yet.
	await clock( '2027-06-06 10:00:00' );
	const id = S.m.pend;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 38 ].team, b: S.t[ 39 ].team };
	const captains = [ { cgc_player_id: S.t[ 38 ].players.captain }, { cgc_player_id: S.t[ 39 ].players.captain } ];
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_pend', code: 'M5-PEND', signed: captains } ) );
	await S.admin.request.post( '/wp-admin/?cgc_test_m5=stuck&event_id=evt_m5_pend', { form: { body } } );
	await sweep();
	expect( ( await state( id ) ).match.status ).toBe( 'agreed' );
	await clock( '2027-06-06 10:02:00' );
	await sweep();
	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( done.match.source ).toBe( 'wedge' );
	expect( done.match.result_method ).toBe( 'regulation' );

	// A replay with a new date: a card sent before that date (the original match) is refused.
	const replay = S.m.replay2;
	const replay_sides = await sidesOf( replay );
	const replay_teams = { a: S.t[ 40 ].team, b: S.t[ 41 ].team };
	const late = JSON.stringify( payload( null, replay_sides, replay_teams, a3and2( replay_sides ), { event_id: 'evt_m5_replay2', code: 'M5-REPLAY2' } ) );
	const refused = await postWedge( late );
	expect( refused.status() ).toBe( 409 );
	expect( ( await refused.json() ).code ).toBe( 'cgc_replay_not_started' );
	expect( ( await state( replay ) ).results ).toHaveLength( 0 );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a match played on its last day is never closed by the deadline on a clock: it waits for its card, however long the round took', async () => {
	// Teed off 23 May 10:00, deadline 23:59. Three days later there is still no card: the organisers are told, nothing is forfeited.
	const id = S.m.long;
	const sides = await sidesOf( id );
	await clock( '2027-05-26 12:00:00' );
	await sweep();
	const waiting = await state( id );
	expect( waiting.match.status ).toBe( 'agreed' );
	expect( waiting.match.result_method ).toBeNull();
	expect( waiting.events ).toContain( 'result_overdue' );
	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user: String( S.t[ 42 ].users.captain ), gross: JSON.stringify( a3and2( sides ) ) } );
	expect( sent.code ).toBe( 'ok' );
	expect( ( await state( id ) ).match.status ).toBe( 'result_submitted' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a handicap change after tee-off does not reach the match: it keeps the handicaps from its start', async () => {
	await clock( '2027-05-10 18:00:00' );
	const id = S.m.frz;
	const captain = S.t[ 44 ].players.captain;
	const before = await probe( 'preview', { id: String( id ) } );
	const strokes = Object.fromEntries( [ ...before.a, ...before.b ].map( ( p ) => [ String( p.player_id ), p.strokes ] ) );
	expect( Object.keys( ( await probe( 'lineups', { id: String( id ) } ) ).strokes ) ).toHaveLength( 0 );
	// The captain's index goes from 10 to 20 after the tee time: live, that would give the captain strokes.
	const changed = await probe( 'reindex', { player: String( captain ), index: '20.0' } );
	expect( changed.code ).toBe( 'ok' );
	expect( changed.index ).toBe( 20 );
	expect( ( await probe( 'lineups', { id: String( id ) } ) ).strokes ).toEqual( strokes );
	const sides = await probe( 'preview', { id: String( id ) } );
	expect( sides.a.find( ( p ) => p.player_id === captain ).strokes ).toBe( strokes[ String( captain ) ] );
	const sent = await probe( 'svc', { call: 'submit', id: String( id ), user: String( S.t[ 44 ].users.captain ), gross: JSON.stringify( a3and2( sides ) ) } );
	expect( sent.code ).toBe( 'ok' );
	expect( ( await state( id ) ).results[ 0 ].computed.players[ captain ].strokes ).toBe( strokes[ String( captain ) ] );
} );

test( 'a saved Wedge card whose match code has spaces around it still holds off the deadline', async () => {
	await clock( '2027-06-21 10:00:00' );
	const id = S.m.pad;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 46 ].team, b: S.t[ 47 ].team };
	const captains = [ { cgc_player_id: S.t[ 46 ].players.captain }, { cgc_player_id: S.t[ 47 ].players.captain } ];
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_pad', code: '  M5-PAD  ', signed: captains, sent_at: '2027-06-21T09:59:00Z' } ) );
	await S.admin.request.post( '/wp-admin/?cgc_test_m5=stuck&event_id=evt_m5_pad', { form: { body } } );
	// Nobody proposed dates, so without the card the deadline would be a double forfeit.
	await sweep();
	expect( ( await state( id ) ).match.status ).toBe( 'proposing' );
	await clock( '2027-06-21 10:02:00' );
	await sweep();
	const done = await state( id );
	expect( done.match.status ).toBe( 'completed' );
	expect( done.match.source ).toBe( 'wedge' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a replay card counts only when its players signed off after the replay tee time', async () => {
	await clock( '2027-05-20 18:00:00' );
	const id = S.m.replay2;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 40 ].team, b: S.t[ 41 ].team };
	const signedAt = ( at ) => [ { cgc_player_id: S.t[ 40 ].players.captain, at }, { cgc_player_id: S.t[ 41 ].players.captain, at } ];
	// The original round's card, sent late: sent after the new tee time, but signed off ten days before it.
	const old = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_rp_old', code: 'M5-REPLAY2', signed: signedAt( '2027-05-10T15:00:00Z' ), sent_at: '2027-05-20T17:00:00Z' } ) );
	const refused = await postWedge( old );
	expect( refused.status() ).toBe( 409 );
	expect( ( await refused.json() ).code ).toBe( 'cgc_replay_not_started' );
	expect( ( await state( id ) ).results ).toHaveLength( 0 );
	const fresh = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_rp_new', code: 'M5-REPLAY2', signed: signedAt( '2027-05-20T16:00:00Z' ), sent_at: '2027-05-20T17:00:00Z' } ) );
	const accepted = await postWedge( fresh );
	expect( accepted.status() ).toBe( 200 );
	expect( ( await accepted.json() ).status ).toBe( 'confirmed' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a Wedge card whose match could not be read at the final save is tried again, not rejected', async () => {
	await clock( '2027-05-10 18:00:00' );
	const id = S.m.rd;
	const sides = await sidesOf( id );
	const teams = { a: S.t[ 48 ].team, b: S.t[ 49 ].team };
	const captains = [ { cgc_player_id: S.t[ 48 ].players.captain }, { cgc_player_id: S.t[ 49 ].players.captain } ];
	const body = JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_rd', code: 'M5-RD', signed: captains } ) );
	const signed = await sign( body );
	// The read of the match under the lock fails once, as a dropped database connection would.
	const res = await S.anon.post( HOOK + '?cgc_test_break=' + encodeURIComponent( 'cgc_matches WHERE id = ' + id + ' AND' ), {
		headers: { 'content-type': 'application/json', 'x-cgc-timestamp': signed.timestamp, 'x-cgc-signature': signed.signature },
		data: body,
	} );
	expect( res.status() ).toBe( 503 );
	const row = ( await probe( 'events', { prefix: 'evt_m5_rd' } ) ).rows[ 0 ];
	expect( row.error || '' ).toBe( '' );
	expect( row.processed_at ).toBeNull();
	expect( ( await state( id ) ).match.status ).toBe( 'agreed' );
	await clock( '2027-05-10 18:02:00' );
	await sweep();
	expect( ( await state( id ) ).match.status ).toBe( 'completed' );
	await clock( '2027-05-10 18:00:00' );
} );

test( 'a Wedge card that does not finish the match is refused and stores no handicaps; the card that does stores the strokes it used', async () => {
	await clock( '2027-05-10 18:00:00' );
	const id = S.m.nos;
	const sides = await probe( 'preview', { id: String( id ) } );
	const teams = { a: S.t[ 50 ].team, b: S.t[ 51 ].team };
	// One up after ten holes: not finished.
	const short = scorecard( sides, 10, { b_behind: [ 1 ] } );
	const refused = await postWedge( JSON.stringify( payload( null, sides, teams, short, { event_id: 'evt_m5_nos', code: 'M5-NOS', margin: '1 UP' } ) ) );
	expect( refused.status() ).toBe( 422 );
	expect( Object.keys( ( await probe( 'lineups', { id: String( id ) } ) ).strokes ) ).toHaveLength( 0 );
	const accepted = await postWedge( JSON.stringify( payload( null, sides, teams, a3and2( sides ), { event_id: 'evt_m5_nos2', code: 'M5-NOS' } ) ) );
	expect( accepted.status() ).toBe( 200 );
	const kept = await probe( 'lineups', { id: String( id ) } );
	for ( const player of [ ...sides.a, ...sides.b ] ) {
		expect( kept.strokes[ String( player.player_id ) ] ).toBe( player.strokes );
	}
	expect( kept.si ).toEqual( SIS );
} );

test( 'each match gets its own missing-card check, even while another match has one waiting', async () => {
	await clock( '2027-05-10 18:00:00' );
	const ids = [ S.m.future, S.m.fut2 ].join( ',' );
	const counts = await probe( 'jobs', { ids } );
	// Both matches have a check waiting: the first one's job does not stop the second from getting its own.
	expect( counts[ String( S.m.future ) ] ).toBeGreaterThanOrEqual( 1 );
	expect( counts[ String( S.m.fut2 ) ] ).toBe( 1 );
	// Scheduling again adds nothing.
	expect( await probe( 'jobs', { ids } ) ).toEqual( counts );
} );
