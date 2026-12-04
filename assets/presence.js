/* A22, D-089: the courtesy warning «also editing» over a record's form. The heartbeat names the records this page has open; the
   server renews the lease and answers the notice text, which is shown or hidden here. Advisory only — nothing is blocked. */
(function ($) {
	if (!$) {
		return;
	}

	function shown() {
		return Array.prototype.map.call(document.querySelectorAll('[data-taxmod-presence]'), function (notice) {
			return notice.getAttribute('data-taxmod-presence');
		});
	}

	$(document).on('heartbeat-send.taxmodPresence', function (event, data) {
		var records = shown();

		if (records.length > 0) {
			data.taxmod_editing = records;
		}
	});

	$(document).on('heartbeat-tick.taxmodPresence', function (event, data) {
		var answer = data && data.taxmod_editing;

		if (!answer) {
			return;
		}

		document.querySelectorAll('[data-taxmod-presence]').forEach(function (notice) {
			var text = answer[notice.getAttribute('data-taxmod-presence')] || '';
			var line = notice.querySelector('p');

			if (line) {
				line.textContent = text;
			}

			notice.hidden = text === '';
		});
	});
}(window.jQuery));
