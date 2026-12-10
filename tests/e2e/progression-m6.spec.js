const { test, expect } = require( '@playwright/test' );
const { PHP_PROBLEM } = require( './helpers' );

// M6: auto-advance, the first-played-match drop, the bye policies, home team by finish time, overrides and
// disqualification, on a real WordPress site. Groups are built with the real bracket engine by the test-only probe
// (tests/e2e/m6-probe.php.txt). Time is the demo clock, so every date is a fixed 2027 date.
test.describe.configure( { mode: 'serial' } );

const S = {};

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
	const query = new URLSearchParams( { cgc_test_m6: mode, ...params } );
	const response = await S.admin.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

const seed = ( tag, n, policy ) => probe( 'seed', { tag, n: String( n ), policy } );
const state = ( group ) => probe( 'state', { group: String( group ) } );
const finish = ( match, winner, at = '', method = 'regulation' ) => probe( 'finish', { match: String( match ), winner: String( winner ), at, method } );

// The match of a bracket, round and slot in a state dump.
const find = ( s, bracket, round, slot ) => s.matches.find( ( m ) => m.bracket === bracket && +m.round_no === round && +m.slot === slot );
const round = ( s, bracket, no ) => s.matches.filter( ( m ) => m.bracket === bracket && +m.round_no === no );
const byId = ( s, id ) => s.matches.find( ( m ) => +m.id === +id );
const teamIn = ( m ) => [ m.team_a_id, m.team_b_id ].filter( Boolean ).map( Number );
const events = ( s, id, kind ) => s.events.filter( ( e ) => +e.match_id === +id && e.kind === kind ).map( ( e ) => JSON.parse( e.payload_json ) );

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

test.beforeAll( async ( { browser, baseURL } ) => {
	test.setTimeout( 300000 );
	const context = await browser.newContext( { baseURL } );
	S.admin = await context.newPage();
	await login( S.admin, process.env.WP_ADMIN_USER || 'admin', process.env.WP_ADMIN_PASS || 'admin' );
	await probe( 'clean' );
	await probe( 'clock', { now: '2027-05-10 12:00:00' } );
} );

test.afterAll( async () => {
	await probe( 'clean' );
} );

test( 'late_entry: a bye team that loses in Round 2 lands in a reserved 2nd Chance Round 2 place', async () => {
	test.setTimeout( 300000 );
	const s0 = await seed( 'ue', 24, 'late_entry' );
	expect( s0.ok ).toBe( true );
	S.g = s0.group;
	// 24 teams: 8 byes, 8 played Round 1 matches, 4 matches of 2nd Chance Round 1 and 4 of Round 2, with 4 places kept free.
	expect( round( s0, 'main', 1 ).filter( ( m ) => m.status === 'bye' ) ).toHaveLength( 8 );
	expect( round( s0, 'second_chance', 1 ) ).toHaveLength( 4 );
	expect( round( s0, 'second_chance', 2 ) ).toHaveLength( 4 );
	S.byeTeams = round( s0, 'main', 2 ).map( ( m ) => teamIn( m )[ 0 ] );
	expect( S.byeTeams ).toHaveLength( 8 );

	// Play the 8 Round 1 matches: team A wins each.
	let i = 0;
	for ( const m of round( s0, 'main', 1 ).filter( ( x ) => x.status === 'open' ) ) {
		i++;
		const done = await finish( m.id, m.team_a_id, '2027-05-10 10:0' + i + ':00' );
		expect( done.error ).toBeUndefined();
	}
	const s1 = await state( S.g );
	for ( const m of round( s1, 'second_chance', 1 ) ) {
		expect( teamIn( m ) ).toHaveLength( 2 );
		expect( m.status ).toBe( 'open' );
	}
	// Round 2 is every bye team against a Round 1 winner. A bye is not a finished match, so the home team is a recorded random pick.
	const r2 = round( s1, 'main', 2 );
	expect( r2.every( ( m ) => m.status === 'open' && teamIn( m ).length === 2 ) ).toBe( true );
	const homeEvents = events( s1, r2[ 0 ].id, 'home_set' );
	expect( homeEvents ).toHaveLength( 1 );
	expect( homeEvents[ 0 ].method ).toBe( 'random' );
	expect( [ ...teamIn( r2[ 0 ] ) ] ).toContain( +r2[ 0 ].home_team_id );
	S.r2 = r2.map( ( m ) => ( { id: m.id, a: m.team_a_id, b: m.team_b_id } ) );
	S.r2bye = S.r2.map( ( m ) => ( S.byeTeams.includes( +m.a ) ? m.a : m.b ) );
	S.r2win = S.r2.map( ( m, k ) => ( +m.a === +S.r2bye[ k ] ? m.b : m.a ) );

	// The first four bye teams lose in Round 2.
	for ( let k = 0; k < 4; k++ ) {
		const done = await finish( S.r2[ k ].id, S.r2win[ k ], '2027-05-20 10:0' + k + ':00' );
		expect( done.error ).toBeUndefined();
	}
	const s2 = await state( S.g );
	const sc2 = round( s2, 'second_chance', 2 );
	const late = sc2.flatMap( teamIn );
	for ( let k = 0; k < 4; k++ ) {
		expect( late ).toContain( +S.r2bye[ k ] );
	}
	expect( late ).toHaveLength( 4 );
	// The four late entrants share the two matches that no 2nd Chance Round 1 match feeds, and those open at once.
	const filled = sc2.filter( ( m ) => teamIn( m ).length === 2 );
	expect( filled ).toHaveLength( 2 );
	expect( filled.every( ( m ) => m.status === 'open' ) ).toBe( true );
	// The winners of those four Round 2 matches moved on to Round 3.
	for ( let k = 0; k < 4; k++ ) {
		expect( teamIn( byId( s2, S.r2[ k ].id ) ) ).toContain( +S.r2win[ k ] );
		expect( round( s2, 'main', 3 ).flatMap( teamIn ) ).toContain( +S.r2win[ k ] );
	}
} );

