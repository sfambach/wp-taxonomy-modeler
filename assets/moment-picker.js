/**
 * The shared date and time picker (Stefan 01.01.2027, revision «Freigegeben am»: «ich kann nur Datum eingeben und auch ohne Zeit,
 * und der lässt mich das einfach … der Dialog sollte einen OK-Button haben, der dann freigeschaltet wird, wenn alles vergeben ist
 * … der aktuelle Tag und Uhrzeit als vorbelegt»).
 *
 * The browser's own `datetime-local` field reads in the browser's notation (mm/dd/yyyy), takes a day without a time, and then
 * quietly sends nothing. This script keeps that field as the carrier of the value (name, form, ISO wire format — nothing changes
 * for the server) but hides it and shows instead:
 *  - a text field in the German notation `TT.MM.JJJJ HH:MM` (`TT.MM.JJJJ` for a day alone) that may be typed into; a half or
 *    wrong entry blocks the save with a clear message (constraint validation, as every other field);
 *  - a calendar button that opens the shared dialog: a month, the time, «OK» enabled only once day AND time are chosen, and
 *    preset with today and now when the field is empty. An unused field stays empty — nothing is filled without the dialog.
 *
 * Without script the browser's field stays as it was. `data-taxmod-native` on a field keeps it native.
 */
