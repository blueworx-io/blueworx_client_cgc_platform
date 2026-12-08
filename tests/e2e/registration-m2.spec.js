const { test, expect } = require( '@playwright/test' );
const { PHP_PROBLEM } = require( './helpers' );

// M2: sign-up, teams, eligibility, mock payment, handicap verification, the funnel and refunds,
// on a real WordPress site. The tests run in order and share the players they create.
test.describe.configure( { mode: 'serial' } );

const uniq = Date.now().toString( 36 );
const PASSWORD = 'correct-horse-battery';
const mail = ( name ) => `e2e-${ uniq }-${ name }@example.test`;
const PNG = Buffer.from( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64' );

// Shared between tests: the portal page address and the pages of players who stay signed in.
const S = { pages: {} };

// Signs in as the admin. The sign-in page sometimes loses the typed password on this test site, so it tries again.
async function login( page ) {
	for ( let attempt = 1; attempt <= 3; attempt++ ) {
		await page.goto( '/wp-login.php' );
		await page.fill( '#user_login', process.env.WP_ADMIN_USER || 'admin' );
		await page.fill( '#user_pass', process.env.WP_ADMIN_PASS || 'admin' );
		await page.click( '#wp-submit' );
		try {
			await page.waitForURL( /wp-admin/, { timeout: 20000 } );
			return;
		} catch ( error ) {
			if ( attempt === 3 ) {
				throw error;
			}
		}
	}
}

async function noPhpProblems( page ) {
	expect( await page.content() ).not.toMatch( PHP_PROBLEM );
}

async function playerPage( browser, baseURL, key ) {
	const context = await browser.newContext( { baseURL } );
	const page = await context.newPage();
	S.pages[ key ] = page;
	return page;
}

async function signUp( page, p ) {
	await page.goto( p.url || S.portal );
	await page.fill( '#cgc-su-name', p.name );
	await page.fill( '#cgc-su-email', p.email );
	await page.fill( '#cgc-su-dob', p.dob || '1985-05-05' );
	await page.selectOption( '#cgc-su-gender', p.gender || 'male' );
	if ( p.passwordless ) {
		await page.check( 'input[name=passwordless]' );
	} else {
		await page.fill( '#cgc-su-pass', PASSWORD );
	}
	await page.click( '#cgc-signup button[type=submit]' );
	await noPhpProblems( page );
}

async function createTeam( page, name, location = 'United Kingdom' ) {
	await page.selectOption( '#cgc-tc-location', { label: location } );
	await page.fill( '#cgc-tc-name', name );
	await page.getByRole( 'button', { name: 'Create team' } ).click();
	await expect( page.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Team created' );
}

async function adminPage( browser, baseURL ) {
	if ( ! S.admin ) {
		const context = await browser.newContext( { baseURL } );
		S.admin = await context.newPage();
		await login( S.admin );
	}
	return S.admin;
}

async function adminFind( page, name ) {
	const res = await page.request.get( `/?cgc_test_m2=find&name=${ encodeURIComponent( name ) }` );
	return res.json();
}

test.beforeAll( async ( { browser, baseURL } ) => {
	// The portal is a block on an ordinary page. Make one the way an editor would.
	const context = await browser.newContext( { baseURL } );
	const page = await context.newPage();
	await login( page );
	const nonce = await ( await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	const res = await page.request.post( '/wp-json/wp/v2/pages', {
		headers: { 'X-WP-Nonce': nonce },
		data: { title: `Enter your team ${ uniq }`, status: 'publish', content: '<!-- wp:cgc/player-portal /-->' },
	} );
	expect( res.ok() ).toBe( true );
	S.portal = ( await res.json() ).link;
	await context.close();
} );

test( 'the portal page draws on the server with sign-up, sign-in and sign-in link forms', async ( { browser, baseURL } ) => {
	const page = await playerPage( browser, baseURL, 'anon' );
	await page.goto( S.portal );
	await noPhpProblems( page );
	await expect( page.locator( 'h2.cgc-portal__title' ) ).toHaveText( 'Enter your team' );
	await expect( page.locator( '#cgc-signup' ) ).toBeVisible();
	await expect( page.locator( '#cgc-signin' ) ).toBeVisible();
	await expect( page.locator( '#cgc-ml-email' ) ).toBeVisible();
} );

test( 'a captain signs up, names a team, pays 150 pounds (demo) and gets a ticket', async ( { browser, baseURL } ) => {
	const page = await playerPage( browser, baseURL, 'a' );
	await signUp( page, { name: 'Alex Captain', email: mail( 'a' ) } );
	await expect( page.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Account created' );
	S.teamA = `Team A ${ uniq }`;
	await createTeam( page, S.teamA );

	const pay = page.getByRole( 'button', { name: 'Pay £150 (demo)' } );
	await expect( pay ).toBeEnabled();
	await pay.click();
	await noPhpProblems( page );
	await expect( page.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Payment received (demo)' );
	await expect( page.locator( '.cgc-portal__ticket' ) ).toContainText( /demo_pi_[a-f0-9]{16}/ );
	await expect( page.locator( '.cgc-portal__ticket' ) ).toContainText( 'Paid (demo)' );

	const found = await adminFind( await adminPage( browser, baseURL ), S.teamA );
	expect( found.team.status ).toBe( 'paid' );
	expect( found.payment ).toMatchObject( { status: 'paid', provider: 'mock', amount_pence: '15000' } );
} );

test( 'a paid team shows as Paid (demo) in the admin payments and registrations screens', async ( { page } ) => {
	await login( page );
	await page.goto( '/wp-admin/admin.php?page=cgc-payments' );
	await noPhpProblems( page );
	const row = page.locator( 'tr[data-payment]', { hasText: S.teamA } );
	await expect( row ).toContainText( 'Paid (demo)' );
	await expect( row ).toContainText( '£150' );
	await expect( row ).toContainText( /demo_pi_/ );

	await page.goto( '/wp-admin/admin.php?page=cgc-registrations' );
	await noPhpProblems( page );
	await expect( page.locator( 'tr[data-team]', { hasText: S.teamA } ) ).toContainText( 'Paid (demo)' );
} );

test( 'someone under 16 cannot sign up', async ( { browser, baseURL } ) => {
	const page = await playerPage( browser, baseURL, 'kid' );
	await signUp( page, { name: 'Too Young', email: mail( 'kid' ), dob: '2012-01-01' } );
	await expect( page.locator( '.cgc-portal__notice--error' ) ).toContainText( 'at least 16' );
	await expect( page.locator( '#cgc-signup' ) ).toBeVisible();
} );

test( 'a player under 18 without a parent or guardian on the team is blocked, then allowed once one joins', async ( { browser, baseURL } ) => {
	const minor = await playerPage( browser, baseURL, 'minor' );
	await signUp( minor, { name: 'Minor E2E', email: mail( 'minor' ), dob: '2010-06-01' } );
	await expect( minor.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Account created' );
	S.teamMinor = `Team Minor ${ uniq }`;
	await createTeam( minor, S.teamMinor );

	// The button is switched off and says why.
	await expect( minor.getByRole( 'button', { name: 'Pay £150 (demo)' } ) ).toBeDisabled();
	await expect( minor.locator( '.cgc-portal__notice--error' ) ).toContainText( 'Players under 18 need a parent or guardian' );

	// Forcing the button on does not help: the server refuses.
	await minor.evaluate( () => {
		const button = [ ...document.querySelectorAll( 'button' ) ].find( ( b ) => b.textContent.includes( 'Pay £150' ) );
		button.disabled = false;
	} );
	await minor.getByRole( 'button', { name: 'Pay £150 (demo)' } ).click();
	await expect( minor.locator( '.cgc-portal__notice--error' ).first() ).toContainText( 'Players under 18 need a parent or guardian' );
	const admin = await adminPage( browser, baseURL );
	const blocked = await adminFind( admin, S.teamMinor );
	expect( blocked.team.status ).toBe( 'draft' );
	expect( blocked.payment ).toBeNull();

	// The captain invites a parent as second player and marks them as the guardian.
	await minor.fill( '#cgc-iv-email', mail( 'guardian' ) );
	await minor.selectOption( '#cgc-iv-role', 'player2' );
	await minor.selectOption( '#cgc-iv-guardian', { label: 'Minor E2E' } );
	await minor.getByRole( 'button', { name: 'Send invite' } ).click();
	await expect( minor.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Invite sent' );
	const link = await minor.locator( '.cgc-portal__invite-link' ).inputValue();
	expect( link ).toMatch( /cgc_invite=[a-f0-9]{64}/ );

	// The parent follows the link, creates an account and accepts.
	const guardian = await playerPage( browser, baseURL, 'guardian' );
	await guardian.goto( link );
	await expect( guardian.locator( '.cgc-portal__note' ) ).toContainText( `Team Minor ${ uniq }` );
	await signUp( guardian, { name: 'Parent E2E', email: mail( 'guardian' ), dob: '1975-03-03', url: link } );
	await expect( guardian.getByRole( 'button', { name: 'Accept' } ) ).toBeVisible();
	await guardian.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( guardian.locator( '.cgc-portal__notice--success' ) ).toContainText( 'You have joined the team' );

	// Now the minor can pay.
	await minor.reload();
	const pay = minor.getByRole( 'button', { name: 'Pay £150 (demo)' } );
	await expect( pay ).toBeEnabled();
	await pay.click();
	await expect( minor.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Payment received (demo)' );
} );

test( 'a pro must be paired with an amateur before the team can pay', async ( { browser, baseURL } ) => {
	const page = await playerPage( browser, baseURL, 'pro' );
	await signUp( page, { name: 'Pat Pro', email: mail( 'pro' ) } );
	await page.check( 'input[name=is_pro]' );
	await page.getByRole( 'button', { name: 'Save profile' } ).click();
	await expect( page.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Profile saved' );
	await createTeam( page, `Team Pro ${ uniq }` );
	await expect( page.locator( '.cgc-portal__notice--error' ) ).toContainText( 'A pro must be paired with an amateur' );
	await expect( page.getByRole( 'button', { name: 'Pay £150 (demo)' } ) ).toBeDisabled();
} );

test( 'a parent who captains the team can enter with their under-18 child', async ( { browser, baseURL } ) => {
	const parent = await playerPage( browser, baseURL, 'pam' );
	await signUp( parent, { name: 'Pam Parent', email: mail( 'pam' ), dob: '1978-02-02' } );
	await createTeam( parent, `Team Pam ${ uniq }` );
	await parent.fill( '#cgc-iv-email', mail( 'kid2' ) );
	await parent.selectOption( '#cgc-iv-role', 'player2' );
	await parent.getByRole( 'button', { name: 'Send invite' } ).click();
	const link = await parent.locator( '.cgc-portal__invite-link' ).inputValue();

	// The child joins the draft team as second player.
	const kid = await playerPage( browser, baseURL, 'kid2' );
	await signUp( kid, { name: 'Kid Two', email: mail( 'kid2' ), dob: '2010-09-09', url: link } );
	await kid.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( kid.locator( '.cgc-portal__notice--success' ) ).toContainText( 'You have joined the team' );

	// The parent cannot pay until they say they are the guardian, and the child cannot claim it.
	await parent.goto( S.portal );
	await expect( parent.getByRole( 'button', { name: 'Pay £150 (demo)' } ) ).toBeDisabled();
	await parent.getByRole( 'button', { name: 'I am the parent or guardian of Kid Two' } ).click();
	await expect( parent.locator( '.cgc-portal__notice--success' ) ).toContainText( 'parent or guardian' );
	await parent.getByRole( 'button', { name: 'Pay £150 (demo)' } ).click();
	await expect( parent.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Payment received (demo)' );
	await kid.goto( S.portal );
	await expect( kid.getByRole( 'button', { name: /I am the parent or guardian/ } ) ).toHaveCount( 0 );
} );

test( 'a parent invited for a player who has since left the team is not made that player\'s guardian', async ( { browser, baseURL } ) => {
	const captain = await playerPage( browser, baseURL, 'cap3' );
	await signUp( captain, { name: 'Cap Three', email: mail( 'cap3' ), dob: '1980-01-01' } );
	await createTeam( captain, `Team Cap3 ${ uniq }` );
	await captain.fill( '#cgc-iv-email', mail( 'kid3' ) );
	await captain.selectOption( '#cgc-iv-role', 'player2' );
	await captain.getByRole( 'button', { name: 'Send invite' } ).click();
	const kidLink = await captain.locator( '.cgc-portal__invite-link' ).inputValue();
	const kid = await playerPage( browser, baseURL, 'kid3' );
	await signUp( kid, { name: 'Kid Three', email: mail( 'kid3' ), dob: '2010-09-09', url: kidLink } );
	await kid.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( kid.locator( '.cgc-portal__notice--success' ) ).toContainText( 'You have joined the team' );

	// The captain invites the child's parent, then the child leaves before the parent answers.
	await captain.goto( S.portal );
	await captain.fill( '#cgc-iv-email', mail( 'mum3' ) );
	await captain.selectOption( '#cgc-iv-role', 'reserve' );
	await captain.selectOption( '#cgc-iv-guardian', { label: 'Kid Three' } );
	await captain.getByRole( 'button', { name: 'Send invite' } ).click();
	const mumLink = await captain.locator( '.cgc-portal__invite-link' ).inputValue();
	await captain.locator( '.cgc-portal__members li', { hasText: 'Kid Three' } ).getByRole( 'button', { name: 'Remove' } ).click();
	await expect( captain.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Removed from the team' );

	const mum = await playerPage( browser, baseURL, 'mum3' );
	await signUp( mum, { name: 'Mum Three', email: mail( 'mum3' ), dob: '1980-02-02', url: mumLink } );
	await mum.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( mum.locator( '.cgc-portal__notice--success' ) ).toContainText( 'You have joined the team' );
	const admin = await adminPage( browser, baseURL );
	const kidRow = await ( await admin.request.get( '/?cgc_test_m2=player&name=Kid%20Three' ) ).json();
	expect( Number( kidRow.guardian_player_id || 0 ) ).toBe( 0 );
} );

test( 'an invite page only names a guardian who is still on the team', async ( { browser, baseURL } ) => {
	const captain = await playerPage( browser, baseURL, 'cap4' );
	await signUp( captain, { name: 'Cap Four', email: mail( 'cap4' ), dob: '1980-01-01' } );
	await createTeam( captain, `Team Cap4 ${ uniq }` );
	await captain.fill( '#cgc-iv-email', mail( 'gee4' ) );
	await captain.selectOption( '#cgc-iv-role', 'player2' );
	await captain.getByRole( 'button', { name: 'Send invite' } ).click();
	const geeLink = await captain.locator( '.cgc-portal__invite-link' ).inputValue();
	const gee = await playerPage( browser, baseURL, 'gee4' );
	await signUp( gee, { name: 'Gee Four', email: mail( 'gee4' ), dob: '1980-03-03', url: geeLink } );
	await gee.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( gee.locator( '.cgc-portal__notice--success' ) ).toContainText( 'You have joined the team' );

	await captain.goto( S.portal );
	await captain.fill( '#cgc-iv-email', mail( 'kid4' ) );
	await captain.selectOption( '#cgc-iv-role', 'reserve' );
	await captain.selectOption( '#cgc-iv-guardian-is', { label: 'Gee Four' } );
	await captain.getByRole( 'button', { name: 'Send invite' } ).click();
	const kidLink = await captain.locator( '.cgc-portal__invite-link' ).inputValue();

	// While the named person is on the team the invite page names them.
	const kid = await playerPage( browser, baseURL, 'kid4' );
	await signUp( kid, { name: 'Kid Four', email: mail( 'kid4' ), dob: '2010-09-09', url: kidLink } );
	await expect( kid.locator( '.cgc-portal__note' ) ).toContainText( 'Gee Four is your parent or guardian' );

	// Once they have left it does not, as accepting would not set them.
	await captain.locator( '.cgc-portal__members li', { hasText: 'Gee Four' } ).getByRole( 'button', { name: 'Remove' } ).click();
	await expect( captain.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Removed from the team' );
	await kid.goto( kidLink );
	await expect( kid.getByRole( 'button', { name: 'Accept' } ) ).toBeVisible();
	await expect( kid.locator( '.cgc-portal__note' ) ).toHaveCount( 0 );
} );

test( 'a player cannot be on a second team', async ( { browser, baseURL } ) => {
	const b = await playerPage( browser, baseURL, 'b' );
	await signUp( b, { name: 'Bea Captain', email: mail( 'b' ) } );
	S.teamB = `Team B ${ uniq }`;
	await createTeam( b, S.teamB );

	// Player A is already on a team, so the invite itself is refused.
	await b.fill( '#cgc-iv-email', mail( 'a' ) );
	await b.selectOption( '#cgc-iv-role', 'player2' );
	await b.getByRole( 'button', { name: 'Send invite' } ).click();
	await expect( b.locator( '.cgc-portal__notice--error' ) ).toContainText( 'already on a team' );

	// A new player is invited, then joins another team first. Accepting the older invite is refused.
	await b.fill( '#cgc-iv-email', mail( 'd' ) );
	await b.selectOption( '#cgc-iv-role', 'reserve' );
	await b.getByRole( 'button', { name: 'Send invite' } ).click();
	const link = await b.locator( '.cgc-portal__invite-link' ).inputValue();

	const d = await playerPage( browser, baseURL, 'd' );
	await signUp( d, { name: 'Dan Captain', email: mail( 'd' ) } );
	await createTeam( d, `Team D ${ uniq }` );
	await d.goto( link );
	await d.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( d.locator( '.cgc-portal__notice--error' ) ).toContainText( 'already on a team' );

	const admin = await adminPage( browser, baseURL );
	expect( ( await adminFind( admin, S.teamB ) ).active_members ).toBe( 1 );
} );

test( 'a captain can cancel an invite and remove a player', async () => {
	const b = S.pages.b;
	await b.goto( S.portal );
	await expect( b.locator( '.cgc-portal__members li', { hasText: mail( 'd' ) } ) ).toContainText( 'invited' );
	await b.locator( '.cgc-portal__members li', { hasText: mail( 'd' ) } ).getByRole( 'button', { name: 'Cancel invite' } ).click();
	await expect( b.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Removed from the team' );
	await expect( b.locator( '.cgc-portal__members li', { hasText: mail( 'd' ) } ) ).toHaveCount( 0 );
} );

test( 'a profile shows the tier live, and a screenshot goes to the admin queue to be approved, adjusted or rejected', async ( { page } ) => {
	const a = S.pages.a;
	await a.goto( S.portal );
	await a.selectOption( '#cgc-pf-body', 'england_golf' );
	await a.fill( '#cgc-pf-whs', 'ENG-123456' );
	await a.fill( '#cgc-pf-index', '12.4' );
	await a.fill( '#cgc-pf-rounds', '2' );
	await expect( a.locator( '[data-cgc-tier-badge]' ) ).toHaveText( 'No tier' );
	await a.fill( '#cgc-pf-rounds', '15' );
	await expect( a.locator( '[data-cgc-tier-badge]' ) ).toHaveText( 'T1' );
	await a.getByRole( 'button', { name: 'Save profile' } ).click();
	await expect( a.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Profile saved' );
	await expect( a.locator( '[data-cgc-tier-badge]' ) ).toHaveText( 'T1' );
	await expect( a.locator( '#cgc-profile' ) ).toContainText( 'Not verified' );

	// Players need a tier before they can send a screenshot.
	const guardian = S.pages.guardian;
	await guardian.goto( S.portal );
	await guardian.fill( '#cgc-pf-index', '20' );
	await guardian.fill( '#cgc-pf-rounds', '5' );
	await guardian.getByRole( 'button', { name: 'Save profile' } ).click();
	await expect( guardian.locator( '[data-cgc-tier-badge]' ) ).toHaveText( 'T2' );

	const d = S.pages.d;
	await d.goto( S.portal );
	await d.fill( '#cgc-pf-index', '30' );
	await d.fill( '#cgc-pf-rounds', '4' );
	await d.getByRole( 'button', { name: 'Save profile' } ).click();
	await expect( d.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Profile saved' );
	// An index above 28 is capped automatically, and the player is told so (here and on the profile).
	await expect( d.locator( '.cgc-portal__notice--success' ) ).toContainText( 'capped at 28.0 automatically' );
	await expect( d.locator( '[data-cgc-cap-note]' ) ).toContainText( 'Your index of 30.0' );

	for ( const p of [ a, guardian, d ] ) {
		await p.setInputFiles( '#cgc-hu-file', { name: 'handicap.png', mimeType: 'image/png', buffer: PNG } );
		await p.getByRole( 'button', { name: 'Upload screenshot' } ).click();
		await expect( p.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Screenshot received' );
		await expect( p.locator( '#cgc-profile' ) ).toContainText( 'Waiting for an organiser' );
	}

	await login( page );
	await page.goto( '/wp-admin/admin.php?page=cgc-handicaps' );
	await noPhpProblems( page );
	const rowFor = ( name ) => page.locator( 'tr[data-verification]', { hasText: name } );
	await expect( rowFor( mail( 'a' ) ) ).toContainText( 'Index 12.4, 15 rounds' );
	await expect( rowFor( mail( 'a' ) ) ).toContainText( 'T1' );
	await expect( rowFor( mail( 'a' ) ).getByRole( 'link', { name: 'View screenshot' } ) ).toHaveAttribute( 'href', /cgc-handicap-[a-f0-9]{16}\.png/ );

	// Approve.
	await rowFor( mail( 'a' ) ).getByRole( 'button', { name: 'Approve' } ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Decision saved' );
	await expect( rowFor( mail( 'a' ) ) ).toHaveCount( 0 );

	// Reject needs a reason.
	await rowFor( mail( 'd' ) ).getByRole( 'button', { name: 'Reject' } ).click();
	await expect( page.locator( '.bw-notice--danger' ) ).toContainText( 'Give a reason' );
	await expect( rowFor( mail( 'd' ) ) ).toHaveCount( 1 );
	await rowFor( mail( 'd' ) ).locator( 'input[name=reason]' ).fill( 'Screenshot does not show a name' );
	await rowFor( mail( 'd' ) ).getByRole( 'button', { name: 'Reject' } ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Decision saved' );

	// Adjust the index and rounds.
	const row = rowFor( mail( 'guardian' ) );
	const verificationId = await row.getAttribute( 'data-verification' );
	await row.locator( 'input[name=index]' ).fill( '18.4' );
	await row.locator( 'input[name=rounds]' ).fill( '12' );
	await row.locator( 'input[name=reason]' ).fill( 'Screenshot shows 18.4 and 12 rounds' );
	await row.getByRole( 'button', { name: 'Adjust' } ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Decision saved' );

	// Players see the outcome. The adjusted tier is recalculated from the adjusted rounds.
	await a.reload();
	await expect( a.locator( '#cgc-profile' ) ).toContainText( 'Verified' );
	await d.reload();
	await expect( d.locator( '#cgc-profile' ) ).toContainText( 'Rejected' );
	await guardian.reload();
	await expect( guardian.locator( '[data-cgc-tier-badge]' ) ).toHaveText( 'T1' );
	await expect( guardian.locator( '#cgc-profile' ) ).toContainText( 'Verified' );
	await expect( guardian.locator( '#cgc-pf-index' ) ).toHaveValue( '18.4' );

	// Every decision is audited with the reason.
	const audit = await ( await page.request.get( `/?cgc_test_m2=audit&entity=handicap_verification&id=${ verificationId }` ) ).json();
	expect( audit ).toHaveLength( 1 );
	expect( audit[ 0 ] ).toMatchObject( { action: 'handicap.adjust', reason: 'Screenshot shows 18.4 and 12 rounds' } );
	expect( JSON.parse( audit[ 0 ].before_json ) ).toMatchObject( { rounds_12m: 5 } );
	expect( JSON.parse( audit[ 0 ].after_json ) ).toMatchObject( { rounds_12m: 12, verification_status: 'verified' } );
} );

test( 'a paid team cannot take a player who breaks the entry rules, and a profile change cannot break them either', async ( { browser, baseURL } ) => {
	// The paid minor team takes a second under-18 as a reserve: refused, as that player has no guardian on the team.
	const minor = S.pages.minor;
	await minor.goto( S.portal );
	await minor.fill( '#cgc-iv-email', mail( 'minor2' ) );
	await minor.selectOption( '#cgc-iv-role', 'reserve' );
	await minor.getByRole( 'button', { name: 'Send invite' } ).click();
	const link = await minor.locator( '.cgc-portal__invite-link' ).inputValue();
	const second = await playerPage( browser, baseURL, 'minor2' );
	await signUp( second, { name: 'Minor Two', email: mail( 'minor2' ), dob: '2010-07-07', url: link } );
	await second.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( second.locator( '.cgc-portal__notice--error' ) ).toContainText( 'Players under 18 need a parent or guardian' );
	const admin = await adminPage( browser, baseURL );
	expect( ( await adminFind( admin, S.teamMinor ) ).active_members ).toBe( 2 );

	// Another under-18 can join the same paid team once the invite names the parent who is already on it.
	await minor.goto( S.portal );
	await minor.fill( '#cgc-iv-email', mail( 'minor3' ) );
	await minor.selectOption( '#cgc-iv-role', 'reserve' );
	await minor.selectOption( '#cgc-iv-guardian-is', { label: 'Parent E2E' } );
	await minor.getByRole( 'button', { name: 'Send invite' } ).click();
	const link3 = await minor.locator( '.cgc-portal__invite-link' ).inputValue();
	const third = await playerPage( browser, baseURL, 'minor3' );
	await signUp( third, { name: 'Minor Three', email: mail( 'minor3' ), dob: '2010-08-08', url: link3 } );
	// The invitee sees who is named before accepting.
	await expect( third.locator( '.cgc-portal__note' ) ).toContainText( 'Parent E2E is your parent or guardian' );
	await third.getByRole( 'button', { name: 'Accept' } ).click();
	await expect( third.locator( '.cgc-portal__notice--success' ) ).toContainText( 'You have joined the team' );
	expect( ( await adminFind( admin, S.teamMinor ) ).active_members ).toBe( 3 );
	// Everyone on the team sees who the under-18 named.
	await minor.goto( S.portal );
	await expect( minor.locator( '.cgc-portal__members li', { hasText: 'Minor Three' } ) ).toContainText( 'Parent or guardian: Parent E2E' );

	// The parent cannot change their date of birth to under 18 while the minor depends on them.
	const parent = S.pages.guardian;
	await parent.goto( S.portal );
	await parent.fill( '#cgc-pf-dob', '2010-01-01' );
	await parent.getByRole( 'button', { name: 'Save profile' } ).click();
	await expect( parent.locator( '.cgc-portal__notice--error' ) ).toContainText( 'Players under 18 need a parent or guardian' );
	await parent.goto( S.portal );
	await expect( parent.locator( '#cgc-pf-dob' ) ).toHaveValue( '1975-03-03' );
} );

test( 'the captain can hand the captaincy to another member, and an organiser can too, and both are audited', async ( { browser, baseURL } ) => {
	const parent = S.pages.pam;
	const admin = await adminPage( browser, baseURL );
	const team = await adminFind( admin, `Team Pam ${ uniq }` );
	await parent.goto( S.portal );
	const kid = parent.locator( '.cgc-portal__members li', { hasText: 'Kid Two' } );
	await kid.locator( '[data-cgc-make-captain]' ).click();
	await expect( parent.locator( '.cgc-portal__notice--success' ) ).toContainText( 'The captain was changed' );
	await expect( parent.locator( '.cgc-portal__members li' ).first() ).toContainText( 'Kid Two' );
	let audit = await ( await admin.request.get( `/?cgc_test_m2=audit&entity=team&id=${ team.team.id }` ) ).json();
	audit = audit.filter( ( row ) => row.action === 'team.captain_change' );
	expect( audit ).toHaveLength( 1 );
	expect( audit[ 0 ].reason ).toContain( 'Kid Two is now the captain, in place of Pam Parent' );
	expect( audit[ 0 ].reason ).toContain( 'the captain' );

	// Pam is no longer the captain, so she cannot do it again. An organiser can put her back, from the Registrations screen.
	await parent.goto( S.portal );
	await expect( parent.locator( '[data-cgc-make-captain]' ) ).toHaveCount( 0 );
	await admin.goto( '/wp-admin/admin.php?page=cgc-registrations' );
	await noPhpProblems( admin );
	const form = admin.locator( `[data-cgc-captain-form="${ team.team.id }"]` );
	await form.locator( 'select[name=member_id]' ).selectOption( { label: 'Pam Parent' } );
	await form.getByRole( 'button', { name: 'Make captain' } ).click();
	await expect( admin.locator( '.bw-notice--success' ) ).toContainText( 'The captain was changed' );
	audit = ( await ( await admin.request.get( `/?cgc_test_m2=audit&entity=team&id=${ team.team.id }` ) ).json() ).filter( ( row ) => row.action === 'team.captain_change' );
	expect( audit ).toHaveLength( 2 );
	expect( audit[ 1 ].reason ).toContain( 'Pam Parent is now the captain' );
	expect( audit[ 1 ].reason ).toContain( 'an organiser' );
	expect( JSON.parse( audit[ 1 ].after_json ).captain_player_id ).not.toBe( JSON.parse( audit[ 1 ].before_json ).captain_player_id );
} );

test( 'a refused profile save leaves a waiting verification in the queue', async ( { browser, baseURL } ) => {
	const parent = S.pages.guardian;
	await parent.goto( S.portal );
	await parent.setInputFiles( '#cgc-hu-file', { name: 'handicap.png', mimeType: 'image/png', buffer: PNG } );
	await parent.getByRole( 'button', { name: 'Upload screenshot' } ).click();
	await expect( parent.locator( '#cgc-profile' ) ).toContainText( 'Waiting for an organiser' );

	// A new index and a date of birth that would break the team: refused, and nothing is cancelled.
	await parent.fill( '#cgc-pf-index', '17.0' );
	await parent.fill( '#cgc-pf-dob', '2010-01-01' );
	await parent.getByRole( 'button', { name: 'Save profile' } ).click();
	await expect( parent.locator( '.cgc-portal__notice--error' ) ).toContainText( 'Players under 18 need a parent or guardian' );
	await parent.goto( S.portal );
	await expect( parent.locator( '#cgc-profile' ) ).toContainText( 'Waiting for an organiser' );
	const admin = await adminPage( browser, baseURL );
	await admin.goto( '/wp-admin/admin.php?page=cgc-handicaps' );
	await expect( admin.locator( 'tr[data-verification]', { hasText: mail( 'guardian' ) } ) ).toHaveCount( 1 );
} );

test( 'changing the handicap details of a verified player cancels the verification', async () => {
	const a = S.pages.a;
	await a.goto( S.portal );
	await a.fill( '#cgc-pf-index', '11.9' );
	await a.getByRole( 'button', { name: 'Save profile' } ).click();
	await expect( a.locator( '#cgc-profile' ) ).toContainText( 'Not verified' );
} );

test( 'a sign-in link works once, and a sign-up without a password emails one', async ( { browser, baseURL, page } ) => {
	await login( page );
	const adminEmail = ( await ( await page.request.get( '/?cgc_test_m2=admin_email' ) ).json() ).email;
	const anon = await playerPage( browser, baseURL, 'magic' );
	await anon.goto( S.portal );
	await anon.fill( '#cgc-ml-email', mail( 'a' ) );
	await anon.getByRole( 'button', { name: 'Email me a link' } ).click();
	await expect( anon.locator( '.cgc-portal__notice--success' ) ).toContainText( 'sign-in link is on its way' );

	// The same answer for an address with no account.
	await anon.fill( '#cgc-ml-email', mail( 'nobody' ) );
	await anon.getByRole( 'button', { name: 'Email me a link' } ).click();
	await expect( anon.locator( '.cgc-portal__notice--success' ) ).toContainText( 'sign-in link is on its way' );

	// Administrator accounts get no sign-in link, and the answer looks the same.
	await anon.fill( '#cgc-ml-email', adminEmail );
	await anon.getByRole( 'button', { name: 'Email me a link' } ).click();
	await expect( anon.locator( '.cgc-portal__notice--success' ) ).toContainText( 'sign-in link is on its way' );

	await page.goto( '/wp-admin/admin.php?page=cgc-emails' );
	await noPhpProblems( page );
	const body = await page.locator( 'tr', { hasText: mail( 'a' ) } ).first().locator( '[data-email-body]' ).innerText();
	const link = body.match( /https?:\/\/\S+cgc_magic=[a-f0-9]{64}\S*/ )[ 0 ];
	await expect( page.locator( 'tr', { hasText: mail( 'nobody' ) } ) ).toHaveCount( 0 );
	// Organisers are emailed about reserve requests (M8), so only a sign-in link to the admin would be wrong.
	await expect( page.locator( 'tr', { hasText: adminEmail } ).filter( { hasText: 'cgc_magic=' } ) ).toHaveCount( 0 );

	const first = await playerPage( browser, baseURL, 'magic1' );
	await first.goto( link );
	await first.getByRole( 'button', { name: 'Continue' } ).click();
	await expect( first.locator( '.cgc-portal__notice--success' ) ).toContainText( 'You are signed in' );
	await expect( first.locator( '.cgc-portal__who' ) ).toContainText( 'Alex Captain' );

	const second = await playerPage( browser, baseURL, 'magic2' );
	await second.goto( link );
	await second.getByRole( 'button', { name: 'Continue' } ).click();
	await expect( second.locator( '.cgc-portal__notice--error' ) ).toContainText( 'expired or was already used' );
	await expect( second.locator( '#cgc-signup' ) ).toBeVisible();

	const nopass = await playerPage( browser, baseURL, 'nopass' );
	await signUp( nopass, { name: 'No Password', email: mail( 'nopass' ), passwordless: true } );
	await expect( nopass.locator( '.cgc-portal__notice--success' ) ).toContainText( 'Check your email' );
	await expect( nopass.locator( '#cgc-signin' ) ).toBeVisible();
} );

test( 'the registration funnel counts match seeded data, and a verified paid team can be approved', async ( { page } ) => {
	await login( page );
	const seeded = await ( await page.request.get( '/?cgc_test_m2=seed' ) ).json();
	await page.goto( `/wp-admin/admin.php?page=cgc-registrations&tournament=${ seeded.tournament_id }` );
	await noPhpProblems( page );
	for ( const [ key, count ] of Object.entries( seeded.expected ) ) {
		await expect( page.locator( `[data-funnel="${ key }"]` ) ).toHaveText( String( count ) );
	}

	// Only the paid team with two verified players offers Approve.
	await expect( page.locator( 'tr[data-team]', { hasText: 'Seed stage 4' } ).getByRole( 'button', { name: 'Approve' } ) ).toHaveCount( 0 );
	const stage5 = page.locator( 'tr[data-team]', { hasText: 'Seed stage 5' } );
	const teamId = await stage5.getAttribute( 'data-team' );
	await stage5.getByRole( 'button', { name: 'Approve' } ).click();
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Team approved' );
	await expect( page.locator( '[data-funnel="approved"]' ) ).toHaveText( '3' );
	await expect( page.locator( '[data-funnel="grouped"]' ) ).toHaveText( '1' );

	const audit = await ( await page.request.get( `/?cgc_test_m2=audit&entity=team&id=${ teamId }` ) ).json();
	expect( audit.map( ( r ) => r.action ) ).toEqual( [ 'team.approve' ] );
} );

test( 'removing a verified player from an approved team withdraws the approval', async ( { browser, baseURL } ) => {
	const page = await adminPage( browser, baseURL );
	const result = await ( await page.request.get( '/?cgc_test_m2=remove_second&name=Seed%20stage%206' ) ).json();
	expect( result.removed ).toBe( true );
	expect( result.status ).toBe( 'paid' );
	const audit = await ( await page.request.get( `/?cgc_test_m2=audit&entity=team&id=${ result.team_id }` ) ).json();
	expect( audit.map( ( r ) => r.action ) ).toEqual( [ 'team.approval_withdrawn' ] );
} );

test( 'a refund writes an audit row, changes the status and frees the players', async ( { page } ) => {
	await login( page );
	const before = await adminFind( page, S.teamA );
	expect( before.payment.status ).toBe( 'paid' );
	const paymentId = before.payment.id;

	await page.goto( '/wp-admin/admin.php?page=cgc-payments' );
	await expect( page.locator( '.bw-notice--warning' ) ).toContainText( 'non-refundable except when a region is cancelled' );
	const row = page.locator( `tr[data-payment="${ paymentId }"]` );
	await row.locator( 'input[name=reason]' ).fill( 'Region cancelled for low numbers' );
	await row.getByRole( 'button', { name: 'Refund (mock)' } ).click();
	await noPhpProblems( page );
	await expect( page.locator( '.bw-notice--success' ) ).toContainText( 'Refund made (demo). The team is withdrawn.' );
	await expect( page.locator( `tr[data-payment="${ paymentId }"]` ) ).toContainText( 'Refunded (demo)' );
	await expect( page.locator( `tr[data-payment="${ paymentId }"]` ).getByRole( 'button', { name: 'Refund (mock)' } ) ).toHaveCount( 0 );

	const after = await adminFind( page, S.teamA );
	expect( after.payment ).toMatchObject( { status: 'refunded', refunded_pence: '15000', refund_reason: 'Region cancelled for low numbers' } );
	expect( after.team.status ).toBe( 'withdrawn' );
	expect( after.active_members ).toBe( 0 );

	const audit = await ( await page.request.get( `/?cgc_test_m2=audit&entity=payment&id=${ paymentId }` ) ).json();
	expect( audit ).toHaveLength( 1 );
	expect( audit[ 0 ] ).toMatchObject( { action: 'payment.refund', reason: 'Region cancelled for low numbers' } );
	expect( JSON.parse( audit[ 0 ].before_json ).payment ).toMatchObject( { status: 'paid' } );
	expect( JSON.parse( audit[ 0 ].after_json ).payment ).toMatchObject( { status: 'refunded', refunded_pence: 15000 } );
	expect( JSON.parse( audit[ 0 ].after_json ).team ).toMatchObject( { status: 'withdrawn' } );

	// A refund needs a reason, and a payment can only be refunded once.
	const noReason = await ( await page.request.get( `/?cgc_test_m2=refund_no_reason&id=${ paymentId }` ) ).json();
	expect( noReason.code ).toBe( 'cgc_reason_required' );
	expect( ( await ( await page.request.get( `/?cgc_test_m2=audit&entity=payment&id=${ paymentId }` ) ).json() ) ).toHaveLength( 1 );

	// The captain is free to enter another team.
	const captain = S.pages.a;
	await captain.goto( S.portal );
	await expect( captain.locator( '#cgc-tc-name' ) ).toBeVisible();
} );

test( 'a failed save whose audit row also fails still says Refund again is safe, because the claim holds the reference', async ( { page } ) => {
	await login( page );
	const before = await adminFind( page, S.teamMinor );
	const result = await ( await page.request.get( `/?cgc_test_m2=refund_nothing_saved&keep_claim=1&id=${ before.payment.id }` ) ).json();
	expect( result.code ).toBe( 'cgc_refund_not_saved' );
	// Trying again with the audit log failing as well keeps saying the same, and never asks the provider again.
	const again = await ( await page.request.get( `/?cgc_test_m2=refund_nothing_saved&keep_claim=1&id=${ before.payment.id }` ) ).json();
	expect( again.code ).toBe( 'cgc_refund_not_saved' );
	await page.request.get( `/?cgc_test_m2=clear_claim&id=${ before.payment.id }` );
} );

test( 'a refund that cannot be saved or noted tells the organiser not to refund again', async ( { page } ) => {
	await login( page );
	const before = await adminFind( page, S.teamMinor );
	expect( before.payment.status ).toBe( 'paid' );
	const result = await ( await page.request.get( `/?cgc_test_m2=refund_nothing_saved&id=${ before.payment.id }` ) ).json();
	expect( result.code ).toBe( 'cgc_refund_not_saved_manual' );
	// The claim is still there and new, so another refund is told the first is still going through.
	const going = await ( await page.request.get( `/?cgc_test_m2=refund_plain&id=${ before.payment.id }` ) ).json();
	expect( going.code ).toBe( 'cgc_refund_in_progress' );
	// Once the claim is old, nobody knows what happened, so a refund is still refused and a person must check.
	await page.request.get( `/?cgc_test_m2=age_claim&id=${ before.payment.id }` );
	const blocked = await ( await page.request.get( `/?cgc_test_m2=refund_plain&id=${ before.payment.id }` ) ).json();
	expect( blocked.code ).toBe( 'cgc_refund_pending' );
	await page.request.get( `/?cgc_test_m2=clear_claim&id=${ before.payment.id }` );
	expect( ( await adminFind( page, S.teamMinor ) ).payment.status ).toBe( 'paid' );
	expect( ( await ( await page.request.get( `/?cgc_test_m2=audit&entity=payment&id=${ before.payment.id }` ) ).json() ) ).toHaveLength( 0 );
} );

test( 'a refund the provider made but the site could not save is recorded, and trying again saves it without a second refund', async ( { page } ) => {
	await login( page );
	const before = await adminFind( page, S.teamMinor );
	expect( before.payment.status ).toBe( 'paid' );
	const id = before.payment.id;
	const failed = await ( await page.request.get( `/?cgc_test_m2=refund_withdraw_fails&id=${ id }` ) ).json();
	expect( failed.code ).toBe( 'cgc_refund_not_saved' );

	// Nothing was half saved: the payment, the team and its players are as before.
	const mid = await adminFind( page, S.teamMinor );
	expect( mid.payment.status ).toBe( 'paid' );
	expect( mid.team.status ).toBe( before.team.status );
	expect( mid.active_members ).toBe( before.active_members );
	expect( ( await ( await page.request.get( `/?cgc_test_m2=audit&entity=payment&id=${ id }` ) ).json() ).map( ( r ) => r.action ) ).toEqual( [ 'payment.refund_unsaved' ] );

	// Trying again saves the refund with the same provider reference.
	const again = await ( await page.request.get( `/?cgc_test_m2=refund_plain&id=${ id }` ) ).json();
	expect( again.code ).toBe( 'refunded' );
	const done = await adminFind( page, S.teamMinor );
	expect( done.payment.status ).toBe( 'refunded' );
	expect( done.team.status ).toBe( 'withdrawn' );
	const audit = await ( await page.request.get( `/?cgc_test_m2=audit&entity=payment&id=${ id }` ) ).json();
	expect( audit.map( ( r ) => r.action ) ).toEqual( [ 'payment.refund_unsaved', 'payment.refund' ] );
	expect( JSON.parse( audit[ 1 ].after_json ).payment.refund_ref ).toBe( JSON.parse( audit[ 0 ].after_json ).payment.refund_ref );
} );

test( 'a second payment for a team that already paid is given back, or flagged when the provider refuses', async ( { page } ) => {
	await login( page );
	const given = await ( await page.request.get( '/?cgc_test_m2=dup_checkout' ) ).json();
	expect( given.code ).toBe( 'cgc_already_paid' );
	expect( given.payment.status ).toBe( 'refunded' );

	const refused = await ( await page.request.get( '/?cgc_test_m2=dup_checkout&refund_fails=1' ) ).json();
	expect( refused.code ).toBe( 'cgc_duplicate_not_refunded' );
	// The money is still held, so the payment is not marked refunded, and an audit row says so.
	expect( refused.payment.status ).toBe( 'paid' );
	const audit = await ( await page.request.get( `/?cgc_test_m2=audit&entity=payment&id=${ refused.payment.id }` ) ).json();
	expect( audit.map( ( r ) => r.action ) ).toEqual( [ 'payment.duplicate_not_refunded' ] );
} );

test( 'two refunds of one payment at the same moment ask the provider once', async ( { page } ) => {
	await login( page );
	const race = await ( await page.request.get( '/?cgc_test_m2=refund_race' ) ).json();
	expect( race.first ).toBe( 'refunded' );
	expect( race.second ).toBe( 'cgc_not_refundable' );
	expect( race.provider_refunds ).toBe( 1 );
	expect( race.audit_rows ).toBe( 1 );
	expect( race.claim_left ).toBe( 0 );
} );

test( 'refunding a leftover duplicate payment keeps the team and its players', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=duplicate_refund' ) ).json();
	expect( r.duplicate_code ).toBe( 'cgc_duplicate_not_refunded' );
	expect( r.refund_code ).toBe( 'ok' );
	// The organiser is not told the team was withdrawn when it was not.
	expect( r.withdrawn ).toBe( false );
	expect( r.duplicate_status ).toBe( 'refunded' );
	expect( r.original_status ).toBe( 'paid' );
	expect( r.team_status ).toBe( 'paid' );
	expect( r.audit_team ).toBe( 'paid' );
	expect( r.active_members ).toBe( 2 );
	expect( r.latest_id ).toBe( r.original_id );
} );

test( 'a duplicate that was refunded automatically does not hide the payment that is still paid', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=auto_refunded' ) ).json();
	expect( r.duplicate_code ).toBe( 'cgc_already_paid' );
	expect( r.duplicate_id ).toBeGreaterThan( r.original_id );
	expect( r.latest_id ).toBe( r.original_id );
	expect( r.latest_status ).toBe( 'paid' );
	expect( r.listed_payment ).toBe( 'paid' );
	expect( r.team_status ).toBe( 'paid' );
} );

test( 'a database failure when marking the team paid gives the money back and says to try again', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=db_fail' ) ).json();
	expect( r.code ).toBe( 'cgc_db_error' );
	expect( r.payment_status ).toBe( 'refunded' );
	expect( r.team_status ).toBe( 'draft' );
} );

test( 'approving or rechecking a team that a refund just withdrew does not bring it back', async ( { page } ) => {
	await login( page );
	const approve = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=approve_race' ) ).json();
	expect( approve.code ).toBe( 'cgc_db_error' );
	expect( approve.team_status ).toBe( 'withdrawn' );
	const recheck = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=recheck_race' ) ).json();
	expect( recheck.changed ).toBe( false );
	expect( recheck.team_status ).toBe( 'withdrawn' );
} );

test( 'refunding both payments of a team at the same moment withdraws the team', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=two_payments' ) ).json();
	expect( r.inner ).toBe( 'ok' );
	expect( r.outer ).toBe( 'ok' );
	// The second refund to be saved sees that nothing is paid any more.
	expect( r.team_status ).toBe( 'withdrawn' );
	expect( r.active_members ).toBe( 0 );
} );

test( 'refunding a payment left behind on a draft team does not withdraw the team', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=stranded' ) ).json();
	expect( r.checkout_code ).toBe( 'cgc_paid_not_saved' );
	expect( r.payment_status ).toBe( 'paid' );
	expect( r.refund_code ).toBe( 'ok' );
	expect( r.payment_after ).toBe( 'refunded' );
	expect( r.team_status ).toBe( 'draft' );
	expect( r.active_members ).toBe( 2 );
} );

test( 'a duplicate the provider refunded but the site could not mark is finished later without a second provider refund', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=unmarked' ) ).json();
	expect( r.checkout_code ).toBe( 'cgc_refund_not_saved' );
	expect( r.status_before ).toBe( 'paid' );
	expect( r.refund_code ).toBe( 'ok' );
	expect( r.provider_refunds ).toBe( 0 );
	expect( r.status_after ).toBe( 'refunded' );
	expect( r.team_status ).toBe( 'paid' );
} );

test( 'a charge the provider gave back but the site could not mark does not keep a team entered later', async ( { page } ) => {
	await login( page );
	const retry = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=unmarked_retry' ) ).json();
	// The captain is told to try again, because the money came back and the team is still a draft.
	expect( retry.first_code ).toBe( 'cgc_db_error' );
	expect( retry.old_status ).toBe( 'paid' );
	expect( retry.second_code ).toBe( 'ok' );
	expect( retry.team_after_pay ).toBe( 'paid' );
	expect( retry.refund_code ).toBe( 'ok' );
	expect( retry.team_status ).toBe( 'withdrawn' );
	expect( retry.active_members ).toBe( 0 );

	const original = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=unmarked_original' ) ).json();
	expect( original.checkout_code ).toBe( 'cgc_refund_not_saved' );
	expect( original.refund_code ).toBe( 'ok' );
	expect( original.team_status ).toBe( 'withdrawn' );
	expect( original.active_members ).toBe( 0 );
} );

test( 'refunding the only payment of a team in a later state withdraws it', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=later_status' ) ).json();
	expect( r.refund_code ).toBe( 'ok' );
	expect( r.team_status ).toBe( 'withdrawn' );
	expect( r.active_members ).toBe( 0 );
} );

test( 'a payment the provider gave back but the site could not mark does not count as paid on any screen or in the funnel', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=unmarked_views' ) ).json();
	expect( r.only_flagged.latest_id ).toBe( r.old_id );
	expect( r.only_flagged.latest_status ).toBe( 'refunded' );
	expect( r.only_flagged.listed ).toBe( 'refunded' );
	expect( r.only_flagged.funnel_paid ).toBe( 0 );
	// After a real payment, the real one is the one shown even though the old row has the lower id.
	expect( r.new_id ).toBeGreaterThan( r.old_id );
	expect( r.after_paying.latest_id ).toBe( r.new_id );
	expect( r.after_paying.latest_status ).toBe( 'paid' );
	expect( r.after_paying.listed ).toBe( 'paid' );
	expect( r.after_paying.funnel_paid ).toBe( 1 );
} );

test( 'a team whose only fee the provider gave back cannot be approved, and the organiser is told why', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=approve_unmarked' ) ).json();
	expect( r.code ).toBe( 'cgc_not_approvable' );
	expect( r.message ).toContain( 'refunded' );
	expect( r.team_status ).toBe( 'paid' );
} );

test( 'a charge the site could not save as paid is given back at once and the team stays a draft', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=charge_unsaved' ) ).json();
	expect( r.code ).toBe( 'cgc_db_error' );
	expect( r.provider_refunds ).toBe( 1 );
	expect( r.payment_status ).toBe( 'refunded' );
	expect( r.team_status ).toBe( 'draft' );
	expect( r.audit_ref ).toMatch( /^demo_pi_x/ );
} );

test( 'a charge the site could not save and the provider will not give back keeps its reference for an organiser', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=charge_unsaved_stuck' ) ).json();
	expect( r.code ).toBe( 'cgc_paid_not_saved' );
	expect( r.message ).toContain( 'Do not pay again' );
	expect( r.message ).toMatch( /reference demo_pi_x/ );
	// A second payment is refused while the first is neither saved nor given back.
	expect( r.second_code ).toBe( 'cgc_paid_not_saved' );
	// The Payments list shows it as paid with its reference, and an organiser can refund it, which frees the team to pay.
	expect( r.listed.status ).toBe( 'paid' );
	// Every other screen agrees it is paid.
	expect( r.views ).toEqual( { registrations: 'paid', latest: 'paid', funnel_paid: 1 } );
	expect( r.listed.ref ).toMatch( /^demo_pi_x/ );
	expect( r.refund_code ).toBe( 'ok' );
	expect( r.refunds ).toBe( 1 );
	expect( r.after ).toBe( 'refunded' );
	expect( r.third_code ).toBe( 'ok' );
	expect( r.team_status ).toBe( 'draft' );
	expect( r.audit_ref ).toMatch( /^demo_pi_x/ );
} );

test( 'a stuck charge saved only in the option shows the same status on every screen', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=charge_unsaved_nolog' ) ).json();
	expect( r.views ).toMatchObject( { registrations: 'paid', latest: 'paid', funnel_paid: 1, list: 'paid' } );
	// The team's ticket keeps the provider reference, which is only in the option.
	expect( r.views.latest_ref ).toMatch( /^demo_pi_x/ );
} );

test( 'a stranded payment whose refund the provider made but the site could not save no longer blocks the captain', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=stranded_refund_claim' ) ).json();
	expect( r.second_before ).toBe( 'cgc_payment_in_progress' );
	expect( r.refund_code ).toBe( 'cgc_refund_not_saved' );
	expect( r.payment_status ).toBe( 'paid' );
	expect( r.latest_status ).toBe( 'refunded' );
	expect( r.second_after ).toBe( 'ok' );
} );

test( 'a stuck charge refunded by the provider but saved only in the refund claim no longer blocks the captain', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=stuck_refund_claim' ) ).json();
	expect( r.second_before ).toBe( 'cgc_paid_not_saved' );
	expect( r.refund_code ).toBe( 'cgc_refund_not_saved' );
	expect( r.listed_confirmed ).toBe( 1 );
	expect( r.second_after ).toBe( 'ok' );
} );

test( 'the Payments list says a refund the provider made is not saved yet and keeps the Refund button', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=stuck_refund_claim&skip_pay=1' ) ).json();
	await page.goto( `/wp-admin/admin.php?page=cgc-payments&tournament=${ r.tid }` );
	await noPhpProblems( page );
	const row = page.locator( `tr[data-payment="${ r.pay_id }"]` );
	await expect( row ).toContainText( 'Refunded, not saved yet' );
	await expect( row.locator( '[data-refund-unsaved]' ) ).toContainText( 'already refunded' );
	await expect( row.getByRole( 'button', { name: /Refund/ } ) ).toBeVisible();
} );

test( 'a team whose payment is paid but has no stuck marker is still refused a second charge', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=charge_half_saved' ) ).json();
	expect( r.code ).toBe( 'cgc_paid_not_saved' );
	expect( r.payment_status ).toBe( 'paid' );
	expect( r.team_status ).toBe( 'draft' );
	// The captain is told to look again, not that the save failed (the first payment may still be finishing).
	expect( r.second_code ).toBe( 'cgc_payment_in_progress' );
	expect( r.payment_count ).toBe( 1 );
	expect( r.holds_money ).toBe( true );
} );

test( 'a stuck charge whose audit row also could not be written still stops a second payment', async ( { page } ) => {
	await login( page );
	const r = await ( await page.request.get( '/?cgc_test_m2=review_r1&case=charge_unsaved_nolog' ) ).json();
	expect( r.code ).toBe( 'cgc_paid_not_saved' );
	expect( r.message ).toMatch( /reference demo_pi_x/ );
	expect( r.second_code ).toBe( 'cgc_paid_not_saved' );
} );
