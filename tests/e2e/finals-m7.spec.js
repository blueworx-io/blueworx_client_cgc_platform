const { test, expect } = require( '@playwright/test' );
const { PHP_PROBLEM } = require( './helpers' );

// M7: qualification, Regional Finals (Stableford leaderboard, 2nd Chance penalty, places, tie-break), the Rest of World
// Group Final, the Grand Final and the Golden Ticket draw, on a real WordPress site. Groups are built with the real bracket
// engine and played through the real advance code by the test-only probe (tests/e2e/m7-probe.php.txt).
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
	const query = new URLSearchParams( { cgc_test_m7: mode, ...params } );
	const response = await S.admin.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

const state = () => probe( 'state' );
const eventNamed = ( s, name ) => s.events.find( ( e ) => e.name === name );
const grand = ( s ) => s.events.find( ( e ) => e.kind === 'grand_final' );
const routeOf = ( event, route ) => event.entries.find( ( e ) => e.route === route && [ 'entered', 'qualified', 'eliminated', 'finished' ].includes( e.status ) );
const live = ( event ) => event.entries.filter( ( e ) => [ 'entered', 'qualified', 'eliminated', 'finished' ].includes( e.status ) && ! [ 'withdrawn', 'dq' ].includes( e.team_status ) );

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

test.beforeAll( async ( { browser, baseURL } ) => {
	test.setTimeout( 300000 );
	const context = await browser.newContext( { baseURL } );
	S.admin = await context.newPage();
	await login( S.admin, process.env.WP_ADMIN_USER || 'admin', process.env.WP_ADMIN_PASS || 'admin' );
	await probe( 'clean' );
	// Groups that other test files left published would hold the finals open (an unfinished group must): set them aside.
	await probe( 'hide_others' );
	await probe( 'clock', { now: '2027-05-10 12:00:00' } );
} );

test.afterAll( async () => {
	await probe( 'clean' );
	await probe( 'restore_others' );
} );

test( 'each UK or Europe group sends exactly 2 teams to its region\'s Regional Final', async () => {
	test.setTimeout( 300000 );
	const sw = await probe( 'seed', { tag: 'a', n: '4', region: 'South West' } );
	expect( sw.ok ).toBe( true );
	S.swGroup = sw.group;
	const played = await probe( 'play', { group: String( sw.group ) } );
	expect( played.error ).toBeUndefined();
	// 4 teams: 3 Main matches and 1 2nd Chance match, all finished.
	expect( played.matches.filter( ( m ) => m.status === 'completed' ) ).toHaveLength( 4 );

	let s = await state();
	expect( s.events ).toHaveLength( 1 );
	const event = eventNamed( s, 'South West Regional Final' );
	expect( event ).toBeTruthy();
	expect( event.venue_id ).toBeTruthy();
	expect( event.event_date ).toBe( '2027-09-30' );
	expect( event.rounds ).toHaveLength( 1 );
	expect( event.rounds[ 0 ].format ).toBe( 'fourball_stableford' );
	expect( live( event ) ).toHaveLength( 2 );
	const main = routeOf( event, 'main' );
	const second = routeOf( event, 'second_chance' );
	expect( main ).toBeTruthy();
	expect( second ).toBeTruthy();
	expect( main.team_id ).not.toBe( second.team_id );
	// The route is stored on each team, and the penalty is only on the 2nd Chance entry.
	expect( main.team_route ).toBe( 'main' );
	expect( second.team_route ).toBe( 'second_chance' );
	expect( +main.penalty ).toBe( 0 );
	expect( +second.penalty ).toBe( 1 );
	expect( +main.source_group_id ).toBe( sw.group );
	S.sw = { main: +main.team_id, second: +second.team_id, event: +event.id, round: +event.rounds[ 0 ].id };

	// Working it out again changes nothing.
	const again = await probe( 'evaluate', { group: String( sw.group ) } );
	expect( again.error ).toBeUndefined();
	expect( again.changed ).toBe( false );
	s = await state();
	expect( live( eventNamed( s, 'South West Regional Final' ) ) ).toHaveLength( 2 );

	// A group in another region goes to that region's own event; Ireland, Belgium and the Netherlands share Europe.
	const nw = await probe( 'seed', { tag: 'b', n: '4', region: 'North West' } );
	S.nwGroup = nw.group;
	expect( ( await probe( 'play', { group: String( nw.group ) } ) ).error ).toBeUndefined();
	const eu = await probe( 'seed', { tag: 'c', n: '4', region: 'Europe', country: 'Ireland' } );
	expect( ( await probe( 'play', { group: String( eu.group ) } ) ).error ).toBeUndefined();
	s = await state();
	expect( s.events ).toHaveLength( 3 );
	expect( live( eventNamed( s, 'North West Regional Final' ) ) ).toHaveLength( 2 );
	const europe = eventNamed( s, 'Europe Regional Final' );
	expect( live( europe ) ).toHaveLength( 2 );
	expect( europe.venue_id ).toBeNull();
} );

