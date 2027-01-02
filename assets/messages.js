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

	function toast( text, tone ) {
		document.querySelectorAll( '.taxmod-toast' ).forEach( function ( old ) {
			old.parentNode.removeChild( old );
		} );

		var node = document.createElement( 'div' );
		node.className = 'taxmod-toast ' + ( tone === 'bad' ? 'taxmod-toast-bad' : ( tone === 'warn' ? 'taxmod-toast-warn' : ( tone === 'info' ? 'taxmod-toast-info' : 'taxmod-toast-ok' ) ) );
		node.setAttribute( 'role', 'status' );
		node.textContent = text;
		document.body.appendChild( node );
	}

	function say( text, tone ) {
		text = String( text || '' ).trim();
		tone = tone === 'bad' || tone === 'warn' || tone === 'info' ? tone : 'ok';

		if ( text === '' ) {
			return;
		}

		lastSaid = Date.now();

		var field = document.querySelector( '.taxmod-messages' );

		if ( ! field ) {
			if ( tone === 'bad' ) {
				alarm( text );
			} else {
				toast( text, tone );
			}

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

		// Stefan 02.01.2027 («wenn Fehler passieren, dann sieht man die nicht, wenn die nur oben in dem Log sind … sollte auch irgendwie
		// ein Pop-up kommen»): every refusal also opens the error pop-up, in sight or not, short or long (was D-1533/D-1909: only
		// out of sight or cut off). It stays until closed.
		if ( tone === 'bad' ) {
			alarm( text );
		}
	}

	// The error pop-up: red, at the top in the middle, over everything; several errors gather in it until «×» closes it.
	function alarm( text ) {
		var box = document.querySelector( '.taxmod-alarm' );

		if ( ! box ) {
			box = document.createElement( 'div' );
			box.className = 'taxmod-alarm';
			box.setAttribute( 'role', 'alert' );

			var head = document.createElement( 'div' );
			head.className = 'taxmod-alarm-head';

			var title = document.createElement( 'strong' );
			title.textContent = words.error || 'Error';

			var close = document.createElement( 'button' );
			close.type = 'button';
			close.className = 'taxmod-alarm-close';
			close.textContent = '×';
			close.title = words.close || 'Close';
			close.setAttribute( 'aria-label', words.close || 'Close' );
			close.addEventListener( 'click', function () {
				box.remove();
			} );

			head.appendChild( title );
			head.appendChild( close );
			box.appendChild( head );
			box.appendChild( document.createElement( 'ul' ) );
			document.body.appendChild( box );
		}

		var list = box.querySelector( 'ul' );
		var same = Array.prototype.some.call( list.children, function ( item ) {
			return item.textContent === text;
		} );

		if ( same ) {
			return;
		}

		var item = document.createElement( 'li' );
		item.textContent = text;
		list.appendChild( item );

		while ( list.children.length > 5 ) {
			list.removeChild( list.firstChild );
		}
	}

	var lastSaid = 0;

	window.taxmodMessage = say;

	/*
	 * Silent failures (Stefan 02.01.2027: «Bei der Mehrfachaktion passiert gar nichts, wenn ich auf Anwenden klicke … Da gibt es
	 * überhaupt keine Nachricht»). A script error in a Taxmod script, a request of this site that fails or answers
	 * `success: false`, raises a refusal of its own — unless the page said something itself since the request began (or within the grace time after), then its words stand.
	 */
	var GRACE = 1500;
	var leaving = false;

	window.addEventListener( 'pagehide', function () {
		leaving = true;
	} );
	window.addEventListener( 'beforeunload', function () {
		leaving = true;
	} );

	function format( pattern, value ) {
		return String( pattern ).replace( '%s', value );
	}

	function later( text, since ) {
		since = since || Date.now();

		window.setTimeout( function () {
			if ( ! leaving && lastSaid < since ) {
				say( text, 'bad' );
			}
		}, GRACE );
	}

	function ours( url ) {
		try {
			var target = new URL( url, window.location.href );

			return target.origin === window.location.origin && ! /heartbeat|wp-auth-check|wp-cron\.php/.test( target.href );
		} catch ( e ) {
			return false;
		}
	}

	function reason( body ) {
		var answer;

		try {
			answer = JSON.parse( body );
		} catch ( e ) {
			return null;
		}

		if ( ! answer || typeof answer !== 'object' ) {
			return null;
		}

		var data = answer.data;
		var text = typeof data === 'string' ? data : ( data && typeof data === 'object' ? ( data.message || data.text || '' ) : '' );

		if ( Array.isArray( data ) && data[ 0 ] && data[ 0 ].message ) {
			text = data[ 0 ].message;
		}

		return { refused: answer.success === false, text: String( text || answer.message || '' ).replace( /<[^>]*>/g, '' ).trim() };
	}

	function judge( status, body, quiet, since ) {
		if ( quiet ) {
			return;
		}

		var said = reason( body || '' );

		if ( status >= 400 ) {
			var http = format( words.server || 'The server answered with an error (HTTP %s). The action was not carried out.', status );

			later( said && said.text ? http + ' ' + said.text : http, since );
		} else if ( said && said.refused ) {
			later( said.text ? format( words.refused || 'The action failed: %s', said.text ) : ( words.refusedBare || 'The action failed without a reason.' ), since );
		}
	}

	if ( window.fetch ) {
		var fetchBefore = window.fetch;

		window.fetch = function ( input, init ) {
			var url = typeof input === 'string' ? input : ( input && input.url ) || String( input );
			var since = Date.now();
			var asked = fetchBefore.apply( this, arguments );

			if ( ! ours( url ) ) {
				return asked;
			}

			asked.then( function ( response ) {
				var json = /json/.test( response.headers.get( 'content-type' ) || '' );

				if ( response.status >= 400 || json ) {
					response.clone().text().then( function ( body ) {
						judge( response.status, body, false, since );
					}, function () {
						judge( response.status, '', false, since );
					} );
				}
			}, function ( error ) {
				if ( ! error || error.name !== 'AbortError' ) {
					later( words.network || 'No answer from the server. The action was not carried out.', since );
				}
			} );

			return asked;
		};
	}

	if ( window.XMLHttpRequest ) {
		var openBefore = XMLHttpRequest.prototype.open;
		var sendBefore = XMLHttpRequest.prototype.send;

		XMLHttpRequest.prototype.open = function ( method, url ) {
			this.taxmodUrl = url;

			return openBefore.apply( this, arguments );
		};

		XMLHttpRequest.prototype.send = function ( body ) {
			var request = this;
			var aborted = false;
			var since = Date.now();

			if ( ours( request.taxmodUrl ) && ! ( typeof body === 'string' && /heartbeat/.test( body ) ) ) {
				request.addEventListener( 'abort', function () {
					aborted = true;
				} );
				request.addEventListener( 'loadend', function () {
					if ( aborted ) {
						return;
					}

					if ( request.status === 0 ) {
						later( words.network || 'No answer from the server. The action was not carried out.', since );

						return;
					}

					var text = request.responseType === '' || request.responseType === 'text' ? request.responseText : '';

					if ( request.responseType === 'json' && request.response ) {
						text = JSON.stringify( request.response );
					}

					judge( request.status, text, request.status < 400 && ! /json/.test( request.getResponseHeader( 'content-type' ) || '' ), since );
				} );
			}

			return sendBefore.apply( this, arguments );
		};
	}

	function fromTaxmod( where ) {
		return /\/wp-content\/plugins\/(wp[-_]tax|wp-taxonomy-modeler|taxmod)/i.test( String( where || '' ) );
	}

	window.addEventListener( 'error', function ( event ) {
		if ( event.error !== undefined && fromTaxmod( event.filename ) ) {
			later( format( words.script || 'Error on the page: %s. The action was probably not carried out.', event.message ) );
		}
	} );

	window.addEventListener( 'unhandledrejection', function ( event ) {
		var why = event.reason;

		if ( why && fromTaxmod( why.stack ) ) {
			later( format( words.script || 'Error on the page: %s. The action was probably not carried out.', why.message || String( why ) ) );
		}
	} );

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
		document.querySelectorAll( '.wrap .notice, .taxmod-toast' ).forEach( function ( notice ) {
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