test( 'overflow: the fifth bye loser raises an admin decision and nothing in that match advances', async () => {
	const s0 = await state( S.g );
	const r3Before = round( s0, 'main', 3 ).flatMap( teamIn ).length;
	const done = await finish( S.r2[ 4 ].id, S.r2win[ 4 ], '2027-05-20 11:00:00' );
	expect( done.error ).toBeUndefined();
	const s1 = await state( S.g );
	const m = byId( s1, S.r2[ 4 ].id );
	expect( m.status ).toBe( 'completed' );
	expect( m.advance_state ).toBe( 'overflow' );
	expect( +m.loser_team_id ).toBe( +S.r2bye[ 4 ] );
	// Auto-advance is blocked: neither team moved, and 2nd Chance Round 2 is unchanged.
	expect( round( s1, 'main', 3 ).flatMap( teamIn ) ).toHaveLength( r3Before );
	expect( round( s1, 'second_chance', 2 ).flatMap( teamIn ) ).not.toContain( +S.r2bye[ 4 ] );
	expect( events( s1, m.id, 'advance_held' )[ 0 ].reason ).toBe( 'overflow' );
	// Approving it as an ordinary hold is refused: it needs a decision.
	expect( ( await probe( 'approve', { match: String( m.id ) } ) ).error ).toBeTruthy();

	// The Progression screen lists it, and the organiser decides there.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-progression' );
	await noPhpProblems( S.admin );
	const card = S.admin.locator( '[data-overflow="' + m.id + '"]' );
	await expect( card ).toBeVisible();
	await card.locator( 'select[name="decision"]' ).selectOption( 'eliminate' );
	await card.locator( 'input[name="reason"]' ).fill( 'Accepting the missed guarantee for this team' );
	await card.locator( 'button[type="submit"]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Decision saved' );
	const s2 = await state( S.g );
	expect( byId( s2, m.id ).advance_state ).toBe( '' );
	expect( round( s2, 'main', 3 ).flatMap( teamIn ) ).toContain( +S.r2win[ 4 ] );
	const audit = await probe( 'audit', { match: String( m.id ), action: 'match.overflow_decision' } );
	expect( audit.rows ).toHaveLength( 1 );
	expect( JSON.parse( audit.rows[ 0 ].before_json ).advance_state ).toBe( 'overflow' );
} );

