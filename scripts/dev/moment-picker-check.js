/**
 * Stefan 01.01.2027 (revision «Freigegeben am»): a date and time field reads TT.MM.JJJJ HH:MM, opens one dialog preset with today
 * and now whose «OK» is enabled only once day and time are chosen, and a half entry blocks the save with a message instead of
 * saving nothing. An unused field stays empty.
 *
 * Real browser (Playwright), a tiny local server, the repository's moment-picker.js and save-state.js.
 * Run: node scripts/dev/moment-picker-check.js
 */
'use strict';

const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const asset = ( name ) => fs.readFileSync( path.join( __dirname, '..', '..', 'assets', name ) );
let posts = [];

const page = '<!doctype html><html lang="de-DE"><head><meta charset="utf-8"><title>Revision</title><link rel="stylesheet" href="/admin.css"><link rel="stylesheet" href="/screen.css"><style>.dashicons{display:inline-block;width:20px;height:20px}</style></head><body><div class="wrap taxmod-page">'
	+ '<form id="rev" method="post" action="/save">'
	+ '<label for="freigabe">Freigegeben am</label><input type="datetime-local" id="freigabe" name="taxmod_value[1][2]" value="" min="2020-01-01T00:00">'
	+ '<input type="datetime-local" name="taxmod_value[1][3]" value="2026-12-25T09:05">'
	+ '<input type="date" name="taxmod_value[1][4]" value="">'
	+ '<label for="pflicht">Pflicht</label><input type="date" id="pflicht" name="taxmod_value[1][5]" value="" required>'
	+ '<button type="submit" class="button taxmod-save" id="save">Speichern</button></form>'
	+ '</div><script src="/save-state.js"></script><script src="/moment-picker.js"></script></body></html>';

const server = http.createServer( ( req, res ) => {
	if ( req.method === 'POST' ) {
		let body = '';
		req.on( 'data', ( c ) => { body += c; } );
		req.on( 'end', () => {
			posts.push( new URLSearchParams( body ) );
			res.writeHead( 303, { Location: '/page' } );
			res.end();
		} );
		return;
	}
	const file = { '/moment-picker.js': 'moment-picker.js', '/save-state.js': 'save-state.js', '/admin.css': 'admin.css', '/screen.css': 'screen.css' }[ req.url ];
	res.writeHead( 200, { 'Content-Type': file ? ( /css$/.test( file ) ? 'text/css' : 'application/javascript' ) : 'text/html' } );
	res.end( file ? asset( file ) : page );
} );

