<?php declare(strict_types=1);

/**
 * Design guard: measures the Taxmod repositories against the shared design and architecture rules
 * (docs/gestaltung-und-architektur.md, D-1186). Report only unless --fail; the rules already kept are failing in
 * design-guard-check.php, the rest join it once their findings are fixed.
 *
 * Usage: php scripts/dev/design-guard.php [--fail] [--only=G1,G2] <repo> [<repo> …]
 *        (no repo: this repository plus every sibling directory named wp_tax_*)
 *
 * A rule listed in lib/design-guard-ceiling.json is a ceiling that only sinks (D-1654): with --fail it fails above its
 * number, not above zero. A ceiling given as {repository: number} holds per repository (G7); an unlisted one stands at zero.
 */

$fail  = in_array('--fail', $argv, true);
$only  = [];

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = explode(',', substr($arg, 7));
    }
}

$repos = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => ! str_starts_with($a, '--')));

if ($repos === []) {
    $self  = dirname(__DIR__, 2);
    $repos = array_merge([$self], glob(dirname($self) . '/wp_tax_*', GLOB_ONLYDIR) ?: []);
}

$repos = sameCheckoutOnce($repos);

/**
 * A renamed repository can stand beside its old clone (wp_tax_ebay → wp_tax_api_ebay): both share one history, and counting
 * both would count every finding twice. The first directory of a history (its first commit) is measured, the others are skipped.
 *
 * @param list<string> $repos
 * @return list<string>
 */
function sameCheckoutOnce(array $repos): array
{
    $seen = [];

    return array_values(array_filter($repos, static function (string $repo) use (&$seen): bool {
        $head = trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' rev-list --max-parents=0 HEAD 2>/dev/null'));

        if ($head === '') {
            return true;
        }

        $first       = ! isset($seen[$head]);
        $seen[$head] = true;

        return $first;
    }));
}

/** The shared building blocks themselves: they are the one place that draws a heading, a dialog, a style. */
/**
 * Shop S3: public pages a module draws inside the site's theme (wp_tax_shop: shop window, product page, handover). They are not
 * admin screens — no ListPage, no admin.css, no modeller renderer on the front end — so the admin-only rules G2, G20, G22, G24
 * and G26 do not apply there. Everything else (escaping, no inline style G7, no SQL) still does.
 */
const PUBLIC_PAGES = '#/src/WordPress/Front/[^/]+\.php$#';
const SHARED_BLOCKS = '#/src/WordPress/(Admin/(ListPage|Tiles|Screen|Bar|StatusBar|Table)|Draw/TileGrid)\.php$#'; // D-1665: Screen, Bar, StatusBar, Table are ListPage's parts

/** The blocks that may draw the blue `button-primary`: the row button, and a dialog's confirm (D-1683). */
const PRIMARY_DRAWERS = '#/src/WordPress/(Admin/ListPage|Draw/(ControlMarkup|DialogMarkup|ConflictDialog|EdgeDrawer))\.php$#'; // EdgeDrawer: the reference dialog's «Take»

/**
 * D-1683 (G27): the main function is blue only on a position, through ListPage::iconButton(primary: true). Counted: a hand-written
 * `button-primary` outside the drawing blocks (comment lines aside), a text button made primary (`primary: true` on a bar or
 * form), and any primary in the bar blocks themselves.
 */
/**
 * G28: a «Save» that is not the renderer's save button — `ListPage::button(__('Save…'))`, the `saved` dashicon picked by hand, or a
 * hand-written `<button>` whose words are «Save»/«Speichern». Comment lines and a line naming `// G28:` with its reason aside.
 */
function ownSaveButtons(string $c): int
{
    $count = 0;

    foreach (explode("\n", $c) as $line) {
        $code = ltrim($line);

        if (str_starts_with($code, '//') || str_starts_with($code, '*') || str_starts_with($code, '/*') || str_contains($code, '// G28:')) {
            continue;
        }

        $count += preg_match("/ListPage::(?:button|iconButton)\\(\\s*(?:esc_html)?__\\(\\s*'(?:Save|Speichern)\\b|ListPage::icon\\(\\s*'saved'|icon:\\s*'saved'|\\[\\],\\s*'saved'\\)/", $code);
    }

    return $count;
}