test( 'overflow decisions: a guarantee match, a play-in, and a decision needs a reason and a real opponent', async () => {
	await finish( S.r2[ 5 ].id, S.r2win[ 5 ], '2027-05-20 12:00:00' );
	let s = await state( S.g );
	expect( byId( s, S.r2[ 5 ].id ).advance_state ).toBe( 'overflow' );
	expect( ( await probe( 'decide', { match: String( S.r2[ 5 ].id ), decision: 'eliminate', reason: '' } ) ).error ).toMatch( /reason/i );
	expect( ( await probe( 'decide', { match: String( S.r2[ 5 ].id ), decision: 'play_in', opponent: '999999', reason: 'x' } ) ).error ).toBeTruthy();
	s = await state( S.g );
	expect( byId( s, S.r2[ 5 ].id ).advance_state ).toBe( 'overflow' ); // Nothing changed.

	// A guarantee match for the sixth team against another team in the group.
	const opponent = s.teams.find( ( t ) => ! teamIn( byId( s, S.r2[ 5 ].id ) ).includes( +t.id ) && ! S.byeTeams.includes( +t.id ) ).id;
	const g = await probe( 'decide', { match: String( S.r2[ 5 ].id ), decision: 'guarantee', opponent: String( opponent ), reason: 'Guarantee match for the bye team' } );
	expect( g.error ).toBeUndefined();
	s = await state( S.g );
	const guarantee = s.matches.find( ( m ) => m.bracket === 'guarantee' );
	expect( guarantee.status ).toBe( 'open' );
	expect( teamIn( guarantee ).sort() ).toEqual( [ +S.r2bye[ 5 ], +opponent ].sort() );
	expect( guarantee.next_match_id ).toBeNull(); // It qualifies nobody.
	expect( round( s, 'main', 3 ).flatMap( teamIn ) ).toContain( +S.r2win[ 5 ] );

	// A play-in for the seventh team against a team waiting in 2nd Chance Round 2.
	await finish( S.r2[ 6 ].id, S.r2win[ 6 ], '2027-05-20 13:00:00' );
	s = await state( S.g );
	expect( byId( s, S.r2[ 6 ].id ).advance_state ).toBe( 'overflow' );
	const waiting = round( s, 'second_chance', 2 ).find( ( m ) => m.status === 'open' );
	const target = teamIn( waiting )[ 0 ];
	const p = await probe( 'decide', { match: String( S.r2[ 6 ].id ), decision: 'play_in', opponent: String( target ), reason: 'Play-in inside the Round 2 window' } );
	expect( p.error ).toBeUndefined();
	s = await state( S.g );
	const playIn = s.matches.find( ( m ) => m.bracket === 'second_chance' && +m.round_no === 2 && m.code.endsWith( '-PI' ) );
	expect( teamIn( playIn ).sort() ).toEqual( [ +S.r2bye[ 6 ], +target ].sort() );
	expect( +playIn.next_match_id ).toBe( +waiting.id ); // The winner takes the place of the team that now plays in.
	const home = byId( s, waiting.id );
	expect( teamIn( home ) ).not.toContain( +target );
	expect( home.status ).toBe( 'pending_opponent' );

	// The last bye team wins its match: nothing drops and nothing is held.
	await finish( S.r2[ 7 ].id, S.r2bye[ 7 ], '2027-05-20 14:00:00' );
	s = await state( S.g );
	expect( byId( s, S.r2[ 7 ].id ).advance_state ).toBe( '' );
	expect( round( s, 'main', 3 ).flatMap( teamIn ) ).toContain( +S.r2bye[ 7 ] );
} );

