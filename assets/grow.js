/**
 * A long text field grows with its words (Stefan 28.12.2026, offer 147582: «das Beschreibungsfeld auch noch höher machen, sodass
 * der ganze Text … reinpasst»). The renderer marks it `data-taxmod-grow` (EdgeDrawer, InputKind::LongText); its `rows` stay the
 * least height, and it never grows past the window (screen.css), where it rolls inside itself. A browser that sizes a field by its
 * content itself (`field-sizing: content`) needs no script.
 */
(function () {
	'use strict';

	if (window.CSS && CSS.supports && CSS.supports('field-sizing', 'content')) {
		return;
	}

	function grow(field) {
		field.style.height = 'auto';
		field.style.height = (field.scrollHeight + field.offsetHeight - field.clientHeight) + 'px';
	}

	function all(root) {
		(root || document).querySelectorAll('textarea[data-taxmod-grow]').forEach(grow);
	}

	document.addEventListener('input', function (event) {
		if (event.target instanceof HTMLTextAreaElement && event.target.hasAttribute('data-taxmod-grow')) {
			grow(event.target);
		}
	});
	// A page brought up to date in place (assets/live.js), a dialog or a tab opened: their fields were drawn while hidden.
	document.addEventListener('taxmod:replaced', function (event) {
		all(event.target instanceof Element ? event.target : document);
	});
	document.addEventListener('toggle', function (event) {
		all(event.target instanceof Element ? event.target : document);
	}, true);
	window.addEventListener('resize', function () {
		all(document);
	});

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () { all(document); });
	} else {
		all(document);
	}
}());
