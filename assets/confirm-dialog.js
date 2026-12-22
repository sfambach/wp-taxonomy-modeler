/**
 * The shared confirm dialog (D-804, D-1063, D-1186): a form or button that asks before it acts carries
 * `data-taxmod-confirm="…"` (`ListPage::confirm()`), and this script asks in the same dialog every Taxmod list
 * draws — «Bestätigen» and «Abbrechen» below, ✕ above, a click beside it does not close it. No `window.confirm`.
 *
 * Small on purpose and loaded with the stylesheet on every Taxmod page, so a module page needs nothing else (D-1187).
 */
( function () {
	'use strict';

	var words = window.taxmodConfirmWords || { title: 'Please confirm', ok: 'Confirm', cancel: 'Cancel' };
	var passed = new WeakSet();

	function element( tag, className, text ) {
		var node = document.createElement( tag );
		node.className = className;

		if ( text !== undefined ) {
			node.textContent = text;
		}

		return node;
	}

	/**
	 * Opens the dialog with `message`; `onOk` runs after «Bestätigen», nothing after «Abbrechen» or ✕. `preview`, given by
	 * the bulk bar (D-1693 (3)), adds what happens and the rows reached: { what: text, rows: [text], more: text }.
	 */
	function ask( message, onOk, preview ) {
		return open( words.title, message, [ { label: words.ok, primary: true, run: onOk } ], preview );
	}

	/**
	 * F36 (D-1680 L8): the same dialog with its own title and buttons, «Abbrechen» always last; each button
	 * { label, primary, run } closes the dialog, then runs.
	 */
	function open( titleText, message, choices, preview ) {
		var shell  = element( 'span', 'taxmod-chooser taxmod-confirm' );
		var toggle = document.createElement( 'input' );
		toggle.type = 'checkbox';
		toggle.className = 'taxmod-dialog-switch';
		toggle.checked = true;

		var dialog = element( 'span', 'taxmod-dialog' );
		var panel  = element( 'span', 'taxmod-dialog-panel' );
		var head   = element( 'span', 'taxmod-dialog-head' );
		var close  = element( 'button', 'taxmod-dialog-close taxmod-dialog-cancel', '×' );
		var body   = element( 'span', 'taxmod-dialog-body', message );

		if ( preview ) {
			body.className += ' taxmod-dialog-preview';

			if ( preview.what ) {
				body.appendChild( element( 'span', 'taxmod-dialog-what', preview.what ) );
			}

			var list = element( 'ul', 'taxmod-dialog-rows' );
			( preview.rows || [] ).forEach( function ( row ) {
				list.appendChild( element( 'li', '', row ) );
			} );

			if ( preview.more ) {
				list.appendChild( element( 'li', 'taxmod-dialog-more', preview.more ) );
			}

			body.appendChild( list );
		}
		var foot   = element( 'span', 'taxmod-dialog-foot' );
		var made   = choices.map( function ( choice ) {
			return element( 'button', 'button' + ( choice.primary ? ' button-primary taxmod-dialog-ok' : '' ), choice.label );
		} );
		var cancel = element( 'button', 'button taxmod-dialog-cancel', words.cancel );

		[ close, cancel ].concat( made ).forEach( function ( button ) {
			button.type = 'button';
		} );
		close.title = words.cancel;
		var title = element( 'span', 'taxmod-dialog-title', titleText );
		title.setAttribute( 'role', 'heading' );
		title.setAttribute( 'aria-level', '2' );
		head.appendChild( title );
		head.appendChild( close );
		made.forEach( function ( button ) {
			foot.appendChild( button );
		} );
		foot.appendChild( cancel );
		panel.appendChild( head );
		panel.appendChild( body );
		panel.appendChild( foot );
		dialog.appendChild( element( 'span', 'taxmod-dialog-shade' ) );
		dialog.appendChild( panel );
		shell.appendChild( toggle );
		shell.appendChild( dialog );
		document.body.appendChild( shell );

		function end() {
			shell.remove();
		}

		close.addEventListener( 'click', end );
		cancel.addEventListener( 'click', end );
		made.forEach( function ( button, at ) {
			button.addEventListener( 'click', function () {
				end();
				choices[ at ].run();
			} );
		} );
		( made[ 0 ] || cancel ).focus();
	}

	window.taxmodConfirm = ask;
	window.taxmodChoose = open;

	/**
	 * D-1693 (3): the rows a bulk action reaches, read from the ticked boxes joining `formId` — the box's own
	 * `data-taxmod-label`, else the first cell of its row that holds text. At most `limit`; the rest only counted.
	 */
	window.taxmodBulkRows = function ( formId, limit ) {
		var rows = [];
		var rest = 0;

		document.querySelectorAll( 'input[name="selected[]"][form="' + formId + '"]:checked' ).forEach( function ( box ) {
			if ( rows.length >= limit ) {
				rest++;
				return;
			}

			var text = box.getAttribute( 'data-taxmod-label' ) || '';
			var row = box.closest( 'tr' );

			if ( text === '' && row ) {
				Array.prototype.some.call( row.cells, function ( cell ) {
					if ( cell.querySelector( 'input[type="checkbox"]' ) ) {
						return false;
					}

					text = cell.textContent.replace( /\s+/g, ' ' ).trim();
					return text !== '';
				} );
			}

			rows.push( text === '' ? box.value : text.slice( 0, 80 ) );
		} );

		return { rows: rows, rest: rest };
	};

	// A button or link that asks: the click waits for the dialog, then goes on as clicked.
	document.addEventListener( 'click', function ( event ) {
		var trigger = event.target instanceof Element ? event.target.closest( 'button[data-taxmod-confirm], input[type="submit"][data-taxmod-confirm], a[data-taxmod-confirm]' ) : null;

		if ( ! trigger || passed.has( trigger ) ) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();
		ask( trigger.getAttribute( 'data-taxmod-confirm' ), function () {
			passed.add( trigger );
			trigger.click();
			passed.delete( trigger );
		} );
	}, true );

	// A form that asks: its submit waits for the dialog, then submits with the same button.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( ! ( form instanceof HTMLFormElement ) || ! form.hasAttribute( 'data-taxmod-confirm' ) || passed.has( form ) ) {
			return;
		}

		var submitter = event.submitter || null;
		event.preventDefault();
		event.stopPropagation();
		ask( form.getAttribute( 'data-taxmod-confirm' ), function () {
			passed.add( form );

			if ( typeof form.requestSubmit === 'function' ) {
				form.requestSubmit( submitter && submitter.form === form ? submitter : undefined );
			} else {
				form.submit();
			}

			passed.delete( form );
		} );
	}, true );
}() );
