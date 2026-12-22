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
 */
( function () {
	'use strict';

	var changed = new WeakSet();
	// The same forms, to be gone through when the page is left; a WeakSet cannot be.
	var unsaved = new Set();
	var leaving = false;
	var words = window.taxmodLeaveWords || { title: 'Unsaved changes', text: 'This page has changes that are not saved yet.', save: 'Save', discard: 'Discard', several: 'Several forms on this page have changes that are not saved yet. Save each with its own «Save», or discard them.' };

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

	function touched( event ) {
		var field = event.target;

		// A search or a filter asks, it changes nothing that could be saved.
		if ( ! field || ! field.form || field.type === 'search' || ( field.classList && field.classList.contains( 'taxmod-tree-filter' ) ) ) {
			return;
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
			return form.isConnected && changed.has( form ) && saveButtonOf( form ) !== null && ! form.closest( '[data-taxmod-autosave]' );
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

		if ( form ) {
			changed.delete( form );
			unsaved.delete( form );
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
		if ( ! event.defaultPrevented ) {
			leaving = true;
		}
	} );

	// The browser's arrows, reload, closing: only the browser itself may ask.
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! leaving && pending().length > 0 ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	document.addEventListener( 'taxmod:replaced', function () {
		showAll( document );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			showAll( document );
		} );
	} else {
		showAll( document );
	}
}() );
