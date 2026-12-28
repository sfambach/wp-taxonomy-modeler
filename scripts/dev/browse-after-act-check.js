/**
 * Earth #835 (28.12.): a dialog whose only field is a chooser opens the one tree dialog instead (D-1619). When its form is sent by the
 * dialog's own button rather than the tree's choice, live.js places the answer in place (D-1417) — the tree dialog stood on over the
 * new page and caught every click. A form sent closes it; the tree's own choice still sends.
 *
 * Real browser (Playwright), the repository's assets/admin.js and admin.css, the markup of «Shop hinzufügen» as the Lager draws it
 * (fixtures/browse-single-pick.html). Run: node scripts/dev/browse-after-act-check.js
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const root = path.join( __dirname, '..', '..' );
const js = fs.readFileSync( path.join( root, 'assets', 'admin.js' ), 'utf8' );
const css = fs.readFileSync( path.join( root, 'assets', 'admin.css' ), 'utf8' );
const form = fs.readFileSync( path.join( __dirname, 'fixtures', 'browse-single-pick.html' ), 'utf8' );

( async () => {
	const browser = await chromium.launch();
	const page = await browser.newPage( { viewport: { width: 1600, height: 1100 } } );
	page.setDefaultTimeout( 5000 );
	let red = 0;
	const say = ( ok, claim ) => {
		red += ok ? 0 : 1;
		console.log( ( ok ? '  ok   ' : '  RED  ' ) + claim );
	};

	page.on( 'pageerror', ( error ) => say( false, 'no script error: ' + error.message ) );
	await page.setContent( '<!doctype html><html><head><style>' + css + '</style></head><body><div class="wrap">' + form
		+ '<p style="margin-top:300px"><button type="button" id="below" class="button">Below</button></p></div><script>' + js + '</script></body></html>' );
	// Sent forms stay on this page, as live.js leaves it standing while the answer is placed.
	await page.evaluate( () => {
		window.sent = [];
		window.addEventListener( 'submit', ( event ) => {
			window.sent.push( ( event.submitter && event.submitter.name ) || '' );
			event.preventDefault();
		} );
	} );

	await page.click( 'label.taxmod-dialog-open' );
	say( await page.evaluate( () => {
		const dialog = document.querySelector( '.taxmod-browse' );

		return !! dialog && ! dialog.hidden && dialog.getAttribute( 'data-mode' ) === 'static';
	} ), 'the dialog with one chooser opens the one tree dialog' );

	// As the e2e did: the shop set on the radio, the dialog's own button pressed — not the tree's choice.
	await page.evaluate( () => {
		document.querySelector( 'input[name="firm"][value="15409"]' ).checked = true;
		document.querySelector( 'form button[type="submit"][name="go"]' ).click();
	} );
	say( await page.evaluate( () => window.sent.length === 1 ), 'the form is sent once' );
	say( await page.evaluate( () => document.querySelector( '.taxmod-browse' ).hidden ), 'a form sent closes the tree dialog standing over the page' );
	say( await page.evaluate( () => {
		const button = document.getElementById( 'below' ).getBoundingClientRect();
		const hit = document.elementFromPoint( button.left + button.width / 2, button.top + button.height / 2 );

		return !! hit && hit.id === 'below';
	} ), 'a button of the page is reached again' );

	// The tree's own choice still sends its dialog's form.
	await page.click( 'label.taxmod-dialog-open' );
	await page.click( '.taxmod-browse-record:has-text("__API-Shop"), .taxmod-browse-list :text("__API-Shop")' );
	const ok = await page.$( '.taxmod-browse-ok:not([disabled])' );

	if ( ok && await ok.isVisible() ) {
		await ok.click();
	}

	await page.waitForTimeout( 50 );
	say( await page.evaluate( () => window.sent.length === 2 && window.sent[ 1 ] === 'go' && document.querySelector( '.taxmod-browse' ).hidden ),
		'the tree\'s choice sends the dialog\'s form with its button and closes' );

	await browser.close();
	console.log( red === 0 ? 'browse-after-act-check: green' : 'browse-after-act-check: ' + red + ' red' );
	process.exit( red === 0 ? 0 : 1 );
} )();