test( 'a 2nd Chance team plays one stroke fewer at the Regional Final and normal again at the Grand Final', async () => {
	test.setTimeout( 300000 );
	expect( ( await probe( 'course' ) ).course ).toBeTruthy();
	const regionalSecond = await probe( 'handicaps', { round: String( S.sw.round ), team: String( S.sw.second ) } );
	const regionalMain = await probe( 'handicaps', { round: String( S.sw.round ), team: String( S.sw.main ) } );
	expect( regionalSecond.error ).toBeUndefined();
	expect( regionalSecond.players ).toHaveLength( 2 );
	expect( regionalSecond.players.map( ( p ) => p.penalty ) ).toEqual( [ 1, 1 ] );
	expect( regionalMain.players.map( ( p ) => p.penalty ) ).toEqual( [ 0, 0 ] );

	// Score the round (the 2nd Chance team has the better scores, so it still qualifies) and close it.
	expect( ( await probe( 'score', { round: String( S.sw.round ), team: String( S.sw.main ), delta: '1' } ) ).error ).toBeUndefined();
	expect( ( await probe( 'score', { round: String( S.sw.round ), team: String( S.sw.second ), delta: '0' } ) ).error ).toBeUndefined();
	let s = await state();
	let board = eventNamed( s, 'South West Regional Final' ).board;
	expect( board.complete ).toBe( true );
	expect( board.rows[ 0 ].team_id ).toBe( S.sw.second );
	expect( board.rows[ 0 ].penalty ).toBe( true );
	const closed = await probe( 'close', { event: String( S.sw.event ) } );
	expect( closed.error ).toBeUndefined();
	expect( closed.qualified ).toHaveLength( 2 );

	s = await state();
	const gf = grand( s );
	expect( gf ).toBeTruthy();
	expect( gf.rounds ).toHaveLength( 3 );
	expect( gf.rounds.map( ( r ) => r.format ) ).toEqual( [ 'fourball_stableford', 'fourball_stableford', 'fourball_stableford' ] );
	const entry = routeOf( gf, 'second_chance' );
	expect( +entry.penalty ).toBe( 0 );
	expect( entry.team_status ).toBe( 'qualified' );
	expect( +routeOf( gf, 'main' ).penalty ).toBe( 0 );
	expect( eventNamed( s, 'South West Regional Final' ).status ).toBe( 'complete' );

	await probe( 'course' );
	const atGrand = await probe( 'handicaps', { round: String( gf.rounds[ 0 ].id ), team: String( S.sw.second ) } );
	expect( atGrand.players.map( ( p ) => p.penalty ) ).toEqual( [ 0, 0 ] );
	// One stroke more at the Grand Final than at the Regional Final, for each player.
	atGrand.players.forEach( ( p, i ) => expect( p.strokes ).toBe( regionalSecond.players[ i ].strokes + 1 ) );
} );