server.listen( 0, '127.0.0.1', async () => {
	const base = 'http://127.0.0.1:' + server.address().port + '/page';
	const browser = await chromium.launch();
	const tab = await browser.newPage();
	const errors = [];
	tab.on( 'pageerror', ( e ) => errors.push( e.message ) );
	let red = 0;
	const check = ( ok, what ) => {
		console.log( '  ' + ( ok ? 'ok  ' : 'FAIL' ) + ' ' + what );
		red += ok ? 0 : 1;
	};
	const two = ( n ) => String( n ).padStart( 2, '0' );

	try {
		await tab.goto( base );
		const typed = tab.locator( '.taxmod-moment-typed' );
		check( await typed.count() === 4, 'every date field gets the German field' );
		check( await tab.locator( 'input[type="datetime-local"]:visible' ).count() === 0, 'the browser field is hidden' );
		check( await typed.nth( 1 ).inputValue() === '25.12.2026 09:05', 'a stored point reads TT.MM.JJJJ HH:MM' );
		check( await typed.first().getAttribute( 'placeholder' ) === 'TT.MM.JJJJ HH:MM', 'an empty field shows the notation' );
		check( await tab.locator( '#freigabe' ).getAttribute( 'name' ) === 'taxmod_value[1][2]', 'the saved field keeps its id' );
		check( await tab.locator( 'label', { hasText: 'Freigegeben am' } ).getAttribute( 'for' ) === await typed.first().getAttribute( 'id' ), 'the label points at the visible field' );
		check( await tab.locator( '#pflicht' ).evaluate( ( f ) => ! f.required ) && await typed.nth( 3 ).evaluate( ( f ) => f.required ), '«required» moves to the visible field' );

		// A required day left empty: the send stops at the visible field with its message, not silently.
		await tab.locator( '#rev' ).evaluate( ( f ) => f.requestSubmit() );
		await tab.waitForTimeout( 300 );
		check( posts.length === 0 && await typed.nth( 3 ).evaluate( ( f ) => ! f.checkValidity() && f.validationMessage !== '' && document.activeElement === f ), 'an empty required field is reported at the visible field' );
		await typed.nth( 3 ).fill( '02.01.2027' );
		await typed.nth( 3 ).blur();

		// The dialog, preset with today and now.
		await tab.locator( '.taxmod-moment-open' ).first().click();
		const now = new Date();
		const dialog = tab.locator( '.taxmod-moment-dialog' );
		check( await dialog.locator( '.taxmod-dialog-panel' ).isVisible(), 'the calendar button opens the dialog' );
		await tab.screenshot( { path: process.env.MOMENT_SHOT || '/tmp/moment-picker.png' } );
		check( await dialog.locator( '.taxmod-moment-picked' ).textContent() === String( now.getDate() ), 'today is preset' );
		check( await dialog.locator( '.taxmod-moment-hour' ).inputValue() === two( now.getHours() ), 'the hour of now is preset' );
		check( await dialog.locator( '.taxmod-moment-ok' ).isEnabled(), '«OK» is enabled with day and time' );
		await dialog.locator( '.taxmod-moment-minute' ).fill( '' );
		check( await dialog.locator( '.taxmod-moment-ok' ).isDisabled(), '«OK» is disabled without a minute' );
		await dialog.locator( '.taxmod-moment-minute' ).fill( '7' );
		await dialog.locator( '.taxmod-moment-hour' ).fill( '14' );
		await dialog.locator( '.taxmod-moment-day[data-day="3"]' ).click();
		await dialog.locator( '.taxmod-moment-ok' ).click();
		check( await dialog.count() === 0, '«OK» closes the dialog' );
		const want = now.getFullYear() + '-' + two( now.getMonth() + 1 ) + '-03T14:07';
		check( await tab.locator( 'input[name="taxmod_value[1][2]"]' ).inputValue() === want, 'the chosen point goes to the saved field' );
		check( await typed.first().inputValue() === '03.' + two( now.getMonth() + 1 ) + '.' + now.getFullYear() + ' 14:07', 'and reads German' );
		check( await tab.locator( '#save' ).getAttribute( 'aria-disabled' ) === null, '«Speichern» wakes up' );

		// Cancel keeps the value; an empty field that is never opened stays empty.
		await tab.locator( '.taxmod-moment-open' ).nth( 1 ).click();
		await tab.locator( '.taxmod-moment-dialog .taxmod-dialog-cancel' ).click();
		check( await tab.locator( 'input[name="taxmod_value[1][3]"]' ).inputValue() === '2026-12-25T09:05', '«Abbrechen» changes nothing' );

		// A day without a time blocks the save with a message.
		await typed.nth( 1 ).fill( '24.12.2026' );
		await tab.locator( '#save' ).click();
		await tab.waitForTimeout( 300 );
		check( posts.length === 0, 'a half entry is not sent' );
		check( /vollständig|completely/.test( await typed.nth( 1 ).evaluate( ( f ) => f.validationMessage ) ), 'the message says date and time must be complete' );
		await typed.nth( 1 ).fill( '24.12.2026 18:30' );
		await typed.nth( 1 ).blur();
		check( await typed.first().evaluate( ( f ) => f.checkValidity() ), 'a whole entry is valid' );
		await typed.first().fill( '01.01.2019 10:00' );
		await typed.first().blur();
		check( /Nicht vor|Not before/.test( await typed.first().evaluate( ( f ) => f.validationMessage ) ), 'a point before min is refused' );
		await typed.first().fill( want.slice( 8, 10 ) + '.' + want.slice( 5, 7 ) + '.' + want.slice( 0, 4 ) + ' 14:07' );
		await typed.first().blur();

		// Day-only field: date alone, clearing works.
		await tab.locator( '.taxmod-moment-open' ).nth( 2 ).click();
		check( await tab.locator( '.taxmod-moment-dialog .taxmod-moment-hour' ).count() === 0, 'a day field asks no time' );
		await tab.locator( '.taxmod-moment-dialog .taxmod-moment-clear' ).click();
		check( await tab.locator( 'input[name="taxmod_value[1][4]"]' ).inputValue() === '', '«Leeren» leaves the day empty' );

		await Promise.all( [ tab.waitForNavigation(), tab.locator( '#save' ).click() ] );
		const sent = posts[ 0 ];
		check( !! sent && sent.get( 'taxmod_value[1][2]' ) === want && sent.get( 'taxmod_value[1][3]' ) === '2026-12-24T18:30' &&  sent.get( 'taxmod_value[1][4]' ) === '' && sent.get( 'taxmod_value[1][5]' ) === '2027-01-02', 'the form sends the wire format, the unused field empty' );

		await tab.setViewportSize( { width: 390, height: 800 } );
		// Earth r137: the whole value stays visible at 390 px, also in a narrow cell.
		await tab.locator( '#rev' ).evaluate( ( f ) => {
			f.classList.add( 'narrow' );
			f.parentNode.insertAdjacentHTML( 'beforeend', '<style>.narrow{width:120px}</style>' );
		} );
		check( await typed.evaluateAll( ( all ) => all.every( ( f ) => f.scrollWidth <= f.clientWidth ) ), 'at 390 px every date field shows its whole value' );
		await tab.locator( '.taxmod-moment-open' ).first().click();
		const box = await tab.locator( '.taxmod-moment-dialog .taxmod-dialog-panel' ).boundingBox();
		check( !! box && box.x >= 0 && box.x + box.width <= 390, 'the dialog fits 390 px' );
		check( errors.length === 0, 'no script errors' + ( errors.length ? ': ' + errors.join( '; ' ) : '' ) );
	} catch ( e ) {
		check( false, 'ran through: ' + e.message );
	}

	await browser.close();
	server.close();
	console.log( red === 0 ? 'moment-picker-check: green' : 'moment-picker-check: ' + red + ' red' );
	process.exit( red === 0 ? 0 : 1 );
} );
