<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

/**
 * Eine Lesung, die scheitert, wenn sie scheitert — statt leer zu antworten.
 *
 * ⚠️ **Der Grund ist gemessen und hat Geld gekostet.** *Beim Umbau auf `sort_order` (TASK-012)
 * blieben zwei `ORDER BY r.position` stehen. Die Kinderabfrage antwortete daraufhin **leer statt
 * zu scheitern**; jedes Gerüst prüft seine eigene Arbeit, indem es die vorhandenen Kinder nach
 * Namen durchsieht, fand keine — und legte alles ein zweites Mal an: **38 Knoten und 54 Kanten
 * Rückstand in einem einzigen Durchlauf.** Kein Wächter hat es gefunden.*
 *
 * ```mermaid
 * flowchart LR
 *   A["kaputte Abfrage"] --> B["$wpdb liefert null"]
 *   B --> C["?: [] — leere Liste"]
 *   C --> D["Aufrufer: «gibt es noch nicht»"]
 *   D --> E["legt es ein zweites Mal an"]
 * ```
 *
 * **Die Klasse von Fehlern ist nicht dieser eine Tippfehler: eine leere Antwort und eine kaputte
 * Abfrage sehen gleich aus.** `$wpdb` meldet einen Fehler nicht von selbst — `get_results()` gibt
 * für beides `null`, und `?: []` macht daraus dieselbe leere Liste. Wer lesend etwas *sucht*, muss
 * darum nach jeder Anweisung `last_error` mitlesen. Das tut diese Klasse an einer Stelle, damit es
 * nicht dreissigmal einzeln richtig gemacht werden muss (`CD-7`s Geist: einmal gelöst, alle nutzen es).
 *
 * ⚠️ **Und die zweite stille Tür ist `prepare()` selbst**: bei falscher Zahl von Platzhaltern gibt
 * es `null` oder `''` zurück, ohne zu werfen — `get_results(null)` ist wieder die leere Liste.
 * Deshalb wird auch die Anweisung geprüft, bevor sie überhaupt läuft.
 *
 * @see docs/NewConcept/50-wordpress-persistence.md
 */
final class Query
{
    /**
     * Was in diesem Seitenaufruf schon gelesen wurde — Art und Anweisung ⇒ Antwort ([D-814](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Gemessen am 2026-09-15: auf der schwersten Knotenseite waren **367 von 550** Abfragen wörtlich dieselbe Anweisung ein
     * zweites Mal. **Jede schreibende Anweisung leert das Gedächtnis** ({@see self::watchWrites()}), also liest niemand nach einem
     * Schreiben einen alten Stand; es lebt nur bis zum Ende des Aufrufs und ist kein zweiter Ort für eine Tatsache.*
     *
     * @var array<string, mixed>
     */
    private static array $read = [];

    private static bool $watching = false;

    /** Wie tief gerade in {@see self::remembering()} gearbeitet wird — ausserhalb wird nichts behalten. */
    private static int $depth = 0;

    /** Wie viele schreibende Anweisungen dieser Aufruf seit dem ersten {@see self::writes()} gesehen hat. */
    private static int $written = 0;

    /** Wie viele davon in eine Tabelle des Modellers gingen — nur sie ändern, was eine Tür gelesen hat (D-1644, S1). */
    private static int $modelWritten = 0;

    /**
     * Ein Stand, der sich nur mit einer schreibenden Anweisung an eine Taxmod-Tabelle ändert. ⚠️ *Eine Verwaltungsseite schreibt
     * nebenbei Optionen, Transienten, Sitzungen; jede davon liesse die geteilte Tür alles neu lesen.*
     */
    public static function modelWrites(): int
    {
        self::watchWrites();

        return self::$modelWritten;
    }

    /**
     * Ein Stand, der sich mit jeder schreibenden Anweisung ändert — wer über mehrere Stücke einer Seite hinweg etwas Gelesenes
     * behält, vergleicht ihn und liest nach einem Schreiben neu.
     */
    public static function writes(): int
    {
        self::watchWrites();

        return self::$written;
    }