test( 'late_entry: a place nobody took is dropped once Round 2 is finished, and the opponent walks over', async () => {
	const s0 = await seed( 'rs', 6, 'late_entry' );
	const g = s0.group;
	// 6 teams: 2 byes, so one 2nd Chance Round 2 place is kept free for a late entry.
	expect( round( s0, 'second_chance', 1 ) ).toHaveLength( 1 );
	const r1 = round( s0, 'main', 1 ).filter( ( m ) => m.status === 'open' );
	expect( r1 ).toHaveLength( 2 );
	for ( const m of r1 ) {
		await finish( m.id, m.team_a_id, '2027-05-10 10:00:00' );
	}
	let s = await state( g );
	for ( const m of round( s, 'main', 2 ) ) {
		// The bye team beats the Round 1 winner.
		const bye = teamIn( m ).find( ( t ) => ! r1.some( ( x ) => +x.team_a_id === t ) );
		await finish( m.id, bye, '2027-05-20 10:00:00' );
	}
	s = await state( g );
	expect( round( s, 'main', 2 ).every( ( m ) => m.status === 'completed' && m.advance_state === '' ) ).toBe( true );
	// The 2nd Chance Round 1 match is played last: its winner meets an empty reserved place and walks over.
	const sc1 = round( s, 'second_chance', 1 )[ 0 ];
	await finish( sc1.id, sc1.team_a_id, '2027-06-01 10:00:00' );
	s = await state( g );
	const sc2 = round( s, 'second_chance', 2 )[ 0 ];
	expect( sc2.status ).toBe( 'completed' );
	expect( sc2.result_method ).toBe( 'walkover' );
	expect( +sc2.winner_team_id ).toBe( +sc1.team_a_id );
} );

test( 'the earlier finisher is home next round; a tie is a random pick that is recorded', async () => {
	const s0 = await seed( 'hm', 8, 'exact_size' );
	S.hm = s0.group;
	const r1 = round( s0, 'main', 1 );
	await finish( r1[ 0 ].id, r1[ 0 ].team_a_id, '2027-05-10 10:00:00' );
	await finish( r1[ 1 ].id, r1[ 1 ].team_a_id, '2027-05-11 10:00:00' );
	let s = await state( S.hm );
	let r2 = round( s, 'main', 2 );
	expect( +r2[ 0 ].home_team_id ).toBe( +r1[ 0 ].team_a_id );
	expect( events( s, r2[ 0 ].id, 'home_set' )[ 0 ].method ).toBe( 'earlier' );
	// Played the other way round, the other team is home.
	await finish( r1[ 3 ].id, r1[ 3 ].team_a_id, '2027-05-12 10:00:00' );
	await finish( r1[ 2 ].id, r1[ 2 ].team_a_id, '2027-05-13 10:00:00' );
	s = await state( S.hm );
	r2 = round( s, 'main', 2 );
	expect( +r2[ 1 ].home_team_id ).toBe( +r1[ 3 ].team_a_id );
	// A tie (the same finish time) is random, and the pick is recorded.
	const t0 = await seed( 'tie', 4, 'exact_size' );
	const f = round( t0, 'main', 1 );
	await finish( f[ 0 ].id, f[ 0 ].team_a_id, '2027-05-10 10:00:00' );
	await finish( f[ 1 ].id, f[ 1 ].team_a_id, '2027-05-10 10:00:00' );
	const t1 = await state( t0.group );
	const final = round( t1, 'main', 2 )[ 0 ];
	const picked = events( t1, final.id, 'home_set' );
	expect( picked ).toHaveLength( 1 );
	expect( picked[ 0 ].method ).toBe( 'random' );
	expect( teamIn( final ) ).toContain( +final.home_team_id );
} );