function ownPrimaries(string $f, string $c): int
{
    $count = 0;

    foreach (explode("\n", $c) as $line) {
        $code = ltrim($line);

        if (str_starts_with($code, '//') || str_starts_with($code, '*') || str_starts_with($code, '/*')) {
            continue;
        }

        $count += preg_match('#/src/WordPress/Admin/(Bar|Screen|StatusBar|Table)\.php$#', $f) === 1 && preg_match('/PRIMARY|button-primary|primary:\s*true/', $code) === 1 ? 1 : 0;
        $count += preg_match(PRIMARY_DRAWERS, $f) === 1 ? 0 : substr_count($code, 'button-primary');
        $count += preg_match_all('/ListPage::button\([^;]*primary:\s*true/', $code);
    }

    return $count;
}

/** Classes of the modeller allowed to hold SQL: the persistence layer and the one owner of each own table. */
const MODELLER_DATA_ACCESS = '#/src/WordPress/(Persistence/|Import/(InboxTable|InboxSchema)\.php|Printing/(PrintJobs|PrintJobSchema)\.php|Currency/(EcbRates|RateSchema)\.php)#';

/**
 * The queries in `$c` that read or write the model's own tables. A query on a table WordPress owns ($wpdb->options, posts,
 * postmeta, users, usermeta, terms) is exempt (D-1186): the rule is about one place per own table, not about WordPress.
 */
function ownTableQueries(string $c): int
{
    preg_match_all('/\$wpdb->(get_\w+|query|insert|update|delete|replace)\(|\bQuery::(rows|row|value|column|run)\(/', $c, $hits, PREG_OFFSET_CAPTURE);
    $count = 0;

    foreach ($hits[0] as [$hit, $at]) {
        $line = ltrim(substr($c, (int) strrpos(substr($c, 0, $at), "\n"), 200));

        if (str_starts_with($line, '//') || str_starts_with($line, '*')) {
            continue;
        }

        $statement = substr($c, $at, (int) (strpos($c, ';', $at) ?: strlen($c)) - $at);
        $count    += preg_match('/\$wpdb->(options|posts|postmeta|users|usermeta|terms|term_taxonomy|term_relationships)\b/', $statement) === 1
            && ! str_contains($statement, 'Schema::table') ? 0 : 1;
    }

    return $count;
}

/**
 * Flat selects over a tree (A4, his word 2026-11-06 «sollte tree chooser mit suche sein»): a `<select>` whose options are places,
 * groups or paths. A select that only stands in for the modeller's chooser when it is missing (`$chooser !== '' ? … :`, `?:`)
 * is the fallback and exempt.
 */
function flatTreeSelects(string $c): int
{
    preg_match_all('/<select\b/', $c, $hits, PREG_OFFSET_CAPTURE);
    $count = 0;

    foreach ($hits[0] as [, $at]) {
        $end      = strpos($c, '</select>', $at);
        $options  = substr($c, $at, ($end === false ? 400 : $end - $at));
        $before   = substr($c, max(0, $at - 400), min(400, $at));
        $tree     = preg_match('/places\(|\$places\b|groupOptions\(|\$groups\b|->path\(/', $options) === 1;
        $fallback = preg_match('/!== \'\' \?|=== \'\' \?|\?:|\$inline \?|return \$choice;/', $before) === 1;
        $count   += $tree && ! $fallback ? 1 : 0;
    }

    return $count;
}

/** `wp_die(` calls in `$c` that are not the fallback of the modeller's ListPage::fail (D-1254). */
function bareDies(string $c): int
{
    preg_match_all('/\bwp_die\(/', $c, $hits, PREG_OFFSET_CAPTURE);
    $count = 0;

    foreach ($hits[0] as [, $at]) {
        $line   = ltrim(substr($c, (int) strrpos(substr($c, 0, $at), "\n"), 200));
        $before = substr($c, max(0, $at - 400), min(400, $at));

        // A line that names its reason (`// G12: …`, with owner) is shown on purpose, e.g. a fragment fetched by script.
        if (str_starts_with($line, '//') || str_starts_with($line, '*') || str_starts_with($line, '/*') || str_contains(strtok($line, "\n"), '// G12:')) {
            continue;
        }

        $count += preg_match('/ListPage::fail\(|method_exists\([^)]*ListPage/', $before) === 1 ? 0 : 1;
    }

    return $count;
}

/**
 * Process words in the modeller's own user-visible strings (D-1632): the modeller holds data and draws it, the process
 * belongs to the logistics modules. Comment lines are skipped; the files that still hold process knowledge are listed with
 * their decision until they move.
 */
/** The module pages whose action buttons are moving out of the modeller's record bar now (D-1632, owner: Fertigung/JLCPCB thread). */
const PROCESS_KNOWN = '#/src/(Core|WordPress)/Import/#'; // D-952 Eingang — the rights of D-1585 and the label kinds moved to the modules (D-1632)

