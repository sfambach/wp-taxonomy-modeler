/**
 * Stefan 02.01.2027: «Bei der Mehrfachaktion passiert gar nichts, wenn ich auf Anwenden klicke … Da gibt es überhaupt keine
 * Nachricht.» A failure in the background opens the error pop-up by itself: a script error in a Taxmod script, a request of
 * this site that fails or answers `success: false`. When the page says something itself, only its words stand.
 *
 * Real browser (Playwright), a tiny local server, the repository's messages.js and admin.css.
 * Run: node scripts/dev/silent-failure-check.js
 */
'use strict';

const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const asset = ( name ) => fs.readFileSync( path.join( __dirname, '..', '..', 'assets', name ) );
const PAGE = '<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="/admin.css"></head><body><div class="wrap taxmod-page">'
	+ '<h1>Liste<span class="taxmod-messages" role="status"><button type="button" class="taxmod-messages-last"></button><ol class="taxmod-messages-list" hidden></ol></span></h1>'
	+ '<button id="apply">Anwenden</button></div><script src="/messages.js"></script>'
	+ '<script src="/wp-content/plugins/wp_tax_stock/assets/bulk.js"></script></body></html>';
const BULK = 'document.getElementById( "apply" ).addEventListener( "click", function () { undefinedThing.run(); } );';

const server = http.createServer( ( req, res ) => {
	const url = new URL( req.url, 'http://x' );
	const json = ( status, body ) => {
		res.writeHead( status, { 'content-type': 'application/json' } );
		res.end( JSON.stringify( body ) );
	};

	if ( url.pathname === '/messages.js' || url.pathname === '/admin.css' ) {
		res.writeHead( 200, { 'content-type': url.pathname.endsWith( '.js' ) ? 'text/javascript' : 'text/css' } );
		res.end( asset( url.pathname.slice( 1 ) ) );
	} else if ( url.pathname.endsWith( '/bulk.js' ) ) {
		res.writeHead( 200, { 'content-type': 'text/javascript' } );
		res.end( BULK );
	} else if ( url.pathname === '/wp-admin/admin-ajax.php' ) {
		const kind = url.searchParams.get( 'kind' );

		if ( kind === 'crash' ) {
			res.writeHead( 500, { 'content-type': 'text/html' } );
			res.end( 'Critical error' );
		} else if ( kind === 'refused' ) {
			json( 200, { success: false, data: { message: 'Kein Lagerort gewählt' } } );
		} else if ( kind === 'bare' ) {
			res.writeHead( 400, { 'content-type': 'text/html' } );
			res.end( '0' );
		} else {
			json( 200, { success: true, data: {} } );
		}
	} else {
		res.writeHead( 200, { 'content-type': 'text/html; charset=utf-8' } );
		res.end( PAGE );
	}
} );

let failed = 0;

function check( what, ok, detail ) {
	console.log( ( ok ? '  OK   ' : '  FAIL ' ) + what + ( ok ? '' : ' — ' + detail ) );
	failed += ok ? 0 : 1;
}

server.listen( 0, async () => {
	const base = 'http://127.0.0.1:' + server.address().port + '/';
	const browser = await chromium.launch();
	const tab = await browser.newPage( { viewport: { width: 1400, height: 900 } } );
	const alarms = () => tab.evaluate( () => [ ...document.querySelectorAll( '.taxmod-alarm li' ) ].map( ( li ) => li.textContent ) );
	const fresh = async ( act ) => {
		await tab.goto( base );
		await tab.evaluate( act );
		await tab.waitForTimeout( 2000 );

		return alarms();
	};

	await tab.goto( base );
	await tab.click( '#apply' );
	await tab.waitForTimeout( 2000 );
	const script = await alarms();
	check( 'a script error behind «Anwenden» opens the pop-up', script.length === 1 && /undefinedThing/.test( script[ 0 ] ), JSON.stringify( script ) );

	const crash = await fresh( () => fetch( '/wp-admin/admin-ajax.php?kind=crash' ) );
	check( 'a request answered with HTTP 500 opens the pop-up', crash.length === 1 && /500/.test( crash[ 0 ] ), JSON.stringify( crash ) );

	const refused = await fresh( () => fetch( '/wp-admin/admin-ajax.php?kind=refused' ) );
	check( 'success:false without a word of the page shows the server\'s reason', refused.length === 1 && /Kein Lagerort gewählt/.test( refused[ 0 ] ), JSON.stringify( refused ) );

	const xhr = await fresh( () => {
		const r = new XMLHttpRequest();
		r.open( 'POST', '/wp-admin/admin-ajax.php?kind=bare' );
		r.send( 'action=taxmod_bulk' );
	} );
	check( 'an XHR answered with HTTP 400 opens the pop-up', xhr.length === 1 && /400/.test( xhr[ 0 ] ), JSON.stringify( xhr ) );

	const own = await fresh( () => fetch( '/wp-admin/admin-ajax.php?kind=refused' ).then( () => window.taxmodMessage( 'Nicht umgebucht: Kein Lagerort', 'bad' ) ) );
	check( 'when the page says it itself, only its words stand', own.length === 1 && own[ 0 ] === 'Nicht umgebucht: Kein Lagerort', JSON.stringify( own ) );

	const fine = await fresh( () => fetch( '/wp-admin/admin-ajax.php?kind=ok' ) );
	check( 'a request that worked opens nothing', fine.length === 0, JSON.stringify( fine ) );

	const aborted = await fresh( () => {
		const stop = new AbortController();
		fetch( '/wp-admin/admin-ajax.php?kind=ok', { signal: stop.signal } ).catch( () => {} );
		stop.abort();
	} );
	check( 'a request the page broke off itself opens nothing', aborted.length === 0, JSON.stringify( aborted ) );

	const foreign = await fresh( () => {
		setTimeout( () => {
			throw new Error( 'not ours' );
		} );
	} );
	check( 'a script error outside Taxmod opens nothing', foreign.length === 0, JSON.stringify( foreign ) );

	await browser.close();
	server.close();
	console.log( failed === 0 ? 'All checks passed.' : failed + ' failed' );
	process.exit( failed === 0 ? 0 : 1 );
} );