test( 'an override re-cascades unplayed matches, keeps an audit trail, and flags a later match that was played', async () => {
	let s = await state( S.hm );
	const r1 = round( s, 'main', 1 );
	const r2m1 = round( s, 'main', 2 )[ 0 ];
	const w1 = +r1[ 0 ].team_a_id;
	const b1 = +r1[ 0 ].team_b_id;
	const w2 = +r1[ 1 ].team_a_id;
	// A reason is required, and nothing changes without one.
	expect( ( await probe( 'override', { match: String( r1[ 0 ].id ), method: 'admin_decision', winner: String( b1 ), reason: '' } ) ).error ).toMatch( /reason/i );
	expect( ( await probe( 'override', { match: String( r1[ 0 ].id ), method: 'admin_decision', winner: '999999', reason: 'x' } ) ).error ).toBeTruthy();
	s = await state( S.hm );
	expect( teamIn( byId( s, r2m1.id ) ).sort() ).toEqual( [ w1, w2 ].sort() );

	const ov = await probe( 'override', { match: String( r1[ 0 ].id ), method: 'admin_decision', winner: String( b1 ), reason: 'Scorecard showed the other team won' } );
	expect( ov.error ).toBeUndefined();
	expect( ov.flagged ).toEqual( [] );
	s = await state( S.hm );
	// The unplayed Round 2 match now has the new winner, and the 2nd Chance place holds the new loser.
	expect( teamIn( byId( s, r2m1.id ) ).sort() ).toEqual( [ b1, w2 ].sort() );
	expect( byId( s, r2m1.id ).status ).toBe( 'open' );
	expect( +byId( s, r1[ 0 ].id ).winner_team_id ).toBe( b1 );
	expect( byId( s, r1[ 0 ].id ).result_method ).toBe( 'admin_override' );
	const sc1 = round( s, 'second_chance', 1 )[ 0 ];
	expect( teamIn( sc1 ) ).toContain( w1 );
	expect( teamIn( sc1 ) ).not.toContain( b1 );
	const audit = await probe( 'audit', { match: String( r1[ 0 ].id ) } );
	expect( audit.rows ).toHaveLength( 1 );
	expect( audit.rows[ 0 ].reason ).toBe( 'Scorecard showed the other team won' );
	expect( +JSON.parse( audit.rows[ 0 ].before_json ).winner_team_id ).toBe( w1 );
	expect( +JSON.parse( audit.rows[ 0 ].after_json ).winner_team_id ).toBe( b1 );

	// The Round 2 match is played, then the Round 1 result is changed again: the played match is flagged and not rewritten.
	await finish( r2m1.id, b1, '2027-05-20 10:00:00' );
	const again = await probe( 'override', { match: String( r1[ 0 ].id ), method: 'walkover', winner: String( w1 ), reason: 'Walkover ruling after an appeal' } );
	expect( again.error ).toBeUndefined();
	expect( again.flagged ).toEqual( [ +r2m1.id ] );
	s = await state( S.hm );
	expect( teamIn( byId( s, r2m1.id ) ).sort() ).toEqual( [ b1, w2 ].sort() );
	expect( byId( s, r2m1.id ).status ).toBe( 'completed' );
	expect( events( s, r2m1.id, 'override_flag' ) ).toHaveLength( 1 );
	// Same winner and method again is refused.
	expect( ( await probe( 'override', { match: String( r1[ 0 ].id ), method: 'walkover', winner: String( w1 ), reason: 'again' } ) ).error ).toBeTruthy();

	// The flag is on the Progression screen and can be marked as looked at.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-progression' );
	await noPhpProblems( S.admin );
	const flag = S.admin.locator( '[data-flag="' + r2m1.id + '"]' );
	await expect( flag ).toBeVisible();
	await flag.locator( 'input[name="reason"]' ).fill( 'Checked with the teams, result stands' );
	await flag.locator( 'button[type="submit"]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'looked at' );
	await expect( S.admin.locator( '[data-flag="' + r2m1.id + '"]' ) ).toHaveCount( 0 );
} );

test( 'an override moves the new winner through the automatic walkovers the old winner had and takes the old winner out', async () => {
	const t = await seed( 'aw', 8, 'exact_size' );
	const r1 = round( t, 'main', 1 );
	const m = r1[ 0 ];
	const r2a = byId( t, m.next_match_id );
	const final = byId( t, r2a.next_match_id );
	const sibling = r1.find( ( x ) => +x.next_match_id === +r2a.id && +x.id !== +m.id );
	const r2b = round( t, 'main', 2 ).find( ( x ) => +x.id !== +r2a.id );
	const old = +m.team_a_id;
	const neu = +m.team_b_id;
	// The other three Round 1 matches end as double forfeits, so neither the Round 2 match nor the final can ever get a second team.
	for ( const x of r1.filter( ( y ) => +y.id !== +m.id ) ) {
		expect( ( await finish( x.id, 0, '', 'double_forfeit' ) ).error ).toBeUndefined();
	}
	let s = await state( t.group );
	expect( byId( s, r2b.id ).result_method ).toBe( 'double_forfeit' );
	expect( byId( s, sibling.id ).result_method ).toBe( 'double_forfeit' );
	// The old winner walks over in Round 2 and again in the final.
	await finish( m.id, old, '2027-05-10 10:00:00' );
	s = await state( t.group );
	for ( const id of [ r2a.id, final.id ] ) {
		expect( byId( s, id ).status ).toBe( 'completed' );
		expect( byId( s, id ).result_method ).toBe( 'walkover' );
		expect( +byId( s, id ).winner_team_id ).toBe( old );
	}

	const ov = await probe( 'override', { match: String( m.id ), method: 'admin_decision', winner: String( neu ), reason: 'Scorecard re-checked: the other team won' } );
	expect( ov.error ).toBeUndefined();
	expect( ov.flagged ).toEqual( [] );
	s = await state( t.group );
	// Nobody played those walkovers: the new winner gets them, and the old winner is no longer in either match.
	for ( const id of [ r2a.id, final.id ] ) {
		const x = byId( s, id );
		expect( x.status ).toBe( 'completed' );
		expect( x.result_method ).toBe( 'walkover' );
		expect( +x.winner_team_id ).toBe( neu );
		expect( teamIn( x ) ).toEqual( [ neu ] );
		expect( events( s, id, 'walkover_reopened' ) ).toHaveLength( 1 );
		expect( events( s, id, 'override_flag' ) ).toHaveLength( 0 );
	}
	// The old winner lost a played match, so it drops to the 2nd Chance Bracket.
	expect( round( s, 'second_chance', 1 ).flatMap( teamIn ) ).toContain( old );
	expect( round( s, 'second_chance', 1 ).flatMap( teamIn ) ).not.toContain( neu );
	const audit = await probe( 'audit', { match: String( m.id ) } );
	// The old loser had walked over in the 2nd Chance Bracket the same way, so those matches are reopened too.
	expect( JSON.parse( audit.rows[ 0 ].after_json ).reopened_match_ids.map( Number ) ).toEqual( expect.arrayContaining( [ +r2a.id, +final.id ] ) );
} );

test( 'a walkover between two real teams is a real result: an override flags it and leaves it alone', async () => {
	const t = await seed( 'rw', 8, 'exact_size' );
	const r1 = round( t, 'main', 1 );
	const m = r1[ 0 ];
	const r2a = byId( t, m.next_match_id );
	const sibling = r1.find( ( x ) => +x.next_match_id === +r2a.id && +x.id !== +m.id );
	const old = +m.team_a_id;
	await finish( m.id, old, '2027-05-10 10:00:00' );
	await finish( sibling.id, sibling.team_a_id, '2027-05-11 10:00:00' );
	// The other team missed the scheduling deadline.
	await finish( r2a.id, old, '', 'walkover' );
	let s = await state( t.group );
	expect( +byId( s, r2a.id ).loser_team_id ).toBe( +sibling.team_a_id );

	const ov = await probe( 'override', { match: String( m.id ), method: 'admin_decision', winner: String( m.team_b_id ), reason: 'Scorecard re-checked: the other team won' } );
	expect( ov.error ).toBeUndefined();
	expect( ov.flagged ).toEqual( [ +r2a.id ] );
	s = await state( t.group );
	const x = byId( s, r2a.id );
	expect( x.status ).toBe( 'completed' );
	expect( +x.winner_team_id ).toBe( old );
	expect( teamIn( x ).sort() ).toEqual( [ old, +sibling.team_a_id ].sort() );
	expect( events( s, r2a.id, 'override_flag' ) ).toHaveLength( 1 );
	expect( events( s, r2a.id, 'walkover_reopened' ) ).toHaveLength( 0 );
} );

test( 'the override drawer sets a winner and method with a reason', async () => {
	const t = await seed( 'ui', 4, 'exact_size' );
	const m = round( t, 'main', 1 )[ 0 ];
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-progression' );
	await noPhpProblems( S.admin );
	const drawer = S.admin.locator( '[data-cgc-drawer]' );
	await expect( drawer ).toBeHidden();
	await S.admin.locator( '[data-cgc-override][data-match="' + m.id + '"]' ).click();
	await expect( drawer ).toBeVisible();
	await expect( drawer ).toContainText( m.code );
	// The drawer sits above its dark cover whatever the theme does, or Save cannot be clicked.
	const above = await S.admin.evaluate( () => [ '[data-cgc-drawer]', '[data-cgc-scrim]' ].map( ( s ) => Number( getComputedStyle( document.querySelector( s ) ).zIndex ) ) );
	expect( above[ 0 ] ).toBeGreaterThan( above[ 1 ] );
	// A double forfeit has no winner, so the winner field goes away.
	await drawer.locator( '[data-cgc-drawer-method]' ).selectOption( 'double_forfeit' );
	await expect( drawer.locator( '[data-cgc-drawer-winner-field]' ) ).toBeHidden();
	await drawer.locator( '[data-cgc-drawer-method]' ).selectOption( 'coin_toss' );
	await expect( drawer.locator( '[data-cgc-drawer-winner-field]' ) ).toBeVisible();
	await expect( drawer.locator( '[data-cgc-drawer-winner] option' ) ).toHaveCount( 2 );
	await drawer.locator( '[data-cgc-drawer-winner]' ).selectOption( String( m.team_b_id ) );
	await drawer.locator( 'textarea[name="reason"]' ).fill( 'Both captains agreed to toss a coin' );
	await drawer.locator( 'button[type="submit"]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Result changed' );
	const s = await state( t.group );
	const done = byId( s, m.id );
	expect( done.status ).toBe( 'completed' );
	expect( done.result_method ).toBe( 'coin_toss' );
	expect( +done.winner_team_id ).toBe( +m.team_b_id );
	// A coin toss is not a played match, so the loser does not drop to the 2nd Chance Bracket.
	expect( round( s, 'second_chance', 1 ).flatMap( teamIn ) ).toHaveLength( 0 );
	expect( round( s, 'main', 2 ).flatMap( teamIn ) ).toContain( +m.team_b_id );
} );

test( 'with Auto-advance winners off, a result waits for approval', async () => {
	const t = await seed( 'aa', 4, 'exact_size' );
	const m = round( t, 'main', 1 )[ 0 ];
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-progression' );
	await S.admin.locator( 'select[name="auto_advance"]' ).selectOption( '0' );
	await S.admin.locator( '[data-cgc-setting] button[type="submit"]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Saved' );
	expect( ( await probe( 'setting', { on: '0' } ) ).auto_advance ).toBe( false );
	await finish( m.id, m.team_a_id, '2027-05-10 10:00:00' );
	let s = await state( t.group );
	expect( byId( s, m.id ).advance_state ).toBe( 'held' );
	expect( round( s, 'main', 2 ).flatMap( teamIn ) ).toHaveLength( 0 );
	expect( round( s, 'second_chance', 1 ).flatMap( teamIn ) ).toHaveLength( 0 );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-progression' );
	await expect( S.admin.locator( '[data-held="' + m.id + '"]' ) ).toBeVisible();
	await S.admin.locator( '[data-held="' + m.id + '"] button[type="submit"]' ).click();
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'approved' );
	s = await state( t.group );
	expect( byId( s, m.id ).advance_state ).toBe( '' );
	expect( round( s, 'main', 2 ).flatMap( teamIn ) ).toContain( +m.team_a_id );
	expect( round( s, 'second_chance', 1 ).flatMap( teamIn ) ).toContain( +m.team_b_id );
	await probe( 'setting', { on: '1' } );
} );

