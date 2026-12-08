const { test, expect } = require( '@playwright/test' );
const { loginAsAdmin, PHP_PROBLEM } = require( './helpers' );

// M3: the championship structure, the group builder and the draw, on a real WordPress site.
// The tests run in order and share the groups they build.
test.describe.configure( { mode: 'serial' } );

const S = {};

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

// Presses a form's button and waits for the page it leads to. Every form here sends you back to a new address
// (a fresh notice key), and the old page often shows the same notice, so waiting for the notice alone can read the old page.
async function submit( button ) {
	const before = S.page.url();
	await Promise.all( [ S.page.waitForURL( ( url ) => url.href !== before ), button.click() ] );
}

async function probe( page, mode, params = {} ) {
	const query = new URLSearchParams( { cgc_test_m3: mode, ...params } );
	const response = await page.request.get( '/wp-admin/?' + query.toString() );
	return response.json();
}

// Drags with real mouse moves, the way a person does.
async function dragTo( page, from, to ) {
	const a = await from.boundingBox();
	const b = await to.boundingBox();
	await page.mouse.move( a.x + 5, a.y + 5 );
	await page.mouse.down();
	await page.mouse.move( a.x + 15, a.y + 15, { steps: 3 } );
	await page.mouse.move( b.x + 300, b.y + 80, { steps: 10 } );
	await page.waitForTimeout( 200 );
	await page.mouse.up();
}

async function groupIds( page ) {
	const ids = {};
	for ( const card of await page.locator( '[data-group-card]' ).all() ) {
		const name = ( await card.locator( '.bw-card__title' ).innerText() ).trim();
		ids[ name ] = await card.getAttribute( 'data-group-card' );
	}
	return ids;
}

test.beforeAll( async ( { browser, baseURL } ) => {
	// Tall, so a group far down the page (below the 64-team South West group, which comes first now that groups follow the regions) is on screen while a team is dragged to it.
	const context = await browser.newContext( { baseURL, viewport: { width: 1280, height: 8200 } } );
	S.page = await context.newPage();
	await loginAsAdmin( S.page );
} );

test( 'the install creates the championship template: four stages, the regions and the Regional Final venues', async () => {
	const structure = await probe( S.page, 'structure' );
	expect( structure.stages.map( ( s ) => s.type ) ).toEqual( [ 'group_ko', 'regional_final', 'group_final', 'grand_final' ] );
	expect( structure.stages[ 0 ].starts_at ).toMatch( /^2027-04-26/ );
	expect( structure.stages[ 0 ].ends_at ).toMatch( /^2027-09-26/ );

	const venues = Object.fromEntries( structure.regions.filter( ( r ) => r.venue ).map( ( r ) => [ r.name, r.venue ] ) );
	expect( venues ).toEqual( {
		'South West': 'Celtic Manor',
		'North West': 'Worsley Park',
		Midlands: 'Breadsall Priory',
		'South East': 'The Grove',
	} );
	expect( structure.regions.map( ( r ) => r.name ) ).toContain( 'Rest of World' );
	expect( String( structure.regions.find( ( r ) => r.name === 'South West' ).event_date ) ).toMatch( /^2027-09-30/ );
} );

