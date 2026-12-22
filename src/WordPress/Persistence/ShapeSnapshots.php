<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

/**
 * The answers about a node's shape (its fields without records), kept between requests until anything in the model is written.
 *
 * ⚠️ *Slot 4, nightly copy 22.12. (`qprof`): a logistics page asked 241–496 statements, 150–250 of them to learn the fields of
 * 7–26 nodes again — order, visibility, settings, types — through `read-node` without records. On the hosting server one
 * statement costs 3–5 ms. The fields change only when somebody changes the model; the rows of a node have been kept since
 * D-1744 under the same rule ({@see NodeSnapshots}).*
 *
 * Rules (as {@see NodeSnapshots}, plus a generation of its own):
 * - **Valid only under the stamp**: the changelog's MAX(id), the generation and a fingerprint of the code (this modeller,
 *   the active plugins and the files they were loaded from — the add-ons come from their filters) and the locale.
 * - **The generation** moves at the end of every request that wrote any model table, whether it wrote a changelog row
 *   or not ({@see Query::modelWrites()}): a write beside the chronicle (a migration, a seed, a settings row) makes it stale too.
 * - **Never while this request has written**: it may see its own rows not yet committed.
 * - **Stored only when the stamp did not move while the answers were made**; at the end of the request, in one file.
 * - Switch `taxmod_shape_snapshots` = `0` turns it off; every answer is made anew as before.
 *
 * Kept: the shape of nodes and, for long lists, values read the same way under the same stamp (first values, unit-value
 * parts, live preset rows); every write to the model reads them afresh.
 */
final class ShapeSnapshots
{
    public const SWITCH = 'taxmod_shape_snapshots';

    public const GENERATION = 'taxmod_model_generation';

    private const FORMAT = 2;

    private const GUARD = "<?php exit; ?>\n";

    private static bool $booted = false;

    private static ?string $stamp = null;

    private static ?string $file = null;

    /** @var array<string, array<mixed>>|null what the file held */
    private static ?array $kept = null;

    /** @var array<string, array<mixed>> answers made in this request, not yet in the file */
    private static array $made = [];

    /** The chronicle's stamp the kept answers are valid for. */
    private static int $chronicle = 0;

    /** When the oldest kept answer was made: past {@see KEEP_SECONDS} the file is made anew. */
    private static int $since = 0;

    /** Load time 22.12.: answers followed through the chronicle window are made anew at least this often (in doubt: fresh). */
    public const KEEP_SECONDS = 900;

    private static int $hits = 0;

    /** A taxmod option was written by a request that is not a plain page view (a settings save, an action). */
    private static bool $optionWritten = false;

    /**
     * Written on every page or by this cache itself: they say nothing about the shape. Load time 22.12. (Earth, Slot 4, K6): every act
     * writes the block stamps and the tile counts' generation, and a form's once mark — counts and marks, never a field, a label or a
     * setting; without them in this list every act moved the generation. Any option not named here still moves it.
     */
    public const QUIET_OPTIONS = [self::GENERATION, self::SWITCH, 'taxmod_primed_options', 'taxmod_option_primer',
        \Taxmod\WordPress\Admin\PageTimesLog::OPTION, \Taxmod\WordPress\Admin\PageTimesLog::DETAIL_OPTION, \Taxmod\WordPress\Admin\PageTimesLog::DAYS_OPTION,
        BlockStamps::OPTION, TileCounts::GENERATION];

    /** Prefixes of options as quiet as {@see QUIET_OPTIONS}: one per form and user. */
    public const QUIET_PREFIXES = [\Taxmod\WordPress\Admin\OnceMark::PREFIX];

    /**
     * `apply_filters(QUIET_FILTER, [])`: names of a module's own options that hold process state only (where a receipt is planned
     * to go, a queue) and never feed a field, a label or a setting of the model. Live 22.12. (WE acts): «assign material» and «put
     * away» wrote such an option on every post, so every act moved the generation and the next page read the large nodes anew.
     * The modeller names no module's option itself; a name not listed here still moves the generation.
     */
    public const QUIET_FILTER = 'taxmod_quiet_options';

    /** Watches the writes from the start and moves the generation after a request that wrote. */
    public static function boot(): void
    {
        if (self::$booted || ! function_exists('add_action')) {
            return;
        }

        self::$booted = true;
        Query::modelWrites();

        add_action('shutdown', [self::class, 'endOfRequest'], 1);

        // Prüftor D-1807: a module's setting kept as an option, outside the chronicle, may feed what a field shows (an add-on,
        // a filter). A page view writes options too (page times, the cron clock): those say nothing and do not count.
        foreach (['added_option', 'updated_option', 'deleted_option'] as $hook) {
            add_action($hook, [self::class, 'optionWritten'], 10, 1);
        }
    }

