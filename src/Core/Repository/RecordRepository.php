<?php declare(strict_types=1);

namespace Taxmod\Core\Repository;

use Taxmod\Core\Model\NodeRecord;
use Taxmod\Core\Model\RecordType;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\TypedValue;

/**
 * Storage for the data half.
 *
 * ⚠️ **Its own identity space** (D-164), so `AUTO_INCREMENT` serves it. Model tables run in the
 * hundreds and data tables in the millions; keeping the two apart is also what stops anybody
 * merging them later.
 *
 * @see docs/NewConcept/50-wordpress-persistence.md
 */
interface RecordRepository
{
    public function add(NodeRecord $record): int;

    public function find(int $id): ?NodeRecord;

    /**
     * Mehrere Sätze in einer Abfrage — die Zusammenfassung (D-753) braucht zu jedem verwiesenen Satz seinen Knoten.
     *
     * @param  list<int>              $ids
     * @return array<int, NodeRecord> Satz-Id => Satz; ohne Eintrag, wo keiner steht.
     */
    public function byIds(array $ids): array;

    /** @return list<NodeRecord> Every record entered against one model node. */
    public function ofNode(int $nodeId): array;

    /** How many records {@see self::ofNode()} would give — for who needs the number and not the records. */
    public function countOfNode(int $nodeId): int;

    /**
     * The `default` records of one node, oldest first — what {@see self::ofNode()} gives, the user records left out in the query: a node
     * with thousands of records answers with its one or two presets.
     *
     * @return list<NodeRecord>
     */
    public function defaultsOfNode(int $nodeId): array;

    /**
     * Der Satz dieser Verwendungsstelle, falls einer angelegt ist.
     *
     * ⚠️ *Seit [D-667](../../../docs/NewConcept/90-decision-log.md): ein Satz **ohne** Kante gehört
     * dem Knoten, einer **mit** gehört dieser Stelle. Vorher stand diese Zugehörigkeit als Text im
     * Pfad einer Wertzeile.*
     */
    public function ofRelation(int $relationId): ?NodeRecord;

    /**
     * Der Satz eines **Knotens** zu einer Kante, die er geerbt hat — die Adresse `Knoten × Kante` (D-697).
     *
     * ⚠️ *{@see self::ofRelation()} findet den Satz des **Besitzers** der Kante. Ein Erbe, der ein geerbtes
     * Auswahlfeld verengt («welche Kinder sind hier erlaubt»), schreibt an dieselbe Kante, aber unter
     * seiner eigenen Nummer — [D-667](../../../docs/NewConcept/90-decision-log.md) hat den Satz dafür
     * vorgesehen, `node_id` und `relation_id` nebeneinander.*
     */
    public function ofRelationAt(int $nodeId, int $relationId): ?NodeRecord;

    /**
     * Die Sätze an vielen Adressen `Knoten × Kante` auf einmal (`CD-7`) — die ganze Kette eines Knotens
     * zu allen seinen Zeilen, wie die Anordnung sie liest ([D-698](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @param  list<int>                             $nodeIds
     * @param  list<int>                             $relationIds
     * @return array<int, array<int, NodeRecord>> Knoten-Id => Kanten-Id => Satz; ohne Eintrag, wo keiner steht.
     */
    public function ofRelationsAt(array $nodeIds, array $relationIds): array;

    /**
     * Dieselbe Frage für viele Stellen auf einmal (`CD-7`).
     *
     * ⚠️ *Ein Formular fragt alle seine Felder nacheinander. Einzeln gefragt kostet das eine Abfrage
     * je Feld — genau das misst `einstellungen-check.php`, und genau das hat es gemeldet, als es diese
     * Methode noch nicht gab: **18 Abfragen für 7 Felder**.*
     *
     * @param  list<int>              $relationIds
     * @return array<int, NodeRecord> Kanten-Id => ihr Satz; ohne Eintrag, wo keiner steht.
     */
    public function ofRelations(array $relationIds): array;