test( 'Grand Final places are a setting per region, and a tie nothing else splits is drawn and recorded', async () => {
	test.setTimeout( 300000 );
	// A second North West group makes four teams in that Regional Final.
	const group = await probe( 'seed', { tag: 'd', n: '4', region: 'North West' } );
	expect( ( await probe( 'play', { group: String( group.group ) } ) ).error ).toBeUndefined();
	let s = await state();
	let nw = eventNamed( s, 'North West Regional Final' );
	expect( live( nw ) ).toHaveLength( 4 );
	expect( live( nw ).filter( ( e ) => e.route === 'main' ) ).toHaveLength( 2 );

	expect( ( await probe( 'places', { region: 'North West', places: '3' } ) ).error ).toBeUndefined();
	expect( ( await probe( 'places', { region: 'North West', places: '0' } ) ).code ).toBe( 'cgc_bad_places' );
	await probe( 'course' );

	const round = +nw.rounds[ 0 ].id;
	const mains = live( nw ).filter( ( e ) => e.route === 'main' ).map( ( e ) => +e.team_id );
	const seconds = live( nw ).filter( ( e ) => e.route === 'second_chance' ).map( ( e ) => +e.team_id );
	// The two Main winners have the same score and the same index: nothing splits them but the draw.
	for ( const team of mains ) {
		expect( ( await probe( 'score', { round: String( round ), team: String( team ), delta: '0' } ) ).error ).toBeUndefined();
	}
	expect( ( await probe( 'score', { round: String( round ), team: String( seconds[ 0 ] ), delta: '1' } ) ).error ).toBeUndefined();

	// The last team's scores go in through the real screen.
	const page = S.admin;
	await page.goto( `/wp-admin/admin.php?page=cgc-finals&round=${ round }&team=${ seconds[ 1 ] }` );
	await noPhpProblems( page );
	await expect( page.locator( '[data-cgc-score-card]' ) ).toContainText( 'M7' );
	const boxes = page.locator( 'input[name^="gross["]' );
	expect( await boxes.count() ).toBe( 36 );
	for ( let i = 0; i < 36; i++ ) {
		await boxes.nth( i ).fill( '9' );
	}
	await page.click( 'button:has-text("Save the scores")' );
	await page.waitForURL( /page=cgc-finals/ );
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Scores saved' );

	s = await state();
	nw = eventNamed( s, 'North West Regional Final' );
	expect( nw.board.complete ).toBe( true );
	expect( nw.board.needs_draw ).toBe( true );
	const first = nw.board.rows.map( ( r ) => r.team_id );
	expect( new Set( first.slice( 0, 2 ) ) ).toEqual( new Set( mains ) );
	expect( nw.board.rows[ 1 ].decided_by ).toBe( 'random_draw' );
	expect( nw.board.rows[ 2 ].team_id ).toBe( seconds[ 0 ] );
	// Looking again gives the same order.
	expect( ( eventNamed( await state(), 'North West Regional Final' ) ).board.rows.map( ( r ) => r.team_id ) ).toEqual( first );

	// The screen shows the leaderboard and closes the event.
	await page.goto( '/wp-admin/admin.php?page=cgc-finals' );
	await noPhpProblems( page );
	await expect( page.locator( `[data-cgc-event="${ nw.id }"]` ) ).toContainText( 'North West Regional Final' );
	await expect( page.locator( `[data-cgc-event="${ nw.id }"] [data-cgc-leaderboard] tbody tr` ) ).toHaveCount( 4 );
	await page.locator( `[data-cgc-event="${ nw.id }"]` ).locator( 'button:has-text("Close and send the top teams")' ).click();
	await page.waitForURL( /page=cgc-finals/ );
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Event closed' );

	s = await state();
	nw = eventNamed( s, 'North West Regional Final' );
	expect( nw.status ).toBe( 'complete' );
	expect( nw.tie_seed ).toBeTruthy();
	expect( nw.entries.filter( ( e ) => e.status === 'qualified' ) ).toHaveLength( 3 );
	expect( nw.entries.filter( ( e ) => e.status === 'eliminated' ) ).toHaveLength( 1 );
	expect( nw.entries.find( ( e ) => e.status === 'eliminated' ).team_id ).toBe( String( seconds[ 1 ] ) );
	// The recorded draw repeats: the final order is the one shown before.
	expect( nw.board.rows.map( ( r ) => r.team_id ) ).toEqual( nw.entries.slice().sort( ( a, b ) => a.position - b.position ).map( ( e ) => +e.team_id ) );
	expect( live( grand( s ) ) ).toHaveLength( 5 );
} );