    /** @param mixed $option the name of the option written */
    public static function optionWritten(mixed $option): void
    {
        $name = (string) $option;

        if (! str_starts_with($name, 'taxmod') || in_array($name, self::QUIET_OPTIONS, true)
            || array_filter(self::QUIET_PREFIXES, static fn (string $prefix): bool => str_starts_with($name, $prefix)) !== []
            || self::quietByModule($name)) {
            return;
        }

        if ((function_exists('wp_doing_cron') && wp_doing_cron()) || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
            return;
        }

        self::$optionWritten = true;
    }

    /** Asked at the write (not once per request): a module adds its filter in plugins_loaded, an early write must not fix the list. */
    private static function quietByModule(string $name): bool
    {
        $names = function_exists('apply_filters') ? apply_filters(self::QUIET_FILTER, []) : [];

        return is_array($names) && in_array($name, $names, true);
    }

    /**
     * A request that wrote anything but records in the chronicle moves the generation; one that wrote only records leaves it to the
     * chronicle window ({@see ChronicleWindow}); one that only read keeps what it made.
     */
    public static function endOfRequest(): void
    {
        if (self::$optionWritten || (Query::modelWrites() > 0 && ! self::wroteOnlyChronicledRecords())) {
            self::$optionWritten = false;
            self::advance();

            return;
        }

        self::flush();
    }

    /**
     * Load time 22.12.: an act that wrote only records, each in the chronicle, leaves the kept files to the chronicle window.
     * ⚠️ *In doubt the generation moves: a write to any other model table, a statement naming no table (a ROLLBACK), or record
     * rows written without one record row in the chronicle.*
     */
    public static function wroteOnlyChronicledRecords(): bool
    {
        $writes = Query::recordWrites();

        return $writes['beside'] === 0 && ($writes['records'] === 0 || ChronicleWindow::recordRowsWritten() > 0);
    }

    /**
     * @param callable(): array<mixed> $make
     * @return array<mixed>
     */
    public static function remember(string $key, callable $make): array
    {
        if (! self::usable()) {
            return $make();
        }

        self::open();

        if (isset(self::$kept[$key])) {
            self::$hits++;

            return self::$kept[$key];
        }

        if (isset(self::$made[$key])) {
            return self::$made[$key];
        }

        $answer = $make();

        if (Query::modelWrites() === 0) {
            self::$made[$key] = $answer;
        }

        return $answer;
    }

    /** How many answers this request took from the file — for the checks. */
    public static function hits(): int
    {
        return self::$hits;
    }

    /** Forgets what this request knows, as a new request would — for the checks. */
    public static function forgetRequest(): void
    {
        self::$optionWritten = false;
        self::$stamp = null;
        self::$file  = null;
        self::$kept  = null;
        self::$made  = [];
        self::$hits  = 0;
        ChronicleWindow::forgetRequest();
    }

    /** Writes the answers made in this request (the end of a request does it by itself). */
    public static function flush(): void
    {
        if (self::$made === [] || self::$file === null || self::$stamp === null || Query::modelWrites() > 0) {
            return;
        }

        // ⚠️ *A write in another request while these answers were made would have been half seen.*
        if (self::freshStamp() !== [self::$stamp, self::$chronicle]) {
            self::$made = [];

            return;
        }

        $all = self::$made + (self::$kept ?? []);
        self::store(dirname(self::$file), self::$file, ['format' => self::FORMAT, 'stamp' => self::$stamp, 'chronicle' => self::$chronicle, 'since' => self::$since, 'answers' => $all]);
        self::$kept = $all;
        self::$made = [];
    }

