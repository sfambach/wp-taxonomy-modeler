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

    /* D-1629: the block «Zeiten» — ▶, ⏸ and «add» are events too; the answer is the block drawn again, so there is one drawing. */
    document.addEventListener('click', function (event) {
        var button = event.target.closest('.taxmod-timelog[data-taxmod-timelog-url] button[name="timelog"]');

        if (!button) {
            return;
        }

        var block = button.closest('.taxmod-timelog');
        var error = block.querySelector('.taxmod-duration-error');
        var typed = block.querySelector('input[type="text"]');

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
                typed: typed ? typed.value : ''
            })
        }).then(function (response) {
            return response.json().then(function (answer) {
                if (!response.ok) {
                    throw new Error(answer.message || response.statusText);
                }

                block.outerHTML = answer.html;
            });
        }).catch(function (failure) {
            error.textContent = ' ' + failure.message;
            button.disabled = false;
        });
    });

    // Stefan 01.12. 17:45: Enter in «Add time» adds the time — it must not send the form the block stands in (the record's head).
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || !event.target.closest('.taxmod-timelog[data-taxmod-timelog-url] input[type="text"]')) {
            return;
        }

        event.preventDefault();
        var add = event.target.closest('.taxmod-timelog').querySelector('button[name="timelog"][value="add"]');

        if (add && !add.disabled) {
            add.click();
        }
    });

    setInterval(tick, 1000);
    tick();
})();