test( 'Rest of World: the Main winner is at home against the 2nd Chance winner, and the winner goes to the Grand Final', async () => {
	test.setTimeout( 300000 );
	const before = ( await state() ).events.length;
	const row = await probe( 'seed', { tag: 'f', n: '4', region: 'Rest of World', country: 'Australia' } );
	expect( row.ok ).toBe( true );
	const played = await probe( 'play', { group: String( row.group ) } );
	expect( played.error ).toBeUndefined();

	const finalMatch = played.matches.find( ( m ) => m.bracket === 'final' );
	const mainFinal = played.matches.filter( ( m ) => m.bracket === 'main' ).sort( ( a, b ) => b.round_no - a.round_no )[ 0 ];
	const scFinal = played.matches.filter( ( m ) => m.bracket === 'second_chance' ).sort( ( a, b ) => b.round_no - a.round_no )[ 0 ];
	expect( finalMatch ).toBeTruthy();
	expect( finalMatch.team_a_id ).toBe( mainFinal.winner_team_id );
	expect( finalMatch.home_team_id ).toBe( mainFinal.winner_team_id );
	expect( finalMatch.team_b_id ).toBe( scFinal.winner_team_id );
	// The Group Final window is the stage's: 28 Sep to 20 Oct 2026 moved on 364 days like the rest of the 2027 grid (a placeholder).
	expect( finalMatch.deadline_at ).toBe( '2027-10-19 22:59:59' );
	expect( finalMatch.status ).toBe( 'open' );
	expect( played.rounds ).toHaveLength( 1 );
	expect( played.rounds[ 0 ].opens_at ).toBe( '2027-09-26 23:00:00' );
	// No Regional Final for a Rest of World group.
	expect( ( await state() ).events.length ).toBe( before );
	// Working it out again makes no second match.
	await probe( 'evaluate', { group: String( row.group ) } );
	const replay = await probe( 'play', { group: String( row.group ) } );
	expect( replay.matches.filter( ( m ) => m.bracket === 'final' ) ).toHaveLength( 1 );

	// An agreed Group Final loses its tee time and course when a ruling changes who plays it.
	const agreed = await probe( 'schedule', { match: String( finalMatch.id ) } );
	expect( agreed.status ).toBe( 'agreed' );
	const newMain = String( mainFinal.team_a_id ) === String( mainFinal.winner_team_id ) ? mainFinal.team_b_id : mainFinal.team_a_id;
	expect( ( await probe( 'override', { match: String( mainFinal.id ), winner: String( newMain ) } ) ).error ).toBeUndefined();
	const reset = await probe( 'match', { match: String( finalMatch.id ) } );
	expect( reset.team_a_id ).toBe( String( newMain ) );
	expect( reset.home_team_id ).toBe( String( newMain ) );
	expect( reset.team_b_id ).toBe( finalMatch.team_b_id );
	expect( reset.status ).toBe( 'open' );
	expect( reset.scheduled_at ).toBeNull();
	expect( reset.course_id ).toBeNull();

	// The Group Final is played: the winner is entered in the Grand Final.
	const done = await probe( 'finish', { match: String( finalMatch.id ), winner: String( finalMatch.team_b_id ) } );
	expect( done.error ).toBeUndefined();
	const s = await state();
	const entry = routeOf( grand( s ), 'group_final' );
	expect( entry ).toBeTruthy();
	expect( entry.team_id ).toBe( finalMatch.team_b_id );
	expect( entry.team_route ).toBe( 'group_final' );
	expect( +entry.penalty ).toBe( 0 );
	expect( live( grand( s ) ) ).toHaveLength( 6 );
	// A ruling that leaves no winner takes the team out of the Grand Final again; a new winner takes its place.
	expect( ( await probe( 'override', { match: String( finalMatch.id ), method: 'double_forfeit', winner: '0' } ) ).error ).toBeUndefined();
	let after = await state();
	expect( live( grand( after ) ) ).toHaveLength( 5 );
	expect( grand( after ).entries.find( ( e ) => e.route === 'group_final' ).status ).toBe( 'withdrawn' );
	expect( ( await probe( 'override', { match: String( finalMatch.id ), winner: String( finalMatch.team_b_id ) } ) ).error ).toBeUndefined();
	after = await state();
	expect( live( grand( after ) ) ).toHaveLength( 6 );
	expect( routeOf( grand( after ), 'group_final' ).team_id ).toBe( finalMatch.team_b_id );
} );