    /** Die Tabellen, die die Gestalt des Modells tragen — Knoten, Felder, Beschriftungen, Einstellungen —, ohne Präfix. */
    private const SHAPE_TABLES = ['nodes', 'relations', 'label_texts', 'labels', 'settings_value', 'settings_object'];

    /** Wie viele schreibende Anweisungen in eine davon gingen, oder in keine benannte Tabelle. */
    private static int $shapeWritten = 0;

    /** Die Tabellen der Sätze und ihre Chronik, ohne Präfix: was ein gewöhnlicher Akt schreibt ({@see ChronicleWindow}). */
    private const RECORD_TABLES = ['node_records', 'relation_records', 'node_records_history', 'relation_records_history', 'changelog'];

    /** Schreibende Anweisungen in die Tabellen der Sätze (ohne Chronik). */
    private static int $recordWritten = 0;

    /** Schreibende Anweisungen in eine andere Tabelle des Modells, oder in keine benannte. */
    private static int $besideRecordsWritten = 0;

    /** @return array{records: int, beside: int} what this request wrote: record tables, and anything else of the model */
    public static function recordWrites(): array
    {
        self::watchWrites();

        return ['records' => self::$recordWritten, 'beside' => self::$besideRecordsWritten];
    }

    /**
     * Ein Stand, der sich nur ändert, wenn die Gestalt des Modells geschrieben wird: Felder und Bäume, die eine Tür gelesen hat,
     * gelten bis dahin weiter, auch wenn Sätze geschrieben werden (D-1644, S1; CD-7).
     */
    public static function modelShapeWrites(): int
    {
        self::watchWrites();

        return self::$shapeWritten;
    }

    /** Wie tief gerade in {@see self::whileModelHolds()} gearbeitet wird. */
    private static int $modelHolds = 0;

    /**
     * Run `$work` while the model itself — nodes, fields, labels, settings — is known not to change: a write then forgets only what
     * was read from the table it writes, instead of everything.
     *
     * ⚠️ *D-1633 (for D-1627), measured 01.12. on 3 000 lots: recalculating a calculated field wrote one part per lot, and each write emptied the
     * memory, so the next write read its node and fields again — some 30 000 of 52 000 statements. Within this scope a write to the
     * records keeps what was read of the model. Outside it every write empties the memory as before ([D-814](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @template T
     * @param  \Closure(): T $work
     * @return T
     */
    public static function whileModelHolds(\Closure $work): mixed
    {
        self::$modelHolds++;

        try {
            // *Remembering, too: an act of the connector runs outside the screen's memory, and without it nothing is kept at all.*
            return self::remembering($work);
        } finally {
            self::$modelHolds--;

            // *D-1692: a write inside an act holds the model as well; the act's own memory must outlive it, so only the
            // outermost scope forgets.*
            if (self::$modelHolds === 0) {
                self::forget();
            }
        }
    }

    /** After a writing statement: everything, or — while the model holds — only what was read from the written table. */
    private static function forgetAfter(string $sql): void
    {
        $table = self::writtenTable($sql);

        if (self::$modelHolds === 0 || $table === null || self::isShape($table)) {
            self::forget();

            return;
        }

        foreach (array_keys(self::$read) as $key) {
            if (str_contains($key, $table)) {
                unset(self::$read[$key]);
            }
        }
    }

    /** Ob eine Tabelle die Gestalt des Modells trägt (ohne ihre Historie, die schreibt mit, ändert aber nichts Gelesenes). */
    private static function isShape(string $table): bool
    {
        $prefix = Schema::table('');

        return str_starts_with($table, $prefix) && in_array(substr($table, strlen($prefix)), self::SHAPE_TABLES, true);
    }

