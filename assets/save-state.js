/**
 * «Speichern» is grey until something in its form changed, then blue (D-1668 (5), D-1671; Stefan 2026-12-12: «dass der
 * Speichern-Knopf nur … aktiviert wird, wenn was geändert wurde»).
 *
 *   L[page drawn] --> I[save button idle: grey, a press does nothing]
 *   C[input / change / taxmod-record-picked in its form] --> W[button awake: blue]
 *   S[taxmod:saved] --> I
 *
 * The button is the one the renderer marks `taxmod-save` (ControlMarkup::SAVE); it may stand outside its form (`form="…"`).
 * What changed is remembered per form in this script, not in the markup, so a page brought up to date in place
 * (`taxmod:replaced`, assets/live.js) does not put a form with typed, unsaved words back to «nothing changed».
 *
 * F36 (D-1680 L8, Stefan 03.12.): who leaves such a form in the same tab is asked first. A link (menu, process bar, «zur Liste»)
 * opens the shared page dialog «Speichern / Verwerfen / Abbrechen» (assets/confirm-dialog.js, no `window.confirm`); the
 * browser's own arrows, reload and closing the tab can only be asked by the browser's question (`beforeunload`). A link into a
 * new tab, a form that saves itself (`data-taxmod-autosave`) and a submit ask nothing.
 *
 * F60 (Stefan 22.12., «keine änderung auf seite trotzdem popup»): only what would be saved counts. Opening a dialog (its switch is
 * a nameless checkbox in the form), ticking rows for a bulk act, or a field without a name changes nothing;
 * and the question is asked only while what the form would send differs from what it held when drawn (or a record was picked).
 * Prüftor 22.12.: «what it would send» is a snapshot per field name, hidden fields included — a row removed, a value taken away
 * by a script or a hidden field written count; a field that arrives later (lazy rows) joins the snapshot as long as it holds its
 * drawn value.
 * F61 (Stefan 22.12., «auch in Wareneingang speichern führt nicht dazu … dass die Seite verlassen werden kann»): a form saved in
 * place (assets/live.js) says `taxmod:saved` with `live` — its words are forgotten, what the server drew back is the new snapshot.
 * Prüftor 22.12.: not when the server answered with an error (live.js says nothing then), and not when words were typed while
 * the save was on its way — those stay unsaved and leaving still asks.
 * F62 (Stefan 28.12.2026, Fertigung 147524: «hätte ich darauf hingewiesen werden müssen. Und dann noch speichern können»): a
 * form or button marked `data-taxmod-leaves` (a status step, ControlMarkup::LEAVES) replaces what the page shows, so another
 * form's unsaved words would be lost. Its submit asks first in the same dialog: «Speichern und weiter» saves that form and, once
 * it is saved in place (`taxmod:saved` with `live`), sends the step as it was asked; «Ohne Speichern weiter» sends it at once;
 * «Abbrechen» stays. A save that fails sends nothing more.
 */