function processWords(string $c): int
{
    preg_match_all("/^(?!\\s*(?:\\*|\\/\\/|\\/\\*)).*__\\(\\s*'[^']*\\b(?:stock|shipping|shipped|purchas\\w*|goods|sales|manufactur(?!er)\\w*|lager\\w*|bestell\\w*|nachbestell\\w*|wareneingang|versand\\w*|fertigung)\\b/im", $c, $hits);

    return count($hits[0]);
}

/**
 * Controls a module draws itself instead of taking them from the Feldkatalog's renderer (D-1654, his word 02.12. «es sollen
 * doch nur felder aus dem feldkatalog verwendet werden»): one finding per line with an `<input>`, `<select>` or `<textarea>`,
 * in PHP markup or made by script. Hidden, tick, radio, button and file inputs carry no field value and are not counted, nor
 * is a line that names its reason (`// G20: <Grund>, <Owner>`).
 */
function ownControls(string $c): int
{
    $count = 0;
    $lines = explode("\n", $c);

    foreach ($lines as $at => $line) {
        $line = trim($line);
        // Design-Nachtcheck 25.12.: a script that sets the type on the next line (`copy.type = 'hidden'`) makes no control.
        $next = trim($lines[$at + 1] ?? '');

        if (preg_match('/^\w+\.type\s*=\s*[\'"](?:hidden|checkbox|radio|submit|button|file)[\'"]/i', $next) === 1) {
            continue;
        }

        if (str_starts_with($line, '//') || str_starts_with($line, '*') || str_starts_with($line, '/*') || str_contains($line, '// G20:')
            || preg_match('/<input\b|<textarea\b|<select\b|el\(\s*[\'"](?:input|select|textarea)[\'"]|createElement\(\s*[\'"](?:input|select|textarea)[\'"]/i', $line) !== 1
            || preg_match('/type=\\\\?[\'"]?(?:hidden|checkbox|radio|submit|button|file)\b|type:\s*[\'"](?:hidden|checkbox|radio|submit|button|file)[\'"]/i', $line) === 1) {
            continue;
        }

        ++$count;
    }

    return $count;
}

/** The renderer (src/WordPress/Draw/, whose drawers are the building blocks themselves) and ListPage: the only files that may write a button by hand (D-1661). */
const BUTTON_DRAWERS = '#/src/WordPress/(Admin/(ListPage|Bar|StatusBar|Table|Screen)\\.php$|Draw/)#';

/**
 * Buttons written by hand instead of by `ListPage::button` / `ListPage::iconButton` (D-1661, R12 «Ein Knopf»): one finding per
 * line with a `<button`, an element of class `button` or a `get_submit_button(`. Comment lines and a line that names its reason
 * (`// G20: <Grund>, <Owner>`, the label editor) are not counted.
 */
function ownButtons(string $c): int
{
    $count = 0;

    foreach (explode("\n", $c) as $line) {
        $line = trim($line);

        if (str_starts_with($line, '//') || str_starts_with($line, '*') || str_starts_with($line, '/*') || str_contains($line, '// G20:') || str_contains($line, '// S5:')) {
            continue;
        }

        $count += preg_match('/<button\b|class=\\\\?[\'"](?:[^\'"]*\s)?button(?:\s|\\\\?[\'"])|\bget_submit_button\(/', $line) === 1 ? 1 : 0;
    }

    return $count;
}

/** The page renderer's own files (D-1665): the four page kinds, the bars, the table and the drawers under them. */
const PAGE_DRAWERS = '#/src/WordPress/(Admin/(ListPage|Screen|Bar|StatusBar|Table|Tiles)\\.php$|Draw/)#';

/**
 * A page put together from the old parts instead of a page kind (D-1665, G23): one finding per call of `ListPage::page`,
 * `heading`, `head`, `listHead`, `recordHead`, `record`, `steps`, `tabs`, `toolbar`, `listBar`, `bulkBar`, `table` or `grid`
 * outside the renderer. Comment lines are skipped.
 */
function oldPageParts(string $c): int
{
    $code = preg_replace('/^\s*(?:\*|\/\/|\/\*).*$/m', '', $c) ?? $c;

    return preg_match_all('/ListPage::(?:page|heading|head|listHead|recordHead|record|steps|tabs|toolbar|listBar|bulkBar|table|grid)\(/', $code);
}