test( 'Grand Final: three rounds with their own formats feed one leaderboard, penalty removed', async () => {
	test.setTimeout( 300000 );
	await probe( 'course' );
	let s = await state();
	// The Grand Final waits for every Regional Final: the Europe one is played and closed first.
	const europe = eventNamed( s, 'Europe Regional Final' );
	expect( ( await probe( 'close', { event: String( grand( s ).id ) } ) ).code ).toBe( 'cgc_qualification_pending' );
	const euTeams = live( europe ).map( ( e ) => +e.team_id );
	for ( let i = 0; i < euTeams.length; i++ ) {
		expect( ( await probe( 'score', { round: String( europe.rounds[ 0 ].id ), team: String( euTeams[ i ] ), delta: String( i ) } ) ).error ).toBeUndefined();
	}
	expect( ( await probe( 'close', { event: String( europe.id ) } ) ).error ).toBeUndefined();
	s = await state();
	const gf = grand( s );
	const rounds = gf.rounds.map( ( r ) => +r.id );
	const teams = live( gf ).map( ( e ) => +e.team_id );
	expect( teams ).toHaveLength( 8 );
	expect( live( gf ).every( ( e ) => +e.penalty === 0 ) ).toBe( true );

	// Matchplay cannot be the first round. Round 3 is changed to the matchplay final for the top two.
	expect( ( await probe( 'round_format', { round: String( rounds[ 0 ] ), format: 'matchplay' } ) ).code ).toBe( 'cgc_bad_format' );
	expect( ( await probe( 'round_format', { round: String( rounds[ 2 ] ), format: 'matchplay' } ) ).error ).toBeUndefined();
	// The first team scores best and the last worst in both Stableford rounds.
	const scoreRound = async ( round ) => {
		for ( let i = 0; i < teams.length; i++ ) {
			const done = await probe( 'score', { round: String( round ), team: String( teams[ i ] ), delta: String( i - 2 ) } );
			expect( done.error ).toBeUndefined();
		}
	};
	await scoreRound( rounds[ 0 ] );
	// A matchplay result waits until every earlier round is scored.
	expect( ( await probe( 'matchplay', { round: String( rounds[ 2 ] ), winner: String( teams[ 1 ] ) } ) ).code ).toBe( 'cgc_rounds_open' );
	await scoreRound( rounds[ 1 ] );
	s = await state();
	let board = grand( s ).board;
	expect( board.complete ).toBe( false );
	expect( board.missing.join( ' ' ) ).toContain( 'matchplay' );
	const refused = await probe( 'close', { event: String( gf.id ) } );
	expect( refused.code ).toBe( 'cgc_scores_missing' );
	// The last teams all score nothing and are split by the draw; the top five are in order.
	expect( board.rows.slice( 0, 5 ).map( ( r ) => r.team_id ) ).toEqual( teams.slice( 0, 5 ) );
	const totals = board.rows.map( ( r ) => r.points );
	expect( totals[ 0 ] ).toBe( board.rows[ 0 ].rounds[ 1 ] + board.rows[ 0 ].rounds[ 2 ] );
	expect( totals ).toEqual( totals.slice().sort( ( x, y ) => y - x ) );

	// A team outside the top two cannot win the matchplay round; the second team can and finishes first.
	expect( ( await probe( 'matchplay', { round: String( rounds[ 2 ] ), winner: String( teams[ 4 ] ) } ) ).code ).toBe( 'cgc_not_finalist' );
	expect( ( await probe( 'matchplay', { round: String( rounds[ 2 ] ), winner: String( teams[ 1 ] ) } ) ).error ).toBeUndefined();
	s = await state();
	board = grand( s ).board;
	expect( board.complete ).toBe( true );
	expect( board.rows[ 0 ].team_id ).toBe( teams[ 1 ] );
	expect( board.rows[ 0 ].matchplay ).toBe( 'won' );
	expect( board.rows[ 1 ].team_id ).toBe( teams[ 0 ] );
	// The result depends on the earlier scores and on the round's settings, so those are fixed now.
	expect( ( await probe( 'round_format', { round: String( rounds[ 2 ] ), format: 'fourball_stableford' } ) ).code ).toBe( 'cgc_round_scored' );
	expect( ( await probe( 'score', { round: String( rounds[ 0 ] ), team: String( teams[ 0 ] ), delta: '9' } ) ).code ).toBe( 'cgc_later_result' );

	const closed = await probe( 'close', { event: String( gf.id ) } );
	expect( closed.error ).toBeUndefined();
	s = await state();
	expect( grand( s ).status ).toBe( 'complete' );
	expect( live( grand( s ) ).every( ( e ) => e.status === 'finished' ) ).toBe( true );

	// The screen shows the finished event with no forms.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-finals' );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( `[data-cgc-event="${ gf.id }"]` ) ).toContainText( 'Grand Final' );
	await expect( S.admin.locator( `[data-cgc-event="${ gf.id }"]` ) ).toContainText( 'Finished' );
	await expect( S.admin.locator( '[data-cgc-group-finals]' ) ).toContainText( 'M7 f T0' );
} );

