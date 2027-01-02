/**
 * D-1909, Earth r86: a refusal that comes back after a save stood only in the message field beside the heading, cut to
 * ««Breite» richtet s…». Since Stefan 02.01.2027 («sollte auch irgendwie ein Pop-up kommen») every refusal, short or long, also
 * stands whole in the error pop-up that stays until «×» closes it; a success stays in the field alone.
 *
 * Real browser (Playwright), a tiny local server, the repository's messages.js and admin.css.
 * Run: node scripts/dev/refusal-whole-check.js
 */
'use strict';

const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const asset = ( name ) => fs.readFileSync( path.join( __dirname, '..', '..', 'assets', name ) );
const LONG = '«Breite» richtet sich nach dem gewählten Wert eines anderen Felds: Hier ist nur «mittel» möglich. Nichts wurde gespeichert.';

function page( text, tone ) {
	return '<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="/admin.css"></head><body><div class="wrap taxmod-page">'
		+ '<h1>Datensatz<span class="taxmod-messages" role="status"><button type="button" class="taxmod-messages-last"></button><ul class="taxmod-messages-list" hidden></ul></span></h1>'
		+ '<div class="taxmod-toast taxmod-toast-' + tone + '" role="status">' + text + '</div>'
		+ '</div><script src="/messages.js"></script></body></html>';
}

const server = http.createServer( ( req, res ) => {
	const url = new URL( req.url, 'http://x' );

	if ( url.pathname === '/messages.js' || url.pathname === '/admin.css' ) {
		res.writeHead( 200, { 'content-type': url.pathname.endsWith( '.js' ) ? 'text/javascript' : 'text/css' } );
		res.end( asset( url.pathname.slice( 1 ) ) );

		return;
	}

	res.writeHead( 200, { 'content-type': 'text/html; charset=utf-8' } );
	res.end( page( url.searchParams.get( 'text' ) || '', url.searchParams.get( 'tone' ) || 'bad' ) );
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
	const shown = async ( text, tone ) => {
		await tab.goto( base + '?' + new URLSearchParams( { text, tone } ) );
		await tab.waitForTimeout( 6000 );

		return tab.evaluate( () => ( {
			field: document.querySelector( '.taxmod-messages-last' ).textContent,
			toasts: [ ...document.querySelectorAll( '.taxmod-alarm li' ) ].map( ( t ) => t.textContent ),
		} ) );
	};

	const lang = await shown( LONG, 'bad' );
	check( 'a long refusal stands in the field', lang.field === LONG, JSON.stringify( lang ) );
	check( 'and whole beside it after six seconds', lang.toasts.length === 1 && lang.toasts[ 0 ] === LONG, JSON.stringify( lang ) );
	await tab.click( '.taxmod-alarm-close' );
	check( 'a click on «×» takes it away', await tab.locator( '.taxmod-alarm' ).count() === 0, 'still there' );

	const kurz = await shown( 'Nicht gespeichert', 'bad' );
	check( 'a short refusal opens the pop-up as well', kurz.field === 'Nicht gespeichert' && kurz.toasts.length === 1 && kurz.toasts[ 0 ] === 'Nicht gespeichert', JSON.stringify( kurz ) );

	const gut = await shown( LONG, 'ok' );
	check( 'a long success stays in the field alone', gut.toasts.length === 0, JSON.stringify( gut ) );

	await browser.close();
	server.close();
	console.log( failed === 0 ? 'All checks passed.' : failed + ' failed' );
	process.exit( failed === 0 ? 0 : 1 );
} );
