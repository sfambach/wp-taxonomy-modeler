/**
 * Stefan 2026-12-28: pictures uploaded to a record get their media library texts from the record. The browser half of
 * scripts/dev/picture-upload-check.php: the mask before the media library on the record form, the upload with its texts, the
 * oblique view as first row (D-1205), the phone page with its own upload, and the head's QR code read back by the scanner's ZXing.
 *
 * Needs a running test install with a record whose node has a picture list (role `images`), as picture-upload-check.php builds one.
 * Run: WP_URL=http://127.0.0.1:8080 WP_USER=admin WP_PASS=admin node scripts/dev/picture-upload-check.js <record id> <head.html> [related id]
 * where head.html holds PictureUpload::headCode(<record id>) (wp eval). Leaves uploaded test pictures in the install.
 */
'use strict';

const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { chromium, devices } = require( 'playwright' );

const base = ( process.env.WP_URL || 'http://127.0.0.1:8080' ).replace( /\/$/, '' );
const record = process.argv[ 2 ];
const head = process.argv[ 3 ] ? fs.readFileSync( process.argv[ 3 ], 'utf8' ) : '';
// Optional: a related record a module offers for <record id> (taxmod_picture_also), to see the tick at work.
const related = process.argv[ 4 ] || '';
// A tiny valid JPEG (1×1 px), so the run needs no image library.
const jpeg = path.join( os.tmpdir(), 'taxmod-picture-upload-check.jpg' );
fs.writeFileSync( jpeg, Buffer.from( '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', 'base64' ) );

let red = 0;
const say = ( ok, claim ) => {
	red += ok ? 0 : 1;
	console.log( ( ok ? '  ok   ' : '  RED  ' ) + claim );
};

async function login( context ) {
	const page = await context.newPage();
	page.setDefaultTimeout( 15000 );
	page.on( 'pageerror', ( error ) => say( false, 'no script error: ' + error.message ) );
	await page.goto( base + '/wp-login.php' );
	await page.fill( '#user_login', process.env.WP_USER || 'admin' );
	await page.fill( '#user_pass', process.env.WP_PASS || 'admin' );
	await page.click( '#wp-submit' );
	await page.waitForLoadState( 'networkidle' );

	return page;
}

