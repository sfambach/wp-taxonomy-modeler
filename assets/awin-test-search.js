/**
 * The test search of a shop's Awin feed tab (D-1661): the shared button announces `taxmod:action` with
 * `taxmod-awin-test:<field>`; the page is opened again with the typed part number in that field's parameter, so nothing
 * of the settings form around it is sent.
 */
(function () {
	'use strict';

	document.addEventListener('taxmod:action', function (event) {
		var action = String(event.detail.action || '');

		if (action.indexOf('taxmod-awin-test:') !== 0) {
			return;
		}

		var name = action.slice('taxmod-awin-test:'.length);
		var field = document.getElementById(name);
		var url = new URL(window.location.href);

		url.searchParams.set(name, field ? field.value : '');
		window.location.href = url.toString();
	});
}());