    /** One statement: the generation moves by one, also when two requests end at once. */
    public static function advance(): void
    {
        global $wpdb;

        if (! isset($wpdb)) {
            return;
        }

        $done = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s",
            self::GENERATION
        ));

        if ($done === 0) {
            add_option(self::GENERATION, '1', '', false);
        }

        wp_cache_delete(self::GENERATION, 'options');
        self::forgetRequest();
    }

    private static function usable(): bool
    {
        return function_exists('wp_upload_dir')
            && get_option(self::SWITCH, '1') !== '0'
            && Query::modelWrites() === 0
            && ! self::$optionWritten;
    }

    private static function open(): void
    {
        if (self::$stamp !== null) {
            return;
        }

        [self::$stamp, self::$chronicle] = self::freshStamp();
        self::$kept  = [];
        self::$since = time();
        $dir         = self::dir();

        if ($dir === null) {
            self::$file = null;

            return;
        }

        self::$file = $dir . '/shape-' . substr(md5(self::secret() . '|' . self::$stamp . '|' . self::reader()), 0, 16) . '.php';
        $kept       = self::load(self::$file, self::$stamp);

        if ($kept === null || $kept['since'] < time() - self::KEEP_SECONDS) {
            return;
        }

        $window = ChronicleWindow::between($kept['chronicle'], self::$chronicle);

        if ($window === null) {
            return;
        }

        self::$since = $kept['since'];
        self::$kept  = self::followed($kept['answers'], $window);

        // What the window left is valid now; the file keeps the newer stamp at the end of the request.
        if ($kept['chronicle'] !== self::$chronicle) {
            self::$made += self::$kept;
        }
    }

    /**
     * The kept answers that the records written since do not touch: the shape of a node whose records changed is made anew (it holds
     * their number), and so is every answer read from values (first values, unit-value parts); the live preset rows stay, since a
     * written default record leaves the window unknown.
     *
     * @param array<string, array<mixed>> $answers
     * @param array{records: array<int, array<int, true>>, counted: array<int, true>} $window
     * @return array<string, array<mixed>>
     */
    private static function followed(array $answers, array $window): array
    {
        if ($window['records'] === []) {
            return $answers;
        }

        return array_filter($answers, static function (string $key) use ($window): bool {
            if (str_starts_with($key, 'preset-rows:')) {
                return true;
            }

            return preg_match('/^read-node:(\d+):/', $key, $m) === 1 && ! isset($window['records'][(int) $m[1]]);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Past every memory of this request: another request's write must show here. The chronicle's stamp apart: a write of records
     * since is followed through the chronicle window.
     *
     * @return array{0: string, 1: int}
     */
    private static function freshStamp(): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT (SELECT MAX(id) FROM ' . Schema::table('changelog') . ") AS c, (SELECT option_value FROM {$wpdb->options} WHERE option_name = %s) AS g",
            self::GENERATION
        ), ARRAY_A);

        return [implode(':', [
            \Taxmod\WordPress\Plugin::VERSION,
            (string) ($row['g'] ?? '0'),
            function_exists('determine_locale') ? determine_locale() : '',
            self::code(),
        ]), (int) ($row['c'] ?? 0)];
    }

    /**
     * Prüftor D-1807: who asks — roles, the taxmod rights and the user's locale. Users alike share a file; another kind of user
     * gets one of its own, so nothing one may see reaches another.
     */
    private static function reader(): string
    {
        if (! function_exists('wp_get_current_user')) {
            return '';
        }

        $user  = wp_get_current_user();
        $roles = array_map('strval', (array) $user->roles);
        sort($roles);
        $caps  = array_keys(array_filter((array) $user->allcaps, static fn (mixed $on, string $cap): bool => $on && str_starts_with($cap, 'taxmod'), ARRAY_FILTER_USE_BOTH));
        sort($caps);

        return implode(',', $roles) . '|' . implode(',', $caps) . '|' . (function_exists('get_user_locale') ? get_user_locale() : '');
    }

    /** The active plugins and when their files changed: an update of a module changes its add-ons and its fields. */
    private static function code(): string
    {
        $active = (array) get_option('active_plugins', []);
        $seen   = [];

        foreach ($active as $plugin) {
            $path   = WP_PLUGIN_DIR . '/' . $plugin;
            $seen[] = $plugin . '@' . (is_file($path) ? (string) filemtime($path) : '');
        }

        return md5(implode('|', $seen));
    }

    private static function dir(): ?string
    {
        $base = wp_upload_dir(null, false);

        if (! empty($base['error']) || ! is_string($base['basedir'] ?? null) || $base['basedir'] === '') {
            return null;
        }

        $dir = rtrim($base['basedir'], '/') . '/taxmod-cache';

        if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
            return null;
        }

        if (! is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
            @file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
        }

        return is_writable($dir) ? $dir : null;
    }

    private static function secret(): string
    {
        return function_exists('wp_salt') ? wp_salt('auth') : (defined('AUTH_KEY') ? (string) AUTH_KEY : 'taxmod');
    }

    /** @return array{chronicle: int, since: int, answers: array<string, array<mixed>>}|null */
    private static function load(string $file, string $stamp): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        $text = @file_get_contents($file);

        if (! is_string($text) || ! str_starts_with($text, self::GUARD)) {
            return null;
        }

        $kept = @unserialize(substr($text, strlen(self::GUARD)), ['allowed_classes' => false]);

        return is_array($kept) && ($kept['format'] ?? null) === self::FORMAT && ($kept['stamp'] ?? null) === $stamp
            && is_int($kept['chronicle'] ?? null) && is_int($kept['since'] ?? null) && is_array($kept['answers'] ?? null)
            ? ['chronicle' => $kept['chronicle'], 'since' => $kept['since'], 'answers' => $kept['answers']] : null;
    }

    /** @param array<string, mixed> $kept */
    private static function store(string $dir, string $file, array $kept): void
    {
        $temp = $dir . '/.tmp-' . bin2hex(random_bytes(6));

        if (@file_put_contents($temp, self::GUARD . serialize($kept), LOCK_EX) === false) {
            @unlink($temp);

            return;
        }

        if (! @rename($temp, $file)) {
            @unlink($temp);
        }

        // Older stamps are never read again.
        foreach ((array) glob($dir . '/shape-*.php') as $old) {
            if (is_string($old) && $old !== $file && @filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
    }
}