( function () {
	'use strict';

	var words = window.taxmodMomentWords || {
		choose: 'Choose date and time', chooseDay: 'Choose date', time: 'Time', now: 'Now', today: 'Today', clear: 'Clear',
		ok: 'OK', cancel: 'Cancel', previous: 'Previous month', next: 'Next month',
		incomplete: 'Enter date and time completely (DD.MM.YYYY HH:MM).', incompleteDay: 'Enter the date completely (DD.MM.YYYY).',
		early: 'Not before %s.', late: 'Not after %s.',
	};
	var lang = document.documentElement.lang || 'de-DE';
	var done = new WeakSet();

	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}

	function element( tag, className, text ) {
		var node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( text !== undefined ) {
			node.textContent = text;
		}

		return node;
	}

	/** { y, m (1–12), d, h, i } from the wire format, or null. */
	function fromWire( value ) {
		var t = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/.exec( value || '' );

		return t ? { y: +t[ 1 ], m: +t[ 2 ], d: +t[ 3 ], h: t[ 4 ] === undefined ? null : +t[ 4 ], i: t[ 5 ] === undefined ? null : +t[ 5 ] } : null;
	}

	function toWire( p, withTime ) {
		var day = String( p.y ).padStart( 4, '0' ) + '-' + pad( p.m ) + '-' + pad( p.d );

		return withTime ? day + 'T' + pad( p.h ) + ':' + pad( p.i ) : day;
	}

	function shown( p, withTime ) {
		var day = pad( p.d ) + '.' + pad( p.m ) + '.' + p.y;

		return withTime ? day + ' ' + pad( p.h === null ? 0 : p.h ) + ':' + pad( p.i === null ? 0 : p.i ) : day;
	}

	function realDay( y, m, d ) {
		var t = new Date( y, m - 1, d );

		return y >= 1 && y <= 9999 && t.getFullYear() === y && t.getMonth() === m - 1 && t.getDate() === d;
	}

	/** What was typed: '' (empty), a point, or false (half or wrong). */
	function fromTyped( text, withTime ) {
		text = text.trim();

		if ( text === '' ) {
			return '';
		}

		var t = /^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:[ ,]+(\d{1,2}):(\d{2}))?$/.exec( text );

		if ( ! t || ( withTime && t[ 4 ] === undefined ) || ! realDay( +t[ 3 ], +t[ 2 ], +t[ 1 ] ) ) {
			return false;
		}

		var p = { y: +t[ 3 ], m: +t[ 2 ], d: +t[ 1 ], h: t[ 4 ] === undefined ? null : +t[ 4 ], i: t[ 5 ] === undefined ? null : +t[ 5 ] };

		return withTime && ( p.h > 23 || p.i > 59 ) ? false : p;
	}

	function boundWord( field, key, withTime ) {
		var p = fromWire( field.getAttribute( key ) );

		return p ? shown( p, withTime && p.h !== null ) : '';
	}

	/** The message for a point outside the field's `min`/`max`, or ''. Wire strings of one form compare as text. */
	function outside( field, wire, withTime ) {
		var min = field.getAttribute( 'min' );
		var max = field.getAttribute( 'max' );

		if ( min && wire < min.slice( 0, wire.length ) ) {
			return words.early.replace( '%s', boundWord( field, 'min', withTime ) );
		}

		if ( max && wire > max.slice( 0, wire.length ) ) {
			return words.late.replace( '%s', boundWord( field, 'max', withTime ) );
		}

		return '';
	}

	/** Carries a point (or '') into the browser's field and tells the page it changed (save-state.js, live acts). */
	function carry( field, wire ) {
		if ( field.value === wire ) {
			return;
		}

		field.value = wire;
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	function check( field, typed, withTime ) {
		var p       = fromTyped( typed.value, withTime );
		var message = p === false ? ( withTime ? words.incomplete : words.incompleteDay ) : '';

		if ( p && ! message ) {
			message = outside( field, toWire( p, withTime ), withTime );
		}

		typed.setCustomValidity( message );
		typed.classList.toggle( 'taxmod-moment-wrong', message !== '' );

		if ( message === '' ) {
			carry( field, p ? toWire( p, withTime ) : '' );
		}

		return message === '';
	}

	function enhance( field ) {
		if ( done.has( field ) || field.hasAttribute( 'data-taxmod-native' ) || field.readOnly || field.disabled ) {
			return;
		}

		done.add( field );

		var withTime = field.type === 'datetime-local';
		var box      = element( 'span', 'taxmod-moment' );
		var typed    = element( 'input', 'taxmod-moment-typed' );
		var button   = element( 'button', 'button taxmod-icon-button taxmod-ink taxmod-moment-open' );
		var icon     = element( 'span', 'dashicons dashicons-calendar-alt' );
		var p        = fromWire( field.value );

		typed.type = 'text';
		typed.autocomplete = 'off';
		typed.inputMode = 'numeric';
		typed.placeholder = withTime ? 'TT.MM.JJJJ HH:MM' : 'TT.MM.JJJJ';
		typed.size = withTime ? 16 : 10;
		typed.value = p ? shown( p, withTime ) : '';
		typed.defaultValue = typed.value;
		typed.setAttribute( 'aria-label', field.getAttribute( 'aria-label' ) || field.title || typed.placeholder );

		if ( field.getAttribute( 'form' ) ) {
			typed.setAttribute( 'form', field.getAttribute( 'form' ) );
		}

		if ( field.id ) {
			// Prüftor #1148: the field keeps its id — scripts and click tests read the value there. A label that points at it now
			// points at what is seen.
			typed.id = field.id + '-shown';
			document.querySelectorAll( 'label[for="' + CSS.escape( field.id ) + '"]' ).forEach( function ( label ) {
				label.htmlFor = typed.id;
			} );
		}

		// Prüftor #1148 (r113): a hidden required field blocks the send silently («not focusable»), so «required» moves to what is seen.
		if ( field.required ) {
			typed.required = true;
			field.required = false;
		}

		if ( field.getAttribute( 'aria-required' ) === 'true' ) {
			typed.setAttribute( 'aria-required', 'true' );
		}

		button.type = 'button';
		button.title = withTime ? words.choose : words.chooseDay;
		icon.setAttribute( 'aria-hidden', 'true' );
		button.appendChild( icon );
		field.parentNode.insertBefore( box, field );
		box.appendChild( field );
		box.appendChild( typed );
		box.appendChild( button );
		field.hidden = true;
		field.tabIndex = -1;

		typed.addEventListener( 'input', function () {
			// While typing only a finished entry is carried; the message comes when the field is left or the form is sent.
			var q = fromTyped( typed.value, withTime );

			if ( q !== false && ( ! q || outside( field, toWire( q, withTime ), withTime ) === '' ) ) {
				check( field, typed, withTime );
			} else {
				typed.setCustomValidity( withTime ? words.incomplete : words.incompleteDay );
			}
		} );
		typed.addEventListener( 'blur', function () {
			check( field, typed, withTime );
		} );
		typed.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'ArrowDown' && event.altKey ) {
				event.preventDefault();
				open( field, typed, withTime );
			}
		} );
		button.addEventListener( 'click', function () {
			open( field, typed, withTime );
		} );
		// A value set by a script or reset by the form shows here too.
		field.addEventListener( 'change', function () {
			var q = fromWire( field.value );

			if ( document.activeElement !== typed ) {
				typed.value = q ? shown( q, withTime ) : '';
				typed.setCustomValidity( '' );
				typed.classList.remove( 'taxmod-moment-wrong' );
			}
		} );
	}

	/** The dialog: month, time, «OK» only when everything is chosen and inside the bounds. */
	function open( field, typed, withTime ) {
		var now    = new Date();
		var typedP = fromTyped( typed.value, withTime );
		var start  = typedP || fromWire( field.value );
		// Stefan 01.01.2027: an empty field opens on today and now.
		var pick   = start ? { y: start.y, m: start.m, d: start.d } : { y: now.getFullYear(), m: now.getMonth() + 1, d: now.getDate() };
		var view   = { y: pick.y, m: pick.m };
		var hour   = start && start.h !== null ? start.h : now.getHours();
		var minute = start && start.i !== null ? start.i : now.getMinutes();

		var shell  = element( 'span', 'taxmod-chooser taxmod-moment-dialog' );
		var toggle = element( 'input', 'taxmod-dialog-switch' );
		var dialog = element( 'span', 'taxmod-dialog' );
		var panel  = element( 'span', 'taxmod-dialog-panel' );
		var head   = element( 'span', 'taxmod-dialog-head' );
		var title  = element( 'span', 'taxmod-dialog-title', withTime ? words.choose : words.chooseDay );
		var close  = element( 'button', 'taxmod-dialog-close', '×' );
		var body   = element( 'span', 'taxmod-dialog-body' );
		var bar    = element( 'span', 'taxmod-moment-bar' );
		var back   = element( 'button', 'button taxmod-icon-button taxmod-moment-back' );
		var month  = element( 'span', 'taxmod-moment-month' );
		var ahead  = element( 'button', 'button taxmod-icon-button taxmod-moment-ahead' );
		var grid   = element( 'span', 'taxmod-moment-grid' );
		var clock  = element( 'label', 'taxmod-moment-clock' );
		var hh     = element( 'input', 'taxmod-moment-hour' );
		var mm     = element( 'input', 'taxmod-moment-minute' );
		var note   = element( 'span', 'taxmod-moment-note' );
		var foot   = element( 'span', 'taxmod-dialog-foot' );
		var ok     = element( 'button', 'button button-primary taxmod-moment-ok', words.ok );
		var nowB   = element( 'button', 'button taxmod-moment-now', withTime ? words.now : words.today );
		var clear  = element( 'button', 'button taxmod-moment-clear', words.clear );
		var cancel = element( 'button', 'button taxmod-dialog-cancel', words.cancel );

		toggle.type = 'checkbox';
		toggle.checked = true;
		title.setAttribute( 'role', 'heading' );
		title.setAttribute( 'aria-level', '2' );
		panel.setAttribute( 'role', 'dialog' );
		panel.setAttribute( 'aria-modal', 'true' );
		close.title = words.cancel;
		back.title = words.previous;
		ahead.title = words.next;
		back.appendChild( element( 'span', 'dashicons dashicons-arrow-left-alt2' ) );
		ahead.appendChild( element( 'span', 'dashicons dashicons-arrow-right-alt2' ) );
		month.setAttribute( 'aria-live', 'polite' );
		grid.setAttribute( 'role', 'grid' );
		note.setAttribute( 'role', 'alert' );
		[ close, back, ahead, ok, nowB, clear, cancel ].forEach( function ( b ) {
			b.type = 'button';
		} );
		[ [ hh, 23, hour ], [ mm, 59, minute ] ].forEach( function ( set ) {
			set[ 0 ].type = 'number';
			set[ 0 ].min = '0';
			set[ 0 ].max = String( set[ 1 ] );
			set[ 0 ].step = '1';
			set[ 0 ].inputMode = 'numeric';
			set[ 0 ].value = pad( set[ 2 ] );
		} );
		hh.setAttribute( 'aria-label', words.time );
		mm.setAttribute( 'aria-label', words.time );

		bar.appendChild( back );
		bar.appendChild( month );
		bar.appendChild( ahead );
		body.appendChild( bar );
		body.appendChild( grid );

		if ( withTime ) {
			clock.appendChild( element( 'span', 'taxmod-moment-clock-word', words.time ) );
			clock.appendChild( hh );
			clock.appendChild( element( 'span', '', ':' ) );
			clock.appendChild( mm );
			body.appendChild( clock );
		}

		body.appendChild( note );
		head.appendChild( title );
		head.appendChild( close );
		foot.appendChild( ok );
		foot.appendChild( nowB );
		foot.appendChild( clear );
		foot.appendChild( cancel );
		panel.appendChild( head );
		panel.appendChild( body );
		panel.appendChild( foot );
		dialog.appendChild( element( 'span', 'taxmod-dialog-shade' ) );
		dialog.appendChild( panel );
		shell.appendChild( toggle );
		shell.appendChild( dialog );
		document.body.appendChild( shell );

		function timeOf( input, top ) {
			var v = input.value.trim();

			return /^\d{1,2}$/.test( v ) && +v <= top ? +v : null;
		}

		function chosen() {
			return withTime
				? { y: pick.y, m: pick.m, d: pick.d, h: timeOf( hh, 23 ), i: timeOf( mm, 59 ) }
				: { y: pick.y, m: pick.m, d: pick.d, h: null, i: null };
		}

		/** «OK» is enabled only when day and time are both there and inside the bounds. */
		function state() {
			var p       = chosen();
			var whole   = !! pick.d && ( ! withTime || ( p.h !== null && p.i !== null ) );
			var message = whole ? outside( field, toWire( p, withTime ), withTime ) : ( withTime ? words.incomplete : words.incompleteDay );

			ok.disabled = message !== '';
			note.textContent = whole ? message : '';
			hh.classList.toggle( 'taxmod-moment-wrong', withTime && p.h === null );
			mm.classList.toggle( 'taxmod-moment-wrong', withTime && p.i === null );
		}

		function draw() {
			var first  = new Date( view.y, view.m - 1, 1 );
			var days   = new Date( view.y, view.m, 0 ).getDate();
			var offset = ( first.getDay() + 6 ) % 7;
			var today  = new Date();

			month.textContent = first.toLocaleDateString( lang, { month: 'long', year: 'numeric' } );
			grid.textContent = '';

			for ( var w = 0; w < 7; w++ ) {
				// 2024-01-01 was a Monday.
				grid.appendChild( element( 'span', 'taxmod-moment-weekday', new Date( 2024, 0, 1 + w ).toLocaleDateString( lang, { weekday: 'short' } ) ) );
			}

			for ( var e = 0; e < offset; e++ ) {
				grid.appendChild( element( 'span', 'taxmod-moment-blank' ) );
			}

			for ( var d = 1; d <= days; d++ ) {
				var day = element( 'button', 'taxmod-moment-day', String( d ) );

				day.type = 'button';
				day.setAttribute( 'data-day', String( d ) );
				day.setAttribute( 'aria-label', new Date( view.y, view.m - 1, d ).toLocaleDateString( lang, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } ) );

				if ( view.y === pick.y && view.m === pick.m && d === pick.d ) {
					day.classList.add( 'taxmod-moment-picked' );
					day.setAttribute( 'aria-pressed', 'true' );
				}

				if ( view.y === today.getFullYear() && view.m === today.getMonth() + 1 && d === today.getDate() ) {
					day.classList.add( 'taxmod-moment-today' );
				}

				grid.appendChild( day );
			}

			state();
		}

		function end() {
			document.removeEventListener( 'keydown', keys, true );
			shell.remove();
			typed.focus();
		}

		function take() {
			if ( ok.disabled ) {
				return;
			}

			var p = chosen();

			typed.value = shown( p, withTime );
			check( field, typed, withTime );
			end();
		}

		function keys( event ) {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				event.stopPropagation();
				end();
			} else if ( event.key === 'Enter' && panel.contains( event.target ) && ! event.target.classList.contains( 'taxmod-dialog-cancel' ) && event.target !== clear && event.target !== nowB ) {
				event.preventDefault();
				take();
			}
		}

		function move( by ) {
			view.m += by;

			if ( view.m < 1 ) {
				view.m = 12;
				view.y--;
			} else if ( view.m > 12 ) {
				view.m = 1;
				view.y++;
			}

			draw();
		}

		back.addEventListener( 'click', function () {
			move( -1 );
		} );
		ahead.addEventListener( 'click', function () {
			move( 1 );
		} );
		grid.addEventListener( 'click', function ( event ) {
			var day = event.target instanceof Element ? event.target.closest( '.taxmod-moment-day' ) : null;

			if ( day ) {
				pick = { y: view.y, m: view.m, d: +day.getAttribute( 'data-day' ) };
				draw();
				grid.querySelector( '.taxmod-moment-picked' ).focus();
			}
		} );
		grid.addEventListener( 'dblclick', function ( event ) {
			if ( event.target instanceof Element && event.target.closest( '.taxmod-moment-day' ) ) {
				take();
			}
		} );
		[ hh, mm ].forEach( function ( input ) {
			input.addEventListener( 'input', state );
			input.addEventListener( 'blur', function () {
				if ( /^\d$/.test( input.value.trim() ) ) {
					input.value = pad( +input.value.trim() );
				}
			} );
		} );
		nowB.addEventListener( 'click', function () {
			var t = new Date();

			pick = { y: t.getFullYear(), m: t.getMonth() + 1, d: t.getDate() };
			view = { y: pick.y, m: pick.m };
			hh.value = pad( t.getHours() );
			mm.value = pad( t.getMinutes() );
			draw();
		} );
		clear.addEventListener( 'click', function () {
			typed.value = '';
			check( field, typed, withTime );
			end();
		} );
		ok.addEventListener( 'click', take );
		close.addEventListener( 'click', end );
		cancel.addEventListener( 'click', end );
		document.addEventListener( 'keydown', keys, true );
		draw();
		( grid.querySelector( '.taxmod-moment-picked' ) || ok ).focus();
	}

	function all( root ) {
		( root || document ).querySelectorAll( 'input[type="datetime-local"], input[type="date"]' ).forEach( enhance );
	}

	// A page brought up to date in place (assets/live.js) or a row added by a script brings new fields.
	document.addEventListener( 'taxmod:replaced', function ( event ) {
		all( event.target instanceof Element ? event.target : document );
	} );
	new MutationObserver( function ( changes ) {
		changes.forEach( function ( change ) {
			change.addedNodes.forEach( function ( node ) {
				if ( node instanceof HTMLInputElement ) {
					if ( node.type === 'datetime-local' || node.type === 'date' ) {
						enhance( node );
					}
				} else if ( node instanceof Element ) {
					all( node );
				}
			} );
		} );
	} ).observe( document.documentElement, { childList: true, subtree: true } );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			all( document );
		} );
	} else {
		all( document );
	}

	window.taxmodMomentEnhance = all;
}() );
