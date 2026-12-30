/**
 * Stefan 30.12. «Wie viel Stück würde er hier denn ins Gebinde buchen? … Da sollten wir eine Zahl angeben»: a stock picker that
 * books an amount (RecordPick::browseButton with `quantity`) shows it prefilled in the tree dialog's foot, and the chosen stock
 * carries what stands there. A picker without `quantity` shows no amount. A hit's `note` (another Bauform) stands in its row.
 *
 * Real browser (Playwright), the repository's assets/admin.js and admin.css, the search answered in place.
 * Run: node scripts/dev/browse-quantity-check.js
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const root = path.join( __dirname, '..', '..' );
const js = fs.readFileSync( path.join( root, 'assets', 'admin.js' ), 'utf8' );
const css = fs.readFileSync( path.join( root, 'assets', 'admin.css' ), 'utf8' );
const pick = ( id, more ) => '<form id="' + id + '"><span class="taxmod-record-pick taxmod-record-browse-only" data-chips="[&quot;PTC&quot;]"'
	+ ' data-record-search="https://wp.test/search?x=1" data-record-branch="https://wp.test/branch?x=1" data-browse-choose="stock"'
	+ ' data-browse-ok="Ins Gebinde umbuchen" data-browse-title="Bestand hinzufügen"' + more + '>'
	+ '<button type="button" class="button taxmod-record-browse">Bestand hinzufügen …</button></span></form>';
const words = '<span hidden id="taxmod-words" data-record-nodes="https://wp.test/nodes" data-cancel="Abbrechen" data-no-hits="Nichts"></span>';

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
	await page.route( 'https://wp.test/**', ( route ) => {
		const url = route.request().url();
		const data = url.includes( '/search' )
			? [ { id: 141433, word: 'Rückstellsicherung (PTC) · 500 mA', quantity: '40', unit: 'Stück', note: 'Andere Bauform: radial RM 5 mm statt 1812', places: [ { place: 7, path: 'Bauteile › Sicherung', quantity: '40', unit: 'Stück' } ] } ]
			: [];

		route.fulfill( { contentType: 'application/json', body: JSON.stringify( { success: true, data } ) } );
	} );
	await page.route( 'https://page.test/', ( route ) => route.fulfill( { contentType: 'text/html; charset=utf-8', body: '<!doctype html><html><head><meta charset="utf-8"><style>' + css + '</style></head><body>'
		+ words + pick( 'with', ' data-browse-quantity="1" data-browse-quantity-word="Menge" data-browse-unit="Stück"' ) + pick( 'without', '' )
		+ '<script>' + js + '</script></body></html>' } ) );
	await page.goto( 'https://page.test/' );
	await page.evaluate( () => {
		window.got = [];
		document.addEventListener( 'taxmod-record-stock', ( event ) => window.got.push( event.detail ) );
	} );

	await page.click( '#with .taxmod-record-browse' );
	await page.waitForSelector( '.taxmod-browse-list [data-place]' );
	say( await page.isVisible( '.taxmod-browse-amount' ), 'the amount stands in the dialog\'s foot' );
	say( await page.inputValue( '.taxmod-browse-amount-value' ) === '1', 'prefilled with what the use asks (1)' );
	say( ( await page.textContent( '.taxmod-browse-amount' ) ).includes( 'Menge' ) && ( await page.textContent( '.taxmod-browse-amount' ) ).includes( 'Stück' ), 'with its word and unit' );
	say( ( await page.textContent( '.taxmod-browse-list .taxmod-browse-note' ) ) === 'Andere Bauform: radial RM 5 mm statt 1812', 'a hit\'s note (another Bauform) stands in its row' );
	await page.screenshot( { path: '/tmp/chk/browse-quantity.png' } );
	await page.fill( '.taxmod-browse-amount-value', '3' );
	await page.click( '.taxmod-browse-list [data-place]' );
	await page.click( '.taxmod-browse-ok' );
	say( await page.evaluate( () => window.got.length === 1 && window.got[ 0 ].quantity === '3' && window.got[ 0 ].place === 7 ), 'the chosen stock carries the amount typed (3)' );

	await page.click( '#without .taxmod-record-browse' );
	await page.waitForSelector( '.taxmod-browse-list [data-place]' );
	say( await page.isHidden( '.taxmod-browse-amount' ), 'a picker without an amount shows none' );
	await page.click( '.taxmod-browse-list [data-place]' );
	await page.click( '.taxmod-browse-ok' );
	say( await page.evaluate( () => window.got.length === 2 && window.got[ 1 ].quantity === null ), 'and its stock carries no amount' );

	await browser.close();
	console.log( red === 0 ? 'browse-quantity-check: green' : 'browse-quantity-check: ' + red + ' red' );
	process.exit( red === 0 ? 0 : 1 );
} )();