test( 'changing Auto-advance winners writes an audit entry with the value before and after', async () => {
	await probe( 'setting', { on: '1' } );
	const start = ( await probe( 'setting_audit' ) ).last;
	const save = async ( value ) => {
		await S.admin.goto( '/wp-admin/admin.php?page=cgc-progression' );
		await S.admin.locator( 'select[name="auto_advance"]' ).selectOption( value );
		await S.admin.locator( '[data-cgc-setting] button[type="submit"]' ).click();
		await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Saved' );
	};
	await save( '0' );
	let rows = ( await probe( 'setting_audit', { after: String( start ) } ) ).rows;
	expect( rows ).toHaveLength( 1 );
	expect( rows[ 0 ].entity_type ).toBe( 'settings' );
	expect( JSON.parse( rows[ 0 ].before_json ) ).toEqual( { auto_advance: true } );
	expect( JSON.parse( rows[ 0 ].after_json ) ).toEqual( { auto_advance: false } );
	// Saving the same value again is not a change, so nothing more is written.
	await save( '0' );
	expect( ( await probe( 'setting_audit', { after: String( start ) } ) ).rows ).toHaveLength( 1 );
	await save( '1' );
	rows = ( await probe( 'setting_audit', { after: String( start ) } ) ).rows;
	expect( rows ).toHaveLength( 2 );
	expect( JSON.parse( rows[ 1 ].after_json ) ).toEqual( { auto_advance: true } );
} );