test( 'build groups: 64 UK teams make one South West group, and the others go to Europe and Rest of World', async () => {
	await probe( S.page, 'seed', { uk: '64', ireland: '3', australia: '5' } );
	await S.page.goto( '/wp-admin/admin.php?page=cgc-groups' );
	await noPhpProblems( S.page );
	await submit( S.page.locator( '[data-cgc-build]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Built 3 groups from 72 teams' );
	await noPhpProblems( S.page );

	// The 64-team South West card comes first and takes a moment to draw: wait for all three cards.
	await expect( S.page.locator( '[data-group-card]' ) ).toHaveCount( 3 );
	S.groups = await groupIds( S.page );
	expect( Object.keys( S.groups ).sort() ).toEqual( [ 'Europe 1', 'Rest of World 1', 'South West 1' ] );
	await expect( S.page.locator( '[data-summary=groups]' ) ).toHaveText( '3' );
	await expect( S.page.locator( '[data-summary=unassigned]' ) ).toHaveText( '0' );
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'South West 1' ] }"] [data-cgc-team]` ) ).toHaveCount( 64 );
	// Three and five teams are not powers of two: the screen warns about the byes.
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'Europe 1' ] }"] [data-cgc-warning=byes]` ) ).toContainText( '1 bye' );
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'Rest of World 1' ] }"] [data-cgc-warning=byes]` ) ).toContainText( '3 byes' );
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'South West 1' ] }"] [data-cgc-warning]` ) ).toHaveCount( 0 );
	// Each card says where its winners go next.
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'South West 1' ] }"] [data-cgc-venue]` ) ).toContainText( 'Celtic Manor, 30 Sep 2027' );
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'Europe 1' ] }"] [data-cgc-venue]` ) ).toContainText( 'not assigned yet' );
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'Rest of World 1' ] }"] [data-cgc-venue]` ) ).toContainText( 'No Regional Final' );
} );

test( 'drag a team to another group: the move is saved and audited', async () => {
	await S.page.goto( '/wp-admin/admin.php?page=cgc-groups' );
	const row = S.page.locator( `[data-group-card="${ S.groups[ 'Europe 1' ] }"] [data-cgc-team]` ).first();
	const teamId = await row.getAttribute( 'data-cgc-team' );
	const name = ( await row.locator( '.bw-table__primary' ).innerText() ).trim();

	await dragTo( S.page, row.locator( '.bw-table__primary' ), S.page.locator( `[data-group-card="${ S.groups[ 'Rest of World 1' ] }"] [data-cgc-group]` ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Team moved' );
	await noPhpProblems( S.page );

	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'Rest of World 1' ] }"] [data-cgc-team="${ teamId }"]` ) ).toHaveCount( 1 );
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'Europe 1' ] }"] [data-cgc-team]` ) ).toHaveCount( 2 );
	const moved = await probe( S.page, 'team_group', { name } );
	expect( String( moved.group_id ) ).toBe( S.groups[ 'Rest of World 1' ] );
	expect( moved.moves ).toBe( 1 );

	// The "Move to" drop-down does the same without dragging: move the team back.
	const back = S.page.locator( `[data-group-card="${ S.groups[ 'Rest of World 1' ] }"] [data-cgc-team="${ teamId }"]` );
	await back.locator( 'select[name=to_group]' ).selectOption( S.groups[ 'Europe 1' ] );
	await back.locator( 'button[type=submit]' ).click();
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Team moved' );
	const again = await probe( S.page, 'team_group', { name } );
	expect( String( again.group_id ) ).toBe( S.groups[ 'Europe 1' ] );
	expect( again.moves ).toBe( 2 );
} );

