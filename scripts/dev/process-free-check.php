<?php declare(strict_types=1);

/**
 * The modeller holds no process: words of a module's trade — stock, purchase, manufacturing, shipping, a platform's
 * name — are counted per file in `src/` and may never rise above `lib/process-free-ceiling.json`
 * ([D-1632](../../docs/NewConcept/90-decision-log.md), CLAUDE.md `AR-3`). A ratchet: the ceiling is only ever lowered,
 * a file not listed has none.
 *
 * ⚠️ *His word 01.12.: «im Grunde war ja hier nur ein Renderer … alles Prozessmäßige sollte eigentlich nicht im Taxonomy
 * landen». Read from PHP's tokens: a comment is no finding — names, strings and translated texts are.*
 *
 *     php scripts/dev/process-free-check.php [--write]
 */

const SOURCE  = __DIR__ . '/../../src';
const CEILING = __DIR__ . '/lib/process-free-ceiling.json';

/** Words of a module's trade; a platform's name is a module's business, never the modeller's. */
const PROCESS_WORDS = '/stock|purchas|manufactur|fertigung|(?<![a-z])lager|wareneingang|inbound|shipment|shipping|logistics|bestell|einbuch|umbuch|ausbuch|orderreported|ebay|jlc|dhl|\bgls\b|\bdpd\b|hermes|mouser|amazon|paypal|aliexpress/i';

/** @return list<string> «line word» for each trade word outside comments. */
function processWords(string $code): array
{
    $aus = [];

    foreach (token_get_all($code) as $token) {
        if (! is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_INLINE_HTML], true)) {
            continue;
        }

        if (preg_match_all(PROCESS_WORDS, $token[1], $treffer) > 0) {
            foreach ($treffer[0] as $wort) {
                $aus[] = $token[2] . ' ' . strtolower($wort);
            }
        }
    }

    return $aus;
}

$zaehlung = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SOURCE, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $funde = processWords((string) file_get_contents($file->getPathname()));

    if ($funde !== []) {
        $zaehlung[str_replace('\\', '/', substr($file->getPathname(), strlen(SOURCE) + 1))] = count($funde);
    }
}

ksort($zaehlung);

if (in_array('--write', $argv, true)) {
    file_put_contents(CEILING, json_encode($zaehlung, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    printf("ceiling written: %d files, %d words\n", count($zaehlung), array_sum($zaehlung));
    exit(0);
}

$decke  = json_decode((string) file_get_contents(CEILING), true, 512, JSON_THROW_ON_ERROR);
$fehler = 0;

foreach ($zaehlung as $datei => $anzahl) {
    $erlaubt = $decke[$datei] ?? 0;

    if ($anzahl > $erlaubt) {
        echo "  FAIL {$datei}: {$anzahl} trade words, ceiling {$erlaubt} — process belongs in a module (D-1632)\n";
        ++$fehler;
    } elseif ($anzahl < $erlaubt) {
        echo "  NOTE {$datei}: {$anzahl} < ceiling {$erlaubt} — lower it (php scripts/dev/process-free-check.php --write)\n";
    }
}

// ⚠️ *The counter-proof: the check must see a word in code and none in a comment, or it is green for the wrong reason.*
$probe = processWords("<?php\n// stock in a comment\n\$a = 'Lager';\nfunction bookStock() {}\n/** eBay */\n");

if ($probe !== ['3 lager', '4 stock']) {
    echo "  FAIL probe: the check does not see what it counts\n";
    ++$fehler;
}

printf("%d files with trade words, %d words, ceiling %d\n", count($zaehlung), array_sum($zaehlung), array_sum($decke));
echo $fehler === 0 ? "OK\n" : "FAILED\n";
exit($fehler === 0 ? 0 : 1);