test( 'a late qualifier cannot change a finished event, and an event waits for the groups that feed it', async () => {
	test.setTimeout( 300000 );
	await probe( 'clean' );
	await probe( 'clock', { now: '2027-05-10 12:00:00' } );
	const p = await probe( 'seed', { tag: 'p', n: '4', region: 'South West' } );
	expect( ( await probe( 'play', { group: String( p.group ) } ) ).error ).toBeUndefined();
	// A second group of the region has not finished: the Regional Final cannot close yet.
	const q = await probe( 'seed', { tag: 'q', n: '4', region: 'South West' } );
	await probe( 'course' );
	let s = await state();
	let sw = eventNamed( s, 'South West Regional Final' );
	expect( live( sw ) ).toHaveLength( 2 );

	// A team that leaves (a refund) is no longer in the field: it does not block the closing.
	const leaver = routeOf( sw, 'second_chance' );
	await probe( 'withdraw_team', { team: String( leaver.team_id ) } );
	s = await state();
	sw = eventNamed( s, 'South West Regional Final' );
	expect( sw.board.rows ).toHaveLength( 1 );
	const stayer = +sw.board.rows[ 0 ].team_id;
	expect( ( await probe( 'score', { round: String( sw.rounds[ 0 ].id ), team: String( stayer ), delta: '0' } ) ).error ).toBeUndefined();
	expect( ( await probe( 'close', { event: String( sw.id ) } ) ).code ).toBe( 'cgc_qualification_pending' );

	// Once the second group has played, its two teams are entered, scored, and the event closes.
	expect( ( await probe( 'play', { group: String( q.group ) } ) ).error ).toBeUndefined();
	s = await state();
	sw = eventNamed( s, 'South West Regional Final' );
	expect( live( sw ) ).toHaveLength( 3 );
	const others = live( sw ).map( ( e ) => +e.team_id ).filter( ( id ) => id !== stayer );
	for ( let i = 0; i < others.length; i++ ) {
		expect( ( await probe( 'score', { round: String( sw.rounds[ 0 ].id ), team: String( others[ i ] ), delta: String( i + 1 ) } ) ).error ).toBeUndefined();
	}
	expect( ( await probe( 'close', { event: String( sw.id ) } ) ).error ).toBeUndefined();

	// A group that finishes after that cannot add a team to the finished event.
	const late = await probe( 'seed', { tag: 'u', n: '4', region: 'South West' } );
	expect( ( await probe( 'play', { group: String( late.group ) } ) ).error ).toBeUndefined();
	const refused = await probe( 'evaluate', { group: String( late.group ) } );
	expect( refused.code ).toBe( 'cgc_event_closed' );
	s = await state();
	expect( eventNamed( s, 'South West Regional Final' ).entries.filter( ( e ) => +e.source_group_id === late.group ) ).toHaveLength( 0 );
	// The finished leaderboard is the stored one.
	const closedBoard = eventNamed( s, 'South West Regional Final' );
	expect( closedBoard.board.rows.map( ( r ) => r.rank ) ).toEqual( closedBoard.board.rows.map( ( r, i ) => i + 1 ) );

	// The Grand Final waits for a group that has not decided its brackets.
	await probe( 'seed', { tag: 'r', n: '4', region: 'North West' } );
	const grandEvent = grand( s );
	expect( ( await probe( 'close', { event: String( grandEvent.id ) } ) ).code ).toBe( 'cgc_qualification_pending' );
} );

test( 'the Finals forms need a nonce', async () => {
	const response = await S.admin.request.post( '/wp-admin/admin-post.php', { form: { action: 'cgc_finals_close', event_id: '1' }, failOnStatusCode: false } );
	expect( response.status() ).toBe( 403 );
	const draw = await S.admin.request.post( '/wp-admin/admin-post.php', { form: { action: 'cgc_finals_draw', tournament: '1' }, failOnStatusCode: false } );
	expect( draw.status() ).toBe( 403 );
} );