/**
 * Page markup written by hand instead of by the renderer (D-1665, G24): one finding per line with `<h2`, `nav-tab`, `<table`,
 * `wp-list-table` or `tablenav`. Comment lines and a print sheet that is its own document (a line naming `// S5:`) are skipped, and a line naming `// G24:` with its reason (a page
 * WordPress draws, such as the profile, or the model editor's own layout, Stefan 21.12.).
 */
function rawPageMarkup(string $c): int
{
    $count = 0;

    foreach (explode("\n", $c) as $line) {
        $line = trim($line);

        if (str_starts_with($line, '//') || str_starts_with($line, '*') || str_starts_with($line, '/*') || str_contains($line, '// S5:') || str_contains($line, '// G24:')) {
            continue;
        }

        $count += preg_match('/<h2\b|\bnav-tab\b|<table\b|\bwp-list-table\b|\btablenav\b/', $line) === 1 ? 1 : 0;
    }

    return $count;
}

/**
 * The bars a file draws above its lists (G17): the shared bar calls, and the calls of the file's own helpers that draw one
 * (`lotsBar()`, `receiptBar()`, …) — each further call of such a helper draws its bar once more.
 */
function listBars(string $c): int
{
    $live = '/^(?!\s*(?:\*|\/\/|\/\*)).*(?:ListPage::(?:bulkBar|listBar)|Bar::(?:bulk|list))\(/m';
    $bars = preg_match_all($live, $c);

    preg_match_all('/function\s+(\w+)\s*\([^{]*\{(.*?)\n    \}/s', $c, $functions, PREG_SET_ORDER);

    foreach ($functions as [, $name, $body]) {
        $inside = preg_match_all($live, $body);

        if ($inside === 0) {
            continue;
        }

        $calls = preg_match_all('/^(?!\s*(?:\*|\/\/|\/\*)).*(?:->|::)' . preg_quote($name, '/') . '\(/m', $c);
        $bars += (max(1, $calls) - 1) * $inside;
    }

    return max(0, $bars);
}

/**
 * G32 (Stefan 21.12. «gleiche Darstellung = gleicher Baustein», 28.12. «eine Seite für Auflistungen, eine für Detailansichten»):
 * a page is one of the page kinds, and `Screen::settings()` is the kind for settings only. A list, a cockpit or a message page drawn
 * as «settings» escapes every check meant for lists. Counted: a call outside a file named `*Settings*`; a real settings page in
 * another file says so with `G32:` on its line or the line above.
 */
function settingsKindOutsideSettings(string $f, string $c): int
{
    if (preg_match('/Settings[^\/]*\.php$/', $f) === 1) {
        return 0;
    }

    $lines = explode("\n", $c);
    $count = 0;

    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*(?:\*|\/\/|\/\*)/', $line) === 1 || ! str_contains($line, 'Screen::settings(')) {
            continue;
        }

        $count += str_contains($line, 'G32:') || str_contains($lines[$i - 1] ?? '', 'G32:') ? 0 : 1;
    }

    return $count;
}

/**
 * G33 (Stefan 28.12., the module «Entwicklung»: «keine Buttons und nix»): a counted list — a heading «Projects (%d)» — is a list of
 * records and is drawn as one: `Screen::list` with `kinds`/`count`, its bar and `Table::list`. Counted: a section whose `title` is
 * such a heading in a file that draws no list bar at all.
 */
function countedListWithoutBar(string $c): int
{
    $counted = preg_match_all("/'title'\s*=>\s*sprintf\((?:\s*\/\*[^*]*\*\/)?\s*__\(\s*'[^']*\(%d\)'/", $c);

    return $counted > 0 && listBars($c) === 0 && ! str_contains($c, "'kinds'") ? $counted : 0;
}

/**
 * G34 (Stefan 01.01.2027 «Shop Selector ist nicht mit Suche, ist nicht diese Bauansicht»): a firm — a shop, a supplier — is chosen
 * with the shared chooser `FirmChoice::field` (tree and search, D-1684, D-1508), never a plain list. Counted: a `SelectMarkup::of(`
 * that the register's firms feed (`->firms(` or `firmTree(` within five lines around it). A call naming `// G34: <Grund>` in those
 * lines is not counted.
 */
function plainFirmSelects(string $c): int
{
    $lines = explode("\n", $c);
    $count = 0;

    foreach ($lines as $i => $line) {
        if (! str_contains($line, 'SelectMarkup::of(')) {
            continue;
        }

        $near = implode("\n", array_slice($lines, max(0, $i - 5), 11));

        if (preg_match('/->firms\(|firmTree\(/', $near) === 1 && ! str_contains($near, '// G34:')) {
            ++$count;
        }
    }

    return $count;
}

