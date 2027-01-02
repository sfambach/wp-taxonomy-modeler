/**
 * 2.0 R7 (Earth: clicks loaded the page twice): a view that only lacks our own scripts and styles comes in place without a
 * second load, its scripts run after it and see the new content; a view lacking someone else's script loads as before.
 *
 * Real browser (Playwright), a tiny local server, the repository's assets/live.js. Run: node scripts/dev/live-assets-check.js
 */
'use strict';

const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const live = fs.readFileSync( path.join( __dirname, '..', '..', 'assets', 'live.js' ) );
const own = 'window.extraRan=(window.extraRan||0)+1;window.extraSaw=!!document.getElementById("b");window.extraData=window.taxmodExtra&&window.taxmodExtra.x;';

function page( view ) {
	const extra = {
		b: '<script id="taxmod-extra-js-extra">var taxmodExtra={x:7};</script><script src="/wp-content/plugins/wp_tax_stock/assets/extra.js" id="taxmod-extra-js"></script>'
			+ '<script src="/wp-content/plugins/wp_tax_stock/assets/late.js" id="taxmod-late-js"></script>',
		c: '<script src="/wp-content/plugins/other/o.js" id="other-js"></script>',
	}[ view ] || '';

	return '<!doctype html><html><head><title>' + view + '</title></head><body><div id="wpbody-content"><div class="wrap taxmod-page" data-taxmod-live-links>'
		+ '<h1 id="' + view + '">View ' + view + '</h1><a id="tob" href="/wp-admin/admin.php?page=x&view=b">b</a> <a id="toc" href="/wp-admin/admin.php?page=x&view=c">c</a></div></div>'
		+ '<script src="/live.js" id="taxmod-live-js"></script>' + extra
		+ '<script>window.loads=(+sessionStorage.loads||0)+1;sessionStorage.loads=window.loads;</script></body></html>';
}

const server = http.createServer( ( req, res ) => {
	const url = new URL( req.url, 'http://x' );
	const body = {
		'/live.js': live,
		'/wp-content/plugins/wp_tax_stock/assets/extra.js': own,
		'/wp-content/plugins/other/o.js': 'window.otherRan=1;',
		// Like dialog-alone.js: starts only on DOMContentLoaded or taxmod:replaced, never by itself.
		'/wp-content/plugins/wp_tax_stock/assets/late.js': 'document.addEventListener("DOMContentLoaded",function(){window.lateRan="dcl";});document.addEventListener("taxmod:replaced",function(){window.lateRan=document.getElementById("b")?"replaced":"old";});document.addEventListener("taxmod:navigated",function(){window.lateNav=1;});',
	}[ url.pathname ];

	if ( url.pathname === '/wp-admin/admin.php' ) {
		res.writeHead( 200, { 'Content-Type': 'text/html' } );
		res.end( page( url.searchParams.get( 'view' ) || 'a' ) );
	} else {
		res.writeHead( body ? 200 : 404, { 'Content-Type': 'application/javascript' } );
		res.end( body || '' );
	}
} );

server.listen( 0, '127.0.0.1', async () => {
	const base = 'http://127.0.0.1:' + server.address().port;
	const browser = await chromium.launch();
	const tab = await browser.newPage();
	let red = 0;
	const check = ( ok, what ) => {
		console.log( '  ' + ( ok ? 'ok  ' : 'FAIL' ) + ' ' + what );
		red += ok ? 0 : 1;
	};

	try {
		await tab.goto( base + '/wp-admin/admin.php?page=x&view=a' );
		await tab.click( '#tob' );
		await tab.waitForFunction( () => window.extraRan === 1, null, { timeout: 5000 } );
		const own = await tab.evaluate( () => ( { loads: window.loads, saw: window.extraSaw, data: window.extraData, url: location.search } ) );
		check( own.loads === 1, 'own missing script: the page is not loaded a second time' );
		check( own.saw === true, '… the script runs after the new view is in place' );
		check( own.data === 7, '… its inline data (…-js-extra) ran before it' );
		check( own.url === '?page=x&view=b', '… the address follows' );
		await tab.waitForFunction( () => window.lateRan !== undefined, null, { timeout: 5000 } ).catch( () => null );
		const late = await tab.evaluate( () => ( { ran: window.lateRan, nav: window.lateNav } ) );
		check( late.ran === 'replaced', 'a script that starts only on taxmod:replaced gets it once more, on the new view' );
		check( late.nav === 1, '… and taxmod:navigated for a followed link' );

		await tab.click( '#toc' );
		await tab.waitForFunction( () => window.otherRan === 1, null, { timeout: 5000 } );
		check( await tab.evaluate( () => +sessionStorage.loads ) === 2, 'someone else\'s missing script: the page loads as before' );
	} catch ( error ) {
		check( false, String( error ) );
	}

	await browser.close();
	server.close();
	console.log( red === 0 ? 'live-assets-check: green' : 'live-assets-check: ' + red + ' red' );
	process.exit( red === 0 ? 0 : 1 );
} );