test( 'a 64-team draw makes 63 Main and 31 2nd Chance fixtures, with seeds 1 and 2 in opposite halves', async () => {
	await S.page.goto( `/wp-admin/admin.php?page=cgc-draw&group=${ S.groups[ 'South West 1' ] }` );
	await noPhpProblems( S.page );
	await expect( S.page.locator( '[data-summary=status]' ) ).toHaveText( 'Not drawn' );
	await S.page.selectOption( '#cgc-method', 'random' );
	await submit( S.page.locator( '[data-cgc-preview]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draft draw made: 94 fixtures' );
	await noPhpProblems( S.page );

	await expect( S.page.locator( '[data-summary=status]' ) ).toHaveText( 'Draft' );
	await expect( S.page.locator( '[data-cgc-bracket=main] [data-cgc-fixture-count]' ) ).toHaveText( '63 fixtures' );
	await expect( S.page.locator( '[data-cgc-bracket=second_chance] [data-cgc-fixture-count]' ) ).toHaveText( '31 fixtures' );
	await expect( S.page.locator( '[data-fixture]' ) ).toHaveCount( 94 );

	const state = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( state.counts ).toEqual( { main: '63', second_chance: '31' } );
	expect( state.group.draw_seed ).toMatch( /^[0-9a-f]{16}$/ );
	expect( state.seed1_slot ).toBeLessThanOrEqual( 16 );
	expect( state.seed2_slot ).toBeGreaterThan( 16 );
	expect( state.bye_seeds ).toEqual( [] );
	expect( state.linked ).toBe( 92 ); // Every fixture but the two finals leads somewhere.
	expect( state.loser_linked ).toBe( 32 ); // Round 1 losers drop to 2nd Chance.
	expect( state.statuses ).toEqual( { draft: '94' } );
	S.firstSeed = state.group.draw_seed;
} );

test( 'the draw can be run again before it is published, and gives a new stored seed', async () => {
	await submit( S.page.locator( '[data-cgc-preview]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draft draw made: 94 fixtures' );
	const state = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( state.group.draw_seed ).not.toBe( S.firstSeed );
	expect( state.counts ).toEqual( { main: '63', second_chance: '31' } );
	expect( state.seeds ).toHaveLength( 64 );
} );

test( 'combined index seeding runs too', async () => {
	await S.page.selectOption( '#cgc-method', 'combined_index' );
	await submit( S.page.locator( '[data-cgc-preview]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draft draw made' );
	const state = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( state.group.seeding_method ).toBe( 'combined_index' );
	expect( state.counts ).toEqual( { main: '63', second_chance: '31' } );
} );

test( 'a swap needs a reason, and writes an audit entry', async () => {
	const before = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( before.swaps ).toBe( 0 );

	const options = await S.page.locator( '#cgc-team_a option' ).all();
	const first = await options[ 0 ].getAttribute( 'value' );
	const last = await options[ options.length - 1 ].getAttribute( 'value' );
	await S.page.selectOption( '#cgc-team_a', first );
	await S.page.selectOption( '#cgc-team_b', last );
	await S.page.fill( '#cgc-swap-reason', 'Two friends should not meet in round 1' );
	await submit( S.page.locator( '[data-cgc-swap]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Teams swapped' );
	await noPhpProblems( S.page );

	const after = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( after.swaps ).toBe( 1 );
	expect( after.counts ).toEqual( { main: '63', second_chance: '31' } );
	expect( after.seeds ).toHaveLength( 64 );
	// Seeds 1 and 2 are still in opposite halves.
	expect( after.seed1_slot ).toBeLessThanOrEqual( 16 );
	expect( after.seed2_slot ).toBeGreaterThan( 16 );
} );

test( 'a draw changed after it was opened is not published by the old button', async () => {
	const form = S.page.locator( 'form:has([data-cgc-publish])' );
	const revision = await form.locator( 'input[name=revision]' ).getAttribute( 'value' );
	expect( revision ).toMatch( /^[0-9a-f]{20}$/ );
	const nonce = await form.locator( 'input[name=_cgc_nonce]' ).getAttribute( 'value' );

	// Another window runs the draw again.
	await submit( S.page.locator( '[data-cgc-preview]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draft draw made' );
	const response = await S.page.request.post( '/wp-admin/admin-post.php', {
		form: { action: 'cgc_draw_publish', _cgc_nonce: nonce, group: S.groups[ 'South West 1' ], tournament: '', revision },
	} );
	expect( await response.text() ).toContain( 'changed after you opened it' );
	expect( ( await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } ) ).group.draw_published_at ).toBeNull();
} );

test( 'publishing opens round 1, and re-running the draw is then disabled and refused', async () => {
	await submit( S.page.locator( '[data-cgc-publish]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draw published' );
	await noPhpProblems( S.page );
	await expect( S.page.locator( '[data-summary=status]' ) ).toHaveText( 'Published' );
	await expect( S.page.locator( '[data-cgc-published]' ) ).toBeVisible();
	await expect( S.page.locator( '[data-cgc-preview]' ) ).toBeDisabled();
	await expect( S.page.locator( '[data-cgc-publish]' ) ).toHaveCount( 0 );

	const state = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( state.group.draw_published_at ).not.toBeNull();
	expect( state.statuses ).toEqual( { open: '32', pending_opponent: '62' } );
	expect( state.publishes ).toBe( 1 );

	// The button is off, but a request sent by hand is refused by the server too.
	const nonce = await S.page.locator( 'form input[value=cgc_draw_preview] ~ input[name=_cgc_nonce]' ).getAttribute( 'value' );
	const response = await S.page.request.post( '/wp-admin/admin-post.php', {
		form: { action: 'cgc_draw_preview', _cgc_nonce: nonce, group: S.groups[ 'South West 1' ], tournament: '', method: 'random', bye_policy: 'exact_size' },
	} );
	expect( await response.text() ).toMatch( /bw-notice--danger[\s\S]*can no longer be run again/ );
	const after = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( after.group.draw_seed ).toBe( state.group.draw_seed );
	expect( after.statuses ).toEqual( state.statuses );

	// A published draw cannot take or lose teams either.
	await S.page.goto( '/wp-admin/admin.php?page=cgc-groups' );
	await expect( S.page.locator( '[data-cgc-build]' ) ).toBeDisabled();
	await expect( S.page.locator( `[data-group-card="${ S.groups[ 'South West 1' ] }"] [data-cgc-team][draggable=true]` ) ).toHaveCount( 0 );
} );

test( 'a swap still works after publishing, and is audited', async () => {
	await S.page.goto( `/wp-admin/admin.php?page=cgc-draw&group=${ S.groups[ 'South West 1' ] }` );
	const options = await S.page.locator( '#cgc-team_a option' ).all();
	await S.page.selectOption( '#cgc-team_a', await options[ 1 ].getAttribute( 'value' ) );
	await S.page.selectOption( '#cgc-team_b', await options[ 2 ].getAttribute( 'value' ) );
	await S.page.fill( '#cgc-swap-reason', 'Captain asked for a different draw' );
	await submit( S.page.locator( '[data-cgc-swap]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Teams swapped' );
	const state = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( state.swaps ).toBe( 2 );
	expect( state.statuses ).toEqual( { open: '32', pending_opponent: '62' } );
} );

test( 'teams that are in no group can form a new group after a draw is published', async () => {
	await probe( S.page, 'add_teams', { count: '2' } );
	await S.page.goto( '/wp-admin/admin.php?page=cgc-groups' );
	await expect( S.page.locator( '[data-summary=unassigned]' ) ).toHaveText( '2' );
	await expect( S.page.locator( '[data-cgc-build]' ) ).toBeDisabled(); // The whole build stays closed.
	await submit( S.page.locator( '[data-cgc-group-unassigned]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Formed 1 new groups from 2 teams' );
	await noPhpProblems( S.page );

	await expect( S.page.locator( '[data-summary=unassigned]' ) ).toHaveText( '0' );
	// The cards below the 64-team group take a moment to draw.
	await expect( S.page.locator( '[data-group-card] .bw-card__title', { hasText: 'South West 2' } ) ).toBeVisible();
	const groups = await groupIds( S.page );
	expect( Object.keys( groups ) ).toContain( 'South West 2' );
	await expect( S.page.locator( `[data-group-card="${ groups[ 'South West 2' ] }"] [data-cgc-team]` ) ).toHaveCount( 2 );
	// The published group is untouched.
	const state = await probe( S.page, 'group', { id: S.groups[ 'South West 1' ] } );
	expect( state.group.draw_published_at ).not.toBeNull();
	expect( state.counts ).toEqual( { main: '63', second_chance: '31' } );
} );

test( 'when a team withdraws from a published draw, its opponent wins by walkover and moves on', async () => {
	const done = await probe( S.page, 'withdraw_first', { id: S.groups[ 'South West 1' ] } );
	expect( done.resolved ).toEqual( { walkovers: 1, reset: false } );
	expect( done.after.status ).toBe( 'completed' );
	expect( done.after.result_method ).toBe( 'walkover' );
	expect( done.after.winner_team_id ).toBe( done.before.team_b_id );
	expect( done.after.loser_team_id ).toBe( done.before.team_a_id );
	expect( [ done.next.team_a_id, done.next.team_b_id ] ).toContain( done.before.team_b_id );
	expect( done.audit ).toBe( 1 );

	await S.page.goto( `/wp-admin/admin.php?page=cgc-draw&group=${ S.groups[ 'South West 1' ] }` );
	await noPhpProblems( S.page );
	await expect( S.page.locator( '[data-summary=teams]' ) ).toHaveText( '63' );
	await expect( S.page.locator( '[data-cgc-published]' ) ).toBeVisible();
	await expect( S.page.locator( '[data-cgc-result]' ).first() ).toContainText( 'Walkover:' );
} );

test( 'byes go to seeds 1 to b, and a group smaller than 64 is published as it is, with byes', async () => {
	// Europe 1 has 3 teams: one bye, to seed 1. It is never topped up to 16, 32 or 64.
	await S.page.goto( `/wp-admin/admin.php?page=cgc-draw&group=${ S.groups[ 'Europe 1' ] }` );
	await expect( S.page.locator( '[data-cgc-warning=not_exact]' ) ).toHaveCount( 0 );
	await S.page.selectOption( '#cgc-method', 'combined_index' );
	await submit( S.page.locator( '[data-cgc-preview]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draft draw made: 4 fixtures' );
	const state = await probe( S.page, 'group', { id: S.groups[ 'Europe 1' ] } );
	expect( state.bye_seeds ).toEqual( [ 1 ] );
	expect( state.counts ).toEqual( { main: '3', second_chance: '1' } );

	await expect( S.page.locator( '[data-cgc-warning=guarantee]' ) ).toContainText( 'Two-match guarantee not met' );
	await submit( S.page.locator( '[data-cgc-publish]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draw published' );
	const done = await probe( S.page, 'group', { id: S.groups[ 'Europe 1' ] } );
	expect( done.statuses ).toEqual( { bye: '1', open: '1', pending_opponent: '2' } );
} );

test( 'manual seeding keeps the organiser order', async () => {
	await S.page.goto( `/wp-admin/admin.php?page=cgc-draw&group=${ S.groups[ 'Rest of World 1' ] }` );
	await S.page.selectOption( '#cgc-method', 'manual' );
	await S.page.selectOption( '#cgc-policy', 'late_entry' );
	await S.page.locator( 'summary:has-text("Manual seeds")' ).click();
	const inputs = S.page.locator( 'input[name^="manual_seed"]' );
	const total = await inputs.count();
	for ( let i = 0; i < total; i++ ) {
		await inputs.nth( i ).fill( String( total - i ) ); // The last team listed is seed 1.
	}
	await submit( S.page.locator( '[data-cgc-preview]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Draft draw made' );
	const state = await probe( S.page, 'group', { id: S.groups[ 'Rest of World 1' ] } );
	expect( state.group.seeding_method ).toBe( 'manual' );
	expect( state.bye_seeds ).toEqual( [ 1, 2, 3 ] );
	await expect( S.page.locator( '[data-cgc-warning=overflow]' ) ).toBeVisible();
	await noPhpProblems( S.page );
} );

test( 'the bye warnings describe the draw that will be published, and a changed group is flagged', async () => {
	// Rest of World 1 was drawn for 5 teams (3 byes). A team leaves without anyone running the draw again.
	await probe( S.page, 'withdraw_first', { id: S.groups[ 'Rest of World 1' ], status: 'draft', raw: '1' } );
	await S.page.goto( `/wp-admin/admin.php?page=cgc-draw&group=${ S.groups[ 'Rest of World 1' ] }` );
	await noPhpProblems( S.page );
	await expect( S.page.locator( '[data-summary=teams]' ) ).toHaveText( '4' );
	await expect( S.page.locator( '[data-summary=byes]' ) ).toHaveText( '3' );
	await expect( S.page.locator( '[data-cgc-warning=overflow]' ) ).toContainText( '3 bye teams' );
	await expect( S.page.locator( '[data-cgc-stale]' ) ).toContainText( 'made for 5 teams' );

	// Publishing it is refused until the draw is run again.
	await submit( S.page.locator( '[data-cgc-publish]' ) );
	await expect( S.page.locator( '.bw-notice--danger' ) ).toContainText( 'Draw it again before publishing' );
	expect( ( await probe( S.page, 'group', { id: S.groups[ 'Rest of World 1' ] } ) ).group.draw_published_at ).toBeNull();

	// The team that left is still in the draft: one button settles it without any payment (the draft is removed).
	await expect( S.page.locator( '[data-cgc-left]' ) ).toContainText( 'still in the draw' );
	await submit( S.page.locator( '[data-cgc-resolve]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'The draw was updated' );
	await expect( S.page.locator( '[data-summary=status]' ) ).toHaveText( 'Not drawn' );
	await expect( S.page.locator( '[data-cgc-left]' ) ).toHaveCount( 0 );
} );

test( 'a team with no region is left out until an organiser sets its region by hand, and a group is never topped up', async () => {
	await probe( S.page, 'add_teams', { count: '2', noregion: '1' } );
	await S.page.goto( '/wp-admin/admin.php?page=cgc-groups' );
	await noPhpProblems( S.page );
	await expect( S.page.locator( '[data-summary=unassigned]' ) ).toHaveText( '2' );
	await expect( S.page.locator( '[data-cgc-team-regions]' ) ).toContainText( '2 teams have no region yet' );
	// How many the published South West group holds now (a team withdrew earlier), to show it is not topped up.
	const southWest = S.page.locator( `[data-group-card="${ S.groups[ 'South West 1' ] }"] [data-cgc-team]` );
	const before = await southWest.count();
	// With no region they cannot form a group.
	await submit( S.page.locator( '[data-cgc-group-unassigned]' ) );
	await expect( S.page.locator( '.bw-notice--danger' ) ).toContainText( 'and have a region' );

	// An organiser chooses the region for each team: nothing is worked out from a postcode.
	for ( let i = 0; i < 2; i++ ) {
		const row = S.page.locator( '[data-cgc-team-region]:has(option[value="0"][selected])' ).first();
		await row.locator( 'select[name=region_id]' ).selectOption( { label: 'North West' } );
		await submit( row.getByRole( 'button', { name: 'Save region' } ) );
		await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Region saved' );
	}
	await expect( S.page.locator( '[data-cgc-team-regions]' ) ).toContainText( 'Every team has a region' );
	await submit( S.page.locator( '[data-cgc-group-unassigned]' ) );
	await expect( S.page.locator( '.bw-notice--success' ) ).toContainText( 'Formed 1 new groups from 2 teams' );
	await expect( S.page.locator( '[data-group-card] .bw-card__title', { hasText: 'North West 1' } ) ).toBeVisible();
	const groups = await groupIds( S.page );
	expect( Object.keys( groups ) ).toContain( 'North West 1' );
	await expect( S.page.locator( `[data-group-card="${ groups[ 'North West 1' ] }"] [data-cgc-team]` ) ).toHaveCount( 2 );
	// The existing South West group (published) was not topped up.
	await expect( southWest ).toHaveCount( before );
	await noPhpProblems( S.page );
} );

test( 'a signed-out visitor is sent to sign in and cannot build groups', async ( { browser, baseURL } ) => {
	const context = await browser.newContext( { baseURL } );
	const page = await context.newPage();
	const response = await page.goto( '/wp-admin/admin.php?page=cgc-groups' );
	// Not signed in: sent to the sign-in page, never shown the screen.
	expect( page.url() ).toContain( 'wp-login.php' );
	expect( response ).not.toBeNull();
	const post = await page.request.post( '/wp-admin/admin-post.php', { form: { action: 'cgc_groups_build' } } );
	expect( await post.text() ).not.toContain( 'Built' );
	await context.close();
} );