    /** Die Tabelle, in die eine Anweisung schreibt, oder null, wo sie keine benennt. */
    private static function writtenTable(string $sql): ?string
    {
        return preg_match('/^\s*(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+(?:\w+\s+)?FROM)\s+`?(\w+)`?/i', $sql, $m) === 1 ? $m[1] : null;
    }

    /** Das Gedächtnis leeren — jede schreibende Anweisung tut es von selbst. */
    public static function forget(): void
    {
        self::$read = [];
    }

    /** @var array{0: float, 1: float} seconds this request waited for its reads and writes, and for its streamed reads */
    private static array $waited = [0.0, 0.0];

    /**
     * Where the time of a page went, as far as this class saw it — for the page times (addendum to D-1482): the milliseconds
     * spent waiting for statements, and those spent in streamed reads ({@see self::each()}, the folding of each row included).
     * What WordPress itself asked is not in it.
     *
     * @return array{0: int, 1: int}
     */
    public static function waited(): array
    {
        return [(int) round(self::$waited[0] * 1000), (int) round(self::$waited[1] * 1000)];
    }

    /**
     * @template T
     * @param callable(): T $ask
     * @return T
     */
    private static function timed(int $which, callable $ask): mixed
    {
        $from = microtime(true);

        try {
            return $ask();
        } finally {
            self::$waited[$which] += microtime(true) - $from;
        }
    }

    /** How many statements this request has sent to the database so far — for the drawing times of the developer mode (Ladezeit S0). */
    public static function asked(): int
    {
        global $wpdb;

        return isset($wpdb->num_queries) ? (int) $wpdb->num_queries : 0;
    }

    /**
     * What one statement costs before it does anything: the middle of `$times` empty questions, in microseconds — for the page
     * times (D-1482). On a host whose database is another machine this is what every statement of a page pays.
     */
    public static function roundTripMicroseconds(int $times = 15): int
    {
        global $wpdb;

        $took = [];

        for ($i = 0; $i < max(1, $times); $i++) {
            $start = hrtime(true);
            $wpdb->query('SELECT 1');
            $took[] = (int) ((hrtime(true) - $start) / 1000);
        }

        sort($took);

        return $took[intdiv(count($took), 2)];
    }

    /** Wie viele Zeichenläufe ({@see self::remembering()}) dieser Prozess begonnen hat. */
    private static int $runs = 0;

    /**
     * Der laufende Zeichenlauf, oder `null` ausserhalb eines solchen — wer selbst etwas behält, behält es nur für diesen Lauf und
     * nie darüber hinaus (ein Wächter schreibt über einen zweiten Prozess, den der Filter nicht sieht).
     */
    public static function rememberingRun(): ?int
    {
        return self::$depth > 0 ? self::$runs : null;
    }

