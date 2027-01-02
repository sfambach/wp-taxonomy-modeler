/**
 * Stefan 02.01.2027 («Umbuchen»-Dialog, Greaseweazle P-43315):
 * 1. «verdeckt … ich muss erst auf die Buttons drücken»: a dialog with several fields and one tree chooser shows the tree open at once.
 * 2. «zweimal auf den Baum klicken, damit er expandiert, aber er ist schon expandiert»: after a search is emptied the fold state holds
 *    again — a shut branch's rows are hidden and one click opens it.
 * 3. «nach … Platinen gesucht. Die findet er nicht»: every word on its own, any order, in the row, the way above it or its number.
 * 4. Sammelumbuchen: no empty small button between «Umbuchen» and «Abbrechen» (hidden «auch» button under WordPress' `.button`).
 *
 * Real browser (Playwright), the repository's assets/admin.js and admin.css. Run: node scripts/dev/tree-in-dialog-open-check.js
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const root = path.join( __dirname, '..', '..' );
const js = fs.readFileSync( path.join( root, 'assets', 'admin.js' ), 'utf8' );
const css = fs.readFileSync( path.join( root, 'assets', 'admin.css' ), 'utf8' );

// [id, depth, word, has children]
const places = [
	[ 1, 0, 'EG', true ], [ 2, 1, 'Regal Schmal', true ], [ 3, 2, 'Fach 4', true ], [ 86179, 3, 'Verkauf', true ],
	[ 128209, 4, 'Verkauf Fertige Bauten', false ], [ 128210, 4, 'Verkauf Platinen und Kits', false ],
	[ 5, 2, 'Fach 1', false ], [ 6, 0, 'Warenausgang', false ], [ 7, 0, 'Bauteile', true ], [ 8, 1, 'Platinenhalter', false ],
];
const rows = places.map( ( [ id, depth, word, kids ] ) => '<div class="taxmod-tree-row' + ( depth > 0 ? ' taxmod-tree-row-shut' : '' ) + '" data-depth="' + depth + '" data-id="' + id + '">'
	+ '<span class="taxmod-tree-indent"></span>'
	+ ( kids ? '<a href="#" class="taxmod-tree-fold taxmod-tree-fold-box" data-fold="zu" aria-expanded="false">&#9656;</a>' : '<span class="taxmod-tree-fold-box"></span>' )
	+ '<span class="taxmod-tree-cell"><label class="taxmod-chooser-row"><input type="radio" name="location" value="' + id + '"> <span class="taxmod-tree-label">' + word + '</span></label></span></div>' ).join( '' );
const chooser = ( id ) => '<span class="taxmod-chooser taxmod-pick"><input type="checkbox" class="taxmod-dialog-switch" id="' + id + '">'
	+ '<label class="taxmod-dialog-open taxmod-chooser-shows" for="' + id + '">—</label><label class="button taxmod-pick-tree" for="' + id + '">T</label>'
	+ '<span class="taxmod-dialog"><span class="taxmod-dialog-shade"></span><span class="taxmod-dialog-panel">'
	+ '<span class="taxmod-dialog-head"><span class="taxmod-dialog-title">Zielort</span></span>'
	+ '<span class="taxmod-chooser-tree"><div class="taxmod-tree"><div class="taxmod-tree-search"><input type="search" class="taxmod-tree-filter"></div>' + rows + '</div></span>'
	+ '<span class="taxmod-dialog-foot"><label class="button taxmod-dialog-ok" for="' + id + '">OK</label></span></span></span></span>';
const dialog = ( id, body ) => '<form><span class="taxmod-chooser"><input type="checkbox" class="taxmod-dialog-switch" id="' + id + '">'
	+ '<label class="button taxmod-dialog-open" for="' + id + '">Umbuchen</label><span class="taxmod-dialog"><span class="taxmod-dialog-shade"></span><span class="taxmod-dialog-panel">'
	+ '<span class="taxmod-dialog-head"><span class="taxmod-dialog-title">Umbuchen: Greaseweazle</span></span>'
	+ '<span class="taxmod-dialog-body">' + body + '</span>'
	+ '<span class="taxmod-dialog-foot"><button type="submit" class="button button-primary">Umbuchen</button><label class="button taxmod-dialog-cancel" for="' + id + '">Abbrechen</label></span>'
	+ '</span></span></span></form>';
const field = ( label, control ) => '<div class="taxmod-form-row"><span>' + label + '</span>' + control + '</div>';

( async () => {
	const browser = await chromium.launch();
	const page = await browser.newPage( { viewport: { width: 1400, height: 1000 } } );
	page.setDefaultTimeout( 5000 );
	let red = 0;
	const say = ( ok, claim ) => {
		red += ok ? 0 : 1;
		console.log( ( ok ? '  ok   ' : '  RED  ' ) + claim );
	};
	const shown = ( id ) => page.isVisible( '#one .taxmod-tree-row[data-id="' + id + '"]' );
	const search = async ( words ) => {
		await page.fill( '#one .taxmod-tree-filter', words );
		await page.dispatchEvent( '#one .taxmod-tree-filter', 'input' );
	};

	page.on( 'pageerror', ( error ) => say( false, 'no script error: ' + error.message ) );
	await page.route( 'https://page.test/', ( route ) => route.fulfill( { contentType: 'text/html; charset=utf-8', body: '<!doctype html><html><head><meta charset="utf-8">'
		+ '<style>.button{display:inline-block}' + css + '</style></head><body>'
		+ '<div id="one">' + dialog( 'dlg-one', field( 'Menge', '<input name="quantity" value="1">' ) + field( 'Nach', chooser( 'pick-one' ) ) + field( 'Quelle leer', '<input type="checkbox" name="source_empty">' ) ) + '</div>'
		+ '<div id="two">' + dialog( 'dlg-two', field( 'Von', chooser( 'pick-a' ) ) + field( 'Nach', chooser( 'pick-b' ) ) ) + '</div>'
		+ '<script>' + js + '</script></body></html>' } ) );
	await page.goto( 'https://page.test/' );

	// 1
	await page.click( '#one > form > .taxmod-chooser > .taxmod-dialog-open' );
	await page.waitForTimeout( 100 );
	say( await page.isVisible( '#one .taxmod-tree-filter' ), '1: the one tree stands open in the dialog at once, no click on the tree button' );
	say( await page.evaluate( () => document.activeElement && document.activeElement.classList.contains( 'taxmod-tree-filter' ) ), '1: the focus is in its search' );
	await page.click( '#one .taxmod-tree-row[data-id="6"] label', { timeout: 1000 } ).catch( () => {} );
	await page.waitForTimeout( 50 );
	say( await page.isVisible( '#one .taxmod-tree-filter' ), '1: it stays open after a choice' );
	await page.click( '#one > form > .taxmod-chooser > .taxmod-dialog > .taxmod-dialog-panel > .taxmod-dialog-foot .taxmod-dialog-cancel' );
	await page.click( '#two > form > .taxmod-chooser > .taxmod-dialog-open' );
	await page.waitForTimeout( 100 );
	say( ! await page.isVisible( '#two .taxmod-tree-filter' ), '1: two choosers in one dialog still open one by one' );
	await page.click( '#two > form > .taxmod-chooser > .taxmod-dialog > .taxmod-dialog-panel > .taxmod-dialog-foot .taxmod-dialog-cancel' );
	await page.click( '#one > form > .taxmod-chooser > .taxmod-dialog-open' );
	await page.waitForTimeout( 100 );
	if ( ! await page.isVisible( '#one .taxmod-tree-filter' ) ) {
		await page.click( '#one .taxmod-pick-tree' );
	}

	// 2
	await search( 'platinen' );
	say( await shown( 128210 ), '2: a search shows the hit under shut branches' );
	await search( '' );
	say( ! await shown( 2 ) && ! await shown( 128210 ), '2: emptied, the shut branches are shut again' );
	await page.click( '#one .taxmod-tree-row[data-id="1"] .taxmod-tree-fold' );
	say( await shown( 2 ) && ! await shown( 3 ), '2: one click opens «EG» one level' );
	await page.click( '#one .taxmod-tree-row[data-id="1"] .taxmod-tree-fold' );
	say( ! await shown( 2 ), '2: the next click shuts it' );

	// 3
	await search( 'Platinen' );
	say( await shown( 128210 ) && await shown( 8 ) && ! await shown( 128209 ), '3: «Platinen» finds «Verkauf Platinen und Kits» (and «Platinenhalter»)' );
	await search( 'Verkauf Platinen' );
	say( await shown( 128210 ) && ! await shown( 128209 ) && ! await shown( 8 ), '3: «Verkauf Platinen» finds only that box' );
	await search( 'platinen verkauf' );
	say( await shown( 128210 ) && ! await shown( 128209 ), '3: any order' );
	await search( 'Fach 4 Fertige' );
	say( await shown( 128209 ) && ! await shown( 128210 ), '3: the way above counts («Fach 4 Fertige»)' );
	await search( 'K-128209' );
	say( await shown( 128209 ) && ! await shown( 128210 ), '3: its number finds it («K-128209»)' );
	say( await shown( 86179 ) && await shown( 1 ), '3: the way to a hit stays visible' );
	await search( '' );

	// 4
	await page.evaluate( () => {
		const foot = document.createElement( 'div' );
		foot.className = 'taxmod-browse-foot';
		foot.id = 'foot';
		foot.innerHTML = '<button type="button" class="button button-primary taxmod-browse-ok">Umbuchen</button><button type="button" class="button taxmod-browse-also" hidden></button><button type="button" class="button taxmod-browse-cancel">Abbrechen</button>';
		document.body.appendChild( foot );
	} );
	say( ! await page.isVisible( '#foot .taxmod-browse-also' ), '4: no empty button between «Umbuchen» and «Abbrechen»' );

	fs.mkdirSync( '/tmp/chk', { recursive: true } );
	await page.screenshot( { path: '/tmp/chk/tree-in-dialog-open.png' } );
	await browser.close();
	console.log( red === 0 ? '\nall green' : '\n' + red + ' red' );
	process.exit( red === 0 ? 0 : 1 );
} )();