/** Rules counted in a module's scripts too (assets/*.js), because a control made by script is still a control of its own. */
/**
 * Stefan 2026-12-18 «jede Detailansicht bekommt den Kopf», 2026-12-28 «Kopf fehlt» on the revision page (G30): the parts of a
 * record page ({@see \Taxmod\WordPress\Admin\Screen::record()}) — an array literal with `'kind'`, `'back'` and `'details'` —
 * without `'head'`. Counted wherever the parts are put together, also in a helper that hands them to the page (ProjectPages).
 * A part list naming `// G30: <Grund>` inside it is not counted.
 */
function recordPartsWithoutHead(string $c): int
{
    $found = 0;
    $seen  = [];

    if (preg_match_all("/'kind'\\s*=>/", $c, $m, PREG_OFFSET_CAPTURE) === 0) {
        return 0;
    }

    foreach ($m[0] as [, $at]) {
        // The array literal the key stands in: back to its unmatched `[`, forward to the matching `]`.
        $depth = 0;
        $open  = -1;

        for ($i = $at; $i >= 0; $i--) {
            $ch = $c[$i];
            $depth += $ch === ']' ? 1 : ($ch === '[' ? -1 : 0);

            if ($depth < 0) {
                $open = $i;
                break;
            }
        }

        if ($open < 0 || isset($seen[$open])) {
            continue;
        }

        $seen[$open] = true;
        $depth       = 0;
        $close       = strlen($c) - 1;

        for ($i = $open; $i < strlen($c); $i++) {
            $depth += $c[$i] === '[' ? 1 : ($c[$i] === ']' ? -1 : 0);

            if ($depth === 0) {
                $close = $i;
                break;
            }
        }

        $parts = substr($c, $open, $close - $open + 1);

        if (str_contains($parts, "'back'") && str_contains($parts, "'details'") && ! str_contains($parts, "'head'") && ! str_contains($parts, '// G30:')) {
            $found++;
        }
    }

    return $found;
}

const SCRIPT_RULES = ['G20 own control in module'];

