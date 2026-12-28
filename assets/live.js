/**
 * The live building block (D-1340, Gesamtkonzept A1): a GET form marked `data-taxmod-live="<id>"` does not load the page.
 * Its answer is fetched, and only the element with that id is swapped. His word 2026-11-12: «beim suchen baut die seite
 * dauernd neu auf schon getippt filter verschwinden … sollte entsprechen aufgklappen und nicht neuladen».
 *
 * ```mermaid
 * flowchart LR
 *   S[submit] --> F[fetch same URL] --> P[parse] --> R[swap #id] --> E[taxmod:replaced]
 *   F -- fails --> N[normal page load]
 * ```
 *
 * The server stays the one place that answers; without a script the form loads the page as before.
 */
( function () {
	'use strict';

	var running = {};

	function urlOf( form ) {
		var url    = new URL( form.getAttribute( 'action' ) || window.location.href, window.location.href );
		var params = new URLSearchParams();

		url.search = '';
		// FormData sees the controls that name the form with `form="…"` too.
		new FormData( form ).forEach( function ( value, name ) {
			if ( typeof value === 'string' ) {
				params.append( name, value );
			}
		} );
		url.search = params.toString();

		return url.toString();
	}

	/**
	 * ⚠️ **What a person is typing in stays the same element.** The answer arrives after more keys were pressed; swapping
	 * the field would throw those keys, the focus and the caret away — exactly his complaint.
	 */
	function keepTyping( old, fresh ) {
		var active = document.activeElement;

		if ( ! active || ! active.name || ! old.contains( active ) ) {
			return;
		}

		var twin = fresh.querySelector( '[name="' + active.name.replace( /"/g, '\\"' ) + '"]' );

		if ( twin && twin.tagName === active.tagName ) {
			twin.parentNode.replaceChild( active, twin );

			return active;
		}

		return null;
	}

	// Moving an element in the document drops its focus; it gets it back with its caret.
	function refocus( field, start, end ) {
		if ( ! field ) {
			return;
		}

		field.focus();

		try {
			field.setSelectionRange( start, end );
		} catch ( e ) {
			// A field without a caret (a select) has nothing to restore.
		}
	}

	function swap( form, targetId ) {
		var url = urlOf( form );

		if ( running[ targetId ] ) {
			running[ targetId ].abort();
		}

		var control = new AbortController();

		running[ targetId ] = control;

		// *The header names the part this answer is wanted for; a page may then draw only that (Ladezeit S2, D-1417).*
		return window.fetch( url, { credentials: 'same-origin', headers: { 'X-Taxmod-Live': targetId }, signal: control.signal } )
			.then( function ( answer ) {
				if ( ! answer.ok ) {
					throw new Error( String( answer.status ) );
				}

				// *A scanned code in a search opens its record (ScanLookup): the answer came from elsewhere, so go there.*
				if ( answer.redirected && pageOf( answer.url ) !== pageOf( url ) ) {
					running[ targetId ] = null;
					window.location.href = answer.url;

					return null;
				}

				return answer.text();
			} )
			.then( function ( html ) {
				if ( html === null ) {
					return;
				}

				var fresh = new DOMParser().parseFromString( html, 'text/html' ).getElementById( targetId );
				var old   = document.getElementById( targetId );

				if ( ! fresh || ! old ) {
					throw new Error( 'missing ' + targetId );
				}

				var active = document.activeElement;
				var start  = active && typeof active.selectionStart === 'number' ? active.selectionStart : null;
				var end    = active && typeof active.selectionEnd === 'number' ? active.selectionEnd : null;

				fresh = document.importNode( fresh, true );

				var kept = keepTyping( old, fresh );

				old.parentNode.replaceChild( fresh, old );
				refocus( kept, start, end );
				window.history.replaceState( window.history.state, '', url );
				running[ targetId ] = null;
				fresh.dispatchEvent( new CustomEvent( 'taxmod:replaced', { bubbles: true, detail: { url: url } } ) );
			} )
			.catch( function ( error ) {
				if ( error && error.name === 'AbortError' ) {
					return;
				}

				running[ targetId ] = null;
				window.location.href = url;
			} );
	}

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( ! form || ! form.matches || ! form.matches( 'form[data-taxmod-live]' ) ) {
			return;
		}

		if ( ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() !== 'get' || ! window.fetch || ! window.DOMParser ) {
			return;
		}

		var targetId = form.getAttribute( 'data-taxmod-live' );

		if ( ! targetId || ! document.getElementById( targetId ) ) {
			return;
		}

		event.preventDefault();
		swap( form, targetId );
	} );

	/* ------------------------------------------------------------------------------------------------------------------
	 * D-1408: the projection (event concept, docs/pakete/ereignisse, «Kern → Fläche: dann gilt jetzt das»). An act no longer
	 * loads the page: its form is sent in the background, the server answers as before (act → redirect → page), and only what
	 * differs is put in place — row by row, so scroll and focus stay. Saving in a dialog says `taxmod:saved`; when the dialog
	 * closes the page behind it is brought up to date the same way. The server stays the one that draws (D-623).
	 *
	 * ```mermaid
	 * flowchart LR
	 *   A[act / save] --> F[fetch] --> P[page answer] --> M[morph .wrap] --> E[taxmod:replaced]
	 *   F -- other page --> N[navigate]
	 *   F -- file --> D[download]
	 *   F -- fails --> R[normal submit]
	 * ```
	 * ---------------------------------------------------------------------------------------------------------------- */

	var KEEP = '.taxmod-messages, [data-taxmod-keep]';

	function pageOf( url ) {
		return new URL( url, window.location.href ).searchParams.get( 'page' ) || '';
	}

	function wrapIn( root ) {
		return root.querySelector( '#wpbody-content .wrap' ) || root.querySelector( '.wrap' );
	}

	// *Server state wins for a field nobody is typing in: a value attribute alone does not move a field the person touched.*
	function syncField( old, fresh ) {
		if ( old === document.activeElement ) {
			return;
		}

		if ( old.tagName === 'INPUT' && ( old.type === 'checkbox' || old.type === 'radio' ) ) {
			old.checked = fresh.hasAttribute( 'checked' );
		} else if ( old.tagName === 'INPUT' && old.type !== 'file' ) {
			old.value = fresh.getAttribute( 'value' ) || '';
		} else if ( old.tagName === 'TEXTAREA' ) {
			old.value = fresh.textContent;
		}
	}

	function syncAttributes( old, fresh ) {
		var i;

		for ( i = old.attributes.length - 1; i >= 0; i-- ) {
			if ( ! fresh.hasAttribute( old.attributes[ i ].name ) ) {
				old.removeAttribute( old.attributes[ i ].name );
			}
		}

		for ( i = 0; i < fresh.attributes.length; i++ ) {
			if ( old.getAttribute( fresh.attributes[ i ].name ) !== fresh.attributes[ i ].value ) {
				old.setAttribute( fresh.attributes[ i ].name, fresh.attributes[ i ].value );
			}
		}
	}

	function matches( old, fresh ) {
		if ( old.nodeType !== fresh.nodeType || old.nodeName !== fresh.nodeName ) {
			return false;
		}

		return old.nodeType !== 1 || ( old.id || '' ) === ( fresh.id || '' );
	}

	/**
	 * The children of `old` become those of `fresh`: a child with the same id, else the next one of the same kind, is kept and
	 * brought up to date; what is new is inserted, what is gone is removed.
	 */
	function morphChildren( old, fresh ) {
		var pool = Array.prototype.slice.call( old.childNodes );
		var used = [];
		var next = 0;

		Array.prototype.slice.call( fresh.childNodes ).forEach( function ( child, at ) {
			var found = -1;
			var k;

			if ( child.nodeType === 1 && child.id ) {
				for ( k = 0; k < pool.length; k++ ) {
					if ( ! used[ k ] && pool[ k ].nodeType === 1 && pool[ k ].id === child.id ) {
						found = k;
						break;
					}
				}
			} else {
				for ( k = next; k < pool.length; k++ ) {
					if ( ! used[ k ] && matches( pool[ k ], child ) ) {
						found = k;
						break;
					}
				}
			}

			var node;

			if ( found >= 0 ) {
				used[ found ] = true;
				next = Math.max( next, found + 1 );
				node = morph( pool[ found ], child );
			} else {
				node = document.importNode( child, true );
			}

			if ( old.childNodes[ at ] !== node ) {
				old.insertBefore( node, old.childNodes[ at ] || null );
			}
		} );

		pool.forEach( function ( child, k ) {
			if ( ! used[ k ] && child.parentNode === old && ! ( child.nodeType === 1 && child.matches( KEEP ) ) ) {
				old.removeChild( child );
			}
		} );
	}

	/**
	 * Stefan 07.12. «nach material anlegen in angekommen wird der dialog nicht geschlossen»: *`isEqualNode` compares attributes,
	 * not the state of a control. A row drawn the same again kept its dialog switch ticked — the dialog the act was sent from
	 * stood open again. A dialog switch takes the state the server drew, as {@see syncField} does where the parts differ.*
	 */
	function closeDialogs( root ) {
		var switches = root.nodeType === 1 ? Array.prototype.slice.call( root.querySelectorAll( '.taxmod-dialog-switch' ) ) : [];

		if ( root.nodeType === 1 && root.classList.contains( 'taxmod-dialog-switch' ) ) {
			switches.push( root );
		}

		switches.forEach( function ( one ) {
			if ( one !== document.activeElement && one.checked !== one.defaultChecked ) {
				one.checked = one.defaultChecked;
			}
		} );
	}

	/** Puts `fresh` in place of `old` only where they differ; equal parts stay the same elements. Answers the node now in place. */
	function morph( old, fresh ) {
		// Stefan 03.12. «einmal geht und beim zweiten mal taucht es nicht in der suche auf»: *the body of a <template> is its content,
		// not its children — morphing it kept the old body under the new key (the tree of another field). A shared body is named by
		// its key (D-866): the same key is the same body and stays, loaded or not; another key takes the fresh template whole.*
		if ( old.nodeType === 1 && old.tagName === 'TEMPLATE' && fresh.nodeType === 1 && fresh.tagName === 'TEMPLATE' ) {
			if ( old.getAttribute( 'data-taxmod-body' ) !== null && old.getAttribute( 'data-taxmod-body' ) === fresh.getAttribute( 'data-taxmod-body' ) ) {
				return old;
			}

			var body = document.importNode( fresh, true );

			old.parentNode.replaceChild( body, old );

			return body;
		}

		if ( old.nodeType === 1 && old.matches( KEEP ) ) {
			return old;
		}

		if ( old.isEqualNode( fresh ) ) {
			closeDialogs( old );

			return old;
		}

		if ( old.nodeType !== 1 ) {
			if ( old.nodeType === fresh.nodeType ) {
				old.nodeValue = fresh.nodeValue;

				return old;
			}

			var other = document.importNode( fresh, true );

			old.parentNode.replaceChild( other, old );

			return other;
		}

		if ( ! matches( old, fresh ) || old.tagName === 'SCRIPT' || old.tagName === 'IFRAME' ) {
			if ( old === document.activeElement ) {
				return old;
			}

			var copy = document.importNode( fresh, true );

			old.parentNode.replaceChild( copy, old );

			return copy;
		}

		syncAttributes( old, fresh );

		if ( old.tagName === 'INPUT' || old.tagName === 'TEXTAREA' ) {
			syncField( old, fresh );

			return old;
		}

		morphChildren( old, fresh );

		if ( old.tagName === 'SELECT' && old !== document.activeElement ) {
			var chosen = fresh.querySelector( 'option[selected]' );

			old.value = chosen ? chosen.value : ( old.options[ 0 ] ? old.options[ 0 ].value : '' );
		}

		return old;
	}

	/*
	 * Stefan 24.12. «überall … nicht die Seite neu laden» (B1): a view put in place keeps the scripts and styles of the page it
	 * replaces. One that needs a script or a style this page has not loaded is loaded the usual way instead (a GET, nothing is
	 * sent twice), so nothing waits for code that never ran.
	 */
	function assetKey( node ) {
		if ( node.tagName === 'SCRIPT' && node.getAttribute( 'src' ) ) {
			return 'src:' + node.getAttribute( 'src' ).split( '?' )[ 0 ];
		}

		if ( node.tagName === 'LINK' && node.getAttribute( 'href' ) ) {
			return 'href:' + node.getAttribute( 'href' ).split( '?' )[ 0 ];
		}

		return node.id ? 'id:' + node.id : '';
	}

	var ASSETS = 'script[src], script[id], link[rel="stylesheet"]';

	function needsAssets( doc ) {
		var have = {};

		document.querySelectorAll( ASSETS ).forEach( function ( node ) {
			have[ assetKey( node ) ] = true;
		} );

		return Array.prototype.some.call( doc.querySelectorAll( ASSETS ), function ( node ) {
			var key = assetKey( node );

			return key !== '' && ! have[ key ];
		} );
	}

	window.taxmodNeedsAssets = function ( html ) {
		return needsAssets( new DOMParser().parseFromString( html, 'text/html' ) );
	};

	/** The assets of doc this page lacks, in the answer's order. */
	function missingAssets( doc ) {
		var have = {};

		document.querySelectorAll( ASSETS ).forEach( function ( node ) {
			have[ assetKey( node ) ] = true;
		} );

		return Array.prototype.filter.call( doc.querySelectorAll( ASSETS ), function ( node ) {
			var key = assetKey( node );

			return key !== '' && ! have[ key ];
		} );
	}

	// *Our own code (the modeller's and the logistics modules') starts as soon as it runs — `readyState` instead of waiting for
	// DOMContentLoaded — so it may come after the page is in place; anyone else's might wait for an event that is long gone.*
	var OWN = /\/wp-content\/plugins\/(wp-taxonomy-modeler|wp_tax_[a-z_]+)\//;

	function ownAsset( node ) {
		if ( node.tagName === 'LINK' ) {
			return true;
		}

		if ( node.getAttribute( 'src' ) ) {
			return OWN.test( node.getAttribute( 'src' ) );
		}

		// *An inline script WordPress prints with a handle (`…-js-extra`, `-js-before`, `-js-after`, `-js-translations`).*
		return /^taxmod[-_]/.test( node.id || '' );
	}

	function loaded( element ) {
		return new Promise( function ( done ) {
			element.addEventListener( 'load', done );
			element.addEventListener( 'error', done );
		} );
	}

	/**
	 * 2.0 R7 (Earth: 11 clicks loaded the page twice — fetched, then loaded again for a script it lacked): a view that only lacks
	 * our own styles and scripts gets them added here and is put in place without a second load. Styles come first, so nothing
	 * flashes unstyled; scripts follow the page, in their order, each after the one before. False when something else is missing
	 * — then the page is loaded as before.
	 */
	function placeWithAssets( html, url, before, after ) {
		var doc     = new DOMParser().parseFromString( html, 'text/html' );
		var missing = missingAssets( doc );

		if ( ! missing.every( ownAsset ) || typeof Promise === 'undefined' ) {
			return false;
		}

		var styles = missing.filter( function ( node ) {
			return node.tagName === 'LINK';
		} ).map( function ( node ) {
			var link = document.importNode( node, true );

			document.head.appendChild( link );

			return loaded( link );
		} );

		Promise.all( styles ).then( function () {
			if ( before ) {
				before();
			}

			place( html, url );

			var scripts = missing.filter( function ( node ) {
				return node.tagName === 'SCRIPT';
			} );

			return scripts.reduce( function ( chain, node ) {
				return chain.then( function () {
					var script = document.createElement( 'script' );

					Array.prototype.forEach.call( node.attributes, function ( attr ) {
						script.setAttribute( attr.name, attr.value );
					} );

					if ( node.getAttribute( 'src' ) ) {
						script.async = false;
						document.body.appendChild( script );

						return loaded( script );
					}

					script.textContent = node.textContent;
					document.body.appendChild( script );

					return null;
				} );
			}, Promise.resolve() ).then( function () {
				// *Prüftor 1.9.6: a script that starts only on DOMContentLoaded or taxmod:replaced (dialog-alone.js) came too late
				// for both — said once more, now that it listens.*
				var wrap = wrapIn( document );

				if ( scripts.length > 0 && wrap ) {
					wrap.dispatchEvent( new CustomEvent( 'taxmod:replaced', { bubbles: true, detail: { url: url || window.location.href } } ) );

					if ( after ) {
						after();
					}
				}
			} );
		} );

		return true;
	}

	function place( html, url ) {
		var doc   = new DOMParser().parseFromString( html, 'text/html' );
		var fresh = wrapIn( doc );
		var old   = wrapIn( document );

		if ( ! fresh || ! old ) {
			// *An answer without a page (an error page of WordPress) is shown as it is.*
			document.open();
			document.write( html );
			document.close();

			return;
		}

		old = morph( old, fresh );

		// *A part a page draws outside its .wrap (a module's left column) takes part when it says so with an id.*
		doc.querySelectorAll( '[data-taxmod-morph][id]' ).forEach( function ( part ) {
			var mine = document.getElementById( part.id );

			if ( mine && ! old.contains( mine ) ) {
				morph( mine, part );
			}
		} );

		if ( doc.title ) {
			document.title = doc.title;
		}

		if ( url ) {
			window.history.replaceState( window.history.state, '', url );
		}

		old.dispatchEvent( new CustomEvent( 'taxmod:replaced', { bubbles: true, detail: { url: url || window.location.href } } ) );
	}

	var refreshing = null;

	/** The page as the server draws it now, put in place. */
	function refresh() {
		if ( ! window.fetch || ! window.DOMParser || ! wrapIn( document ) ) {
			return;
		}

		if ( refreshing ) {
			refreshing.abort();
		}

		refreshing = new AbortController();

		window.fetch( window.location.href, { credentials: 'same-origin', signal: refreshing.signal } )
			.then( function ( answer ) {
				return answer.ok ? answer.text() : null;
			} )
			.then( function ( html ) {
				refreshing = null;

				if ( html ) {
					place( html, '' );
				}
			} )
			.catch( function () {
				refreshing = null;
			} );
	}

	window.taxmodRefresh = refresh;

	var showing = null;

	/**
	 * D-1462: a list asks the server for another answer — a search, a filter, an order — and the page is put in place without
	 * loading (D-1408); its address follows. An older question still on its way is dropped.
	 */
	function show( url ) {
		if ( ! window.fetch || ! window.DOMParser || ! wrapIn( document ) ) {
			window.location.href = url;

			return;
		}

		if ( showing ) {
			showing.abort();
		}

		showing = new AbortController();

		window.fetch( url, { credentials: 'same-origin', signal: showing.signal } )
			.then( function ( answer ) {
				if ( ! answer.ok || pageOf( answer.url ) !== pageOf( url ) ) {
					throw new Error( String( answer.status ) );
				}

				return answer.text();
			} )
			.then( function ( html ) {
				showing = null;
				place( html, url );
			} )
			.catch( function ( error ) {
				if ( error && error.name === 'AbortError' ) {
					return;
				}

				showing = null;
				window.location.href = url;
			} );
	}

	window.taxmodShow = show;

	function fileName( answer ) {
		var found = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec( answer.headers.get( 'Content-Disposition' ) || '' );

		return found ? decodeURIComponent( found[ 1 ] ) : 'download';
	}

	function download( answer ) {
		return answer.blob().then( function ( blob ) {
			var link = document.createElement( 'a' );

			link.href     = URL.createObjectURL( blob );
			link.download = fileName( answer );
			document.body.appendChild( link );
			link.click();
			link.parentNode.removeChild( link );
			setTimeout( function () {
				URL.revokeObjectURL( link.href );
			}, 1000 );
		} );
	}

	/**
	 * F61, Prüftor 22.12.: did the server keep what was sent? Not when it answered with an error status, an error message
	 * (`notice-error`, a red toast) or the conflict dialog (D-1148) — the form then stays «changed» and leaving still asks.
	 */
	function keptBy( answer, html ) {
		if ( ! answer.ok ) {
			return false;
		}

		var doc = new DOMParser().parseFromString( html, 'text/html' );

		return ! doc.querySelector( '.notice-error, .taxmod-toast-bad, .taxmod-conflict' );
	}

	// *What one act sends, read from the form as it stands at the click: a later answer may redraw the fields before it goes.*
	function requestOf( form, submitter ) {
		var body = new FormData( form );

		if ( submitter && submitter.name ) {
			body.append( submitter.name, submitter.value );
		}

		return { key: actKey( form, submitter ), body: body, target: new URL( ( submitter && submitter.getAttribute( 'formaction' ) ) || form.getAttribute( 'action' ) || window.location.href, window.location.href ) };
	}

	function act( form, request ) {
		var method = ( form.getAttribute( 'method' ) || 'get' ).toLowerCase();
		var target = request.target;
		var body   = request.body;
		var init   = { credentials: 'same-origin', method: method === 'post' ? 'POST' : 'GET' };

		if ( method === 'post' ) {
			init.body = body;
		} else {
			target.search = '';
			body.forEach( function ( value, name ) {
				if ( typeof value === 'string' ) {
					target.searchParams.append( name, value );
				}
			} );
		}

		form.setAttribute( 'aria-busy', 'true' );

		var answered = false;

		return window.fetch( target.toString(), init ).then( function ( answer ) {
			answered = true;
			form.removeAttribute( 'aria-busy' );

			var type = answer.headers.get( 'Content-Type' ) || '';

			if ( type.indexOf( 'text/html' ) === -1 ) {
				return download( answer ).then( function () {
					return null;
				} );
			}

			// *Another page is another view with its own scripts: go there, as a link would (a GET, nothing is sent twice).*
			if ( pageOf( answer.url ) !== pageOf( window.location.href ) ) {
				window.location.href = answer.url;

				return null;
			}

			return answer.text().then( function ( html ) {
				var kept = keptBy( answer, html );

				// *B1: the act is done; a view that needs code this page lacks is shown by loading its address (a GET) — unless it
				// only lacks our own code, which comes along (R7).*
				if ( window.taxmodNeedsAssets( html ) ) {
					if ( ! placeWithAssets( html, answer.url ) ) {
						window.location.href = answer.url;
					}

					return kept;
				}

				place( html, answer.url );

				return kept;
			} );
		} ).catch( function ( error ) {
			// *Live-Check 69: «Reservieren» and «Reservierung aufheben» went out twice — the act had arrived, only putting its answer
			// in place failed, and the fallback below sent the form again. Said here, so the next check names what failed.*
			if ( answered ) {
				window.console && window.console.error && window.console.error( 'taxmod live act: answer not placed', error );
			}

			throw { answered: answered, error: error };
		} );
	}

	function liveAct( form, submitter ) {
		if ( ! form.closest || ! form.closest( '.wrap' ) || form.hasAttribute( 'data-taxmod-live' ) || form.hasAttribute( 'data-taxmod-reload' ) ) {
			return false;
		}

		if ( ( form.getAttribute( 'target' ) || '' ) !== '' || ( submitter && ( submitter.getAttribute( 'formtarget' ) || '' ) !== '' ) ) {
			return false;
		}

		var action = new URL( ( submitter && submitter.getAttribute( 'formaction' ) ) || form.getAttribute( 'action' ) || window.location.href, window.location.href );

		// *Only acts of this admin; a form to another site or the login loads as before.*
		if ( action.origin !== window.location.origin || action.pathname.indexOf( '/wp-admin/' ) === -1 ) {
			return false;
		}

		return true;
	}

	/*
	 * D-1434: one click acts once. A form being sent sends nothing more and its button is locked; each sent form carries a one-time
	 * mark the server uses up (`OnceMark`), so a second request — a double click on a page without this script, the back button —
	 * acts no more and goes where the first went. After a live act the form gets a fresh mark, it may act again.
	 */
	function freshMark() {
		if ( window.crypto && window.crypto.randomUUID ) {
			return window.crypto.randomUUID();
		}

		return Date.now().toString( 36 ) + '-' + Math.random().toString( 36 ).slice( 2 ) + Math.random().toString( 36 ).slice( 2 );
	}

	function markOf( form ) {
		var field = form.querySelector( 'input[name="_taxmod_once"]' );

		if ( ! field ) {
			field      = document.createElement( 'input' );
			field.type = 'hidden';
			field.name = '_taxmod_once';
			form.appendChild( field );
		}

		if ( ! field.value ) {
			field.value = freshMark();
		}

		return field;
	}

	/*
	 * Stefan 23.12. «mehrfach hintereinander reservieren während gespeichert wird scheint nicht zu funktionieren»: a second act
	 * of a form still on its way was dropped without a word (the lock above). Another button of the same live form now waits its
	 * turn: what the form held at that click is kept, sent once the act before it is answered, with a fresh mark of its own. The
	 * same button again stays one act (a double click); a form that asks first or loads the page the usual way keeps the lock.
	 *
	 * ```mermaid
	 * flowchart LR
	 *   C[click while busy] --> K{same act or asks?}
	 *   K -- yes --> X[dropped, D-1434]
	 *   K -- no --> Q[queued, button marked] --> A[answer of the act before] --> S[sent with a fresh mark]
	 * ```
	 */
	function actKey( form, submitter ) {
		var to = ( submitter && submitter.getAttribute( 'formaction' ) ) || form.getAttribute( 'action' ) || '';

		return to + '|' + ( submitter && submitter.name ? submitter.name + '=' + submitter.value : '' );
	}

	function queueOf( form ) {
		if ( ! form.taxmodQueue ) {
			form.taxmodQueue = [];
		}

		return form.taxmodQueue;
	}

	// *Redrawn by every answer: the buttons still waiting are marked again, as the server's page knows nothing of them.*
	function showQueue( form ) {
		var waiting = queueOf( form ).map( function ( one ) {
			return one.key;
		} );

		Array.prototype.forEach.call( form.elements, function ( button ) {
			if ( button.tagName !== 'BUTTON' && button.type !== 'submit' ) {
				return;
			}

			if ( waiting.indexOf( actKey( form, button ) ) !== -1 ) {
				button.setAttribute( 'data-taxmod-queued', '' );
				button.setAttribute( 'aria-busy', 'true' );
				button.disabled = true;
			} else if ( button.hasAttribute( 'data-taxmod-queued' ) ) {
				button.removeAttribute( 'data-taxmod-queued' );
				button.removeAttribute( 'aria-busy' );
				button.disabled = button.hasAttribute( 'data-taxmod-locked' );
			}
		} );
	}

	/*
	 * Prüftor review of #971: a waiting act must not send back what the act before it changed. Only what the person changed on
	 * the page — a field whose value differs from the one the server drew (`defaultValue`, `defaultChecked`, `defaultSelected`) —
	 * is kept from the click; every other field is read again when the act goes, as the answer before it left the form.
	 */
	function changed( field ) {
		if ( field.disabled || ! field.name || field.type === 'submit' || field.type === 'button' || field.type === 'file' ) {
			return false;
		}

		if ( field.type === 'checkbox' || field.type === 'radio' ) {
			return field.checked !== field.defaultChecked;
		}

		if ( field.tagName === 'SELECT' ) {
			return Array.prototype.some.call( field.options, function ( option ) {
				return option.selected !== option.defaultSelected;
			} );
		}

		return field.type !== 'hidden' && 'defaultValue' in field && field.value !== field.defaultValue;
	}

	function typedOf( form ) {
		var names = [];
		var data  = new FormData( form );
		var typed = {};

		Array.prototype.forEach.call( form.elements, function ( field ) {
			if ( changed( field ) && names.indexOf( field.name ) === -1 ) {
				names.push( field.name );
			}
		} );

		names.forEach( function ( name ) {
			typed[ name ] = data.getAll( name );
		} );

		return typed;
	}

	// *The form as the last answer left it, with what the person had changed at the click laid over it.*
	function freshBody( form, request ) {
		var body = new FormData( form );

		Object.keys( request.typed ).forEach( function ( name ) {
			body.delete( name );
			request.typed[ name ].forEach( function ( value ) {
				body.append( name, value );
			} );
		} );

		if ( request.button ) {
			body.append( request.button[ 0 ], request.button[ 1 ] );
		}

		return body;
	}

	function wait( form, submitter ) {
		if ( ! form.taxmodSending || ! submitter || form.hasAttribute( 'data-taxmod-confirm' ) ) {
			return;
		}

		var key = actKey( form, submitter );

		if ( key === form.taxmodSending || queueOf( form ).some( function ( one ) {
			return one.key === key;
		} ) ) {
			return;
		}

		var request = requestOf( form, submitter );

		request.queued = true;
		request.typed  = typedOf( form );
		request.button = submitter && submitter.name ? [ submitter.name, submitter.value ] : null;
		queueOf( form ).push( request );
		showQueue( form );
	}

	function lock( form, submitter ) {
		form.setAttribute( 'aria-busy', 'true' );

		if ( submitter && 'disabled' in submitter ) {
			submitter.setAttribute( 'data-taxmod-locked', '' );
			// *After the submit event: a button disabled now is still sent with the form, the browser took it already.*
			setTimeout( function () {
				submitter.disabled = true;
			}, 0 );
		}
	}

	function unlock( form, renew ) {
		form.removeAttribute( 'aria-busy' );
		document.querySelectorAll( '[data-taxmod-locked]' ).forEach( function ( button ) {
			if ( button.form === form ) {
				button.disabled = false;
				button.removeAttribute( 'data-taxmod-locked' );
			}
		} );

		if ( renew ) {
			markOf( form ).value = freshMark();
		}
	}

	// *Capture on window, before every other listener: a form already on its way is not sent twice, whoever would send it.*
	window.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( ! form || ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() !== 'post' ) {
			return;
		}

		if ( form.getAttribute( 'aria-busy' ) === 'true' ) {
			event.preventDefault();
			event.stopImmediatePropagation();
			wait( form, event.submitter || null );

			return;
		}

		markOf( form );

		// *Stefan 20.12.: the act goes back to the list as it stands now — list-head.js keeps its search and filters in the address
		// after the page was drawn, so the referer the server drew is older (`ListQuestion`).*
		form.querySelectorAll( 'input[name="_wp_http_referer"]' ).forEach( function ( field ) {
			field.value = window.location.pathname + window.location.search;
		} );
	}, true );

	// *Back to a page from the browser's cache: its forms may be sent again — the server knows the mark and acts no more.*
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			document.querySelectorAll( 'form[aria-busy="true"]' ).forEach( function ( form ) {
				unlock( form, false );
			} );
		}
	} );

	// *On window: every listener of the document (confirm dialog, quiet save) has spoken before this one decides.*
	window.addEventListener( 'submit', function ( event ) {
		var form      = event.target;
		var submitter = event.submitter || null;
		var post      = form && ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() === 'post';

		if ( event.defaultPrevented || ! form ) {
			return;
		}

		if ( ! window.fetch || ! window.DOMParser || ! liveAct( form, submitter ) ) {
			// *Sent the usual way (D-1434): locked while the page goes, and freed after a while in case the answer leaves the page
			// standing. A fresh mark only where the page stays for certain — another window. Anywhere else the form keeps its mark:
			// a server still working after that while catches a second click by it, and a download gives its mark back itself
			// (`OnceMark::atEnd`), so it can be asked for again.*
			if ( post ) {
				var elsewhere = ( form.getAttribute( 'target' ) || '' ) !== '' || !! ( submitter && ( submitter.getAttribute( 'formtarget' ) || '' ) !== '' );

				if ( ! elsewhere ) {
					lock( form, submitter );
				}

				setTimeout( function () {
					unlock( form, elsewhere );
				}, 8000 );
			} else if ( ( form.getAttribute( 'target' ) || '' ) === '' ) {
				leaving();
			}

			return;
		}

		event.preventDefault();
		send( form, submitter, requestOf( form, submitter ), false );
	} );

	// *One act of a live form; when it is answered, the next one waiting for this form goes (see `wait`).*
	function send( form, submitter, request, reload ) {
		var post = ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() === 'post';

		if ( post ) {
			form.taxmodSending = request.key;
			lock( form, submitter );
		}

		act( form, request ).then( function ( placed ) {
			unlock( form, true );
			next( form, reload );

			// *F61 (Stefan 22.12. «auch in Wareneingang speichern führt nicht dazu … dass die Seite verlassen werden kann»): a form sent
			// here and answered with its page, without an error, holds what the server keeps now — said as for any save, so save-state.js forgets its
			// words and asks no more when the page is left. `live`: the page is up to date already, nothing to refresh behind a dialog.*
			// Prüftor Modeller 28.12. (FA 68494): an answer that draws the form anew puts another element in its place — the save is
			// said on the one now standing under the same id, so «Speichern und weiter» goes on.
			var now = form.isConnected ? form : ( form.id ? document.getElementById( form.id ) : null );

			if ( post && placed === true && now instanceof HTMLFormElement ) {
				now.dispatchEvent( new CustomEvent( 'taxmod:saved', { bubbles: true, detail: { form: now, live: true } } ) );
			}
		} ).catch( function ( failure ) {
			unlock( form, false );

			// *D-1434: one click acts once. The server has acted — showing its result is a page load, never the same form again.
			// Acts still waiting go first; the page is loaded after the last of them.*
			if ( failure && failure.answered ) {
				next( form, true );

				return;
			}

			// *Not sent at all: the waiting acts are given up with it, their buttons free again — the page loads anew.*
			form.taxmodSending = '';
			form.taxmodQueue   = [];
			showQueue( form );

			// *A waiting act has no button to send again with: the page is loaded, and shows what is booked.*
			if ( request.queued ) {
				window.location.reload();

				return;
			}

			form.setAttribute( 'data-taxmod-reload', '' );

			if ( submitter && form.requestSubmit ) {
				form.requestSubmit( submitter );
			} else {
				form.submit();
			}
		} );
	}

	// *The next act waiting for this form, sent with a fresh mark and the page's present address. False when none waits.*
	function next( form, reload ) {
		var request = queueOf( form ).shift();

		form.taxmodSending = '';

		if ( ! request ) {
			if ( reload ) {
				window.location.reload();
			}

			return false;
		}

		if ( form.isConnected ) {
			request.body = freshBody( form, request );
		}

		request.body.set( '_taxmod_once', freshMark() );

		if ( request.body.has( '_wp_http_referer' ) ) {
			request.body.set( '_wp_http_referer', window.location.pathname + window.location.search );
		}

		send( form, null, request, reload );
		showQueue( form );

		return true;
	}

	/**
	 * D-1560: the page says that it is working. His words 2026-11-21: «dann ist mir nicht ganz klar, wann er da was lädt …
	 * vielleicht müsste man dem Benutzer dann ein Feedback geben, dass er gerade lädt», «das Gleiche ist mit Speichern».
	 *
	 * ```mermaid
	 * flowchart LR
	 *   A["form aria-busy (D-1434)"] --> S["said(): one state at body"]
	 *   B["follower aria-busy (D-1551)"] --> S
	 *   C["a Taxmod link or GET form leaves the page"] --> S
	 *   S --> D["data-taxmod-busy = saving | loading → bar and cursor (admin.css)"]
	 * ```
	 *
	 * Nothing new is remembered for forms and followers: the state is read from the `aria-busy` they carry already. Only a
	 * page on its way out has no element to carry it, so that one is a flag — taken back when the page comes out of the
	 * browser's cache, and after a while in case the answer was a download and the page stays. A view that is fetched
	 * instead of loaded ({@see go}) raises the same flag and takes it back when its answer is in place.
	 */
	var away  = false;
	var awayTimer = 0;
	var words = window.taxmodLiveWords || {};

	function said() {
		var body   = document.body;
		var saving = false;
		var busy   = away;

		if ( ! body ) {
			return;
		}

		document.querySelectorAll( '[aria-busy="true"]' ).forEach( function ( one ) {
			busy   = true;
			saving = saving || ( one.tagName === 'FORM' && ( one.getAttribute( 'method' ) || 'get' ).toLowerCase() === 'post' );
		} );

		if ( ! busy ) {
			body.removeAttribute( 'data-taxmod-busy' );
			body.removeAttribute( 'data-taxmod-busy-word' );

			return;
		}

		body.setAttribute( 'data-taxmod-busy', saving ? 'saving' : 'loading' );
		body.setAttribute( 'data-taxmod-busy-word', ( saving ? words.saving : words.loading ) || '' );
	}

	function leaving() {
		away = true;
		said();
		window.clearTimeout( awayTimer );
		awayTimer = window.setTimeout( function () {
			away = false;
			said();
		}, 30000 );
	}

	if ( window.MutationObserver ) {
		new MutationObserver( said ).observe( document.documentElement, { attributes: true, attributeFilter: [ 'aria-busy' ], subtree: true } );
	}

	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			away = false;
			said();
		}
	} );

	// D-1408: a save in a dialog (also in the page a view dialog shows) leaves the page behind it out of date until it closes.
	var stale = false;

	document.addEventListener( 'taxmod:saved', function ( event ) {
		var inDialog = event.detail && event.detail.form && event.detail.form.closest && event.detail.form.closest( '.taxmod-dialog' );

		// *A save on the page itself shows its own value already; refreshing there could overwrite what is still being typed.
		// A live act (F61) has put the whole page in place already.*
		if ( inDialog && ! event.detail.live ) {
			stale = true;
		}
	} );

	document.addEventListener( 'change', function ( event ) {
		var sw = event.target;

		if ( stale && sw.classList && sw.classList.contains( 'taxmod-dialog-switch' ) && ! sw.checked ) {
			stale = false;
			refresh();
		}
	} );

	/*
	 * D1 (Stefan 24.12., «Ohne Preis» showed an old state): a change saved in another tab of this site leaves this page behind.
	 * Every act says so to the other tabs (localStorage); a page that heard it is put in place anew once it is seen again —
	 * never while something is typed, chosen or open here, so nothing begun is lost. It waits for the next look instead.
	 *
	 * ```mermaid
	 * flowchart LR
	 *   A[act in tab A] --> S[localStorage taxmod.changed] --> B[tab B: behind]
	 *   B --> V{seen and nothing begun?}
	 *   V -- yes --> R[refresh: page put in place]
	 *   V -- no --> W[wait for the next look]
	 * ```
	 */
	var CHANGED = 'taxmod.changed';
	var behind  = false;

	function told() {
		try {
			window.localStorage.setItem( CHANGED, String( Date.now() ) + '-' + Math.random().toString( 36 ).slice( 2 ) );
		} catch ( e ) {
			// No storage (private mode): the other tabs stay as they are, as before.
		}
	}

	window.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( form && ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() === 'post' && ! event.defaultPrevented ) {
			told();
		}
	} );
	document.addEventListener( 'taxmod:saved', told );

	// *Begun here: a field changed and not saved, an open dialog, a form on its way.*
	function begun() {
		var wrap = wrapIn( document );

		if ( ! wrap || wrap.querySelector( '[aria-busy="true"], .taxmod-dialog-switch:checked' ) ) {
			return true;
		}

		return Array.prototype.some.call( wrap.querySelectorAll( 'form' ), function ( form ) {
			return Array.prototype.some.call( form.elements, changed );
		} ) || Array.prototype.some.call( document.querySelectorAll( 'input[form], select[form], textarea[form]' ), changed );
	}

	function catchUp() {
		if ( behind && document.visibilityState === 'visible' && ! begun() ) {
			behind = false;
			refresh();
		}
	}

	window.addEventListener( 'storage', function ( event ) {
		if ( event.key === CHANGED ) {
			behind = true;
			catchUp();
		}
	} );
	document.addEventListener( 'visibilitychange', catchUp );
	window.addEventListener( 'focus', catchUp );

	// *A page shown in a view dialog tells its opener; the frame is the same site, so its document is reachable.*
	function tellOpener() {
		try {
			if ( window.parent && window.parent !== window && window.parent.document ) {
				window.parent.document.dispatchEvent( new CustomEvent( 'taxmod:frame-saved' ) );
			}
		} catch ( e ) {
			// Another origin: nothing to tell.
		}
	}

	document.addEventListener( 'taxmod:saved', tellOpener );
	document.addEventListener( 'taxmod:replaced', tellOpener );

	document.addEventListener( 'taxmod:frame-saved', function () {
		stale = true;
	} );

	// *An act inside the frame that loads its page again is a change too: every load after the first marks the page behind.*
	document.addEventListener( 'load', function ( event ) {
		var frame = event.target;

		if ( ! frame || frame.tagName !== 'IFRAME' || ! frame.classList.contains( 'taxmod-view-dialog-frame' ) ) {
			return;
		}

		if ( frame.getAttribute( 'data-taxmod-loaded' ) ) {
			stale = true;
		}

		frame.setAttribute( 'data-taxmod-loaded', '1' );
	}, true );

	/* ------------------------------------------------------------------------------------------------------------------
	 * Ladezeit S2/S3 (D-1417): on a page marked `data-taxmod-live-links` a link to the same page does not load it. His word
	 * 2026-11-17: «der baum wird einmal komplett bei jedem seitenaufbau geladen … nur die teile laden die gebraucht werden».
	 * A fold triangle (`.taxmod-tree-fold-box`) fetches only the part the page names in `data-taxmod-fold-part`, says so in a
	 * header, and puts that part in place; any other link fetches the page and puts it in place like an act (D-1408), as a new
	 * history entry. The parameters in `data-taxmod-carry` are taken from the address, so an older link keeps the fold state.
	 *
	 * ```mermaid
	 * flowchart LR
	 *   T[triangle] --> P[fetch, header: part] --> S[morph the part] --> R[replaceState]
	 *   L[link] --> C[carry fold state] --> F[fetch page] --> M[morph .wrap] --> H[pushState]
	 *   P -- fails --> N[normal load]
	 *   F -- fails --> N
	 * ```
	 * ---------------------------------------------------------------------------------------------------------------- */
	var navigating = null;
	var pushed     = false;

	function sameView( link ) {
		// *B1 (Stefan 24.12.): every Taxmod page (`ListPage::page` draws `.wrap.taxmod-page`), not only the model tree; a page that
		// must load says so with `data-taxmod-links-reload`.*
		var page = link.closest( '.wrap[data-taxmod-live-links]' ) || link.closest( '.wrap.taxmod-page:not([data-taxmod-links-reload])' );

		if ( ! page || ( link.getAttribute( 'target' ) || '' ) !== '' || link.hasAttribute( 'download' ) || link.hasAttribute( 'data-taxmod-reload' ) ) {
			return null;
		}

		var url = new URL( link.href, window.location.href );

		// *A link that acts (it carries a nonce) loads as before: fetched and then loaded on a refusal, it would act twice.*
		if ( url.searchParams.has( '_wpnonce' ) || url.searchParams.has( '_taxmod_once' ) ) {
			return null;
		}

		if ( url.origin !== window.location.origin || url.pathname !== window.location.pathname || pageOf( url.href ) !== pageOf( window.location.href ) ) {
			return null;
		}

		// *A link to a spot on this very page is the browser's.*
		if ( url.hash && url.href.split( '#' )[ 0 ] === window.location.href.split( '#' )[ 0 ] ) {
			return null;
		}

		return { page: page, url: url };
	}

	function carry( page, url ) {
		var now = new URL( window.location.href ).searchParams;

		( page.getAttribute( 'data-taxmod-carry' ) || '' ).split( ' ' ).forEach( function ( name ) {
			if ( name !== '' && now.get( name ) !== null ) {
				url.searchParams.set( name, now.get( name ) );
			}
		} );
	}

	function go( url, part ) {
		if ( navigating ) {
			navigating.abort();
		}

		navigating = new AbortController();
		// D-1560: a view fetched instead of loaded says so the same way.
		window.clearTimeout( awayTimer );
		away = true;
		said();

		var init = { credentials: 'same-origin', signal: navigating.signal };

		if ( part ) {
			init.headers = { 'X-Taxmod-Live': part };
		}

		window.fetch( url, init )
			.then( function ( answer ) {
				if ( ! answer.ok || pageOf( answer.url ) !== pageOf( url ) ) {
					throw new Error( String( answer.status ) );
				}

				return answer.text();
			} )
			.then( function ( html ) {
				navigating = null;
				away = false;
				said();

				if ( ! part ) {
					if ( needsAssets( new DOMParser().parseFromString( html, 'text/html' ) ) ) {
						// *R7: our own missing code comes along; anything else loads the address as before.*
						if ( ! placeWithAssets( html, '', function () {
							window.history.pushState( { taxmod: true }, '', url );
							pushed = true;
						}, function () {
							document.dispatchEvent( new CustomEvent( 'taxmod:navigated', { detail: { url: url } } ) );
						} ) ) {
							window.location.href = url;

							return;
						}

						window.scrollTo( 0, 0 );
						document.dispatchEvent( new CustomEvent( 'taxmod:navigated', { detail: { url: url } } ) );

						return;
					}

					window.history.pushState( { taxmod: true }, '', url );
					pushed = true;
					place( html, '' );
					// *Another view starts at its top, as a loaded page would; a jump (`#…`) is the page's own business below.*
					if ( ! new URL( url, window.location.href ).hash ) {
						document.querySelectorAll( '.taxmod-shell-main' ).forEach( function ( main ) {
							main.scrollTop = 0;
						} );
						window.scrollTo( 0, 0 );
					}
					// *What a page load would do besides drawing — an anchor, a jump — is the page's own business.*
					document.dispatchEvent( new CustomEvent( 'taxmod:navigated', { detail: { url: url } } ) );

					return;
				}

				var doc   = new DOMParser().parseFromString( html, 'text/html' );
				var ids   = part.split( ' ' );
				var found = ids.every( function ( id ) {
					return document.getElementById( id ) && doc.getElementById( id );
				} );

				if ( ! found ) {
					throw new Error( 'missing ' + part );
				}

				ids.forEach( function ( id ) {
					morph( document.getElementById( id ), document.importNode( doc.getElementById( id ), true ) );
				} );
				window.history.replaceState( window.history.state, '', url );
				document.getElementById( ids[ 0 ] ).dispatchEvent( new CustomEvent( 'taxmod:replaced', { bubbles: true, detail: { url: url } } ) );
			} )
			.catch( function ( error ) {
				if ( error && error.name === 'AbortError' ) {
					return;
				}

				navigating = null;
				window.location.href = url;
			} );
	}

	// *B1: a script that follows a link (the row click of admin.js) goes the same way as a click on it.*
	window.taxmodFollow = function ( link ) {
		var found = sameView( link );

		if ( ! found || ! window.fetch || ! window.DOMParser ) {
			window.location.href = link.href;

			return;
		}

		carry( found.page, found.url );
		go( found.url.toString(), '' );
	};

	// *On window, like the submit above: a link another script takes over (confirm, inherited rows) has said so before this decides.*
	window.addEventListener( 'click', function ( event ) {
		if ( event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || ! window.fetch || ! window.DOMParser ) {
			return;
		}

		var link  = event.target instanceof Element ? event.target.closest( 'a[href]' ) : null;
		var found = link ? sameView( link ) : null;

		if ( ! found ) {
			return;
		}

		event.preventDefault();

		var fold = link.matches( '.taxmod-tree-fold-box' ) ? ( found.page.getAttribute( 'data-taxmod-fold-part' ) || '' ) : '';

		if ( ! fold ) {
			carry( found.page, found.url );
		}

		go( found.url.toString(), fold );
	} );

	// *A link to a Taxmod page that loads the page: registered after the one above, so a link answered without a page load (go) is seen as prevented.*
	window.addEventListener( 'click', function ( event ) {
		var link = event.target && event.target.closest ? event.target.closest( 'a[href]' ) : null;

		if ( ! link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
			|| ( link.getAttribute( 'target' ) || '' ) !== '' || link.hasAttribute( 'download' ) ) {
			return;
		}

		var to = new URL( link.href, window.location.href );

		// *Only the jump within this page (`#…`) stays; a Taxmod page is one whose address names `page=taxmod…`.*
		if ( to.origin !== window.location.origin || ! /^taxmod/.test( to.searchParams.get( 'page' ) || '' )
			|| ( to.pathname === window.location.pathname && to.search === window.location.search && to.hash !== '' ) ) {
			return;
		}

		leaving();
	} );

	// *Back and forward through entries this block made: the page for that address, put in place.*
	window.addEventListener( 'popstate', function () {
		if ( pushed ) {
			refresh();
		}
	} );

	/* ------------------------------------------------------------------------------------------------------------------
	 * Auswahl = Ereignis (D-1551). His word 2026-11-21 08:42: «Ich wähle was aus, ein Event wird gesetzt und ja, Sachen
	 * reagieren darauf.» Every choice — a select, a checkbox, a radio, a tree chooser, a record pick — says `taxmod:chosen`
	 * at its form with {field, value, form}. A choice inside a dialog with «OK» counts when the dialog closes, and only if the
	 * value differs from when it opened: «Abbrechen» puts it back, so nothing was chosen. A value a script writes (a hidden
	 * field behind a shared tree) is said with `window.taxmodChosen( control )`.
	 *
	 * What depends on a field says so with `data-taxmod-follows="<field> …"` and an id; a token is the field's whole name or
	 * its last `[…]` part. It is fetched anew from `data-taxmod-source` (else the page itself) with the values it follows as
	 * `taxmod_chosen[<name>]`, and put in place like the projection of D-1408 — no save, no full reload.
	 *
	 * ```mermaid
	 * flowchart LR
	 *   C[change / OK / taxmodChosen] --> E[taxmod:chosen at the form] --> F[followers of the field]
	 *   F --> G[GET source + taxmod_chosen] --> M[morph #id] --> R[taxmod:replaced]
	 * ```
	 * ---------------------------------------------------------------------------------------------------------------- */

	var CHOICE = 'select, input[type="checkbox"], input[type="radio"], input[type="hidden"]';

	function valueOf( form, name ) {
		var controls = form
			? Array.prototype.filter.call( form.elements, function ( one ) {
				return one.name === name;
			} )
			: Array.prototype.slice.call( document.getElementsByName( name ) );
		var values = [];

		controls.forEach( function ( one ) {
			if ( one.disabled || ( ( one.type === 'checkbox' || one.type === 'radio' ) && ! one.checked ) ) {
				return;
			}

			if ( one.tagName === 'SELECT' ) {
				Array.prototype.forEach.call( one.selectedOptions, function ( option ) {
					values.push( option.value );
				} );

				return;
			}

			values.push( one.value );
		} );

		var many = /\[\]$/.test( name ) || controls.some( function ( one ) {
			return one.multiple;
		} ) || controls.filter( function ( one ) {
			return one.type === 'checkbox';
		} ).length > 1;

		return many ? values : ( values[ 0 ] || '' );
	}

	function follows( token, name ) {
		return token !== '' && ( token === name || name.slice( -( token.length + 2 ) ) === '[' + token + ']' );
	}

	var following = {};

	function fetchFollower( follower, form ) {
		var url  = new URL( follower.getAttribute( 'data-taxmod-source' ) || window.location.href, window.location.href );
		var sent = {};

		( follower.getAttribute( 'data-taxmod-follows' ) || '' ).split( ' ' ).forEach( function ( token ) {
			var named = {};

			Array.prototype.forEach.call( form ? form.elements : [], function ( one ) {
				if ( one.name && follows( token, one.name ) ) {
					named[ one.name ] = true;
				}
			} );

			Object.keys( named ).forEach( function ( name ) {
				sent[ name ] = valueOf( form, name );
			} );
		} );

		// *One parameter as JSON: a field's name carries brackets of its own, which PHP would read as nesting.*
		url.searchParams.set( 'taxmod_chosen', JSON.stringify( sent ) );

		if ( following[ follower.id ] ) {
			following[ follower.id ].abort();
		}

		var running = following[ follower.id ] = new AbortController();

		follower.setAttribute( 'aria-busy', 'true' );

		return window.fetch( url.toString(), { credentials: 'same-origin', signal: running.signal, headers: { 'X-Taxmod-Live': follower.id } } )
			.then( function ( answer ) {
				if ( ! answer.ok ) {
					throw new Error( String( answer.status ) );
				}

				return answer.text();
			} )
			.then( function ( html ) {
				var fresh = new DOMParser().parseFromString( html, 'text/html' ).getElementById( follower.id );
				var mine  = document.getElementById( follower.id );

				delete following[ follower.id ];

				if ( ! fresh || ! mine ) {
					throw new Error( 'taxmod:chosen — the answer has no #' + follower.id );
				}

				mine = morph( mine, fresh );
				mine.removeAttribute( 'aria-busy' );
				mine.dispatchEvent( new CustomEvent( 'taxmod:replaced', { bubbles: true, detail: { url: url.toString() } } ) );
			} )
			.catch( function ( error ) {
				if ( error && error.name === 'AbortError' ) {
					return;
				}

				delete following[ follower.id ];
				follower.removeAttribute( 'aria-busy' );
				// *Said, not silent: the follower keeps what it showed, and the form still saves what was chosen.*
				window.console.error( error );
			} );
	}

	function chosen( control ) {
		if ( ! control || ! control.name ) {
			return;
		}

		var form  = control.form || null;
		var value = valueOf( form, control.name );

		( form || control ).dispatchEvent( new CustomEvent( 'taxmod:chosen', { bubbles: true, detail: { field: control.name, value: value, form: form } } ) );
	}

	window.taxmodChosen = chosen;

	document.addEventListener( 'taxmod:chosen', function ( event ) {
		var detail = event.detail || {};

		if ( ! window.fetch || ! window.DOMParser ) {
			return;
		}

		document.querySelectorAll( '[data-taxmod-follows][id]' ).forEach( function ( follower ) {
			var form = follower.closest( 'form' ) || ( follower.getAttribute( 'form' ) ? document.getElementById( follower.getAttribute( 'form' ) ) : null );
			var hit  = ( follower.getAttribute( 'data-taxmod-follows' ) || '' ).split( ' ' ).some( function ( token ) {
				return follows( token, detail.field || '' );
			} );

			if ( hit && ( ! detail.form || ! form || form === detail.form ) ) {
				fetchFollower( follower, detail.form || form );
			}
		} );
	} );

	var DIALOG = '.taxmod-chooser';
	var opened = new WeakMap();

	function pendingIn( control ) {
		var chooser = control.closest( DIALOG );
		var theSwitch = chooser ? chooser.querySelector( '.taxmod-dialog-switch' ) : null;

		return theSwitch && theSwitch.checked && control.closest( '.taxmod-dialog-panel' ) && chooser.querySelector( '.taxmod-dialog-foot' ) ? theSwitch : null;
	}

	function namesIn( chooser ) {
		var names = {};

		chooser.querySelectorAll( '.taxmod-dialog-panel [name]' ).forEach( function ( one ) {
			// *The shared tree's radios only carry a choice to the field that opened it, which says it itself.*
			if ( one.matches( CHOICE ) && ! one.classList.contains( 'taxmod-dialog-switch' ) && ! one.closest( '.taxmod-shared-pick' ) ) {
				names[ one.name ] = one;
			}
		} );

		return names;
	}

	function chosenFromChange( event ) {
		var control = event.target;

		if ( ! control || ! control.matches ) {
			return;
		}

		// *The dialog's own switch: opening remembers the values inside, closing says what differs now.*
		if ( control.classList.contains( 'taxmod-dialog-switch' ) ) {
			var chooser = control.closest( DIALOG );

			if ( ! chooser ) {
				return;
			}

			var names = namesIn( chooser );

			if ( control.checked ) {
				var before = {};

				Object.keys( names ).forEach( function ( name ) {
					before[ name ] = JSON.stringify( valueOf( names[ name ].form, name ) );
				} );
				opened.set( control, before );

				return;
			}

			var was = opened.get( control ) || {};

			opened.delete( control );
			Object.keys( names ).forEach( function ( name ) {
				if ( was[ name ] !== JSON.stringify( valueOf( names[ name ].form, name ) ) ) {
					chosen( names[ name ] );
				}
			} );

			return;
		}

		if ( ! control.name || ! control.matches( CHOICE ) || pendingIn( control ) ) {
			return;
		}

		chosen( control );
	}

	// *Capturing: the dialog's switch is remembered before admin.js moves the focus or a value into the panel.*
	document.addEventListener( 'change', chosenFromChange, true );

	// *A name being typed is a choice too where its field says so (`data-taxmod-typed`, D-1555): the similar data elements
	// follow it while the dialog is still open — said after a short pause, not on every key.*
	var typing = new WeakMap();

	document.addEventListener( 'input', function ( event ) {
		var control = event.target;

		if ( ! control || ! control.matches || ! control.matches( 'input[data-taxmod-typed]' ) ) {
			return;
		}

		window.clearTimeout( typing.get( control ) );
		typing.set( control, window.setTimeout( function () {
			chosen( control );
		}, 350 ) );
	} );

	// *A pick from the quick search sets its radio without a «change» (D-1311).*
	document.addEventListener( 'taxmod-record-picked', function ( event ) {
		if ( event.target && ! pendingIn( event.target ) ) {
			chosen( event.target );
		}
	} );
} )();