    /**
     * Die Datensätze **mehrerer** Knoten — in einer Abfrage.
     *
     * ⚠️ **Gebraucht seit [D-602](../../../docs/NewConcept/90-decision-log.md).** *Die Auflösungskette
     * einer Einstellung geht über die **Vorfahren**, und ein Knoten hat so viele Vorfahren, wie er
     * tief steht. Mit {@see self::ofNode()} je Stufe wäre die Zahl der Abfragen die Tiefe des Baums —
     * genau das N+1, das `CD-7` verbietet und `einstellungen-check.php` misst.*
     *
     * @param  list<int>                    $nodeIds
     * @return array<int, list<NodeRecord>> Je angefragte Id genau ein Eintrag, notfalls leer.
     */
    public function ofNodes(array $nodeIds): array;

    /** @return list<RelationRecord> Everything one record holds, in one statement. */
    public function valuesOf(int $recordId): array;

    /**
     * Die Kanten-Datensätze **mehrerer** Knoten-Datensätze — in einer Abfrage.
     *
     * ⚠️ **Damit die Teile einer Einstellung nicht je Teil eine Abfrage kosten** (`CD-7`,
     * [D-159](../../../docs/NewConcept/90-decision-log.md): *«both loaded before it starts»*). *Eine
     * Einstellung mit `1..*` kann mehrere Teile haben — [D-548](../../../docs/NewConcept/90-decision-log.md),
     * für das Farbschema — und jeder ist ein eigener Knoten-Datensatz. Mit `valuesOf()` je Teil wäre die
     * Zahl der Abfragen die Zahl der Zeilen, und genau das verbietet die Regel.*
     *
     * @param  list<int>                    $recordIds
     * @return array<int, list<RelationRecord>> Je angefragte Id genau ein Eintrag, notfalls leer.
     */
    public function valuesOfMany(array $recordIds): array;

    /**
     * D-1794: the presets of the nodes in the path that live at these records — field → rows marked with their node
     * ({@see \Taxmod\Core\Model\LivePresets}). The reads above already show them; a write asks here to store only a difference.
     *
     * @param list<int> $recordIds
     * @return array<int, array<int, list<RelationRecord>>> record → field → rows; a record without live presets is absent
     */
    public function livePresetsOf(array $recordIds): array;

    /**
     * D-1909 (Polzahl aus der Bauform): the values the node chosen in another field allows on this field of the record — empty where
     * it says nothing or fixes one value (a fixed value comes with {@see self::livePresetsOf()}, its row marked `fixed`).
     *
     * @return list<\Taxmod\Core\Model\TypedValue>
     */
    public function allowedByChoiceOf(int $recordId, int $relationId): array;

    /**
     * Die Werte aller Sätze eines Knotens, aber nur in den genannten Feldern — **eine Abfrage** (`CD-7`,
     * [D-1486](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Gemessen am 2026-11-18 am Wareneingang des Lagers: die Werte **aller** Felder aller Sätze zu holen war 41 % der Seite,
     * gebraucht wurde eine Handvoll Felder. Die Sätze selbst liefert {@see self::ofNode()}; ein Satz ohne Wert in diesen
     * Feldern hat hier keinen Eintrag.*
     *
     * @param  list<int>                    $relationIds
     * @return array<int, list<RelationRecord>> Satz-Id → Werte, in der Reihenfolge von {@see self::valuesOfMany()}.
     */
    public function valuesOfNode(int $nodeId, array $relationIds): array;

    /**
     * Alle Sätze eines Knotens mit ihren Rohwerten je Feld — der Rohwert ist {@see \Taxmod\Core\Model\TypedValue::rawValue()}
     * ([D-1489](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ⚠️ *Für den Leser, der Tausende Sätze braucht und nur ihren gespeicherten Text: Wert-Objekte für jede Zeile zu halten
     * kostete lokal gemessen (2026-11-19, 33.057 Werte) 54 MB in der Spitze, gefaltet sind es 18.*
     *
     * @return array<int, array<int, list<string>>> Satz-Id → Feld-Id → Rohwerte in gespeicherter Reihenfolge; jeder Satz des
     *                                              Knotens hat einen Eintrag, notfalls leer.
     */
    public function rawValuesOfNode(int $nodeId): array;