    /** Ob gerade behalten wird — dann lohnt es, eine Frage breiter zu stellen und die Antwort für die nächsten mitzunehmen. */
    public static function isRemembering(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Eine Arbeit, während der Gelesenes behalten wird — vorher und nachher ist das Gedächtnis leer.
     *
     * ⚠️ *Nur für die Dauer eines Zeichenlaufs und nicht für den ganzen Prozess: ein Wächter schreibt über einen **zweiten** Prozess und
     * liest danach im ersten — dessen Schreiben sieht der Filter hier nicht. Gemessen am 2026-09-15 an `labels-page-save`.*
     *
     * @template T
     * @param  callable(): T $work
     * @return T
     */
    public static function remembering(callable $work): mixed
    {
        if (self::$depth === 0) {
            self::forget();
            self::$runs++;
        }

        self::$depth++;

        try {
            return $work();
        } finally {
            self::$depth--;

            if (self::$depth === 0) {
                self::forget();
            }
        }
    }

    /**
     * Zeilen lesen. Wirft, wenn die Abfrage scheitert — nie eine leere Liste als Ersatz.
     *
     * @param string $doing Was gerade versucht wurde, für die Fehlermeldung.
     * @param string|null $sql Die fertige Anweisung, meist aus `$wpdb->prepare()`.
     * @return list<array<string, mixed>>
     */
    public static function rows(string $doing, ?string $sql): array
    {
        self::statementIsUsable($doing, $sql);

        /** @var list<array<string, mixed>> */
        return self::remembered('rows', (string) $sql, static function () use ($doing, $sql): array {
            global $wpdb;

            $wpdb->last_error = '';
            $rows             = $wpdb->get_results($sql, ARRAY_A);

            self::nothingWentWrong($doing);

            return $rows ?: [];
        });
    }

    /**
     * Zeilen lesen und jede sofort weiterreichen, ohne die Antwort zu halten ([D-1489](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Für die eine Lesung, deren Antwort Zehntausende Zeilen hat: als Liste gehalten kostete jede Wertzeile rund 1600 Byte
     * in der Spitze, und das Lesegedächtnis hielt die Liste ein zweites Mal. **Nicht behalten** — wer so liest, behält sein
     * gefaltetes Ergebnis selbst. **`$each` darf die Datenbank nicht fragen**: solange die Antwort strömt, ist die Verbindung
     * belegt. Ohne mysqli (SQLite in der Cloud) fällt der Weg auf {@see self::rows()} zurück.*
     *
     * @param callable(array<string, string|null>): void $each
     */
    public static function each(string $doing, ?string $sql, callable $each, string $what = ''): void
    {
        self::statementIsUsable($doing, $sql);

        $from  = microtime(true);
        $held  = memory_get_usage();
        $rows  = 0;
        $count = static function (array $row) use ($each, &$rows): void {
            $rows++;
            $each($row);
        };

        try {
            self::stream($doing, (string) $sql, $count);
        } finally {
            $key = trim($doing . ' ' . $what) . ' ← ' . self::askedBy();
            $was = self::$streamed[$key] ?? [0, 0, 0.0, 0];

            self::$streamed[$key] = [$was[0] + 1, $was[1] + $rows, $was[2] + microtime(true) - $from, $was[3] + max(0, memory_get_usage() - $held)];
        }
    }

    /**
     * What this request streamed (D-1644, S0): per reading, its subject and who asked for it — how often, rows, ms, KB still held
     * after it. Names of the program and node ids only, never a value.
     *
     * @return array<string, array{reads: int, rows: int, ms: int, kb: int}>
     */
    public static function streamed(): array
    {
        return array_map(static fn (array $s): array => ['reads' => $s[0], 'rows' => $s[1], 'ms' => (int) round($s[2] * 1000), 'kb' => intdiv($s[3], 1024)], self::$streamed);
    }

    /** @var array<string, array{0: int, 1: int, 2: float, 3: int}> reading ← asker → reads, rows, seconds, bytes */
    private static array $streamed = [];

    /**
     * The first caller outside the reading machinery — the door, the persistence layer, a module's gateway and its `table()` are
     * the way, not the reason. `Class::method`, the namespace left out.
     */
    private static function askedBy(): string
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 24);

        foreach ($frames as $frame) {
            $class = (string) ($frame['class'] ?? '');

            if ($class === '' || str_starts_with($class, __NAMESPACE__ . '\\') || preg_match('/(?:ModelDoor|ModelGateway)$/', $class) === 1
                || in_array($frame['function'], ['table', 'recordsOf', '{closure}'], true) || str_contains($frame['function'], '{closure')) {
                continue;
            }

            return substr((string) strrchr('\\' . $class, '\\'), 1) . '::' . $frame['function'];
        }

        // *No class asked — a script or a plain function did: its file names it.*
        $outermost = end($frames);

