/* D-1612: the shown time of a running stopwatch runs on while the page is open. Only shown — the server counts at «Stop». */
(function () {
    var loaded = Date.now();

    function tick() {
        document.querySelectorAll('[data-taxmod-stopwatch]').forEach(function (shown) {
            var perMinute = Number(shown.getAttribute('data-taxmod-stopwatch-minute')) || 60;
            var minutes = Math.floor((Number(shown.getAttribute('data-taxmod-stopwatch')) + (Date.now() - loaded) / 1000) / perMinute);

            shown.textContent = Math.floor(minutes / 60) + ':' + String(minutes % 60).padStart(2, '0') + ' h';
        });
    }

    setInterval(tick, 15000);
    document.addEventListener('taxmod:replaced', function () {
        loaded = Date.now();
    });
})();
