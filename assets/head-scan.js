/**
 * The scan field in the head (Stefan 2026-12-28, {@see HeadScan}): one way in for the hand scanner, the camera and typing.
 *
 * ```mermaid
 * flowchart LR
 *   K["fast keys + Enter outside a field"] --> R[route]
 *   C["camera / Enter in the head field"] --> R
 *   R --> T{"visible process field takes it?"}
 *   T -- yes --> F["chosen there, message"]
 *   T -- no --> G["head form sent: the module's find page"]
 * ```
 *
 * A hand scanner is a keyboard (D-1206): its keys come far faster than a hand types them. Inside a field the scanner types into that
 * field, as before; outside one the burst goes here, so no click into the head is needed.
 * ⚠️ *A page waiting for a scan (Einbuchen, Umbuchen …) keeps the code: a process field marked `data-taxmod-scan-target` takes the
 * codes it names — the one last touched, else the first one visible. The page never jumps away from an open process.*
 */
( function () {
	'use strict';

	var config = window.taxmodHeadScan || {};
	var words  = config.words || { taken: 'Scanned «%s» into the field', none: '«%s» fits no record in this field' };
	var input  = document.getElementById( 'taxmod-head-scan-code' );
	var GAP    = 50;
	var LEAST  = 4;
	var WAIT   = 4000;
	var keys   = [];
	var last   = 0;
	var touched = null;

	if ( ! input || ! input.form ) {
		return;
	}

	function say( text, kind ) {
		if ( typeof window.taxmodMessage === 'function' ) {
			window.taxmodMessage( text, kind );
		}
	}

	function typing( target ) {
		var tag = target && target.tagName ? target.tagName.toLowerCase() : '';

		return tag === 'input' || tag === 'textarea' || tag === 'select' || ( target && target.isContentEditable );
	}

	/** A label code «K-123» or «K123» as letter and record, else null. */
	function label( code ) {
		var found = /^([A-Za-z])-?(\d+)$/.exec( code );

		return found ? { letter: found[ 1 ].toUpperCase(), record: found[ 2 ] } : null;
	}

	function takes( target, code ) {
		var wanted = ( target.getAttribute( 'data-taxmod-scan-target' ) || '' ).split( /\s+/ );
		var named  = label( code );

		if ( named && wanted.indexOf( named.letter ) !== -1 ) {
			return true;
		}

		return /^\d{8,14}$/.test( code ) && wanted.indexOf( 'gtin' ) !== -1;
	}

	function visible( element ) {
		return element.offsetParent !== null || element.getClientRects().length > 0;
	}

	function targetFor( code ) {
		var all = Array.prototype.filter.call( document.querySelectorAll( '[data-taxmod-scan-target]' ), function ( target ) {
			return visible( target ) && takes( target, code );
		} );

		if ( touched && all.indexOf( touched ) !== -1 ) {
			return touched;
		}

		return all[ 0 ] || null;
	}

	/** The record picker's quick search (D-958) answers by itself; one hit is taken, none or several stay for the hand. */
	function intoQuick( quick, code ) {
		var pick = quick.closest( '.taxmod-record-pick' );
		var hits = pick ? pick.querySelector( '.taxmod-record-hits' ) : null;
		var clear = pick ? pick.querySelector( '.taxmod-record-clear:not([hidden])' ) : null;

		if ( ! hits ) {
			return false;
		}

		if ( clear && quick.hidden ) {
			clear.click();
		}

		quick.hidden = false;
		quick.value = code;
		quick.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		var started = Date.now();
		var watch = window.setInterval( function () {
			var found = hits.querySelectorAll( '.taxmod-record-hit' );

			if ( found.length === 1 ) {
				window.clearInterval( watch );
				found[ 0 ].click();
				say( words.taken.replace( '%s', code ), 'ok' );
			} else if ( found.length > 1 ) {
				window.clearInterval( watch );
				quick.focus();
			} else if ( Date.now() - started > WAIT || ! hits.hidden && hits.querySelector( '.taxmod-record-nohit' ) ) {
				window.clearInterval( watch );
				say( words.none.replace( '%s', code ), 'bad' );
			}
		}, 100 );

		return true;
	}

	function into( target, code ) {
		var named = label( code );
		var radio = named ? target.querySelector( 'input[type="radio"][value="' + named.record + '"]' ) : null;

		if ( radio ) {
			radio.click();
			radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			say( words.taken.replace( '%s', code ), 'ok' );

			return true;
		}

		var quick = target.querySelector( '.taxmod-record-quick' );

		if ( quick ) {
			return intoQuick( quick, code );
		}

		var field = target.querySelector( 'input[type="text"], input[type="search"], input:not([type])' );

		if ( field && ! field.readOnly && ! field.disabled ) {
			field.value = code;
			field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			say( words.taken.replace( '%s', code ), 'ok' );

			return true;
		}

		return false;
	}

	/** True when a process field took the code; else the head form goes. */
	function route( code ) {
		var target = targetFor( code );

		if ( target && into( target, code ) ) {
			input.value = '';

			return true;
		}

		return false;
	}

	function send( code ) {
		input.value = code;

		if ( input.form.requestSubmit ) {
			input.form.requestSubmit();
		} else if ( ! route( code ) ) {
			input.form.submit();
		}
	}

	document.addEventListener( 'focusin', function ( event ) {
		var target = event.target instanceof Element ? event.target.closest( '[data-taxmod-scan-target]' ) : null;

		if ( target ) {
			touched = target;
		}
	} );

	input.form.addEventListener( 'submit', function ( event ) {
		var code = input.value.trim();

		if ( code === '' || route( code ) ) {
			event.preventDefault();
		}
	} );

	function burst() {
		if ( keys.length < LEAST ) {
			return false;
		}

		var spans = 0;

		for ( var i = 1; i < keys.length; i++ ) {
			spans += keys[ i ].at - keys[ i - 1 ].at;
		}

		return spans / ( keys.length - 1 ) < GAP;
	}

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.ctrlKey || event.altKey || event.metaKey || typing( event.target ) ) {
			keys = [];

			return;
		}

		var now = Date.now();

		if ( now - last > GAP * 2 ) {
			keys = [];
		}

		last = now;

		if ( event.key === 'Enter' ) {
			if ( burst() ) {
				event.preventDefault();
				send( keys.map( function ( key ) { return key.char; } ).join( '' ) );
			}

			keys = [];

			return;
		}

		if ( event.key && event.key.length === 1 ) {
			keys.push( { char: event.key, at: now } );
		}
	}, true );
}() );