$rules = [
    'G1 confirm()'      => ['D-804, D-1063', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : preg_match_all('/(?<!::)\bconfirm\(/', $c)],
    'G2 own <h1>'       => ['D-989', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) || preg_match(PUBLIC_PAGES, $f) ? 0 : preg_match_all('/^(?!.*<body)(?!.*\/\/ S5:).*<h1[ >]/m', $c)], // a print sheet is its own document
    'G3 inline style/script' => ['D-1068', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : preg_match_all('/^(?!.*\/\/ S5:).*(?:<(style|script)[ >]|\\son(click|change|submit|input|key\\w+)=)/m', $c)],
    'G4 SQL outside data layer' => ['D-1186', static fn (string $f, string $c): int => preg_match(MODELLER_DATA_ACCESS, $f) || str_ends_with($f, 'LegacyProposals.php') ? 0 : ownTableQueries($c)], // LegacyProposals: the mail module's one-time move out of its old table (audit P1.6)
    'G5 modeller internals' => ['D-1186', static fn (string $f, string $c, bool $module): int => $module ? preg_match_all('/Taxmod\\\\WordPress\\\\Persistence\\\\/', $c) : 0],
    'G6 ability outside gateway' => ['D-1186', static fn (string $f, string $c, bool $module): int => $module && ! str_ends_with($f, 'ModelGateway.php') ? preg_match_all("/wp_get_ability\(\s*'taxmod\//", $c) : 0],
    'G9 flat select over a tree' => ['D-1186, D-1182', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : flatTreeSelects($c)],
    // D-1308: «Save» stands in the toolbar above the form (ListPage::toolbar, Control::saving), not as a WordPress submit row below it.
    // A single act beside its one input (scan, upload a file) is not a save and is not counted. Measured, not failing yet.
    'G10 save button below a form' => ['D-1308', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : preg_match_all("/submit_button\\(\\s*(?:esc_html)?__\\(\\s*'(?:Save|Speichern)/", $c)],
    // D-1316: a module file that draws a record editor draws a back link too — counted per file, one finding per file without one.
    // D-1665: a record page from Screen::record carries its way back as «back»/«backLabel», drawn first in its bar.
    'G11 record page without back link' => ['D-1316', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : (str_contains($c, "apply_filters('taxmod_record_editor'") && ! str_contains($c, 'ListPage::back(') && ! str_contains($c, "'backLabel'") ? 1 : 0)],
    // D-1254 (V5): a refusal goes through ListPage::fail/act. A wp_die that only stands in when ListPage is missing (fallback right
    // after `ListPage::fail(` or a `method_exists(…ListPage…)`) is exempt. Measured, not failing yet.
    'G12 bare wp_die' => ['D-1254', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : bareDies($c)],
    // D-1394: a module names a role (ModelDoor::roles()), never a model id. Counts 12-digit model ids in src/. Measured; failing
    // once the first module has moved to the shared role table.
    'G13 model id in code' => ['D-1394', static fn (string $f, string $c): int => preg_match_all('/(?<![\\d.])1490001\\d{5}(?!\\d)/', preg_replace('/^\\s*(?:\\*|\\/\\/|\\/\\*).*$/m', '', $c) ?? $c)],
    // D-1403 (the page template, his word 16.11. «keine buttons für alles dafür für angeharkt, keine bulk funktion ? toolbar wieder
    // vergessen»): an act on ticked rows is a choice of the bulk selection (ListPage::bulkBar), never a button of its own — so no
    // button label speaks of «the ticked ones» (a dialog title inside a bulk choice may). Measured, failing once the last finding is fixed.
    'G14 own button for ticked rows' => ['D-1403', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : preg_match_all("/(?:<button[^\\n]*?>'\\s*\\.\\s*esc_html|submit_button\\(\\s*(?:esc_html)?)__\\(\\s*'(?:Angehakte|Ausgewählte|Checked|Selected|Ticked)\\b/u", $c)],
    // D-1403: a list whose rows carry a tick has the one bar of the template — the bulk selection — in the same file.
    'G15 ticked list without bulk bar' => ['D-1403', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : (preg_match('/check-column[^\n]*<input type=\\?"checkbox"/', $c) === 1 && ! str_contains($c, 'ListPage::bulkBar(') && ! str_contains($c, 'Bar::bulk(') ? 1 : 0)],
    // His word 16.11. «wir hatten ein seitentemplate festgelegt»: a module page is framed by ListPage::page (list pages) or
    // ListPage::record (a single record, D-1373), not by its own `<div class="wrap">`. Measured, failing once the last is moved.
    'G16 page without the template' => ['D-1373, D-1186', static fn (string $f, string $c, bool $module): int => $module && ! preg_match(SHARED_BLOCKS, $f) ? preg_match_all('/<div class=.?"wrap\b/', $c) : 0],
    // D-1500: every list stands under the one bar (ListPage::bulkBar or ListPage::listBar), so no page shows list-head.js's
    // second kind of head. Counted per file: tables beyond the bars drawn in it.
    'G17 table without the bar' => ['D-1500, D-1462', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0
        : max(0, preg_match_all('/^(?!\s*(?:\*|\/\/|\/\*)).*(?:ListPage::table|Table::list)\(/m', $c) - listBars($c))],
    // D-1632: a module offers no action on the modeller's pages; its actions stand on its own page (D-1574).
    'G18 module action in modeller' => ['D-1632', static fn (string $f, string $c, bool $module): int => $module ? preg_match_all("/add_filter\\(\\s*'taxmod_record_actions'/", $c) : 0],
    // D-1632: no process word in the modeller's own strings, except the files PROCESS_KNOWN names.
    'G19 process word in modeller' => ['D-1632', static fn (string $f, string $c, bool $module): int => $module || preg_match(PROCESS_KNOWN, $f) ? 0 : processWords($c)],
    // D-1654: a module takes its fields from the Feldkatalog, so it draws no control of its own. A ceiling that only sinks.
    'G20 own control in module' => ['D-1654', static fn (string $f, string $c, bool $module): int => $module && ! preg_match(PUBLIC_PAGES, $f) ? ownControls($c) : 0],
    // D-1501: a number a person typed is read by DecimalText::typed (trims spaces, non-breaking ones too, both decimal signs), never
    // by a module's own `str_replace(',', '.')`. Redundancy review R1 (02.12.). A ceiling that only sinks.
    'G21 hand-read number in module' => ['D-1501', static fn (string $f, string $c, bool $module): int => $module ? preg_match_all("/^(?!.*\\/\\/ G21:).*str_replace\\(\\s*['\"],['\"]\\s*,\\s*['\"]\\.['\"]/m", $c) : 0],
    // D-1661: every button comes from the renderer's building block. A ceiling that only sinks (modules at 0 since R12).
    'G22 own button' => ['D-1661', static fn (string $f, string $c): int => preg_match(BUTTON_DRAWERS, $f) || preg_match(PUBLIC_PAGES, $f) ? 0 : ownButtons($c)],
    // D-1665: a page is one of the four page kinds (Screen), its bar is Bar, the bar at the top StatusBar, its table Table. A ceiling that only sinks.
    'G23 page from old parts' => ['D-1665', static fn (string $f, string $c): int => preg_match(PAGE_DRAWERS, $f) ? 0 : oldPageParts($c)],
    // D-1665: no hand-written heading, tab or table on a page (print sheets aside, `// S5:`). A ceiling per repository that only sinks:
    // one sum over all repositories let the test tables of new supplier modules (Farnell, Mouser) slip under it (Stefan 16.12.2026).
    'G24 raw page markup' => ['D-1665', static fn (string $f, string $c): int => preg_match(PAGE_DRAWERS, $f) || preg_match(PUBLIC_PAGES, $f) ? 0 : rawPageMarkup($c)],
    // D-1680: which tab a link opens in is decided by Link::to alone (L2–L5), so no page writes its own `target=`. A ceiling per repository that only sinks.
    'G26 own link target' => ['D-1680', static fn (string $f, string $c): int => str_ends_with($f, '/src/WordPress/Admin/Link.php') || preg_match(PAGE_DRAWERS, $f) || preg_match(PUBLIC_PAGES, $f) ? 0 : preg_match_all('/\\btarget=\\\\?["\']/', $c)],
    // D-1683: the blue main function stands only on a position (ListPage::iconButton primary), never on a bar. A ceiling that only sinks.
    'G27 main function outside a position' => ['D-1683', static fn (string $f, string $c): int => ownPrimaries($f, $c)],
    // Stefan 22.12. (offer 130083, «Speichern» with words and a tick, awake right after saving): every «Speichern» is the renderer's one
    // save button (Control::saving → the diskette, grey until its form changed, assets/save-state.js). Counted: a «Save» drawn as an
    // ordinary button or with the hand-picked `saved` icon. A ceiling per repository that only sinks.
    'G28 save button not the diskette' => ['D-1308, D-1671', static fn (string $f, string $c): int => preg_match(BUTTON_DRAWERS, $f) ? 0 : ownSaveButtons($c)],
    // Stefan 22.12. («Angebot gespeichert.» as a bar under the bar): what an act did is said in the message field beside the heading
    // (D-1203, assets/messages.js). An `inline` notice stays where it is drawn, so a success notice is never inline. A ceiling per repository that only sinks.
    'G29 success message as a bar' => ['D-1203', static fn (string $f, string $c): int => preg_match_all('/notice-success[^"\'\n]*\binline\b/', $c)],
    // Stefan 2026-12-18/28: every record page opens with its head — number and path, its main data, its pictures. A ceiling per
    // repository that only sinks.
    'G30 record page without head' => ['D-1788', static fn (string $f, string $c): int => preg_match(PAGE_DRAWERS, $f) ? 0 : recordPartsWithoutHead($c)],
    // D-1068: how a page looks is said once, in the modeller's admin.css, by a named class. A value that comes from data (a colour
    // from the Stammdaten, a width from a number) is handed over as a CSS variable — `style="--taxmod-…:…"` — and is not counted.
    // An attribute array's `'style' => 'width:…'` is the same inline style and is counted too.
    // A ceiling per repository that only sinks.
    // G32/G33 (Stefan 28.12.): one page for lists, one for details — a list never hides in the settings kind or in a plain grid.
    'G32 settings kind outside settings' => ['D-1665', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : settingsKindOutsideSettings($f, $c)],
    'G33 counted list without the list block' => ['D-1500, D-1665', static fn (string $f, string $c): int => preg_match(SHARED_BLOCKS, $f) ? 0 : countedListWithoutBar($c)],
    // G34 (Stefan 01.01.2027): a firm is chosen with the shared chooser, not a plain list of the register's firms.
    'G34 firm chosen in a plain list' => ['D-1508, D-1684', static fn (string $f, string $c, bool $module): int => $module ? plainFirmSelects($c) : 0],
    'G7 style= attribute' =>['D-1068', static fn (string $f, string $c): int => preg_match_all('/style=\\\\?["\'](?!--)|[\'"]style[\'"]\\s*=>\\s*[\'"](?!--)[a-z-]+\\s*:/', $c)],
];