    /**
     * Wer diese Datensätze **hält** — je Satz die Wertzeile, die auf ihn zeigt, oder kein Eintrag.
     *
     * ⚠️ **Ein Teil ist ein Datensatz wie jeder andere, und genau das macht ihn ununterscheidbar.**
     * *Gemessen am 2026-08-31 an `Einheitenwert`: 23 Datensätze, **einer davon** ein Teil des Satzes von
     * `__uv Resistor` über die Kante `resistance`. Er stand zwischen den anderen, ohne dass etwas ihn
     * unterschied — und er ist kein Datensatz dieses Knotens im gewöhnlichen Sinn, sondern ein Stück
     * eines fremden. Der Eigentümer wollte die Spalte: «zu welchem Knoten/Kante es gehört, würde ich auch
     * noch vorne dran schreiben».*
     *
     * ⚠️ *In **einer** Abfrage für alle (`CD-7`), weil die Frage je Zeile eines Blocks gestellt wird.*
     *
     * @param  list<int> $recordIds
     * @return array<int, RelationRecord> Satz-Id => die Wertzeile, die ihn hält; fehlt sie, ist er eigenständig.
     */
    public function holdersOf(array $recordIds): array;

    /**
     * **Alle** Wertzeilen, die auf diesen Satz zeigen — anders als {@see self::holdersOf()}, das je Satz nur den ersten Halter nennt.
     *
     * ⚠️ *Für die Zeile «Verwiesen von» am geöffneten Satz ([D-902](../../../docs/NewConcept/90-decision-log.md)): ein Exemplar zeigt
     * seinen Kauf, ohne dass es ein eigenes Kauf-Feld trägt. In einer Abfrage (`CD-7`).*
     *
     * @return list<RelationRecord>
     */
    public function referrersOf(int $recordId): array;

    /**
     * Die verweisenden Wertzeilen vieler Sätze in einer Abfrage — der Vergleich im Satz-Block fragt je Spalte (D-916, `CD-7`).
     *
     * @param  list<int>                           $recordIds
     * @return array<int, list<RelationRecord>>    Satz-Id ⇒ die Zeilen, die auf ihn zeigen.
     */
    public function referrersOfMany(array $recordIds): array;

    /**
     * Every value row that points at this **node** — a chosen constant, in records and in settings alike (D-1458, `CD-7`: one query).
     *
     * @return list<RelationRecord>
     */
    public function nodeReferrers(int $nodeId): array;

    /**
     * How many value rows choose each of these **nodes** — records and settings alike, in one query (D-1474, `CD-7`); a node
     * nothing chooses is absent.
     *
     * @param  list<int> $nodeIds
     * @return array<int, int> node id → rows that choose it
     */
    public function nodeReferrerCounts(array $nodeIds): array;
    /**
     * Eine Wertzeile schreiben — und **sagen, welche Version dabei entstanden ist**.
     *
     * ⚠️ **Der Rückgabewert ist neu und er ist der Grund, warum Wertänderungen überhaupt melden
     * können** ([D-634](../../../docs/NewConcept/90-decision-log.md)): *die Version wird im Speicher
     * gezählt, weil `RelationRecord` sie nicht trägt. Ohne diese Antwort wüsste der Kern die Nummer nicht,
     * die er ins Änderungsbuch schreiben muss — und genau daran lag es, dass er es nicht tat.*
     *
     * `$nodeId`: der Knoten des Satzes, wo der Schreiber ihn ohnehin kennt — ob ein Text vertraulich ist, kann von ihm
     * abhängen ([D-1578](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @return int Die Version der geschriebenen Zeile; bei einer neuen Zeile die erste.
     */
    public function putValue(RelationRecord $value, ?int $nodeId = null): int;

    /**
     * Jede Wertzeile dieses Feldes in diesem Datensatz.
     *
     * ⚠️ *Adressiert über die **Kante** und nicht mehr über einen Pfad (Fassung 39, TASK-002,
     * [D-667](../../../docs/NewConcept/90-decision-log.md)) — die Spalte sagte ohnehin nichts, was
     * `relation_id` nicht schon sagte.*
     *
     * @return int|null Die Version der entfernten Zeile, oder null, wenn keine da war.
     */
    public function forgetValue(int $recordId, int $relationId, string $locale): ?int;

    /**
     * Genau eine Wertzeile — mehrere Werte eines Feldes teilen sich eine Kante ([D-530](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @return int|null Die Version der entfernten Zeile, oder null, wenn keine da war.
     */
    public function forgetValueById(int $id): ?int;