( function () {
	'use strict';

	var changed = new WeakSet();
	// Forms where a record was picked: its chooser writes a hidden field, which keeps no drawn value to compare with.
	var picked = new WeakSet();
	// The same forms, to be gone through when the page is left; a WeakSet cannot be.
	var unsaved = new Set();
	var leaving = false;
	// Prüftor 22.12. (F61): forms typed into while they were being saved in place — the server has not got those words.
	var typedWhileSaving = new WeakSet();
	var words = window.taxmodLeaveWords || { title: 'Unsaved changes', text: 'This page has changes that are not saved yet.', save: 'Save', discard: 'Discard', several: 'Several forms on this page have changes that are not saved yet. Save each with its own «Save», or discard them.', stepText: 'This page has changes that are not saved yet. Save them before going on?', saveGo: 'Save and go on', goOn: 'Go on without saving' };

	function buttons( root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( '.taxmod-save' ) );
	}

	function show( button ) {
		var awake = ! button.form || changed.has( button.form );

		button.classList.toggle( 'taxmod-save-idle', ! awake );
		button.classList.toggle( 'taxmod-save-changed', awake && !! button.form );

		if ( awake ) {
			button.removeAttribute( 'aria-disabled' );
		} else {
			button.setAttribute( 'aria-disabled', 'true' );
		}
	}

	function showAll( root ) {
		buttons( root ).forEach( show );
	}

	function showForm( form ) {
		Array.prototype.forEach.call( form.elements, function ( element ) {
			if ( element.classList && element.classList.contains( 'taxmod-save' ) ) {
				show( element );
			}
		} );
	}

	/** F60: a field whose value is saved with its form — not a dialog's switch, a search, a filter or a row's tick for a bulk act. */
	function counts( field ) {
		return !! field && !! field.form && typeof field.name === 'string' && field.name !== '' && ! field.disabled
			&& ! ( field.type === 'search' ) && [ 'button', 'submit', 'reset', 'image', 'file' ].indexOf( field.type ) === -1
			&& ! ( field.classList && ( field.classList.contains( 'taxmod-tree-filter' ) || field.classList.contains( 'taxmod-dialog-switch' ) ) )
			&& ! ( field.closest && field.closest( '.check-column' ) );
	}

	/** F60: does a field hold another value than the page drew? A hidden field keeps none to compare with, so it never does. */
	function differs( field ) {
		if ( field.type === 'checkbox' || field.type === 'radio' ) {
			return field.checked !== field.defaultChecked;
		}

		if ( field instanceof HTMLSelectElement ) {
			var options = Array.prototype.slice.call( field.options );
			var drawn   = options.some( function ( option ) {
				return option.defaultSelected;
			} );

			return options.some( function ( option, index ) {
				return option.selected !== ( drawn ? option.defaultSelected : ( ! field.multiple && index === 0 ) );
			} );
		}

		return field.type !== 'hidden' && 'defaultValue' in field && field.value !== field.defaultValue;
	}

	// The form's values when drawn, by field name (Prüftor 22.12.).
	var drawn = new WeakMap();

	function snapshot( form ) {
		var values = new Map();

		Array.prototype.forEach.call( form.elements, function ( field ) {
			if ( ! counts( field ) ) {
				return;
			}

			var list = values.get( field.name ) || [];

			if ( field.type === 'checkbox' || field.type === 'radio' ) {
				if ( field.checked ) {
					list.push( field.value );
				}
			} else if ( field instanceof HTMLSelectElement ) {
				Array.prototype.forEach.call( field.selectedOptions, function ( option ) {
					list.push( option.value );
				} );
			} else {
				list.push( field.value );
			}

			values.set( field.name, list );
		} );

		return values;
	}

	function remember( form ) {
		drawn.set( form, snapshot( form ) );
	}

	function rememberAll() {
		Array.prototype.forEach.call( document.forms, function ( form ) {
			// A page brought up to date in place keeps the words typed and not saved.
			if ( ! changed.has( form ) ) {
				remember( form );
			}
		} );
	}

	function edited( form ) {
		if ( picked.has( form ) ) {
			return true;
		}

		var before = drawn.get( form );

		if ( ! before ) {
			return Array.prototype.some.call( form.elements, function ( field ) {
				return counts( field ) && differs( field );
			} );
		}

		var now    = snapshot( form );
		var change = false;

		before.forEach( function ( values, name ) {
			change = change || ! now.has( name ) || JSON.stringify( now.get( name ) ) !== JSON.stringify( values );
		} );

		now.forEach( function ( values, name ) {
			if ( change || before.has( name ) ) {
				return;
			}

			// A field drawn after the page (a lazy row) joins as drawn; one already typed into is a change.
			var typed = Array.prototype.some.call( form.elements, function ( field ) {
				return field.name === name && counts( field ) && differs( field );
			} );

			if ( typed ) {
				change = true;
			} else {
				before.set( name, values );
			}
		} );

		return change;
	}

	function touched( event ) {
		var field = event.target;

		// A search, a filter, a dialog opened or a row ticked changes nothing that could be saved (F60).
		if ( ! counts( field ) ) {
			return;
		}

		if ( event.type === 'taxmod-record-picked' ) {
			picked.add( field.form );
		}

		if ( field.form.getAttribute( 'aria-busy' ) === 'true' ) {
			typedWhileSaving.add( field.form );
		}

		if ( ! changed.has( field.form ) ) {
			changed.add( field.form );
			unsaved.add( field.form );
			showForm( field.form );
		}
	}

	function saveButtonOf( form ) {
		return Array.prototype.find.call( form.elements, function ( element ) {
			return element.classList && element.classList.contains( 'taxmod-save' );
		} ) || null;
	}

	/** The forms with words typed and not saved: still on the page, with a «Speichern» of their own, not saving themselves. */
	function pending() {
		return Array.from( unsaved ).filter( function ( form ) {
			return form.isConnected && changed.has( form ) && saveButtonOf( form ) !== null && ! form.closest( '[data-taxmod-autosave]' ) && edited( form );
		} );
	}

	function save( form ) {
		var button = saveButtonOf( form );

		if ( typeof form.requestSubmit === 'function' ) {
			form.requestSubmit( button && button.type === 'submit' ? button : undefined );
		} else {
			form.submit();
		}
	}

	// A script's form.submit() fires no «submit» event, but leaves on purpose all the same (confirm-dialog.js, admin.js).
	var nativeSubmit = HTMLFormElement.prototype.submit;
	HTMLFormElement.prototype.submit = function () {
		leaving = true;
		return nativeSubmit.call( this );
	};

	document.addEventListener( 'input', touched, true );
	document.addEventListener( 'change', touched, true );
	// F25 (Stefan 17.12.2026 22:22): a hit taken from a chooser's quick search (e.g. «Neues Material in «Gruppe»» in the goods in)
	// sends no «change», only this event — the choice was made, so «Speichern» wakes up.
	document.addEventListener( 'taxmod-record-picked', touched, true );

	// An idle button does nothing; it stays reachable by keyboard and keeps its tooltip.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target instanceof Element ? event.target.closest( '.taxmod-save.taxmod-save-idle' ) : null;

		if ( button ) {
			event.preventDefault();
			event.stopImmediatePropagation();
		}
	}, true );

	document.addEventListener( 'taxmod:saved', function ( event ) {
		var form = event.detail && event.detail.form ? event.detail.form : ( event.target instanceof HTMLFormElement ? event.target : null );

		// F61: a save in place (live.js) left nothing — the page stays and asks again for what is typed next.
		if ( event.detail && event.detail.live ) {
			leaving = false;

			// Words typed while it was on its way stayed in their field (morph keeps the focused one) and were not sent.
			if ( form && typedWhileSaving.has( form ) ) {
				typedWhileSaving.delete( form );
				showForm( form );

				return;
			}
		}

		if ( form ) {
			changed.delete( form );
			picked.delete( form );
			unsaved.delete( form );
			remember( form );
			showForm( form );
		}
	} );

	// A link in the same tab asks; it runs after the page's own click handlers, so a link they took (a dialog opener) is left alone.
	document.addEventListener( 'click', function ( event ) {
		var link = event.target instanceof Element ? event.target.closest( 'a[href]' ) : null;

		if ( ! link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
			|| ( link.target && link.target !== '_self' ) || link.hasAttribute( 'download' ) ) {
			return;
		}

		var to = new URL( link.href, window.location.href );

		if ( to.protocol === 'javascript:' || ( to.href.split( '#' )[ 0 ] === window.location.href.split( '#' )[ 0 ] && to.hash !== '' ) ) {
			return;
		}

		var forms = pending();

		if ( forms.length === 0 || typeof window.taxmodChoose !== 'function' ) {
			return;
		}

		var discard = { label: words.discard, run: function () {
			leaving = true;
			window.location.href = to.href;
		} };

		event.preventDefault();
		// One page load saves one form: with several unsaved, «Speichern» would keep the others' words only by chance.
		window.taxmodChoose( words.title, forms.length > 1 ? words.several : words.text, forms.length > 1 ? [ discard ] : [
			{ label: words.save, primary: true, run: function () {
				save( forms[ 0 ] );
			} },
			discard,
		] );
	} );

	// A submit leaves on purpose — unless a script took it (live.js saves in place), which the window hears as prevented.
	window.addEventListener( 'submit', function ( event ) {
		if ( event.target instanceof HTMLFormElement ) {
			typedWhileSaving.delete( event.target );
		}

		if ( ! event.defaultPrevented ) {
			leaving = true;
		}
	} );

	// F62: a status step (`data-taxmod-leaves`) asks before another form's unsaved words are lost. On the window and in the
	// capture phase, so it is heard before the live acts (live.js) and the confirm dialog take the submit.
	var stepping = new WeakSet();

	function leavesWith( form, submitter ) {
		return form.hasAttribute( 'data-taxmod-leaves' ) || !! ( submitter && submitter.hasAttribute && submitter.hasAttribute( 'data-taxmod-leaves' ) );
	}

	/** The step as it was asked, kept apart from the page: a save in place may redraw the form and its dialog. */
	function stepCopy( form, submitter ) {
		var copy = document.createElement( 'form' );
		var data = new FormData( form );

		if ( submitter && submitter.name ) {
			data.append( submitter.name, submitter.value );
		}

		copy.method = form.getAttribute( 'method' ) || 'post';
		copy.action = ( submitter && submitter.getAttribute( 'formaction' ) ) || form.getAttribute( 'action' ) || window.location.href;
		copy.hidden = true;
		data.forEach( function ( value, name ) {
			// A one-time mark of the step not sent is left behind; live.js gives the copy a fresh one (D-1434).
			if ( name === '_taxmod_once' || typeof value !== 'string' ) {
				return;
			}

			var field   = document.createElement( 'input' );
			field.type  = 'hidden';
			field.name  = name;
			field.value = value;
			copy.appendChild( field );
		} );

		return copy;
	}

	function go( copy ) {
		stepping.add( copy );
		( document.querySelector( '.wrap' ) || document.body ).appendChild( copy );
		// The shared way of sending (requestSubmit, else the patched submit), as «Speichern» does.
		save( copy );
	}

	/*
	 * Prüftor Fertigung 28.12.2026 (FA 68494): a save that asks itself (reservations held in planning) or loads its page leaves
	 * the page — the step waits in this tab's storage and follows on the page the save came back to, once, if that page shows no
	 * error and is the same view. A save that failed, a step older than a minute or another view drop it.
	 */
	var LATER   = 'taxmod.stepAfterSave';
	var waiting = null;

	// The save's own question answered «Abbrechen» (or ✕): nothing left, so no step follows later either.
	document.addEventListener( 'click', function ( event ) {
		if ( waiting && event.target instanceof Element && event.target.closest( '.taxmod-confirm .taxmod-dialog-cancel' ) ) {
			waiting = null;
		}
	}, true );

	// Only a page that really goes keeps the step for the next one.
	window.addEventListener( 'pagehide', function () {
		if ( waiting ) {
			keep( waiting );
		}
	} );

	function keep( copy ) {
		try {
			window.sessionStorage.setItem( LATER, JSON.stringify( {
				at: Date.now(),
				view: window.location.search,
				action: copy.action,
				fields: Array.prototype.map.call( copy.elements, function ( field ) {
					return [ field.name, field.value ];
				} ),
			} ) );
		} catch ( e ) {
			// No storage: the step is pressed again by hand, as before.
		}
	}

	function forget() {
		try {
			window.sessionStorage.removeItem( LATER );
		} catch ( e ) {
			// Nothing kept.
		}
	}

	function sameView( was ) {
		var now = new URLSearchParams( window.location.search );
		var ok  = true;

		new URLSearchParams( was ).forEach( function ( value, name ) {
			ok = ok && now.get( name ) === value;
		} );

		return ok;
	}

	function resume() {
		var later = null;

		try {
			later = JSON.parse( window.sessionStorage.getItem( LATER ) || 'null' );
		} catch ( e ) {
			later = null;
		}

		forget();

		if ( ! later || Date.now() - later.at > 60000 || ! sameView( later.view ) || document.querySelector( '.notice-error, .taxmod-toast-bad, .taxmod-conflict' ) ) {
			return;
		}

		var copy    = document.createElement( 'form' );
		copy.method = 'post';
		copy.action = later.action;
		copy.hidden = true;
		later.fields.forEach( function ( pair ) {
			var field   = document.createElement( 'input' );
			field.type  = 'hidden';
			field.name  = pair[ 0 ];
			field.value = pair[ 1 ];
			copy.appendChild( field );
		} );
		go( copy );
	}

	window.addEventListener( 'submit', function ( event ) {
		var form      = event.target;
		var submitter = event.submitter || null;

		if ( ! ( form instanceof HTMLFormElement ) || stepping.has( form ) || ! leavesWith( form, submitter ) || typeof window.taxmodChoose !== 'function' ) {
			return;
		}

		var forms = pending().filter( function ( other ) {
			return other !== form;
		} );

		if ( forms.length === 0 ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		var copy    = stepCopy( form, submitter );

		// Never a dialog in a dialog (D-1747): the step's own dialog (reason, confirmation) closes, what it holds is in the copy.
		Array.prototype.forEach.call( form.querySelectorAll( '.taxmod-dialog-switch' ), function ( open ) {
			open.checked = false;
		} );
		var goOn    = { label: words.goOn || words.discard, run: function () {
			forms.forEach( function ( other ) {
				unsaved.delete( other );
			} );
			go( copy );
		} };
		var saveGo  = { label: words.saveGo || words.save, primary: true, run: function () {
			var target = forms[ 0 ];

			function saved( done ) {
				var form = done.detail && done.detail.form ? done.detail.form : done.target;

				if ( form !== target && ! ( target.id && form && form.id === target.id ) ) {
					return;
				}

				document.removeEventListener( 'taxmod:saved', saved );
				document.removeEventListener( 'taxmod:replaced', failed );
				waiting = null;

				// Saved in place: the step follows. A save that loads the page leaves it — the kept step follows there (resume).
				if ( done.detail && done.detail.live && ! typedWhileSaving.has( target ) ) {
					go( copy );
				}
			}

			// live.js says `taxmod:replaced` after a save it put in place; without `taxmod:saved` first the server refused it.
			function failed() {
				waiting = null;
				setTimeout( function () {
					document.removeEventListener( 'taxmod:saved', saved );
					document.removeEventListener( 'taxmod:replaced', failed );
				}, 0 );
			}

			document.addEventListener( 'taxmod:saved', saved );
			document.addEventListener( 'taxmod:replaced', failed );
			waiting = copy;
			save( target );
		} };

		// One page load saves one form: with several unsaved only «Ohne Speichern weiter» goes on.
		window.taxmodChoose( words.title, forms.length > 1 ? words.several : ( words.stepText || words.text ), forms.length > 1 ? [ goOn ] : [ saveGo, goOn ] );
	}, true );

	// The browser's arrows, reload, closing: only the browser itself may ask.
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! leaving && pending().length > 0 ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	document.addEventListener( 'taxmod:replaced', function () {
		// A submit taken by live.js was answered in place: the page stayed, so it asks again — also after a save that failed (F61).
		leaving = false;
		rememberAll();
		showAll( document );
	} );

	// A form drawn later than the page is remembered before its first input (focus comes first).
	document.addEventListener( 'focusin', function ( event ) {
		var form = event.target && event.target.form;

		if ( form && ! drawn.has( form ) && ! changed.has( form ) ) {
			remember( form );
		}
	}, true );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			rememberAll();
			showAll( document );
			resume();
		} );
	} else {
		rememberAll();
		showAll( document );
		resume();
	}
}() );