test( 'disqualifying a team forfeits its matches and the opponent moves on', async () => {
	const t = await seed( 'dq', 8, 'exact_size' );
	const r1 = round( t, 'main', 1 );
	// Seed 1 wins and waits in Round 2; then it is disqualified before its opponent is known.
	await finish( r1[ 0 ].id, r1[ 0 ].team_a_id, '2027-05-10 10:00:00' );
	expect( ( await probe( 'dq', { team: String( r1[ 0 ].team_a_id ), reason: '' } ) ).error ).toMatch( /reason/i );
	const dq = await probe( 'dq', { team: String( r1[ 0 ].team_a_id ), reason: 'Breach of the handicap rules' } );
	expect( dq.error ).toBeUndefined();
	let s = await state( t.group );
	expect( s.teams.find( ( x ) => +x.id === +r1[ 0 ].team_a_id ).status ).toBe( 'dq' );
	expect( teamIn( round( s, 'main', 2 )[ 0 ] ) ).not.toContain( +r1[ 0 ].team_a_id );
	// The next team to finish in that half walks over the vacant place.
	await finish( r1[ 1 ].id, r1[ 1 ].team_a_id, '2027-05-11 10:00:00' );
	s = await state( t.group );
	const r2 = round( s, 'main', 2 )[ 0 ];
	expect( r2.status ).toBe( 'completed' );
	expect( +r2.winner_team_id ).toBe( +r1[ 1 ].team_a_id );
	// An unplayed match of a disqualified team ends as a forfeit for the opponent.
	const out = await probe( 'dq', { team: String( r1[ 2 ].team_a_id ), reason: 'Ineligible player' } );
	expect( out.forfeits ).toBe( 1 );
	s = await state( t.group );
	const forfeited = byId( s, r1[ 2 ].id );
	expect( forfeited.result_method ).toBe( 'forfeit' );
	expect( +forfeited.winner_team_id ).toBe( +r1[ 2 ].team_b_id );
	expect( round( s, 'main', 2 ).flatMap( teamIn ) ).toContain( +r1[ 2 ].team_b_id );
	// A forfeit is not a played match: the disqualified team is not sent to 2nd Chance.
	expect( round( s, 'second_chance', 1 ).flatMap( teamIn ) ).not.toContain( +r1[ 2 ].team_a_id );
} );

test( 'r1_losers_only warns that the two-match guarantee is missed', async () => {
	const t = await seed( 'r1', 6, 'r1_losers_only' );
	const r1 = round( t, 'main', 1 ).filter( ( m ) => m.status === 'open' );
	for ( const m of r1 ) {
		await finish( m.id, m.team_a_id, '2027-05-10 10:00:00' );
	}
	let s = await state( t.group );
	const m = round( s, 'main', 2 )[ 0 ];
	const bye = teamIn( m ).find( ( x ) => ! r1.some( ( y ) => +y.team_a_id === x ) );
	const other = teamIn( m ).find( ( x ) => x !== bye );
	await finish( m.id, other, '2027-05-20 10:00:00' );
	s = await state( t.group );
	// Only Round 1 losers drop: the bye team that lost its first match is out, and not in 2nd Chance Round 2.
	expect( round( s, 'second_chance', 2 ).flatMap( teamIn ) ).not.toContain( bye );
	expect( ( await probe( 'misses' ) ).misses.filter( ( x ) => +x.group_id === +t.group ) ).toHaveLength( 1 );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-progression' );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-cgc-guarantee-miss]' ).first() ).toContainText( 'two-match guarantee' );
} );
