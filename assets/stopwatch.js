/* D-1612: a duration field with its stopwatch. ▶/⏸ are an event to the server (Stefan 2026-12-01 «sollte das nicht einfach ein
   Event sein, das geschickt wird») — it saves a typed time, takes the moment and answers the new state; the page shows it without
   loading again. The running time ticks here as a clock «1:30:05»; only the server counts. */
(function () {
    var started = {};

    function two(number) {
        return String(number).padStart(2, '0');
    }

    function clock(seconds) {
        seconds = Math.max(0, Math.floor(seconds));

        return Math.floor(seconds / 3600) + ':' + two(Math.floor(seconds % 3600 / 60)) + ':' + two(seconds % 60);
    }

    function tick() {
        document.querySelectorAll('[data-taxmod-stopwatch]').forEach(function (shown) {
            var key = shown.getAttribute('data-taxmod-stopwatch-key') || '';

            if (!started[key]) {
                key = String(Math.random());
                shown.setAttribute('data-taxmod-stopwatch-key', key);
                started[key] = Date.now();
            }

            shown.textContent = clock(Number(shown.getAttribute('data-taxmod-stopwatch')) + (Date.now() - started[key]) / 1000);
        });
    }

    function show(field, answer) {
        var words = JSON.parse(field.getAttribute('data-taxmod-stopwatch-words') || '{}');
        var box = field.querySelector('input');
        var button = field.querySelector('button');
        var icon = button.querySelector('.dashicons');
        var running = field.querySelector('.taxmod-stopwatch-running');

        box.value = answer.shown;
        field.setAttribute('data-taxmod-stopwatch-runs', answer.running ? '1' : '0');
        button.value = answer.running ? words.stopValue : words.startValue;
        button.title = answer.running ? words.stop : words.start;
        button.setAttribute('aria-label', button.title);
        icon.classList.toggle('dashicons-controls-play', !answer.running);
        icon.classList.toggle('dashicons-controls-pause', answer.running);
        running.hidden = !answer.running;
        running.removeAttribute('data-taxmod-stopwatch-key');

        if (answer.running) {
            running.setAttribute('data-taxmod-stopwatch', String(answer.total));
        } else {
            running.removeAttribute('data-taxmod-stopwatch');
        }

        running.textContent = clock(answer.total);
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.taxmod-duration[data-taxmod-stopwatch-url] button');

        if (!button) {
            return;
        }

        var field = button.closest('.taxmod-duration');
        var error = field.querySelector('.taxmod-duration-error');

        event.preventDefault();
        button.disabled = true;
        error.textContent = '';

        fetch(field.getAttribute('data-taxmod-stopwatch-url'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-WP-Nonce': field.getAttribute('data-taxmod-stopwatch-nonce')},
            body: JSON.stringify({
                record: Number(field.getAttribute('data-taxmod-stopwatch-record')),
                field: Number(field.getAttribute('data-taxmod-stopwatch-field')),
                start: field.getAttribute('data-taxmod-stopwatch-runs') !== '1',
                typed: field.querySelector('input').value
            })
        }).then(function (response) {
            return response.json().then(function (answer) {
                if (!response.ok) {
                    throw new Error(answer.message || response.statusText);
                }

                show(field, answer);
            });
        }).catch(function (failure) {
            error.textContent = ' ' + failure.message;
        }).then(function () {
            button.disabled = false;
        });
    });

    /* D-1629: the block «Zeiten» — ▶, ⏸, «add» and 🗑 are events too; the answer is the block drawn again, so there is one drawing.
       Stefan 2026-12-18: the info of the current step goes with each of them; the steps a person opened stay open after the answer. */
    var opened = {};

    function reopen(block) {
        var record = block.getAttribute('data-taxmod-timelog-record');

        Object.keys(opened[record] || {}).forEach(function (kind) {
            fold(block, kind, true);
        });
    }

    function fold(block, kind, show) {
        var toggle = block.querySelector('.taxmod-timelog-toggle[data-taxmod-timelog-kind="' + CSS.escape(kind) + '"]');

        if (!toggle) {
            return;
        }

        toggle.setAttribute('aria-expanded', String(show));
        block.querySelectorAll('tr[data-taxmod-timelog-of="' + CSS.escape(kind) + '"]').forEach(function (row) {
            row.hidden = !show;
        });
    }

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('.taxmod-timelog .taxmod-timelog-toggle');

        if (!toggle) {
            return;
        }

        var block = toggle.closest('.taxmod-timelog');
        var record = block.getAttribute('data-taxmod-timelog-record');
        var kind = toggle.getAttribute('data-taxmod-timelog-kind');
        var show = toggle.getAttribute('aria-expanded') !== 'true';

        event.preventDefault();
        opened[record] = opened[record] || {};

        if (show) {
            opened[record][kind] = true;
        } else {
            delete opened[record][kind];
        }

        fold(block, kind, show);
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.taxmod-timelog[data-taxmod-timelog-url] button[name="timelog"]');

        if (!button) {
            return;
        }

        var block = button.closest('.taxmod-timelog');
        var error = block.querySelector('.taxmod-duration-error');
        // Stefan 2026-12-30: ✓ at an entry sends the duration of its own line.
        var typed = button.value === 'change' ? button.closest('tr').querySelector('input.taxmod-timelog-change') : block.querySelector('input.taxmod-timelog-typed');
        var info = block.querySelector('input.taxmod-timelog-info');

        event.preventDefault();
        button.disabled = true;
        error.textContent = '';

        fetch(block.getAttribute('data-taxmod-timelog-url'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-WP-Nonce': block.getAttribute('data-taxmod-timelog-nonce')},
            body: JSON.stringify({
                record: Number(block.getAttribute('data-taxmod-timelog-record')),
                action: button.value,
                typed: typed ? typed.value : '',
                info: info ? info.value : '',
                entry: Number(button.getAttribute('data-taxmod-timelog-entry') || 0)
            })
        }).then(function (response) {
            return response.json().then(function (answer) {
                if (!response.ok) {
                    throw new Error(answer.message || response.statusText);
                }

                var holder = document.createElement('div');
                holder.innerHTML = answer.html;
                var fresh = holder.firstElementChild;
                block.replaceWith(fresh);
                reopen(fresh);
            });
        }).catch(function (failure) {
            error.textContent = ' ' + failure.message;
            button.disabled = false;
        });
    });

    // Stefan 01.12. 17:45: Enter in «Add time» adds the time — it must not send the form the block stands in (the record's head).
    document.addEventListener('keydown', function (event) {
        // Enter in the info only keeps the form where it is; the info goes with the next ▶, ⏸ or «add».
        if (event.key === 'Enter' && event.target.closest('.taxmod-timelog input.taxmod-timelog-info')) {
            event.preventDefault();

            return;
        }

        if (event.key === 'Enter' && event.target.closest('.taxmod-timelog input.taxmod-timelog-change')) {
            event.preventDefault();
            event.target.closest('tr').querySelector('button[name="timelog"][value="change"]').click();

            return;
        }

        if (event.key !== 'Enter' || !event.target.closest('.taxmod-timelog[data-taxmod-timelog-url] input.taxmod-timelog-typed')) {
            return;
        }

        event.preventDefault();
        var add = event.target.closest('.taxmod-timelog').querySelector('button[name="timelog"][value="add"]');

        if (add && !add.disabled) {
            add.click();
        }
    });

    /* Stefan 2026-12-23: «020000» was read as 20000 minutes. The box shows what it reads before anything is saved — the rules of
       Taxmod\Core\Service\Duration::parse() (ISO 8601 basic hhmmss / 0hmm, the clock, a bare number = minutes, h/min/s). */
    var factors = {s: 1, min: 60, h: 3600};

    function read(typed) {
        var text = typed.trim();
        var part = text.match(/^(\d{1,3})\s*[.,\s]\s*(\d{2})\s*[.,\s]\s*(\d{2})(?:\s*h)?$/)
            || text.match(/^(\d{2})(\d{2})(\d{2})$/)
            || text.match(/^(\d{1,3})\s+(\d{2})()$/)
            || text.match(/^(0\d)(\d{2})()$/)
            || text.match(/^(\d+):([0-5]?\d)(?::([0-5]?\d))?(?:\s*h)?$/);

        if (part) {
            return Number(part[2]) > 59 || Number(part[3] || 0) > 59 ? null : part[1] * 3600 + part[2] * 60 + Number(part[3] || 0);
        }

        text = text.replace(/,/g, '.');

        if (/^\d+(?:\.\d+)?$/.test(text)) {
            return Number(text) * 60;
        }

        var total = 0;
        var rest = text.replace(/(\d+(?:\.\d+)?)\s*([^\d\s.]+)/g, function (all, number, symbol) {
            total = factors[symbol] === undefined ? NaN : total + number * factors[symbol];

            return '';
        });

        return rest.trim() === '' && text !== '' && !isNaN(total) ? total : null;
    }

    document.addEventListener('input', function (event) {
        var box = event.target.closest('.taxmod-duration input[type="text"], input.taxmod-timelog-typed');

        if (!box) {
            return;
        }

        var shown = box.parentNode.querySelector('.taxmod-duration-read');

        if (!shown) {
            shown = document.createElement('span');
            shown.className = 'taxmod-duration-read description';
            shown.setAttribute('aria-live', 'polite');
            box.insertAdjacentElement('afterend', shown);
        }

        var seconds = read(box.value);
        shown.textContent = seconds === null || clock(seconds) === box.value.trim() ? '' : ' = ' + clock(seconds);
    });

    setInterval(tick, 1000);
    tick();
})();