    /**
     * Einen ganzen Datensatz entfernen, mitsamt seinen Werten.
     *
     * WICHTIG: Gebraucht, seit die Wahl eines Renderers einen Datensatz anlegt (D-583). Waehlt
     * jemand einen anderen, sind die Felder des alten sinnlos -- sie gehoeren einem Knoten, der
     * hier nicht mehr steht. Stehen zu lassen hiesse, Waisen zu erzeugen.
     *
     * @return int|null Die Version des entfernten Datensatzes, oder null, wenn es ihn nicht gab.
     */
    public function forgetRecord(int $id): ?int;

    /**
     * Die **Art** eines bestehenden Datensatzes umstellen — `default`, `user` oder `example`.
     *
     * ⚠️ **Sein Wort:** *«default / user / example muss einstellbar sein.»* *Gewaehlt wurde sie
     * bisher nur beim Anlegen ([D-651](../../../docs/NewConcept/90-decision-log.md),
     * [D-653](../../../docs/NewConcept/90-decision-log.md)) — danach stand sie als Spalte da und
     * liess sich nicht mehr anfassen.*
     *
     * ⚠️ **Es ist keine Kleinigkeit an einer Anzeige, sondern eine Wirkung**
     * ([D-654](../../../docs/NewConcept/90-decision-log.md)): *ein `default` ist eine **Vorbelegung**
     * und greift in jede kuenftige Eingabe ein, ein `example` wird nur gezeigt. Umstellen aendert
     * also, was mit kuenftigen Datensaetzen geschieht* — darum zaehlt die Zeile ihre Version hoch
     * und geht mit ihrem alten Zustand in den Schatten, wie jede andere Aenderung.
     *
     * @return int|null Die neue Version, oder null, wenn es den Datensatz nicht gibt.
     */
    public function retypeRecord(int $id, RecordType $kind): ?int;

    /**
     * Einen Satz an einen anderen Knoten hängen — seine Werte bleiben, denn sie hängen an Kanten, nicht am Knoten
     * ([D-756](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @return int|null Die neue Version; `null`, wenn es den Satz nicht gibt.
     */
    public function moveRecord(int $id, int $nodeId): ?int;

    /**
     * The change counters of these records — what a save compares with what its form read
     * ([D-1148](../../../docs/NewConcept/90-decision-log.md)); one query (`CD-7`).
     *
     * ⚠️ *`$lock` holds the rows until the transaction ends, so a second writer of the same record waits and then sees the raised
     * version instead of passing the same check at the same moment.*
     *
     * @param  list<int>       $ids
     * @return array<int, int> record id ⇒ version; a record that is gone has no entry.
     */
    public function versionsOf(array $ids, bool $lock = false): array;

    /**
     * Raise a record's version because something it owns changed — a value, a part ([D-089](../../../docs/NewConcept/90-decision-log.md):
     * «`version` is bumped by any write to an identity or to the rows it owns»; [D-1148](../../../docs/NewConcept/90-decision-log.md)).
     *
     * @return int|null The new version; `null` when the record does not exist.
     */
    public function touch(int $id): ?int;

    /**
     * Records whose value at one relation equals this one, wherever in the record it sits.
     *
     * ⚠️ **This is what `relation_id` is for** (D-134) — the question *which parts are 4k7* asked
     * once, over an index, rather than by unpacking every record. A range asks the same way with
     * a comparison instead of an equality; the shape is the same and only the operator differs.
     *
     * @return list<int> record ids
     */
    public function findByRelationValue(int $relationId, TypedValue $value): array;

    /**
     * Records holding one of these texts exactly at one of these relations — the scan engine's lookup of an EAN or a part number
     * in the fields marked `scan` (Stefan 2026-12-18), one read for all fields and all texts.
     *
     * @param  list<int>    $relationIds
     * @param  list<string> $texts
     * @return list<int> record ids, the part records as they stand (their owner is not looked up here)
     */
    public function recordsHoldingText(array $relationIds, array $texts): array;

    /**
     * Welche Sätze über diese Kante schon von einem Satz gehalten werden — Satzverweis => der haltende Satz. Für eine eindeutige
     * Kante das, was nicht mehr angeboten wird ([D-838](../../../docs/NewConcept/90-decision-log.md)); in einer Abfrage (`CD-7`).
     *
     * @return array<int, int>
     */
    public function recordRefsHeldAt(int $relationId): array;