test( 'Golden Ticket draw: only eligible teams, repeatable from the seed, respond-by, expiry and reassigning', async () => {
	test.setTimeout( 300000 );
	await probe( 'clean' );
	await probe( 'clock', { now: '2027-04-09 09:00:00' } );

	// Eight eligible teams, plus teams that must never be drawn.
	const g = await probe( 'seed', { tag: 'g', n: '8', region: 'South West' } );
	await probe( 'seed', { tag: 'h', n: '4', region: 'Rest of World', country: 'Canada' } );
	await probe( 'seed', { tag: 'i', n: '2', region: 'South West', paid: '2027-04-09 12:00:00' } );
	await probe( 'seed', { tag: 'j', n: '2', region: 'South West', status: 'draft' } );
	await probe( 'seed', { tag: 'k', n: '2', region: 'South West', paid: '' } );
	const eligible = await probe( 'eligible', { seed: 'seed-42' } );
	const gTeams = g.teams.map( ( t ) => +t.id ).sort( ( a, b ) => a - b );
	expect( eligible.eligible.slice().sort( ( a, b ) => a - b ) ).toEqual( gTeams );
	expect( eligible.cutoff ).toBe( '2027-04-08 22:59:59' );

	// The screen shows the eligible count and the form before the draw.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-golden-tickets' );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-cgc-draw]' ) ).toContainText( '8 teams are eligible' );

	// The draw waits for the payment cut-off, so a team that pays late but in time is still in it.
	await probe( 'clock', { now: '2027-04-01 12:00:00' } );
	expect( ( await probe( 'draw', { seed: 'seed-42' } ) ).code ).toBe( 'cgc_draw_early' );

	await probe( 'clock', { now: '2027-05-10 12:00:00' } );
	const drawn = await probe( 'draw', { seed: 'seed-42' } );
	expect( drawn.error ).toBeUndefined();
	expect( drawn.seed ).toBe( 'seed-42' );
	expect( drawn.teams ).toHaveLength( 4 );
	// Only eligible teams, and exactly what the stored seed gives again.
	drawn.teams.forEach( ( t ) => expect( gTeams ).toContain( +t ) );
	expect( drawn.teams.map( Number ) ).toEqual( eligible.picks.map( Number ) );
	expect( ( await probe( 'draw', { seed: 'again' } ) ).code ).toBe( 'cgc_draw_done' );

	let s = await state();
	expect( s.draw.rng_seed ).toBe( 'seed-42' );
	expect( +s.draw.eligible_count ).toBe( 8 );
	const order = JSON.parse( s.draw.order_json ).map( Number );
	expect( order.slice( 0, 4 ) ).toEqual( drawn.teams.map( Number ) );
	expect( s.tickets ).toHaveLength( 4 );
	expect( s.tickets.every( ( t ) => t.status === 'offered' && t.respond_by === '2027-05-17 12:00:00' ) ).toBe( true );

	// The Regional Finals exist as soon as the tickets are offered (no group has finished), so the organiser can assign them.
	expect( s.events.map( ( e ) => e.name ).sort() ).toEqual( [ 'Europe Regional Final', 'Midlands Regional Final', 'North West Regional Final', 'South East Regional Final', 'South West Regional Final' ] );
	expect( s.events.every( ( e ) => live( e ).length === 0 ) ).toBe( true );
	const sw = eventNamed( s, 'South West Regional Final' );
	const nw = eventNamed( s, 'North West Regional Final' );

	// A team cannot accept before the venue is chosen. The organiser chooses it on the screen.
	const first = s.tickets[ 0 ];
	expect( ( await probe( 'respond', { ticket: first.id, accept: '1' } ) ).code ).toBe( 'cgc_no_venue' );
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-golden-tickets' );
	await S.admin.locator( `[data-ticket="${ first.id }"] select[name="event_id"]` ).selectOption( { label: 'North West Regional Final' } );
	await S.admin.locator( `[data-ticket="${ first.id }"]` ).locator( 'button:has-text("Assign")' ).first().click();
	await S.admin.waitForURL( /page=cgc-golden-tickets/ );
	await expect( S.admin.locator( '.bw-notice--success' ) ).toContainText( 'Regional Final assigned' );
	expect( ( await probe( 'respond', { ticket: first.id, accept: '1' } ) ).error ).toBeUndefined();
	s = await state();
	const ticketEvent = eventNamed( s, 'North West Regional Final' );
	let entry = routeOf( ticketEvent, 'golden_ticket' );
	expect( entry ).toBeTruthy();
	expect( entry.team_id ).toBe( first.team_id );
	expect( entry.team_route ).toBe( 'golden_ticket' );
	expect( +entry.penalty ).toBe( 0 );

	// A decline gives the ticket to the next team in the draw's order.
	const second = s.tickets[ 1 ];
	expect( ( await probe( 'assign', { ticket: second.id, event: String( sw.id ) } ) ).error ).toBeUndefined();
	expect( ( await probe( 'respond', { ticket: second.id, accept: '0' } ) ).error ).toBeUndefined();
	s = await state();
	expect( s.tickets ).toHaveLength( 5 );
	const fifth = s.tickets[ 4 ];
	expect( +fifth.team_id ).toBe( order[ 4 ] );
	expect( fifth.replaces_id ).toBe( second.id );
	expect( +fifth.event_id ).toBe( +sw.id );
	expect( s.tickets[ 1 ].status ).toBe( 'declined' );

	// Unanswered tickets expire after the respond-by date and go to the next team in the order.
	await probe( 'clock', { now: '2027-05-18 12:00:00' } );
	expect( ( await probe( 'expire' ) ).expired ).toBe( 3 );
	s = await state();
	expect( s.tickets.filter( ( t ) => t.status === 'expired' ) ).toHaveLength( 3 );
	expect( s.tickets ).toHaveLength( 8 );
	expect( s.tickets.slice( 5 ).map( ( t ) => +t.team_id ) ).toEqual( order.slice( 5, 8 ) );
	expect( s.tickets.filter( ( t ) => t.status === 'offered' ) ).toHaveLength( 3 );
	// An answer after the deadline is refused; running the check again changes nothing yet.
	expect( ( await probe( 'expire' ) ).expired ).toBe( 0 );
	await probe( 'clock', { now: '2027-05-26 12:00:00' } );
	expect( ( await probe( 'expire' ) ).expired ).toBe( 3 );
	s = await state();
	// Nobody is left to give the tickets to: every team in the draw has had one, and none is given twice.
	expect( s.tickets ).toHaveLength( 8 );
	expect( new Set( s.tickets.map( ( t ) => t.team_id ) ).size ).toBe( 8 );
	expect( s.tickets.find( ( t ) => t.id === first.id ).status ).toBe( 'accepted' );

	// Qualifying by playing overrides the ticket: the holder wins its group (in the South West) while its ticket was for the
	// North West. The play route is used, the ticket entry is set aside, and the ticket stays accepted as the backup.
	const holder = +first.team_id;
	const played = await probe( 'play', { group: String( g.group ), prefer: String( holder ) } );
	expect( played.error ).toBeUndefined();
	s = await state();
	const swEvent = eventNamed( s, 'South West Regional Final' );
	const mine = swEvent.entries.filter( ( e ) => +e.team_id === holder );
	expect( mine ).toHaveLength( 1 );
	expect( mine[ 0 ].route ).toBe( 'main' );
	expect( mine[ 0 ].team_route ).toBe( 'main' );
	expect( live( swEvent ) ).toHaveLength( 2 );
	const ticketEntry = eventNamed( s, 'North West Regional Final' ).entries.find( ( e ) => +e.team_id === holder );
	expect( ticketEntry.status ).toBe( 'superseded' );
	expect( live( eventNamed( s, 'North West Regional Final' ) ) ).toHaveLength( 0 );
	expect( s.tickets.find( ( t ) => t.id === first.id ).status ).toBe( 'accepted' );
	expect( s.tickets ).toHaveLength( 8 );

	// A ruling takes the playing place away before any scores: the accepted ticket is the backup again.
	const mainFinal = played.matches.filter( ( m ) => m.bracket === 'main' ).sort( ( x, y ) => y.round_no - x.round_no )[ 0 ];
	const other = String( mainFinal.team_a_id ) === String( holder ) ? mainFinal.team_b_id : mainFinal.team_a_id;
	expect( ( await probe( 'override', { match: String( mainFinal.id ), winner: String( other ) } ) ).error ).toBeUndefined();
	s = await state();
	expect( eventNamed( s, 'South West Regional Final' ).entries.find( ( e ) => +e.team_id === holder ).status ).toBe( 'withdrawn' );
	expect( eventNamed( s, 'South West Regional Final' ).entries.find( ( e ) => String( e.team_id ) === String( other ) ).route ).toBe( 'main' );
	const back = eventNamed( s, 'North West Regional Final' ).entries.find( ( e ) => +e.team_id === holder );
	expect( back.status ).toBe( 'entered' );
	expect( back.route ).toBe( 'golden_ticket' );
	expect( back.team_route ).toBe( 'golden_ticket' );

	// The screen lists the tickets with their status.
	await S.admin.goto( '/wp-admin/admin.php?page=cgc-golden-tickets' );
	await noPhpProblems( S.admin );
	await expect( S.admin.locator( '[data-cgc-tickets] tbody tr' ) ).toHaveCount( 8 );
	await expect( S.admin.locator( '[data-cgc-draw]' ) ).toContainText( 'seed-42' );
	await expect( S.admin.locator( `[data-ticket="${ first.id }"]` ) ).toContainText( 'Accepted' );
} );
