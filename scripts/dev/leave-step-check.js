/**
 * F62 (Stefan 28.12.2026, Fertigung 147524: «hätte ich darauf hingewiesen werden müssen. Und dann noch speichern können»): a status
 * step (`data-taxmod-leaves`) with another form's changes unsaved asks first. «Abbrechen» sends nothing, «Ohne Speichern weiter»
 * sends the step alone, «Speichern und weiter» saves in place and then sends the step as asked; with nothing unsaved it asks nothing.
 *
 * Real browser (Playwright), a tiny local server, the repository's live.js, confirm-dialog.js and save-state.js.
 * Run: node scripts/dev/leave-step-check.js
 */
'use strict';

const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const asset = ( name ) => fs.readFileSync( path.join( __dirname, '..', '..', 'assets', name ) );
let posts = [];
let saved = '1';

function page() {
	return '<!doctype html><html><head><title>Auftrag</title></head><body><div id="wpbody-content"><div class="wrap taxmod-page">'
		+ '<h1>Auftrag · Stück ' + saved + '</h1>'
		+ '<form id="head" method="post" action="/wp-admin/admin-post.php"><input name="what" type="hidden" value="save"><input name="count" id="count" value="' + saved + '">'
		+ '<button type="submit" class="button taxmod-save" name="do" value="save">Speichern</button></form>'
		+ '<form id="step" method="post" action="/wp-admin/admin-post.php" data-taxmod-leaves><input type="hidden" name="what" value="step">'
		+ '<button type="submit" id="go" name="do" value="staging">In Bereitstellung →</button></form>'
		+ '<a id="away" href="/wp-admin/admin.php?page=x&list=1">Aufträge</a>'
		+ '</div></div><script src="/confirm-dialog.js"></script><script src="/save-state.js"></script><script src="/live.js"></script></body></html>';
}

const server = http.createServer( ( req, res ) => {
	const url = new URL( req.url, 'http://x' );

	if ( req.method === 'POST' ) {
		let body = '';
		req.on( 'data', ( c ) => { body += c; } );
		req.on( 'end', () => {
			// live.js sends FormData (multipart), the browser itself urlencoded.
			const form = new URLSearchParams( /multipart/.test( req.headers[ 'content-type' ] || '' ) ? '' : body );
			for ( const m of body.matchAll( /name="([^"]+)"\r\n\r\n([^\r]*)\r\n/g ) ) {
				form.append( m[ 1 ], m[ 2 ] );
			}
			posts.push( form.get( 'what' ) + ':' + form.get( 'do' ) + ( form.has( 'count' ) ? ':' + form.get( 'count' ) : '' ) );
			if ( form.get( 'what' ) === 'save' ) {
				saved = form.get( 'count' );
			}
			res.writeHead( 303, { Location: '/wp-admin/admin.php?page=x' } );
			res.end();
		} );
		return;
	}

	if ( url.pathname === '/wp-admin/admin.php' ) {
		res.writeHead( 200, { 'Content-Type': 'text/html' } );
		res.end( page() );
		return;
	}

	const body = { '/live.js': 'live.js', '/confirm-dialog.js': 'confirm-dialog.js', '/save-state.js': 'save-state.js' }[ url.pathname ];
	res.writeHead( body ? 200 : 404, { 'Content-Type': 'application/javascript' } );
	res.end( body ? asset( body ) : '' );
} );

server.listen( 0, '127.0.0.1', async () => {
	const base = 'http://127.0.0.1:' + server.address().port + '/wp-admin/admin.php?page=x';
	const browser = await chromium.launch();
	const tab = await browser.newPage();
	let red = 0;
	const check = ( ok, what ) => {
		console.log( '  ' + ( ok ? 'ok  ' : 'FAIL' ) + ' ' + what );
		red += ok ? 0 : 1;
	};
	const fresh = async () => {
		posts = [];
		saved = '1';
		await tab.goto( base );
	};
	const dialogButton = ( text ) => tab.locator( '.taxmod-confirm .taxmod-dialog-foot button', { hasText: text } );

	try {
		await fresh();
		await tab.click( '#go' );
		await tab.waitForFunction( () => document.querySelector( 'h1' ) && performance.now() > 0, null, { timeout: 3000 } );
		await tab.waitForTimeout( 400 );
		check( posts.join( ',' ) === 'step:staging' && await tab.locator( '.taxmod-confirm' ).count() === 0, 'nothing unsaved: the step goes without a question: ' + posts.join( ',' ) );

		await fresh();
		await tab.fill( '#count', '2' );
		await tab.click( '#go' );
		await tab.waitForSelector( '.taxmod-confirm', { timeout: 3000 } );
		const labels = await tab.locator( '.taxmod-confirm .taxmod-dialog-foot button' ).allTextContents();
		check( labels.some( ( l ) => /Save and go on/.test( l ) ) && labels.some( ( l ) => /Go on without saving/.test( l ) ) && labels.some( ( l ) => /Cancel/.test( l ) ),
			'unsaved: the step asks «Save and go on / Go on without saving / Cancel»: ' + labels.join( ' | ' ) );
		await dialogButton( 'Cancel' ).first().click();
		await tab.waitForTimeout( 300 );
		check( posts.length === 0 && await tab.inputValue( '#count' ) === '2', '«Cancel» sends nothing and keeps what was typed' );

		await tab.click( '#go' );
		await tab.waitForSelector( '.taxmod-confirm', { timeout: 3000 } );
		await dialogButton( 'Go on without saving' ).click();
		await tab.waitForFunction( () => true, null, { timeout: 3000 } );
		await tab.waitForTimeout( 600 );
		check( posts.join( ',' ) === 'step:staging', '«Go on without saving» sends the step alone: ' + posts.join( ',' ) );

		await fresh();
		await tab.fill( '#count', '3' );
		await tab.click( '#go' );
		await tab.waitForSelector( '.taxmod-confirm', { timeout: 3000 } );
		await dialogButton( 'Save and go on' ).click();
		await tab.waitForFunction( () => /Stück 3/.test( document.querySelector( 'h1' ).textContent ), null, { timeout: 5000 } ).catch( () => null );
		await tab.waitForTimeout( 800 );
		check( posts.join( ',' ) === 'save:save:3,step:staging', '«Save and go on» saves first, then sends the step as asked: ' + posts.join( ',' ) );
	} catch ( error ) {
		check( false, String( error ) );
	}

	await browser.close();
	server.close();
	console.log( red === 0 ? 'leave-step-check: green' : 'leave-step-check: ' + red + ' red' );
	process.exit( red === 0 ? 0 : 1 );
} );