if ($only !== []) {
    $rules = array_filter($rules, static fn (string $rule): bool => in_array(strtok($rule, ' '), $only, true), ARRAY_FILTER_USE_KEY);
}

$ceilings = json_decode((string) file_get_contents(__DIR__ . '/lib/design-guard-ceiling.json'), true)['ceilings'];
$total    = 0;
$byRule   = [];
$byRepo   = [];
$byBase   = [];
$lines    = [];

foreach ($repos as $repo) {
    $repo   = rtrim($repo, '/');
    $name   = basename((string) realpath($repo));
    $module = $name !== 'wp-taxonomy-modeler';
    $counts = array_fill_keys(array_keys($rules), 0);
    $where  = [];

    if (! is_dir($repo . '/src')) {
        continue;
    }

    $files = new AppendIterator();

    foreach (['src', 'assets'] as $dir) {
        if (is_dir($repo . '/' . $dir)) {
            $files->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/' . $dir, FilesystemIterator::SKIP_DOTS)));
        }
    }

    foreach ($files as $file) {
        $path   = $file->getPathname();
        $script = $file->getExtension() === 'js';

        if (($file->getExtension() !== 'php' && ! $script) || preg_match('#/(vendor|node_modules|build)/|\.min\.js$#', $path) === 1) {
            continue;
        }

        $content = (string) file_get_contents($path);

        if (! $script) {
            $byBase[$file->getFilename()][] = [$name, $path];
        }

        foreach ($rules as $rule => [, $count]) {
            if ($script && ! in_array($rule, SCRIPT_RULES, true)) {
                continue;
            }

            $n = $count($path, $content, $module);

            if ($n > 0) {
                $counts[$rule] += $n;
                $where[$rule][] = substr($path, strlen($repo) + 1) . ' (' . $n . ')';
            }
        }
    }

    $lines[] = '## ' . $name;

    foreach ($counts as $rule => $n) {
        $byRepo[$rule][$name] = $n;
    }

    foreach ($counts as $rule => $n) {
        if ($n > 0) {
            $lines[] = sprintf('  %-28s %4d  [%s]  %s', $rule, $n, $rules[$rule][0], implode(', ', array_slice($where[$rule], 0, 6)) . (count($where[$rule]) > 6 ? ', …' : ''));
            $byRule[$rule] = ($byRule[$rule] ?? 0) + $n;
            $total        += isset($ceilings[strtok($rule, ' ')]) ? 0 : $n;
        }
    }
}

