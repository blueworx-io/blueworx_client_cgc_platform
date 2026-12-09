// Times the main admin screens of a running test site, for the performance pass at --scale=full (BUILD_BRIEF section 7).
// Usage: node tests/integration/page-times.mjs http://127.0.0.1:8891 [user] [password]
// Prints one line per screen: seconds to the last byte, and the size of the page.

const base = process.argv[2] || 'http://127.0.0.1:8891';
const user = process.argv[3] || 'admin';
const pass = process.argv[4] || 'admin';

const jar = new Map();

function remember( response ) {
	for ( const line of response.headers.getSetCookie() ) {
		const [ pair ] = line.split( ';' );
		const at = pair.indexOf( '=' );
		jar.set( pair.slice( 0, at ), pair.slice( at + 1 ) );
	}
}

function cookies() {
	return [ ...jar ].map( ( [ name, value ] ) => name + '=' + value ).join( '; ' );
}

async function login() {
	remember( await fetch( base + '/wp-login.php', { redirect: 'manual' } ) );
	jar.set( 'wordpress_test_cookie', 'WP%20Cookie%20check' );
	const body = new URLSearchParams( { log: user, pwd: pass, 'wp-submit': 'Log In', redirect_to: base + '/wp-admin/', testcookie: '1' } );
	const response = await fetch( base + '/wp-login.php', { method: 'POST', body, redirect: 'manual', headers: { cookie: cookies(), 'content-type': 'application/x-www-form-urlencoded' } } );
	remember( response );
	if ( ! [ ...jar.keys() ].some( ( name ) => name.startsWith( 'wordpress_logged_in' ) ) ) {
		throw new Error( 'Sign-in failed' );
	}
}

const screens = [
	'cgc-overview',
	'cgc-registrations',
	'cgc-payments',
	'cgc-handicaps',
	'cgc-groups',
	'cgc-draw',
	'cgc-matches',
	'cgc-results',
	'cgc-progression',
	'cgc-finals',
	'cgc-golden-tickets',
	'cgc-announcements',
	'cgc-emails',
	'cgc-tournaments',
	'cgc-demo',
];

await login();
for ( const slug of screens ) {
	const start = performance.now();
	const response = await fetch( base + '/wp-admin/admin.php?page=' + slug, { headers: { cookie: cookies() } } );
	const html = await response.text();
	const seconds = ( ( performance.now() - start ) / 1000 ).toFixed( 2 );
	console.log( slug.padEnd( 20 ) + response.status + '  ' + seconds + 's  ' + Math.round( html.length / 1024 ) + ' KB' );
}