/**
 * D-1661 (R12 «Ein Knopf»): a script button drawn by `ListPage::button(…, action:)` or `ListPage::iconButton(…, action:)` carries
 * `data-taxmod-action`. A click announces `taxmod:action` {action, button, done} on the button and locks it — `aria-busy` and
 * `disabled` — so a second click does nothing (the same promise D-1434 gives a sent form). The listener ends the lock with
 * `detail.done()` or by sending `taxmod:done` on the button; a listener that fails never calls either, so 8 s end the lock in any case.
 *
 * ```mermaid
 * flowchart LR
 *   C[click] --> B{busy?} -- yes --> X[nothing]
 *   B -- no --> L[lock] --> E[taxmod:action] --> D[done / taxmod:done / 8 s] --> U[unlock]
 * ```
 */
( function () {
	'use strict';

	function unlock( button ) {
		window.clearTimeout( button.taxmodActionTimer );
		button.removeAttribute( 'aria-busy' );
		button.disabled = false;
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( 'button[data-taxmod-action]' ) : null;

		if ( ! button ) {
			return;
		}

		event.preventDefault();

		if ( button.disabled || button.getAttribute( 'aria-busy' ) === 'true' ) {
			event.stopImmediatePropagation();

			return;
		}

		button.setAttribute( 'aria-busy', 'true' );
		button.disabled          = true;
		button.taxmodActionTimer = window.setTimeout( function () {
			unlock( button );
		}, 8000 );

		button.dispatchEvent( new CustomEvent( 'taxmod:action', {
			bubbles: true,
			detail: {
				action: button.getAttribute( 'data-taxmod-action' ),
				button: button,
				done: function () {
					unlock( button );
				},
			},
		} ) );
	}, true );

	document.addEventListener( 'taxmod:done', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( 'button[data-taxmod-action]' ) : null;

		if ( button ) {
			unlock( button );
		}
	} );
}() );