foreach ($ceilings as $id => $ceiling) {
    foreach ($byRepo as $rule => $perRepo) {
        if (strtok($rule, ' ') !== $id || ! is_array($ceiling)) {
            continue;
        }

        foreach ($perRepo as $repoName => $n) {
            $own = $ceiling[$repoName] ?? 0; // a repository not listed has nothing to sink from

            if ($n > 0 || $own > 0) {
                $lines[] = sprintf('## %s in %s: %d (ceiling %d)%s', $rule, $repoName, $n, $own, $n > $own ? ' — ABOVE THE CEILING' : '');
            }

            $total += $n > $own ? 1 : 0;
        }
    }

    foreach ($byRule as $rule => $n) {
        if (strtok($rule, ' ') === $id && ! is_array($ceiling)) {
            $lines[] = sprintf('## %s: %d (ceiling %d)%s', $rule, $n, $ceiling, $n > $ceiling ? ' — ABOVE THE CEILING' : '');
            $total  += $n > $ceiling ? 1 : 0;
        }
    }
}

if ($only !== [] && ! in_array('G8', $only, true)) {
    $byBase = [];
}

$lines[] = '## G8 copied classes (same file name, ≥ 80 % equal lines, different repositories)';

foreach ($byBase as $base => $copies) {
    if ($base === 'Plugin.php' || count(array_unique(array_column($copies, 0))) < 2) {
        continue;
    }

    $first = file((string) $copies[0][1], FILE_IGNORE_NEW_LINES) ?: [];
    $same  = [$copies[0][0]];

    foreach (array_slice($copies, 1) as [$repoName, $path]) {
        $other = file($path, FILE_IGNORE_NEW_LINES) ?: [];
        $equal = count(array_intersect($first, $other));

        if ($repoName !== $copies[0][0] && $equal >= 0.8 * max(count($first), count($other))) {
            $same[] = $repoName;
        }
    }

    if (count(array_unique($same)) > 1) {
        $lines[] = '  ' . $base . ': ' . implode(', ', array_unique($same));
        $total++;
    }
}

echo implode(PHP_EOL, $lines), PHP_EOL, PHP_EOL, 'findings: ', $total, PHP_EOL;

exit($fail && $total > 0 ? 1 : 0);
