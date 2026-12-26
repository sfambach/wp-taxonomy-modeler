<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Exception\CannotUndoAct;
use Taxmod\Core\Model\FrozenState;
use Taxmod\Core\Model\IdentitySpace;
use Taxmod\Core\Model\Label;
use Taxmod\Core\Model\SeededRole;
use Taxmod\Core\Repository\Changelog;
use Taxmod\Core\Service\Labels;
use Taxmod\WordPress\Admin\SettingsScreen;

/**
 * Setzt eine Zeile auf ihren vorigen Stand zurück — aus dem Schatten, vorwärts geschrieben.
 *
 * ⚠️ **[D-536](../../../docs/NewConcept/90-decision-log.md), und der ganze Grund für die
 * Schattentabellen:** *der Eigentümer: «wenn ich zurück will, dann drehe ich einfach die aktuelle
 * Version und habe die Vorgängerversion wieder verfügbar».*
 *
 * ⚠️ **Vorwärts und nicht zurückgespult** ([D-172](../../../docs/NewConcept/90-decision-log.md)):
 * *ein Zurücksetzen ist **ein neuer Schreibvorgang**, der den alten Inhalt wiederherstellt und dabei
 * die Version weiterzählt. Die Geschichte wird nie kürzer — **auch das Zurücksetzen selbst steht
 * hinterher als Version da**, und ein zweites Zurücksetzen kehrt es um.*
 *
 * ```mermaid
 * flowchart LR
 *   L["lebend v3"] --> A["v3 in den Schatten"]
 *   A --> F["v2 aus dem Schatten holen"]
 *   F --> W["v2s Inhalt lebend schreiben, als v4"]
 * ```
 *
 * ⚠️ *Ein gelöschter Stand ist kein Sonderfall: steht lebend nichts mehr, ist der oberste
 * Schattenstand der letzte gelebte, und er wird wieder eingefügt.*
 *
 * @see docs/NewConcept/50-wordpress-persistence.md
 */