( async () => {
	if ( ! record ) {
		console.log( 'usage: node scripts/dev/picture-upload-check.js <record id> [head.html]' );
		process.exit( 2 );
	}

	const browser = await chromium.launch();

	// ---- PC: the record form, the mask, the media library ----
	const pc = await login( await browser.newContext( { viewport: { width: 1720, height: 1000 } } ) );
	await pc.goto( base + '/wp-admin/admin.php?page=taxmod&taxmod_open_record=' + record );
	const knopf = pc.locator( '[data-taxmod-pictures] .taxmod-media-library' ).first();
	say( await knopf.count() === 1, 'the record form has a picture list with its media button' );
	await knopf.click();
	await pc.waitForSelector( '.taxmod-picture-view' );
	say( true, 'the media button opens the mask first' );
	await pc.locator( '.taxmod-picture-view' ).first().click();
	const title = await pc.locator( '[data-taxmod-picture-text=title]' ).inputValue();
	say( / - /.test( title ), 'the title is «record - view»: ' + title );
	const pressed = await pc.locator( '.taxmod-picture-view[aria-pressed=true]' ).evaluate( ( el ) => getComputedStyle( el ).backgroundColor );
	say( pressed !== 'rgb(255, 255, 255)', 'the chosen view is filled, not only outlined' );
	await pc.locator( '[data-taxmod-picture-text=title]' ).fill( title + ' X' );
	await pc.locator( '.taxmod-picture-view' ).nth( 1 ).click();
	await pc.locator( '.taxmod-picture-view' ).first().click();
	say( await pc.locator( '[data-taxmod-picture-text=title]' ).inputValue() === title + ' X', 'a text the person changed stays changed' );
	await pc.locator( '[data-taxmod-picture-go=upload]' ).click();
	await pc.waitForSelector( '.media-modal', { state: 'visible' } );
	await pc.locator( '.media-modal input[type=file]' ).first().setInputFiles( jpeg );
	await pc.waitForSelector( '.media-modal .attachment.selected:not(.uploading)', { timeout: 30000 } );
	await pc.waitForTimeout( 1000 );
	const id = await pc.locator( '.media-modal .attachment.selected' ).first().getAttribute( 'data-id' );
	await pc.locator( '.media-modal .media-button-select' ).click();
	await pc.waitForTimeout( 1000 );
	const first = await pc.locator( '[data-taxmod-pictures] li.taxmod-switch-chosen input' ).first().getAttribute( 'value' );
	say( first === 'media:' + id, 'the oblique view stands first (D-1205): ' + first + ' = media:' + id );
	const stored = await pc.evaluate( async ( url ) => ( await ( await fetch( url ) ).json() ), base + '/wp-json/wp/v2/media/' + id + '?context=edit&_wpnonce=' + await pc.evaluate( () => ( window.wpApiSettings || {} ).nonce || '' ) ).catch( () => null );
	if ( stored && stored.title ) {
		say( stored.title.raw === title + ' X', 'the upload carries the mask\'s title: ' + stored.title.raw );
		say( stored.alt_text !== '', 'the upload carries an alt text: ' + stored.alt_text );
	}
	await pc.screenshot( { path: path.join( os.tmpdir(), 'picture-upload-pc.png' ) } );

	const holds = async ( page, one ) => page.evaluate( async ( adresse ) => ( await ( await fetch( adresse, { credentials: 'same-origin' } ) ).text() ), base + '/wp-admin/admin.php?page=taxmod&taxmod_open_record=' + one );
	if ( related !== '' ) {
		const there = await holds( pc, related );
		say( there.includes( 'value="media:' + id + '"' ), 'the ticked related record #' + related + ' took the picture too' );
	}

	// ---- Phone: the page the head's QR code opens ----
	const phone = await login( await browser.newContext( { ...devices[ 'iPhone 13' ] } ) );
	await phone.goto( base + '/wp-admin/admin.php?page=taxmod-picture&taxmod_open_record=' + record );
	await phone.waitForSelector( '.taxmod-picture-view' );
	// Stefan 30.12.: one button; without `capture` the phone's own choice offers camera and gallery.
	say( await phone.locator( '.taxmod-picture-phone input[type=file]' ).count() === 1 && await phone.locator( '.taxmod-picture-phone input[type=file][capture]' ).count() === 0, 'the phone page has one picture button (camera and gallery in the phone\'s choice)' );
	say( await phone.locator( '.taxmod-picture-phone input[type=file][multiple]' ).count() === 1, '… taking several at once' );
	await phone.locator( '.taxmod-picture-view' ).nth( 2 ).click();
	if ( related !== '' ) {
		say( await phone.locator( '.taxmod-picture-mask input[type=checkbox][value="' + related + '"]:checked' ).count() === 1, 'the phone mask offers the related record, ticked' );
	}
	await phone.locator( '.taxmod-picture-phone input[type=file]' ).last().setInputFiles( jpeg );
	await phone.waitForSelector( '.taxmod-picture-sent li', { timeout: 30000 } );
	const sent = await phone.locator( '.taxmod-picture-sent li' ).first().textContent();
	say( ! /&#|%s/.test( sent ), 'the phone names the added picture in plain words: ' + sent );
	await phone.screenshot( { path: path.join( os.tmpdir(), 'picture-upload-phone.png' ), fullPage: true } );
	if ( related !== '' ) {
		const ids = ( await holds( phone, related ) ).match( /value="media:(\d+)"/g ) || [];
		say( ids.length >= 2, 'the phone upload went to the related record too (' + ids.length + ' pictures there)' );
	}

	// ---- The head's QR code, read back by the ZXing the scanner uses ----
	if ( head !== '' ) {
		const vendor = base + '/wp-content/plugins/wp-taxonomy-modeler/assets/vendor/barcode-detector/';
		const qr = await browser.newPage();
		await qr.goto( vendor + 'README.md' );
		await qr.setContent( head );
		await qr.addScriptTag( { url: vendor + 'ponyfill.js' } );
		const read = await qr.evaluate( async ( wasm ) => {
			const api = window.BarcodeDetectionAPI;
			api.prepareZXingModule( { overrides: { locateFile: ( file, prefix ) => ( file.endsWith( '.wasm' ) ? wasm : prefix + file ) } } );
			const xml = new XMLSerializer().serializeToString( document.querySelector( 'svg' ) );
			const img = new Image();
			img.src = 'data:image/svg+xml;base64,' + btoa( unescape( encodeURIComponent( xml ) ) );
			await img.decode();
			const canvas = document.createElement( 'canvas' );
			canvas.width = canvas.height = 245;
			const g = canvas.getContext( '2d' );
			g.fillStyle = '#fff';
			g.fillRect( 0, 0, 245, 245 );
			g.drawImage( img, 0, 0, 245, 245 );

			return ( await new api.BarcodeDetector( { formats: [ 'qr_code' ] } ).detect( canvas ) ).map( ( one ) => one.rawValue );
		}, vendor + 'zxing_reader.wasm' );
		say( read.length === 1 && read[ 0 ].endsWith( 'page=taxmod-picture&taxmod_open_record=' + record ), 'the head\'s QR code reads as the phone page: ' + read[ 0 ] );
	}

	await browser.close();
	console.log( red === 0 ? 'picture-upload-check.js: all ok' : 'picture-upload-check.js: ' + red + ' red' );
	process.exit( red === 0 ? 0 : 1 );
} )();