        return is_array($outermost) && isset($outermost['file']) ? basename((string) $outermost['file']) : '?';
    }

    /** @param callable(array<string, string|null>): void $each */
    private static function stream(string $doing, string $sql, callable $each): void
    {
        global $wpdb;

        $link = $wpdb->dbh ?? null;

        if (! $link instanceof \mysqli) {
            array_map($each, self::rows($doing, $sql));

            return;
        }

        $wpdb->flush();
        $wpdb->last_error = '';
        // Derselbe Filter, den `$wpdb` für jede Anweisung ruft: wer Anweisungen zählt oder mitliest, sieht auch diese.
        $sql = (string) apply_filters('query', (string) $sql);

        self::timed(1, static function () use ($link, $sql, $doing, $each, $wpdb): void {
            $result = mysqli_query($link, $sql, MYSQLI_USE_RESULT);
            $wpdb->num_queries++;

            if (! $result instanceof \mysqli_result) {
                $wpdb->last_error = mysqli_error($link);
                self::nothingWentWrong($doing);

                return;
            }

            try {
                while (($row = mysqli_fetch_assoc($result)) !== null && $row !== false) {
                    $each($row);
                }
            } finally {
                mysqli_free_result($result);
            }

            // *A stream that breaks off (the connection lost half way) ends the loop like its last row does: said, not swallowed —
            // whoever folds the rows would otherwise work with a part of them.*
            if (mysqli_errno($link) !== 0) {
                $wpdb->last_error = mysqli_error($link);
                self::nothingWentWrong($doing);
            }
        });
    }

    /**
     * Eine Zeile lesen, oder `null`, wenn es sie **wirklich** nicht gibt.
     *
     * @return array<string, mixed>|null
     */
    public static function row(string $doing, ?string $sql): ?array
    {
        self::statementIsUsable($doing, $sql);

        /** @var array<string, mixed>|null */
        return self::remembered('row', (string) $sql, static function () use ($doing, $sql): ?array {
            global $wpdb;

            $wpdb->last_error = '';
            $row              = $wpdb->get_row($sql, ARRAY_A);

            self::nothingWentWrong($doing);

            return $row;
        });
    }

    /**
     * Eine einzelne Spalte lesen.
     *
     * @return list<string>
     */
    public static function column(string $doing, ?string $sql): array
    {
        self::statementIsUsable($doing, $sql);

        /** @var list<string> */
        return self::remembered('column', (string) $sql, static function () use ($doing, $sql): array {
            global $wpdb;

            $wpdb->last_error = '';
            $values           = $wpdb->get_col($sql);

            self::nothingWentWrong($doing);

            return array_map(strval(...), $values ?: []);
        });
    }

    /** Einen einzelnen Wert lesen, oder `null`, wenn es ihn **wirklich** nicht gibt. */
    public static function value(string $doing, ?string $sql): ?string
    {
        self::statementIsUsable($doing, $sql);

        /** @var string|null */
        return self::remembered('value', (string) $sql, static function () use ($doing, $sql): ?string {
            global $wpdb;

            $wpdb->last_error = '';
            $value            = $wpdb->get_var($sql);

            self::nothingWentWrong($doing);

            return $value === null ? null : (string) $value;
        });
    }

    /**
     * Eine Antwort aus dem Gedächtnis, sonst lesen und behalten — eine gescheiterte Lesung wirft und wird nicht behalten.
     *
     * @param 'rows'|'row'|'column'|'value' $kind
     * @param callable(): mixed             $read
     */
    private static function remembered(string $kind, string $sql, callable $read): mixed
    {
        // D-1485: a locking read is the check at the point of writing (D-1148) — it asks the database every time, never the memory.
        if (self::$depth === 0 || preg_match('/\bFOR\s+UPDATE\s*$/i', $sql) === 1) {
            return self::timed(0, $read);
        }

        self::watchWrites();

        $key = $kind . "\0" . $sql;

        if (array_key_exists($key, self::$read)) {
            return self::$read[$key];
        }

        return self::$read[$key] = self::timed(0, $read);
    }

    /**
     * ⚠️ *Über den Filter `query`, den `$wpdb` für **jede** Anweisung ruft — auch für `insert()`, `update()`, `delete()` und
     * `dbDelta` — und nicht über {@see self::run()} allein: die Speicher schreiben auch an `run()` vorbei.*
     */
    private static function watchWrites(): void
    {
        if (self::$watching || ! function_exists('add_filter')) {
            return;
        }

        self::$watching = true;

        add_filter('query', static function (string $sql): string {
            if (preg_match('/^\s*(SELECT|WITH|SHOW|EXPLAIN|DESCRIBE)\b/i', $sql) !== 1) {
                self::$written++;

                // *Prüftor 02.12. (D-1644 S1): jeder Akt öffnet und schliesst seine Transaktion (Transaction::run). Diese
                // Anweisungen schreiben nichts, zählten aber als Schreiben ohne Tabelle — die geteilte Tür las danach Felder und
                // Bäume neu, je Buchung (CD-7). Nur ROLLBACK zählt weiter: es nimmt Geschriebenes zurück, das schon gelesen sein kann.*
                // *Prüftor 02.12. (#472): auch das Gedächtnis vergisst dabei nichts — ein SAVEPOINT im Akt liess sonst alle Knoten neu lesen.*
                if (preg_match('/^\s*(?:START\s+TRANSACTION|BEGIN|COMMIT|SAVEPOINT|RELEASE\s+SAVEPOINT)\b/i', $sql) === 1) {
                    return $sql;
                }

                self::forgetAfter($sql);

                // *Was nicht als INSERT/REPLACE/UPDATE/DELETE einer benannten Tabelle zu lesen ist, zählt mit: lieber einmal zu viel neu lesen.*
                $table = self::writtenTable($sql);

                if ($table === null || str_starts_with($table, Schema::table(''))) {
                    self::$modelWritten++;
                }

                if ($table === null || self::isShape($table)) {
                    self::$shapeWritten++;
                }

                $own = $table === null || ! str_starts_with($table, Schema::table('')) ? null : substr($table, strlen(Schema::table('')));

                if ($own !== null && in_array($own, self::RECORD_TABLES, true)) {
                    self::$recordWritten += $own === 'changelog' ? 0 : 1;
                } elseif ($table === null || $own !== null) {
                    self::$besideRecordsWritten++;
                }
            }

            return $sql;
        });
    }

    /**
     * Eine schreibende Anweisung. Gibt die Zahl betroffener Zeilen zurück.
     *
     * ⚠️ *`0` betroffene Zeilen und ein Fehler sehen bei `$wpdb->query()` ebenfalls fast gleich aus —
     * `false` gegen `0`, und ein `if (! $getan)` verwechselt beide.*
     */
    public static function run(string $doing, ?string $sql): int
    {
        global $wpdb;

        self::statementIsUsable($doing, $sql);

        $wpdb->last_error = '';
        $affected         = self::timed(0, static fn (): int|bool => $wpdb->query($sql));

        self::nothingWentWrong($doing);

        if ($affected === false) {
            throw new \RuntimeException($doing . ': die Anweisung ist gescheitert.');
        }

        return (int) $affected;
    }

    /**
     * ⚠️ *Eine leere Anweisung ist kein leeres Ergebnis.* `prepare()` gibt bei falscher Zahl von
     * Platzhaltern `null` oder `''` zurück, und `get_results('')` antwortet mit einer leeren Liste,
     * ohne dass die Datenbank je gefragt wurde.
     */
    private static function statementIsUsable(string $doing, ?string $sql): void
    {
        if ($sql === null || trim($sql) === '') {
            throw new \RuntimeException(
                $doing . ': die Anweisung ist leer — meist eine prepare()-Vorlage, die zu ihren Werten nicht passt.'
            );
        }
    }

    private static function nothingWentWrong(string $doing): void
    {
        global $wpdb;

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException($doing . ': ' . $wpdb->last_error);
        }
    }
}