final class Restore
{
    /**
     * Den Stand vor dem aktuellen wiederherstellen.
     *
     * @return bool `false`, wenn es nichts wiederherzustellen gibt — **kein Fehler**, sondern die
     *              ehrliche Antwort auf «diese Zeile hatte nie einen Vorgänger».
     */
    public static function previous(string $liveTable, int $id): bool
    {
        TileCounts::forget(TileCounts::MODEL);
        // D-1514: an undo may take «Vertraulich» back or bring it back; the remembered edges are read again.
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        global $wpdb;

        $schatten = self::shadowFor($liveTable);

        if ($schatten === null) {
            throw new \RuntimeException("«{$liveTable}» hat keine Geschichte.");
        }

        $lebend  = Schema::table($liveTable);
        $verlauf = Schema::table($schatten);

        $jetzige = $wpdb->get_var($wpdb->prepare("SELECT version FROM {$lebend} WHERE id = %d", $id));
        $jetzige = $jetzige === null ? null : (int) $jetzige;

        // ⚠️ **Erst den gegenwärtigen Stand aufheben, dann suchen.** *Sonst wäre er nach dem
        // Zurücksetzen verloren, und ein zweites Zurücksetzen käme nicht mehr hierher zurück.*
        if ($jetzige !== null) {
            Shadow::keepOne($liveTable, $id);
        }

        // ⚠️ *Streng **unter** der lebenden Version, weil die eben selbst in den Schatten gewandert
        // ist — ohne das «kleiner als» holte man sich den Zustand, von dem man wegwill.*
        $ziel = $jetzige === null
            ? $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$verlauf} WHERE id = %d ORDER BY version DESC LIMIT 1",
                $id
            ), ARRAY_A)
            : $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$verlauf} WHERE id = %d AND version < %d ORDER BY version DESC LIMIT 1",
                $id,
                $jetzige
            ), ARRAY_A);

        if ($ziel === null) {
            return false;
        }

        $spalten = [];

        // ⚠️ *Und die benannten Nur-im-Schatten-Spalten dieser einen Tabelle*
        // ([D-619](../../../docs/NewConcept/90-decision-log.md), TASK-013): **`parked_by_group_id`
        // gibt es lebend nicht mehr**, und sie mitzuschreiben liesse das Einfügen scheitern — an einer
        // Stelle, an der der Benutzer «zurückholen» geklickt hat.
        $nurImSchatten = [...Schema::SHADOW_ONLY, ...(Schema::SHADOW_ONLY_IN[$schatten] ?? [])];

        foreach ($ziel as $name => $wert) {
            if (! in_array($name, $nurImSchatten, true)) {
                $spalten[$name] = $wert;
            }
        }

        // ⚠️ *Die neue Version zählt weiter, statt die alte Nummer zurückzuholen — sonst gäbe es
        // zweimal dieselbe Version mit verschiedenem Inhalt, und der Schatten hätte keinen
        // eindeutigen Schlüssel mehr.*
        $spalten['version'] = ($jetzige ?? (int) $ziel['version']) + 1;

        $formate = array_fill(0, count($spalten), '%s');

        if ($jetzige === null) {
            $wpdb->insert($lebend, $spalten, $formate);
        } else {
            unset($spalten['id']);
            $wpdb->update($lebend, $spalten, ['id' => $id], array_slice($formate, 1), ['%d']);
        }

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException("«{$liveTable}» liess sich nicht zurücksetzen: " . $wpdb->last_error);
        }

        self::restoreName($liveTable, $id, (string) ($ziel['name'] ?? ''));

        return true;
    }

    /**
     * Den Namen aus der Schattenzeile zurück in die Beschriftungen (TASK-019,
     * [D-580](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ **Der Schatten behält `name`, die lebende Zeile hat ihn nicht mehr.** *Er steht damit in der
     * Liste der Nur-im-Schatten-Spalten und würde beim Zurückholen einfach übergangen — **dann käme
     * ein rückgängig gemachtes Umbenennen ohne seinen Namen zurück**. Er wird deshalb hier
     * geschrieben, dorthin, wo er jetzt wohnt.*
     *
     * ⚠️ *Die Standardsprache, wie überall, wo `Node::$name` gemeint ist
     * ([D-387](../../../docs/NewConcept/90-decision-log.md),
     * [D-645](../../../docs/NewConcept/90-decision-log.md)). **Übersetzungen bleiben stehen**: der
     * Schatten kennt sie nicht, und was er nicht kennt, darf er nicht überschreiben.*
     */
    private static function restoreName(string $liveTable, int $id, string $name): void
    {
        if ($name === '' || ! in_array($liveTable, ['nodes', 'relations'], true)) {
            return;
        }

        (new WpdbLabelRepository())->put(new Label(
            $id,
            $liveTable === 'relations' ? IdentitySpace::Relation : IdentitySpace::Node,
            SeededRole::Name,
            Label::BASE_NUMBER,
            SettingsScreen::neutralLocale(),
            $name
        ));
    }

    /**
     * Welche lebende Tabelle hinter einer Journalart steckt.
     *
     * ⚠️ *`installation` und `gone` haben keine — die erste ist kein Ding im Modell, die zweite
     * bezeichnet eines, das es nicht mehr gibt.*
     */
    private const TABLE_OF_KIND = ['node' => 'nodes', 'relation' => 'relations'];

    /**
     * Einen ganzen Akt zurücksetzen — jede Zeile, die er angefasst hat.
     *
     * ⚠️ **Der Wächter ist der Punkt, nicht das Zurücksetzen** ([OQ-137](../../../docs/NewConcept/91-open-questions.md)):
     * *«eine Gruppe umzukehren ist richtig, **wenn seither nichts anderes geschah** — und die Frage
     * «seither» hatte keine Antwort.» **Jetzt hat sie eine:** die Journalzeile trägt die Version, die
     * sie erzeugt hat; steht lebend eine höhere, hat jemand danach geschrieben, und diese Zeile wird
     * **verweigert statt überfahren**.*
     *
     * ⚠️ **Ohne Version wird ebenfalls verweigert.** *Die 19 968 bestehenden Journalzeilen haben
     * keine, und blind zurückzusetzen hiesse, fremde Arbeit zu treffen. **Ein Akt ist erst
     * umkehrbar, wenn er beim Schreiben gesagt hat, was er erzeugt hat** — das ist die Bedingung,
     * unter der [D-534](../../../docs/NewConcept/90-decision-log.md)s Massenakt gebaut werden darf.*
     *
     * @return array{restored: list<array{table: string, id: int}>, refused: list<array{table: string, id: int, why: string}>}
     */
    public static function group(int $changeGroupId): array
    {
        TileCounts::forget(TileCounts::MODEL);
        // D-1514: an undo may take «Vertraulich» back or bring it back; the remembered edges are read again.
        \Taxmod\WordPress\Privacy\FieldSeal::forget();

        global $wpdb;

        $zeilen = $wpdb->get_results($wpdb->prepare(
            'SELECT owner_id, owner_kind, version FROM ' . Schema::table('changelog') . '
             WHERE change_group_id = %d ORDER BY id ASC',
            $changeGroupId
        ), ARRAY_A) ?: [];

        $bericht  = ['restored' => [], 'refused' => []];
        $gesehen  = [];

        foreach ($zeilen as $zeile) {
            $tabelle = self::TABLE_OF_KIND[(string) $zeile['owner_kind']] ?? null;
            $id      = (int) $zeile['owner_id'];

            if ($tabelle === null) {
                continue;
            }

            // ⚠️ *Eine Zeile, die der Akt mehrfach angefasst hat, wird **einmal** zurückgesetzt — die
            // erste Journalzeile ist die mit der ältesten Version, und ein zweiter Schritt ginge einen
            // Stand zu weit.*
            if (isset($gesehen["{$tabelle}:{$id}"])) {
                continue;
            }

            $gesehen["{$tabelle}:{$id}"] = true;

            if ($zeile['version'] === null) {
                $bericht['refused'][] = ['table' => $tabelle, 'id' => $id, 'why' => 'die Journalzeile nennt keine Version'];

                continue;
            }

            $jetzige = $wpdb->get_var($wpdb->prepare(
                'SELECT version FROM ' . Schema::table($tabelle) . ' WHERE id = %d',
                $id
            ));

            if ($jetzige !== null && (int) $jetzige > (int) $zeile['version']) {
                $bericht['refused'][] = [
                    'table' => $tabelle,
                    'id'    => $id,
                    'why'   => "seither wurde geschrieben: lebend {$jetzige}, der Akt schuf {$zeile['version']}",
                ];

                continue;
            }

            if (self::previous($tabelle, $id)) {
                $bericht['restored'][] = ['table' => $tabelle, 'id' => $id];

                continue;
            }

            $bericht['refused'][] = ['table' => $tabelle, 'id' => $id, 'why' => 'es gibt keinen Vorgänger'];
        }

        return $bericht;
    }

    /**
     * Die Tabellen in der Reihenfolge, in der ein Undo zurückschreibt; gelöscht wird rückwärts.
     *
     * ⚠️ *Erst der Knoten, dann die Kante, die auf ihn zeigt, dann die Einstellung an der Kante — Fremdschlüssel lassen keine
     * andere Reihenfolge zu.*
     */
    private const UNDO_ORDER = ['nodes', 'relations', 'settings_object', 'settings_value', 'node_records', 'relation_records'];

    /** Was ein Satz-Schreiber zurücknehmen darf, ohne das Modell ändern zu dürfen (D-936). */
    private const RECORD_TABLES = ['node_records', 'relation_records'];

    /** Die Journalverben einer Beschriftung — sie hat keinen Schatten, ihr Vorher steht im Journal ({@see Labels}). */
    private const LABEL_VERBS = ['label set', 'label cleared'];

    /** Umbenennen schreibt den Namen am Dienst vorbei in die Beschriftung; sein Vorher steht im Journal unter `name`. */
    private const NAME_VERBS = ['renamed' => 'nodes', 'attribute renamed' => 'relations'];

    /**
     * Einen Akt über seine Änderungsnummer zurücknehmen — als neuer Akt, vorwärts geschrieben.
     *
     * ⚠️ **[D-172](../../../docs/NewConcept/90-decision-log.md), gebaut mit [D-1410](../../../docs/NewConcept/90-decision-log.md):**
     * *jede Zeile, die der Akt angelegt hat, wird entfernt; jede, die er abgelegt hat (geändert oder gelöscht), bekommt ihren
     * Stand von vorher zurück; jede Beschriftung ihren Text aus dem Journal. **Das Undo ist selbst ein Akt mit eigener Nummer** —
     * ein Undo des Undo stellt den Stand wieder her.*
     *
     * ⚠️ **Ganz oder gar nicht.** *Hat ein anderer Akt eine der Zeilen seither geschrieben, wird nichts geschrieben und der andere
     * Akt genannt ({@see CannotUndoAct::writtenSince()}). Kein Teil-Undo ohne Meldung.*
     *
     * ⚠️ **Kein Verweis ins Leere** (D-1701): *verweist ein Satz, den das Undo nicht mitnimmt, auf einen Satz, den
     * es entfernen würde, wird nichts geschrieben und jeder Verweiser mit seinem Akt genannt ({@see CannotUndoAct::referencedSince()}).*
     *
     * ```mermaid
     * flowchart LR
     *   A["Akt N"] --> S["Schatten mit archived_by = N: Vorher"]
     *   A --> C["Zeilen mit created_by = N: neu"]
     *   A --> L["Journal 'label set': Vorher-Text"]
     *   S & C & L --> W{"seither ein anderer Akt?"}
     *   W -- ja --> X["verweigern, Akt nennen"]
     *   W -- nein --> R{"verweist ein bleibender Satz auf Neues?"}
     *   R -- ja --> Y["verweigern, Verweiser nennen"]
     *   R -- nein --> U["Akt U: Vorher schreiben, Neues entfernen"]
     * ```
     *
     * @return array{act: int, undone_by: int, restored: int, removed: int, labels: int, settings: int}
     */
    public static function act(int $act, Changelog $changelog, bool $recordsOnly = false): array
    {
        // D-1514: an undo may take «Vertraulich» back or bring it back; the remembered edges are read again.
        \Taxmod\WordPress\Privacy\FieldSeal::forget();
        global $wpdb;

        $journal = Schema::table('changelog');

        if ((int) Query::value('Akt suchen', $wpdb->prepare("SELECT COUNT(*) FROM {$journal} WHERE change_group_id = %d", $act)) === 0) {
            throw CannotUndoAct::unknown($act);
        }

        if ($changelog->currentAct() === $act) {
            throw CannotUndoAct::stillOpen($act);
        }

        $plan    = [];
        $spaeter = [];

        foreach (self::UNDO_ORDER as $tabelle) {
            $plan[$tabelle] = self::planFor($tabelle, $act, $spaeter);
        }

        $beschriftungen = self::labelPlan($act, $spaeter);
        $namen          = self::namePlan($act, $spaeter);
        // D-1698: settings kept as options come back too (D-1611).
        $optionen       = SettingsJournal::plan($act, $spaeter);

        $spaeter = self::stillStanding($act, array_values(array_unique($spaeter)));

        if ($spaeter !== []) {
            // ⚠️ *Alle späteren Änderungen auf einmal nennen (Rückweg-Test 26.12.): auch die, die nur auf Neues des Akts verweisen
            // oder in seinen Knoten schrieben — sonst taucht nach dem ersten Undo die nächste Ablehnung auf.*
            foreach (self::referrersOf($plan['node_records']['remove'], $plan['relation_records']['remove'], array_map('intval', array_keys($plan['relation_records']['restore']))) as $verweis) {
                $spaeter[] = $verweis['act'];
            }

            foreach (self::recordsLeftIn(array_map('intval', $plan['nodes']['remove']), [...array_map('intval', $plan['node_records']['remove']), ...array_map('intval', array_keys($plan['node_records']['restore']))]) as $knoten) {
                array_push($spaeter, ...$knoten['acts']);
            }

            $spaeter = array_values(array_unique($spaeter));
            sort($spaeter);

            throw CannotUndoAct::writtenSince($act, $spaeter);
        }

        // D-1701: the module that owns the records says first — a booking is cancelled, not removed, and it knows why.
        $veto = apply_filters(
            \Taxmod\WordPress\Plugin::UNDO_VETO_FILTER,
            null,
            $act,
            $plan['node_records']['remove'],
            array_map('intval', array_keys($plan['node_records']['restore']))
        );

        if (is_string($veto) && trim($veto) !== '') {
            throw CannotUndoAct::vetoed($act, trim($veto));
        }

        // D-1701: a record the act created and a later record points at is not removed — the pointer would point nowhere.
        $verweiser = self::referrersOf($plan['node_records']['remove'], $plan['relation_records']['remove'], array_map('intval', array_keys($plan['relation_records']['restore'])));

        if ($verweiser !== []) {
            throw CannotUndoAct::referencedSince($act, $verweiser);
        }

        // Gesamttest 2.0 Lauf 8: a node the undo would remove still holds records it leaves — they would stand without a node.
        // A record the act moved into the node goes back where it was with the undo (restore) and counts as taken along.
        $bewohnt = self::recordsLeftIn(array_map('intval', $plan['nodes']['remove']), [...array_map('intval', $plan['node_records']['remove']), ...array_map('intval', array_keys($plan['node_records']['restore']))]);

        if ($bewohnt !== []) {
            throw CannotUndoAct::nodeHoldsRecords($act, $bewohnt);
        }

        $beruehrt = array_filter($plan, static fn (array $teil): bool => $teil['restore'] !== [] || $teil['remove'] !== []);

        if ($beruehrt === [] && $beschriftungen === [] && $namen === [] && $optionen === []) {
            throw CannotUndoAct::nothingToTakeBack($act);
        }

        if ($recordsOnly && ($beschriftungen !== [] || $namen !== [] || $optionen !== [] || array_diff(array_keys($beruehrt), self::RECORD_TABLES) !== [])) {
            throw CannotUndoAct::touchesTheModel($act);
        }

        TileCounts::forget(TileCounts::MODEL);

        $bericht = ['act' => $act, 'undone_by' => 0, 'restored' => 0, 'removed' => 0, 'labels' => 0, 'settings' => 0];

        // ⚠️ *Keine eigene Transaktion: der Aufrufer schreibt sein Akt ganz oder gar nicht ({@see Transaction::whole()}), und ein
        // zweites `START TRANSACTION` darin schlösse seines still ab.*
        $changelog->beginAct();

        try {
            // *Zuerst die Journalzeile: ab hier hat das Undo seine Nummer, und jede Zeile, die es schreibt, trägt sie.*
            $bericht['undone_by'] = $changelog->record($act, 'installation', 'act undone', null, (string) $act, null);

            foreach (self::UNDO_ORDER as $tabelle) {
                $bericht['restored'] += self::writeBack($tabelle, $plan[$tabelle]['restore']);
            }

            foreach (array_reverse(self::UNDO_ORDER) as $tabelle) {
                $bericht['removed'] += self::removeRows($tabelle, $plan[$tabelle]['remove']);
            }

            $bericht['labels'] = self::writeLabels($beschriftungen, $changelog) + self::writeNames($namen, $changelog);
            $bericht['settings'] = SettingsJournal::restore($optionen, $changelog);
        } finally {
            $changelog->endAct();
        }

        return $bericht;
    }

    /**
     * Gesamttest 2.0 Lauf 8: the records in nodes the undo would remove that it leaves standing (not its own) — per node with
     * the changes that wrote them, which are taken back first.
     *
     * @param list<int> $knoten nodes the undo would remove
     * @param list<int> $saetze node_records the undo removes itself or puts back where they were
     * @return list<array{node: int, records: int, acts: list<int>}>
     */
    private static function recordsLeftIn(array $knoten, array $saetze): array
    {
        global $wpdb;

        if ($knoten === []) {
            return [];
        }

        $out = [];

        foreach (Query::rows('Sätze in entfernten Knoten zählen', $wpdb->prepare(
            'SELECT node_id, id, created_by_group_id FROM ' . Schema::table('node_records') . ' WHERE node_id IN (' . implode(',', array_fill(0, count($knoten), '%d')) . ') ORDER BY node_id, id',
            ...$knoten
        )) as $zeile) {
            if (in_array((int) $zeile['id'], $saetze, true)) {
                continue;
            }

            $node = (int) $zeile['node_id'];
            $out[$node] ??= ['node' => $node, 'records' => 0, 'acts' => []];
            $out[$node]['records']++;

            if ((int) ($zeile['created_by_group_id'] ?? 0) > 0) {
                $out[$node]['acts'][(int) $zeile['created_by_group_id']] = true;
            }
        }

        return array_values(array_map(static fn (array $n): array => ['node' => $n['node'], 'records' => $n['records'], 'acts' => array_keys($n['acts'])], $out));
    }

    /**
     * Die Sätze, die auf einen zu entfernenden Satz zeigen und selbst bleiben würden — mit dem Akt, der den Verweis schrieb.
     *
     * ⚠️ *Der Wächter «dieselben Zeilen seither geschrieben» sieht nur die Zeilen des Akts. Ein **anderer** Satz, der später auf
     * einen angelegten Satz verweist (eine Verbrauchszeile auf den Posten einer Inventur), schreibt keine dieser Zeilen — und
     * zeigte nach dem Entfernen ins Leere. Eine Abfrage für alle Sätze (CD-7).*
     *
     * ```mermaid
     * flowchart LR
     *   A["Akt N legt Satz P an"] --> B["Akt M: Satz V verweist auf P"]
     *   B --> U{"Undo N"}
     *   U --> X["verweigern: V (Akt M) nennen"]
     * ```
     *
     * @param list<int> $saetze  node_records, die das Undo entfernen würde
     * @param list<int> $werte   relation_records, die das Undo entfernen würde
     * @param list<int> $zurueck relation_records, die das Undo auf ihren Stand von vorher zurückschreibt — Lager #673 (22.12.):
     *                           ein Verweis, den der Akt auf einen neuen Satz umgebogen hat, zeigt danach wieder auf den alten
     * @return list<array{record: int, refers_to: int, act: int}>
     */
    private static function referrersOf(array $saetze, array $werte, array $zurueck = []): array
    {
        global $wpdb;

        if ($saetze === []) {
            return [];
        }

        $plaetze = implode(',', array_fill(0, count($saetze), '%d'));
        $gefunden = [];

        foreach (Query::rows('Verweise auf entfernte Sätze suchen', $wpdb->prepare(
            'SELECT v.id, v.node_record_id, v.value_ref, v.created_by_group_id FROM ' . Schema::table('relation_records') . " v
             WHERE v.value_ref_kind = 'record' AND v.value_ref IN ({$plaetze})
             ORDER BY v.node_record_id, v.id",
            ...$saetze
        )) as $zeile) {
            $satz = (int) $zeile['node_record_id'];

            // *Was das Undo ohnehin mitnimmt, zeigt hinterher auf nichts mehr: ein Verweis des Akts selbst, oder einer aus einem Satz, den es entfernt.*
            if (in_array((int) $zeile['id'], $werte, true) || in_array((int) $zeile['id'], $zurueck, true) || in_array($satz, $saetze, true)) {
                continue;
            }

            $gefunden[$satz . ':' . (int) $zeile['value_ref']] = ['record' => $satz, 'refers_to' => (int) $zeile['value_ref'], 'act' => (int) ($zeile['created_by_group_id'] ?? 0)];
        }

        return array_values($gefunden);
    }

    /** Was ein Undo ins Journal schreibt — ein Akt, der nur das schrieb, hat nichts als Undos getan. */
    private const UNDO_VERBS = ['act undone', 'rows written', ...self::LABEL_VERBS, 'renamed', 'attribute renamed', SettingsJournal::VERB];

    /**
     * Die späteren Akte, deren Schreiben noch gilt — ohne die, die ein Undo aufgehoben hat, und ohne die reinen Undos selbst.
     *
     * ⚠️ *Schritt für Schritt zurück ist der Normalfall: erst den jüngsten Akt, dann den davor — einzeln oder in einem Akt. Ein Akt,
     * den ein geltendes Undo zurückgenommen hat, hat nichts hinterlassen; ein Undo, das nur zurücknahm (nichts sonst ins Journal
     * schrieb) und nur Akte nach diesem, hat den Stand wiederhergestellt, den dieser Akt hinterliess. Ein Undo gilt, solange es
     * nicht selbst zurückgenommen ist — darum rekursiv: ein zurückgenommenes Undo lässt seinen Akt wieder gelten.*
     *
     * ⚠️ **Der Schutz bleibt** (D-1410): *jede andere spätere Änderung bleibt stehen und wird genannt — auch ein Akt, der neben einem
     * Undo selbst schrieb.*
     *
     * ```mermaid
     * flowchart LR
     *   B["B schrieb dieselben Zeilen"] --> U{"gilt ein Undo von B?"}
     *   U -- ja --> W["B fällt weg"]
     *   U -- nein --> N["B wird genannt"]
     *   X["X = Undo von B"] --> P{"nur Undos, nur nach A?"}
     *   P -- ja --> W
     *   P -- nein --> N
     * ```
     *
     * Rückweg-Test 26.12. (A 906611, B 906653): *undo B, dann undo A — einzeln und in einem Akt — wurde mit «changed since by change
     * 906653» abgelehnt, weil nur Paare zählten, deren Undo selbst eine der Zeilen schrieb.*
     *
     * @param list<int> $spaeter
     * @return list<int>
     */
    private static function stillStanding(int $act, array $spaeter): array
    {
        global $wpdb;

        $echte = array_values(array_filter($spaeter, static fn (int $a): bool => $a > 0));

        if ($echte === []) {
            return $spaeter;
        }

        $journal  = Schema::table('changelog');
        $nimmt    = []; // Undo-Akt => [zurückgenommene Akte]
        $bekannt  = array_fill_keys($echte, true);
        $offen    = $echte;

        // *Undos dieser Akte, Undos dieser Undos …: wenige Runden, je eine Abfrage für alle (CD-7).*
        for ($runde = 0; $offen !== [] && $runde < 16; $runde++) {
            $plaetze = implode(',', array_fill(0, count($offen), '%d'));
            $neu     = [];

            foreach (Query::rows('Undo-Akte lesen', $wpdb->prepare(
                "SELECT change_group_id, owner_id FROM {$journal}
                 WHERE what = 'act undone' AND change_group_id > %d AND (change_group_id IN ({$plaetze}) OR owner_id IN ({$plaetze}))",
                ...[$act, ...$offen, ...$offen]
            )) as $zeile) {
                $undo = (int) $zeile['change_group_id'];
                $ziel = (int) $zeile['owner_id'];
                $nimmt[$undo][$ziel] = true;

                foreach ([$undo, $ziel] as $akt) {
                    if (! isset($bekannt[$akt])) {
                        $bekannt[$akt] = true;
                        $neu[]         = $akt;
                    }
                }
            }

            $offen = $neu;
        }

        if ($nimmt === []) {
            return $spaeter;
        }

        $zurueckgenommenVon = [];

        foreach ($nimmt as $undo => $ziele) {
            foreach (array_keys($ziele) as $ziel) {
                $zurueckgenommenVon[$ziel][] = $undo;
            }
        }

        $gilt = [];
        $giltNoch = static function (int $akt) use (&$giltNoch, &$gilt, $zurueckgenommenVon): bool {
            if (! isset($gilt[$akt])) {
                $gilt[$akt] = true;

                foreach ($zurueckgenommenVon[$akt] ?? [] as $undo) {
                    if ($undo > $akt && $giltNoch($undo)) {
                        $gilt[$akt] = false;
                        break;
                    }
                }
            }

            return $gilt[$akt];
        };

        $undos   = array_map('intval', array_keys($nimmt));
        $plaetze = implode(',', array_fill(0, count($undos), '%d'));
        $verben  = implode(',', array_fill(0, count(self::UNDO_VERBS), '%s'));
        $gemischt = array_fill_keys(array_map('intval', Query::column('Undo-Akte mit eigenem Schreiben suchen', $wpdb->prepare(
            "SELECT DISTINCT change_group_id FROM {$journal} WHERE change_group_id IN ({$plaetze}) AND what NOT IN ({$verben})",
            ...[...$undos, ...self::UNDO_VERBS]
        ))), true);

        $bleiben = [];

        foreach (array_values(array_unique($spaeter)) as $akt) {
            if ($akt <= 0) {
                $bleiben[] = $akt;
                continue;
            }

            if (! $giltNoch($akt)) {
                continue;
            }

            $nurUndo = isset($nimmt[$akt]) && ! isset($gemischt[$akt])
                && array_filter(array_keys($nimmt[$akt]), static fn (int $ziel): bool => $ziel <= $act) === [];

            if (! $nurUndo) {
                $bleiben[] = $akt;
            }
        }

        sort($bleiben);

        return $bleiben;
    }

    /**
     * Was ein Akt an einer Tabelle hinterlassen hat: die Vorher-Zeilen und die neuen Zeilen.
     *
     * @param list<int> $spaeter wird um die Akte ergänzt, die seither dieselben Zeilen geschrieben haben
     * @return array{restore: array<int, array<string, mixed>>, remove: list<int>}
     */
    private static function planFor(string $tabelle, int $act, array &$spaeter): array
    {
        global $wpdb;

        $schatten = self::shadowFor($tabelle) ?? throw new \RuntimeException("«{$tabelle}» hat keine Geschichte.");
        $lebend   = Schema::table($tabelle);
        $verlauf  = Schema::table($schatten);

        // *Je Zeile die erste Ablage des Akts: der Stand, bevor er sie anfasste.*
        $vorher = [];

        foreach (Query::rows('Vorher-Zeilen des Akts lesen', $wpdb->prepare(
            "SELECT * FROM {$verlauf} WHERE archived_by_group_id = %d ORDER BY id ASC, version ASC",
            $act
        )) as $zeile) {
            $vorher[(int) $zeile['id']] ??= $zeile;
        }

        $neu = array_map('intval', Query::column('Zeilen des Akts lesen', $wpdb->prepare(
            "SELECT id FROM {$lebend} WHERE created_by_group_id = %d",
            $act
        )));

        // ⚠️ *Und was der Akt angelegt hat und ein anderer seither geändert oder gelöscht — die Zeile lebt dann vielleicht gar nicht
        // mehr, oder ein Undo dieses anderen hat sie unter seiner eigenen Nummer zurückgeholt ({@see self::writeBack()}). Rückweg-Test
        // 26.12.: ohne diese Zeilen fand das Undo die zurückgeholte Zeile nicht als seine.*
        $angelegtAb = [];

        foreach (Query::rows('fremde Ablagen neuer Zeilen suchen', $wpdb->prepare(
            "SELECT id, MIN(version) AS version FROM {$verlauf} WHERE created_by_group_id = %d GROUP BY id",
            $act
        )) as $zeile) {
            $angelegtAb[(int) $zeile['id']] = (int) $zeile['version'];
        }

        foreach (Query::column('fremde Ablagen neuer Zeilen suchen', $wpdb->prepare(
            "SELECT DISTINCT archived_by_group_id FROM {$verlauf} WHERE created_by_group_id = %d AND archived_by_group_id <> %d",
            $act,
            $act
        )) as $anderer) {
            $spaeter[] = (int) $anderer;
        }

        $ids = array_values(array_unique([...array_keys($vorher), ...$neu, ...array_keys($angelegtAb)]));

        if ($ids === []) {
            return ['restore' => [], 'remove' => []];
        }

        $plaetze = implode(',', array_fill(0, count($ids), '%d'));
        $leben   = [];

        foreach (Query::rows('lebende Zeilen lesen', $wpdb->prepare(
            "SELECT id, version, created_by_group_id FROM {$lebend} WHERE id IN ({$plaetze})",
            ...$ids
        )) as $zeile) {
            $leben[(int) $zeile['id']] = $zeile;
        }

        // ⚠️ *Ab welcher Version eine fremde Ablage «seither» heisst: die erste des Akts, sonst — eine nur angelegte Zeile — die
        // lebende.*
        $ab = [];

        foreach ($ids as $id) {
            $ab[$id] = isset($vorher[$id]) ? (int) $vorher[$id]['version'] : ($angelegtAb[$id] ?? (int) ($leben[$id]['version'] ?? 0));
        }

        foreach (Query::rows('spätere Ablagen suchen', $wpdb->prepare(
            "SELECT id, version, archived_by_group_id FROM {$verlauf}
             WHERE id IN ({$plaetze}) AND (archived_by_group_id IS NULL OR archived_by_group_id <> %d)",
            ...[...$ids, $act]
        )) as $zeile) {
            if ((int) $zeile['version'] >= $ab[(int) $zeile['id']]) {
                $spaeter[] = (int) ($zeile['archived_by_group_id'] ?? 0);
            }
        }

        $plan = ['restore' => [], 'remove' => []];

        foreach ($ids as $id) {
            $lebt     = isset($leben[$id]);
            $erzeuger = $lebt ? (int) ($leben[$id]['created_by_group_id'] ?? 0) : 0;

            // *Vom Akt angelegt — oder schon vor ihm abwesend: das Vorher ist «gibt es nicht».*
            if (! isset($vorher[$id]) || (int) ($vorher[$id]['created_by_group_id'] ?? 0) === $act) {
                // ⚠️ *Trägt die lebende Zeile eine andere Nummer, hat ein späterer Akt sie (wieder) angelegt. Er wird genannt; hebt ihn
                // ein Undo auf ({@see self::stillStanding()}), ist der Stand der des Akts, und die Zeile geht mit.*
                if ($lebt && $erzeuger !== $act && $erzeuger !== 0) {
                    $spaeter[] = $erzeuger;
                }

                if ($lebt) {
                    $plan['remove'][] = $id;
                }

                continue;
            }

            // ⚠️ *Lebt die Zeile wieder, obwohl der Akt sie zuletzt gelöscht hat, hat sie ein anderer Akt zurückgeholt. Er wird genannt;
            // hebt ihn ein Undo auf, bleibt der Plan der gewöhnliche.*
            if ($lebt && $erzeuger !== 0 && $erzeuger !== $act && $erzeuger !== (int) ($vorher[$id]['created_by_group_id'] ?? 0)) {
                $spaeter[] = $erzeuger;
            }

            $plan['restore'][$id] = $vorher[$id] + ['_lebend' => $lebt ? (int) $leben[$id]['version'] : null];
        }

        return $plan;
    }

    /**
     * Die Vorher-Stände zurückschreiben, vorwärts mit neuer Version.
     *
     * @param array<int, array<string, mixed>> $zeilen
     */
    private static function writeBack(string $tabelle, array $zeilen): int
    {
        global $wpdb;

        if ($zeilen === []) {
            return 0;
        }

        $lebend  = Schema::table($tabelle);
        $verlauf = Schema::table(self::shadowFor($tabelle) ?? '');
        $spalten = array_values(array_diff(Shadow::columnsOf($tabelle), ['id', 'version', 'created_by_group_id']));

        // ⚠️ **Plätze erst freiräumen** (`one_place` an Knoten und Kanten): *ein Undo von «verschieben» tauscht oft zwei Zeilen; wer
        // zuerst zurückschreibt, fände den Platz noch besetzt. Die Zwischenwerte liegen oberhalb jedes echten Platzes.*
        $freiraeumen = in_array('sort_order', $spalten, true);
        $zwischen    = 4_000_000_000;

        foreach ($zeilen as $id => $zeile) {
            if ($zeile['_lebend'] === null) {
                continue;
            }

            Shadow::keepOne($tabelle, $id);

            if ($freiraeumen) {
                $wpdb->query($wpdb->prepare("UPDATE {$lebend} SET sort_order = %d WHERE id = %d", $zwischen++, $id));
            }
        }

        foreach ($zeilen as $id => $zeile) {
            $werte = [];

            foreach ($spalten as $spalte) {
                $werte[$spalte] = $zeile[$spalte] ?? null;
            }

            if ($zeile['_lebend'] !== null) {
                $werte['version'] = $zeile['_lebend'] + 1;
                $wpdb->update($lebend, $werte, ['id' => $id]);
            } else {
                // *Gelöscht und zurückgeholt: angelegt von diesem Akt, damit sein eigenes Undo sie wieder entfernt.*
                $werte['id']                  = $id;
                $werte['version']             = (int) Query::value('höchste Version lesen', $wpdb->prepare("SELECT MAX(version) FROM {$verlauf} WHERE id = %d", $id)) + 1;
                $werte['created_by_group_id'] = ActStamp::for($tabelle, 'created_by_group_id');
                $wpdb->insert($lebend, $werte);
            }

            if ($wpdb->last_error !== '') {
                throw new \RuntimeException("«{$tabelle}» {$id} liess sich nicht zurückschreiben: " . $wpdb->last_error);
            }
        }

        return count($zeilen);
    }

    /** @param list<int> $ids */
    private static function removeRows(string $tabelle, array $ids): int
    {
        global $wpdb;

        foreach ($ids as $id) {
            Shadow::keepOne($tabelle, $id, true);
            $wpdb->delete(Schema::table($tabelle), ['id' => $id], ['%d']);

            if ($wpdb->last_error !== '') {
                throw new \RuntimeException("«{$tabelle}» {$id} liess sich nicht entfernen: " . $wpdb->last_error);
            }
        }

        return count($ids);
    }

    /**
     * Die Beschriftungen, die der Akt gesetzt oder geleert hat, mit ihrem Text von vorher.
     *
     * @param list<int> $spaeter
     * @return list<array{label: Label, before: ?string}>
     */
    private static function labelPlan(int $act, array &$spaeter): array
    {
        global $wpdb;

        $journal = Schema::table('changelog');
        $verben  = implode(',', array_fill(0, count(self::LABEL_VERBS), '%s'));
        $zeilen  = Query::rows('Beschriftungen des Akts lesen', $wpdb->prepare(
            "SELECT id, owner_id, owner_kind, before_state, after_state FROM {$journal}
             WHERE change_group_id = %d AND what IN ({$verben}) ORDER BY id ASC",
            $act,
            ...self::LABEL_VERBS
        ));

        $plan = [];

        foreach ($zeilen as $zeile) {
            $vorher  = FrozenState::parse($zeile['before_state'] === null ? null : (string) $zeile['before_state']);
            $nachher = FrozenState::parse($zeile['after_state'] === null ? null : (string) $zeile['after_state']);
            $form    = $vorher ?? $nachher;
            $raum    = IdentitySpace::tryFrom((string) $zeile['owner_kind']);
            $rolle   = SeededRole::tryFrom((string) ($form?->field('role') ?? ''));

            if ($form === null || $raum === null || $rolle === null) {
                continue;
            }

            $schluessel = implode('|', [$zeile['owner_id'], $raum->value, $rolle->value, $form->field('number'), $form->field('locale')]);

            $plan[$schluessel] ??= [
                'label'  => new Label((int) $zeile['owner_id'], $raum, $rolle, (string) $form->field('number'), (string) $form->field('locale'), (string) ($nachher?->field('text') ?? '')),
                'before' => $vorher?->field('text'),
                'after'  => $nachher?->field('text'),
                'from'   => (int) $zeile['id'],
            ];
        }

        // ⚠️ *Dieselbe Frage wie bei den Zeilen: hat seither ein anderer Akt diese Beschriftung geschrieben?*
        foreach ($plan as $eintrag) {
            $label = $eintrag['label'];

            foreach (Query::rows('spätere Beschriftungen suchen', $wpdb->prepare(
                "SELECT change_group_id, before_state, after_state FROM {$journal}
                 WHERE owner_id = %d AND owner_kind = %s AND what IN ({$verben}) AND id > %d AND change_group_id <> %d",
                $label->ownerId,
                $label->ownerKind->value,
                ...[...self::LABEL_VERBS, $eintrag['from'], $act]
            )) as $spaetere) {
                $form = FrozenState::parse((string) ($spaetere['before_state'] ?? $spaetere['after_state'] ?? ''));

                if ($form !== null && $form->field('role') === $label->role->value && $form->field('locale') === $label->locale && $form->field('number') === $label->number) {
                    $spaeter[] = (int) $spaetere['change_group_id'];
                }
            }
        }

        return array_values(array_map(static fn (array $e): array => ['label' => $e['label'], 'before' => $e['before']], $plan));
    }

    /**
     * Die Namen, die der Akt umbenannt hat, mit dem Namen von vorher.
     *
     * @param list<int> $spaeter
     * @return list<array{id: int, kind: string, what: string, before: string, after: string}>
     */
    private static function namePlan(int $act, array &$spaeter): array
    {
        global $wpdb;

        $journal = Schema::table('changelog');
        $verben  = array_keys(self::NAME_VERBS);
        $plan    = [];

        foreach (Query::rows('Umbenennungen des Akts lesen', $wpdb->prepare(
            "SELECT id, owner_id, owner_kind, what, before_state, after_state FROM {$journal}
             WHERE change_group_id = %d AND what IN (%s, %s) ORDER BY id ASC",
            $act,
            ...$verben
        )) as $zeile) {
            $plan[$zeile['what'] . '|' . $zeile['owner_id']] ??= [
                'id'     => (int) $zeile['owner_id'],
                'kind'   => (string) $zeile['owner_kind'],
                'what'   => (string) $zeile['what'],
                'before' => (string) $zeile['before_state'],
                'after'  => (string) $zeile['after_state'],
                'from'   => (int) $zeile['id'],
            ];
        }

        foreach ($plan as $eintrag) {
            foreach (Query::column('spätere Umbenennungen suchen', $wpdb->prepare(
                "SELECT change_group_id FROM {$journal} WHERE owner_id = %d AND what = %s AND id > %d AND change_group_id <> %d",
                $eintrag['id'],
                $eintrag['what'],
                $eintrag['from'],
                $act
            )) as $anderer) {
                $spaeter[] = (int) $anderer;
            }
        }

        return array_values(array_map(static function (array $e): array {
            unset($e['from']);

            return $e;
        }, $plan));
    }

    /**
     * Den alten Namen zurück — und ins Journal, vertauscht, damit das Undo dieses Undo ihn wieder findet.
     *
     * @param list<array{id: int, kind: string, what: string, before: string, after: string}> $plan
     */
    private static function writeNames(array $plan, Changelog $changelog): int
    {
        foreach ($plan as $eintrag) {
            $name = FrozenState::parse($eintrag['before'])?->field('name');

            if ($name === null || $name === '') {
                continue;
            }

            self::restoreName(self::NAME_VERBS[$eintrag['what']], $eintrag['id'], $name);
            $changelog->record($eintrag['id'], $eintrag['kind'], $eintrag['what'], $eintrag['after'], $eintrag['before'], null);
        }

        return count($plan);
    }

    /** @param list<array{label: Label, before: ?string}> $plan */
    private static function writeLabels(array $plan, Changelog $changelog): int
    {
        if ($plan === []) {
            return 0;
        }

        $labels = new Labels(new WpdbLabelRepository(), SettingsScreen::neutralLocale(), $changelog);

        foreach ($plan as $eintrag) {
            $label = $eintrag['label'];

            if ($eintrag['before'] === null) {
                $labels->forget($label);
            } else {
                $labels->put(new Label($label->ownerId, $label->ownerKind, $label->role, $label->number, $label->locale, $eintrag['before']));
            }
        }

        return count($plan);
    }

    private static function shadowFor(string $liveTable): ?string
    {
        $stelle = array_search($liveTable, Schema::LIVE_TABLES, true);

        return $stelle === false ? null : (Schema::SHADOW_TABLES[$stelle] ?? null);
    }
}
