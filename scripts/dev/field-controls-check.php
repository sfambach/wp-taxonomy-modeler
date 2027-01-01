<?php declare(strict_types=1);
/**
 * A module's form uses the modeller's own field controls and reads them back the same way (D-1250).
 *
 *     php scripts/dev/field-controls-check.php [path/to/wordpress]
 *
 * @see docs/gestaltung-und-architektur.md A8
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require __DIR__ . '/lib/no-write.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Taxmod\Core\Model\Type\IntType;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));

$types = (new WpdbNodeRepository())->byImplementations([TextType::class, IntType::class]);
$built = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'k', 'name' => '__fc Kauf', 'parent' => wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root']],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@k', 'target' => $types[TextType::class]?->id ?? 0, 'name' => '__fc Name'],
    ['op' => 'add_field', 'ref' => 'count', 'node' => '@k', 'target' => $types[IntType::class]?->id ?? 0, 'name' => '__fc Anzahl'],
    ['op' => 'create_record', 'ref' => 'r', 'node' => '@k'],
    ['op' => 'set_values', 'record' => '@r', 'values' => ['@name' => 'Edge Card', '@count' => '5']],
]]);

check('the test node is built', is_array($built), is_wp_error($built) ? $built->get_error_message() : '');

if (! is_array($built)) {
    exit(1);
}

$ref  = $built['refs'];
$door = new ModelDoor();

// D-1538: a part field, built before any control is drawn — the drawing remembers the model of its request.
$teil = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'mass', 'node' => $ref['k'], 'target' => 4232, 'name' => '__fc Gewicht', 'kind' => 'composition', 'multiplicity' => '0..1'],
]]);

$new = $door->controls($ref['k'], [$ref['name'], $ref['count']], 'buy', 'f1', 0, [$ref['count'] => '10']);
check('the controls are the modeller\'s, named prefix[relation]', str_contains($new[$ref['count']] ?? '', 'name="buy[' . $ref['count'] . ']"') && str_contains($new[$ref['count']] ?? '', 'form="f1"'), wp_json_encode($new));
check('a whole number gets the number control of its type', str_contains($new[$ref['count']] ?? '', 'inputmode="numeric"'));
check('a value handed in stands in the control', str_contains($new[$ref['count']] ?? '', 'value="10"'));
check('a field not handed in stays empty, no made-up default', ! str_contains($new[$ref['name']] ?? '', 'value='), $new[$ref['name']] ?? '');

$held = $door->controls($ref['k'], [$ref['count']], 'buy', '', $ref['r']);
check('a record\'s own value stands in its control', str_contains($held[$ref['count']] ?? '', 'value="5"'), $held[$ref['count']] ?? '');
check('only the fields asked for are drawn', array_keys($held) === [$ref['count']]);

$typed = $door->typed($ref['k'], [$ref['name'] => 'Edge \\"x\\"', $ref['count'] => '10', 999 => 'not a field']);
check('typed values come back raw, unslashed', ($typed[$ref['name']] ?? null) === 'Edge "x"' && ($typed[$ref['count']] ?? null) === '10', wp_json_encode($typed));
check('an empty field is left out', ! isset($door->typed($ref['k'], [$ref['count'] => ''])[$ref['count']]));
check('a field the node does not have is left out', ! isset($typed[999]));

$arten = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'a', 'name' => '__fc Arten', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'ein', 'name' => '__fc Eingang', 'parent' => '@a', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'v', 'name' => '__fc Verbrauch', 'parent' => '@a', 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'bb', 'name' => '__fc Betriebsbedarf', 'parent' => '@v', 'class' => 'Constant'],
    ['op' => 'add_field', 'ref' => 'art', 'node' => $ref['k'], 'target' => '@a', 'name' => '__fc Art', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
]]);
$ar     = is_array($arten) ? $arten['refs'] : [];
$ganz   = $ar === [] ? '' : ($door->controls($ref['k'], [$ar['art']], 'buy')[$ar['art']] ?? '');
$engen  = $ar === [] ? '' : ($door->controls($ref['k'], [$ar['art']], 'buy', '', 0, [], [$ar['art'] => $ar['v']])[$ar['art']] ?? '');
$fremd  = $ar === [] ? '' : ($door->controls($ref['k'], [$ar['art']], 'buy', '', 0, [], [$ar['art'] => $ref['k']])[$ar['art']] ?? '');
check('without a root the chooser offers the whole target', str_contains($ganz, '__fc Eingang') && str_contains($ganz, '__fc Betriebsbedarf'), $ganz);
check('a root narrows the chooser to its branch (D-1298)', str_contains($engen, '__fc Betriebsbedarf') && ! str_contains($engen, '__fc Eingang'), $engen);
check('only leaves are offered, not the branch itself', $ar !== [] && ! str_contains($engen, 'value="' . $ar['v'] . '"'), $engen);
check('a root outside the target is ignored', str_contains($fremd, '__fc Eingang'), $fremd);

$tr      = is_array($teil) ? $teil['refs'] : [];
$control = $tr === [] ? '' : ($door->controls($ref['k'], [$tr['mass']], 'buy', '', $ref['r'])[$tr['mass']] ?? '');
preg_match('/name="buy\\[' . ($tr['mass'] ?? 0) . '\\]\\[([^\\]]*)\\]\\[' . 4234 . '\\]"/', $control, $hit);
check('a part field posts its inner fields one level deeper', $hit !== [], $control);
$partKey = $hit[1] ?? 'neu';
$parts   = $tr === [] ? [] : $door->typed($ref['k'], [$tr['mass'] => [$partKey => [4234 => ' 3 ', 'x' => 'junk']]]);
check('a part field comes back in the part form of write-data (D-1538)', ($parts[$tr['mass']][sanitize_key($partKey)][4234] ?? null) === '3', wp_json_encode($parts));
check('an empty part is left out', $tr !== [] && ! isset($door->typed($ref['k'], [$tr['mass'] => [$partKey => [4234 => '']]])[$tr['mass']]));
$wrote = $tr === [] ? null : wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => $parts]]]);
check('write-data takes the part form as it comes', is_array($wrote), is_wp_error($wrote) ? $wrote->get_error_message() : wp_json_encode($wrote));
$back = $tr === [] ? '' : ($door->controls($ref['k'], [$tr['mass']], 'buy', '', $ref['r'])[$tr['mass']] ?? '');
check('the written part stands in its control again', str_contains($back, 'value="3"'), $back);
$dimension = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'abm', 'node' => $ref['k'], 'target' => 13411, 'name' => '__fc Abmessung', 'kind' => 'composition', 'multiplicity' => '0..1'],
]]);
$abm    = is_array($dimension) ? $dimension['refs']['abm'] : 0;
$deep   = $abm === 0 ? [] : $door->typed($ref['k'], [$abm => ['0' => [13413 => ['0' => [4234 => '12', 4236 => '']], 13414 => ['0' => [4234 => '']]]]]);
check('a part inside a part comes back one level deeper, the same form (D-1538)', ($deep[$abm]['0'][13413]['0'][4234] ?? null) === '12' && ! isset($deep[$abm]['0'][13414]), wp_json_encode($deep));
$again = $abm === 0 ? '' : ($door->controls($ref['k'], [$abm], 'buy', '', 0, $deep)[$abm] ?? '');
check('a part handed in the typed form stands in its controls, without a record (D-1538)', str_contains($again, 'value="12"'), $again);
$weight = $tr === [] ? '' : ($door->controls($ref['k'], [$tr['mass']], 'buy', '', 0, [$tr['mass'] => ['0' => [4234 => '800']]])[$tr['mass']] ?? '');
check('a unit value handed in stands in its control', str_contains($weight, 'value="800"'), $weight);
$compact = $tr === [] ? null : wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'set_setting', 'node' => 4232, 'field' => $tr['mass'], 'attribute' => 'renderer', 'value' => 'compact'],
    ['op' => 'set_setting', 'node' => 4232, 'field' => $tr['mass'], 'attribute' => 'with_label', 'value' => 'false'],
]]);
$line = is_array($compact) ? ($door->controls($ref['k'], [$tr['mass']], 'buy', '', 0, [$tr['mass'] => ['0' => [4234 => '800']]])[$tr['mass']] ?? '') : '';
// ⚠️ *Seit dem Wächter G7 (2026-12-03, D-1068) steht `flex-wrap:wrap` nicht mehr inline, sondern an der Klasse in assets/display.css (PR-9, benannt).*
check('a unit value set compact at one field stands in one line, without the part names its use site switched off, breaking between parts (D-1538)', str_contains($line, 'taxmod-compact taxmod-compact-horizontal') && ! str_contains($line, 'taxmod-compact-label') && str_contains($line, 'value="800"'), $line);
$wroteDeep = $abm === 0 ? null : wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => $deep]]]);
check('write-data takes the deeper form as it comes', is_array($wroteDeep), is_wp_error($wroteDeep) ? $wroteDeep->get_error_message() : wp_json_encode($wroteDeep));

// Stefan 22.12. (offer 130083): a multi-line field keeps its line breaks when a module's form sends it; a one-line field does not.
$lines = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'add_field', 'ref' => 'note', 'node' => $ref['k'], 'target' => $types[TextType::class]?->id ?? 0, 'name' => '__fc Notiz'],
    // A use site's setting lives at its target node, tied to the field (as the compact unit value below).
    ['op' => 'set_setting', 'node' => $types[TextType::class]?->id ?? 0, 'field' => '@note', 'attribute' => 'renderer', 'value' => 'textarea'],
]]);
$note  = is_array($lines) ? (int) $lines['refs']['note'] : 0;
$two   = $note === 0 ? [] : $door->typed($ref['k'], [$note => "first line\r\n\r\nsecond **line**", $ref['name'] => "one\nline"]);
check('the multi-line field is drawn as a text area', $note !== 0 && str_contains($door->controls($ref['k'], [$note], 'buy')[$note] ?? '', '<textarea'));
check('a multi-line field keeps its line breaks (offer text)', ($two[$note] ?? null) === "first line\n\nsecond **line**", wp_json_encode($two));
check('a one-line field stays one line', ($two[$ref['name']] ?? null) === 'one line', wp_json_encode($two));

// 29.12. (project 147787): the text field of a part keeps its kind of text too — a section text kept one line, and a placeholder
// in angle brackets was taken for a tag.
$sect = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'ab', 'name' => '__fc Abschnitt', 'parent' => wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root']],
    ['op' => 'add_field', 'ref' => 'atext', 'node' => '@ab', 'target' => $types[TextType::class]?->id ?? 0, 'name' => '__fc Text'],
    ['op' => 'set_setting', 'node' => $types[TextType::class]?->id ?? 0, 'field' => '@atext', 'attribute' => 'renderer', 'value' => 'textarea'],
    ['op' => 'add_field', 'ref' => 'texts', 'node' => $ref['k'], 'target' => '@ab', 'name' => '__fc Abschnittstexte', 'kind' => 'composition', 'multiplicity' => '0..*'],
]]);
$sr    = is_array($sect) ? $sect['refs'] : [];
$sent  = "Anschluss:\r\n- 3V3 → 3,3 V\r\n- GND → GND\r\n\r\ntcp://<IP-der-Bridge>:8888 <b>fett</b><script>x</script>";
$part  = $sr === [] ? [] : $door->typed($ref['k'], [$sr['texts'] => ['neu' => [$sr['atext'] => $sent]]]);
$kept  = (string) ($part[$sr['texts'] ?? 0]['neu'][$sr['atext'] ?? 0] ?? '');
check('a multi-line text inside a part keeps its line breaks (section text)', str_contains($kept, "Anschluss:\n- 3V3 → 3,3 V\n- GND → GND\n\n"), wp_json_encode($part));
check('a placeholder in angle brackets stays text', str_contains($kept, 'tcp://<IP-der-Bridge>:8888'), $kept);
check('a real tag is still taken out', ! str_contains($kept, '<b>') && ! str_contains($kept, '<script>'), $kept);
check('a one-line field keeps a placeholder too', ($door->typed($ref['k'], [$ref['name'] => 'Port <IP-von-HA>'])[$ref['name']] ?? null) === 'Port <IP-von-HA>');

// Earth r105: a «<» that opens no tag stays — typed, stored, read back and drawn escaped once.
$arrow = 'Spannungsregler 230V <-> 5V, <= 2A, x < 3 > 1';
$typedArrow = (string) ($door->typed($ref['k'], [$ref['name'] => $arrow . ' <b>fett</b><!-- c -->'])[$ref['name']] ?? '');
check('a one-line field keeps «<->», «<=» and a lone «<» and «>», but not a tag or a comment', $typedArrow === $arrow . ' fett', $typedArrow);
$savedArrow = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [['op' => 'set_values', 'record' => $ref['r'], 'values' => [$ref['name'] => $typedArrow]]]]);
check('the text with «<->» is written', is_array($savedArrow), is_wp_error($savedArrow) ? $savedArrow->get_error_message() : '');
$readArrow = wp_get_ability('taxmod/query')->execute(['node' => $ref['k'], 'where' => [['field' => $ref['name'], 'op' => 'eq', 'value' => $arrow]]]);
check('it is read back as typed', str_contains((string) wp_json_encode($readArrow, JSON_UNESCAPED_UNICODE), 'Spannungsregler 230V <-> 5V'), (string) wp_json_encode($readArrow, JSON_UNESCAPED_UNICODE));
$drawnArrow = (new ModelDoor())->controls($ref['k'], [$ref['name']], 'buy', '', $ref['r'])[$ref['name']] ?? '';
check('its control shows it escaped once — no «&amp;lt;», no raw «<->»', str_contains($drawnArrow, 'Spannungsregler 230V &lt;-&gt; 5V') && ! str_contains($drawnArrow, '&amp;lt;') && ! str_contains($drawnArrow, '<->'), $drawnArrow);

// Stefan 22.12. («Ich kann keine Versandart wählen», «Plus legt nur eine neue Zeile an»): a record list whose target holds no record
// says so instead of a grey empty line whose «+» only adds another.
$empty = wp_get_ability('taxmod/apply')->execute(['dry_run' => false, 'changes' => [
    ['op' => 'create_node', 'ref' => 'leer', 'name' => '__fc Versandarten', 'parent' => wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root']],
    ['op' => 'add_field', 'ref' => 'lname', 'node' => '@leer', 'target' => $types[TextType::class]?->id ?? 0, 'name' => '__fc Bezeichnung'],
    ['op' => 'add_field', 'ref' => 'ways', 'node' => $ref['k'], 'target' => '@leer', 'name' => '__fc Wege', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
]]);
$ways = is_array($empty) ? (int) $empty['refs']['ways'] : 0;
$none = $ways === 0 ? '' : ($door->controls($ref['k'], [$ways], 'buy', 'f1', $ref['r'])[$ways] ?? '');
check('an empty record list says there is nothing to choose yet', str_contains($none, 'taxmod-ref-none') && str_contains($none, '__fc Wege') && ! str_contains($none, 'taxmod-ref-row'), $none);
check('it still sends the field, empty', str_contains($none, 'name="buy[' . $ways . '][values][]"'), $none);

wp_set_current_user(0);
check('without the capability no control is drawn', $door->controls($ref['k'], [$ref['count']], 'buy') === []);

echo $bad === 0 ? "\nall green\n" : "\n$bad failed\n";
exit($bad === 0 ? 0 : 1);