    /**
     * Every user record of one node with the record its reference field points at — the parent links of a record tree
     * ([D-1084](../../../docs/NewConcept/90-decision-log.md)); **one query** for all records and links (`CD-7`).
     *
     * ⚠️ *Several nodes for `within` ([D-1209](../../../docs/NewConcept/90-decision-log.md)): a place may live in a child node of the
     * field's target, and its sub-places with it.*
     *
     * @param  int|list<int> $nodeId
     * @return array<int, int|null> Satz-Id ⇒ the record its first value on `$relationId` refers to, `null` where it holds none.
     */
    public function parentLinksOf(int|array $nodeId, int $relationId): array;

    /**
     * Which records hold at least one value on this relation — so a field can be moved or merged without hiding a value
     * ([D-941](../../../docs/NewConcept/90-decision-log.md)); one query (`CD-7`).
     *
     * @return list<int> record ids
     */
    public function recordsWithValuesOn(int $relationId): array;

    /**
     * Sätze dieser Knoten, die jede Bedingung erfüllen — die Suche hinter «jeder Satz unter Model» ([D-958](../../../docs/NewConcept/90-decision-log.md), F3a).
     *
     * ⚠️ *Eine Bedingung ist ein Suchwort: es trifft, wenn ein Textwert des Satzes es enthält **oder** der Satz an einem der genannten
     * Knoten steht (deren Name das Wort enthält — die Namen kennt der Aufrufer, die Tabelle nicht). Eine Abfrage (`CD-7`), neueste zuerst.*
     *
     * @param  list<int>                                     $nodeIds
     * @param  list<array{text: string, nodes: list<int>}>   $conditions
     * @return list<int> record ids
     */
    public function recordsMatching(array $nodeIds, array $conditions, int $limit): array;

    /**
     * Sätze dieser Knoten, deren Felder jede Bedingung erfüllen, eine Seite davon und wie viele es insgesamt sind — für
     * `taxmod/query` ([D-1209](../../../docs/NewConcept/90-decision-log.md)). Zwei Abfragen, gleich wie viele Bedingungen (`CD-7`).
     *
     * ⚠️ *`eq`/`in` vergleichen den gespeicherten Wert (Text, Zahl, Datum oder die Id eines Verweises), `contains` einen Text
     * ohne Rücksicht auf Gross und Klein; Feld 0 heisst «irgendein Textwert des Satzes». `between` nimmt zwei Tage `Y-m-d` und trifft
     * ein Datum (oder einen Text, der mit einem Tag beginnt) an einem davon oder dazwischen ({@see DateBetween}).*
     *
     * @param  list<int>                                                  $nodeIds
     * @param  list<array{field: int, op: string, values: list<string>}>  $conditions
     * @return array{total: int, ids: list<int>} ids aufsteigend
     */
    public function recordsWhere(array $nodeIds, array $conditions, int $limit, int $offset): array;

    /**
     * Everything these nodes hold as data — the records and their values.
     *
     * ⚠️ **Das ist die Durchsetzung von [C102](../../../docs/NewConcept/10-domain-core.md), und die
     * fehlte.** Der Eigentümer: *«solange noch eine Referenz da ist, kann ein Knoten nicht endgültig
     * gelöscht werden. Somit wäre ein Record ohne Knoten undenkbar. Und wenn man ihn löschen will und
     * das Risiko eingeht, dann müssen die Daten **mitgelöscht** werden.»*
     *
     * ⚠️ *Sein Grund ist der bessere Teil: **«sonst weiss man ja auch gar nicht, wie dieser Record
     * interpretiert werden soll. Wir haben ein einziges Datum, einen Text oder eine Zahl — was soll
     * ich denn damit machen? Das weiss keiner mehr.»** Ein Wert ohne sein Feld ist keine Altlast,
     * sondern eine Zahl ohne Bedeutung.*
     *
     * ⚠️ **Der Changelog geht ausdrücklich nicht mit** ([D-065](../../../docs/NewConcept/90-decision-log.md)):
     * die Geschichte überlebt die Sache. *Was hier verschwindet, sind **Daten**, nicht die Nachricht,
     * dass es sie gab.*
     *
     * @param  list<int> $nodeIds
     * @return array{records: int, values: int} Was ging, damit eine Oberfläche es sagen kann.
     */
    public function forgetNodes(array $nodeIds): array;
}
