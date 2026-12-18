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
 */
( function () {
	'use strict';

	var changed = new WeakSet();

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
			showForm( field.form );
		}
	}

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
			showForm( form );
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
