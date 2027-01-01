/**
 * The message field beside the heading (D-1203): every Taxmod page says what just happened in the same place, without a
 * reload, and keeps the last messages to look back at. `window.taxmodMessage( text, tone )` or the event `taxmod:message`
 * write to it — tone `ok`,
 * `bad`, `warn` or `info`; notices WordPress drew on a reloaded page are moved into it as well. A page without the field keeps
 * the old toast top right.
 *
 * Loaded with the stylesheet on every Taxmod page (D-1187), like the confirm dialog.
 */
( function () {
	'use strict';

	var KEY = 'taxmodMessages';
	var KEEP = 30;
	var words = window.taxmodMessageWords || { none: 'No messages yet.', recent: 'Recent messages' };

	function history() {
		try {
			var stored = JSON.parse( window.localStorage.getItem( KEY ) || '[]' );

			return Array.isArray( stored ) ? stored : [];
		} catch ( e ) {
			return [];
		}
	}

	function remember( entry ) {
		var all = [ entry ].concat( history() ).slice( 0, KEEP );

		try {
			window.localStorage.setItem( KEY, JSON.stringify( all ) );
		} catch ( e ) {
			// A browser that stores nothing still shows the message; only the list stays short.
		}

		return all;
	}

	function clock( time ) {
		var d = new Date( time );

		return ( '0' + d.getHours() ).slice( -2 ) + ':' + ( '0' + d.getMinutes() ).slice( -2 );
	}

	function fill( field, all ) {
		var last = field.querySelector( '.taxmod-messages-last' );
		var list = field.querySelector( '.taxmod-messages-list' );

		list.textContent = '';

		if ( all.length === 0 ) {
			var empty = document.createElement( 'li' );
			empty.textContent = words.none;
			list.appendChild( empty );

			return;
		}

		all.forEach( function ( entry ) {
			var item = document.createElement( 'li' );
			item.className = 'is-' + entry.tone;
			item.textContent = clock( entry.time ) + '  ' + entry.text;
			list.appendChild( item );
		} );

		return last;
	}

	function toast( text, tone, echo ) {
		document.querySelectorAll( '.taxmod-toast' ).forEach( function ( old ) {
			old.parentNode.removeChild( old );
		} );

		var node = document.createElement( 'div' );
		node.className = 'taxmod-toast ' + ( tone === 'bad' ? 'taxmod-toast-bad' : ( tone === 'warn' ? 'taxmod-toast-warn' : ( tone === 'info' ? 'taxmod-toast-info' : 'taxmod-toast-ok' ) ) );
		node.setAttribute( 'role', 'status' );
		node.textContent = text;
		if ( echo ) {
			// Already in the field: gather() must not take it in a second time.
			node.setAttribute( 'data-taxmod-echo', '' );
		}
		document.body.appendChild( node );
	}

	function say( text, tone ) {
		text = String( text || '' ).trim();
		tone = tone === 'bad' || tone === 'warn' || tone === 'info' ? tone : 'ok';

		if ( text === '' ) {
			return;
		}

		var field = document.querySelector( '.taxmod-messages' );

		if ( ! field ) {
			toast( text, tone );

			return;
		}

		var all = remember( { text: text, tone: tone, time: Date.now() } );
		var last = field.querySelector( '.taxmod-messages-last' );

		last.textContent = text;
		last.title = text;
		field.className = 'taxmod-messages is-' + tone + ' is-fresh';
		fill( field, all );

		// The colour fades, the words stay until the next message.
		window.setTimeout( function () {
			field.classList.remove( 'is-fresh' );
		}, 4000 );

		// D-1533: a refusal is seen where one acted. ⚠️ *Stefan 20.11. «beim ersten Mal nicht gespeichert»: the live page kept him
		// down at the rows while the refusal stood in the field up beside the heading.* Out of sight, it shows as a toast as well.
		var box = field.getBoundingClientRect();

		if ( tone === 'bad' && ( box.bottom < 0 || box.top > window.innerHeight ) ) {
			toast( text, tone, true );
			window.setTimeout( function () {
				document.querySelectorAll( '.taxmod-toast' ).forEach( function ( old ) {
					old.parentNode.removeChild( old );
				} );
			}, 10000 );
		} else if ( tone === 'bad' && last.scrollWidth > last.clientWidth ) {
			// D-1909, Earth r86: a refusal longer than the field was cut to «… richtet s…» — it stands whole until clicked away.
			toast( text, tone, true );
			var whole = document.querySelector( '.taxmod-toast[data-taxmod-echo]' );

			whole.classList.add( 'taxmod-toast-stay' );
			whole.addEventListener( 'click', function () {
				whole.remove();
			} );
		}
	}

	window.taxmodMessage = say;

	// The shared contract for acts in the background (D-1203): `taxmod:message` with {text, ok} or {text, tone}; the field
	// takes it and cancels the event, so the sender knows not to fall back on its own toast.
	document.addEventListener( 'taxmod:message', function ( event ) {
		var detail = event.detail || {};

		if ( ! document.querySelector( '.taxmod-messages' ) ) {
			return;
		}

		event.preventDefault();
		say( detail.text, detail.tone || ( detail.ok === false ? 'bad' : 'ok' ) );
	} );

	// A notice WordPress drew after a reload carries no buttons of its own: its words move into the field.
	function gather( field ) {
		document.querySelectorAll( '.wrap .notice, .taxmod-toast:not([data-taxmod-echo])' ).forEach( function ( notice ) {
			// *Earth-e2e 0.2.423: after «Verschieben» a toast was already gone when this ran — «Cannot read properties of null».*
			if ( ! notice.isConnected || notice.closest( '.taxmod-dialog' ) || notice.classList.contains( 'inline' ) || notice.querySelector( 'a, button, form, input, select' ) ) {
				return;
			}

			// Stefan 01.01.2027 («sollte gelb sein, Warnung»): a warning stood blue like a note — it keeps its own tone.
			var tone = notice.classList.contains( 'notice-error' ) || notice.classList.contains( 'taxmod-toast-bad' ) ? 'bad'
				: ( notice.classList.contains( 'notice-warning' ) || notice.classList.contains( 'taxmod-toast-warn' ) ? 'warn'
				: ( notice.classList.contains( 'notice-success' ) || notice.classList.contains( 'taxmod-toast-ok' ) ? 'ok' : 'info' ) );

			say( notice.textContent, tone );
			notice.remove();
		} );

		fill( field, history() );
	}

	function start() {
		var field = document.querySelector( '.taxmod-messages' );

		if ( ! field ) {
			return;
		}

		var opener = field.querySelector( '.taxmod-messages-last' );
		var list = field.querySelector( '.taxmod-messages-list' );

		opener.setAttribute( 'aria-label', words.recent );
		opener.addEventListener( 'click', function () {
			var open = list.hidden;
			list.hidden = ! open;
			opener.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		} );
		document.addEventListener( 'click', function ( event ) {
			if ( ! field.contains( event.target ) ) {
				list.hidden = true;
				opener.setAttribute( 'aria-expanded', 'false' );
			}
		} );

		gather( field );
	}

	// D-1408: a page put in place by assets/live.js brings its notices like a reload did; they move into the field.
	document.addEventListener( 'taxmod:replaced', function () {
		var field = document.querySelector( '.taxmod-messages' );

		if ( field ) {
			gather( field );
		}
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
