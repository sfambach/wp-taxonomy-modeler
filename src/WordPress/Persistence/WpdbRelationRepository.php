<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Exception\ConcurrentChange;
use Taxmod\Core\Model\IdentitySpace;
use Taxmod\Core\Model\Label;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\SeededRole;
use Taxmod\Core\Repository\RelationRepository;
use Taxmod\WordPress\Admin\SettingsScreen;

/**
 * Relations in a table of our own, reached through `$wpdb`.
 *
 * ⚠️ **The inheritance rows are the tree.** `nodes.path` is derived from them (D-014); this is
 * where the truth is written, and the path is rewritten from it afterwards.
 *
 * @see docs/NewConcept/50-wordpress-persistence.md
 */
final class WpdbRelationRepository implements RelationRepository
{
    /**
     * Das Wort, das die Tabelle bis TASK-018 für den Baum benutzt hat.
     *
     * ⚠️ **Es steht hier, weil der **Schatten** es noch kennt** ([D-581](../../../docs/NewConcept/90-decision-log.md)).
     * *Lebend gibt es keine Vererbungskante mehr, also fällt jede `kind <>`-Bedingung auf `relations`.
     * **`relations_history` ist der eine Ort, an dem sie bleiben muss**: dort stehen alte
     * Vererbungskanten, darunter geparkte, und `RelationKind::from('inheritance')` wirft seit dem
     * Streichen des Aufzählungsfalls. **Gemessen: genau eine solche Zeile brachte
     * `page-blocks-check` zum Absturz, bevor diese Bedingung zurückkam** — die Auslassung war keine
     * Zierde.*
     */
    private const RETIRED_INHERITANCE_KIND = 'inheritance';

    /**
     * Die Spalten einer Kante — **und der Name kommt aus den Beschriftungen** (TASK-019, D-580, D-646).
     *
     * ⚠️ *`relations.name` gibt es nicht mehr. Der Verweis ist an der Kante **freiwillig** (D-580):
     * eine namenlose Kante hat keine Beschriftungszeile, und `COALESCE` macht daraus die leere
     * Zeichenkette, die dort immer schon stand.*
     *
     * ⚠️ **Zwei Verbünde und ein `COALESCE`, weil der Name in der **gewählten** Sprache gelesen wird
     * und die Standardsprache der Rückfall ist** (TASK-065, TASK-061,
     * [D-645](../../../docs/NewConcept/90-decision-log.md),
     * [D-387](../../../docs/NewConcept/90-decision-log.md)). *`t` ist die gewählte Sprache, `d` die
     * Standardsprache; wo `t` nichts hat, kommt `d`, und wo **beide** nichts haben, die leere
     * Zeichenkette — **das ist die namenlose Kante und bleibt es** (D-580). Derselbe Umbau wie an
     * {@see WpdbNodeRepository::COLUMNS}, mit diesem einen Unterschied.*
     *
     * ⚠️ *Der Rückfall ist eine Anzeige und keine Festschreibung: was er liefert, wird beim nächsten
     * Speichern nicht als Text der gewählten Sprache zurückgeschrieben ({@see self::writeName()}).*
     */
    private const COLUMNS = "r.id, r.version, r.from_node_id, r.to_node_id, r.kind, COALESCE(t.text_name, d.text_name, '') AS name, r.sort_order, r.hide, r.multiplicity, r.read_only, r.is_unique";

    /**
     * In welcher Sprache dieser Speicher Namen liest und schreibt.
     *
     * ⚠️ **`null` heisst «die, die oben gewählt ist»** ({@see SettingsScreen::requestedLocale()}),
     * und ausserhalb eines Bildschirms ist das die Standardsprache. *So bekommt jeder vorhandene
     * Aufrufer die gewählte Sprache, ohne dass eine Verdrahtung sich ändert, und ein Wächter kann
     * eine Sprache festnageln, statt sie aus der Umgebung zu erben.*
     */
    public function __construct(private readonly ?string $locale = null)
    {
    }

    /** Die gewählte Sprache. */
    private function readLocale(): string
    {
        return $this->locale ?? SettingsScreen::requestedLocale();
    }

    private static function fromRelations(): string
    {
        return ' FROM ' . Schema::table('relations') . ' r LEFT JOIN ' . Schema::table('label_texts') . ' t'
            . ' ON t.label_id = r.label_id AND t.locale = %s AND t.number = %s '
            . ' LEFT JOIN ' . Schema::table('label_texts') . ' d'
            . ' ON d.label_id = r.label_id AND d.locale = %s AND d.number = %s ';
    }

    /**
     * ⚠️ *Die vier Werte der Verbünde stehen **vorn** in der Argumentliste, weil `FROM` vor `WHERE`
     * steht und `prepare()` der Reihe nach füllt — erst die gewählte Sprache, dann die
     * Standardsprache.*
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function nameArgs(): array
    {
        return [
            $this->readLocale(),
            Label::BASE_NUMBER,
            SettingsScreen::neutralLocale(),
            Label::BASE_NUMBER,
        ];
    }

    /**
     * Der Name der Kante geht in die Beschriftungen (TASK-019, D-580).
     *
     * ⚠️ **Eine namenlose Kante bekommt keine Beschriftungszeile** — *«die 127 Vererbungskanten haben
     * heute keinen Namen und brauchen auch keinen» (D-580). Der Verweis ist hier freiwillig, und
     * freiwillig heisst: nichts anlegen, was leer bliebe.*
     *
     * ⚠️ **Geschrieben wird in die Sprache, in der gelesen wurde** (TASK-065). *Vorher stand hier
     * fest die Standardsprache, und damit hiess ein Feld in jeder Sprache gleich, auch wo der Knoten
     * dahinter längst übersetzt war.*
     *
     * ⚠️ **Und hier steht die Sicherung gegen das stille Festschreiben, dieselbe wie am Knoten**
     * ({@see WpdbNodeRepository::writeName()}). *Eine Kante ohne deutschen Namen **zeigt** den
     * englischen (`COALESCE(t, d)`). Speichert jemand auf Deutsch irgendetwas anderes an ihr —
     * verstecken, verschieben, das Ziel wechseln —, dann fährt genau dieser angezeigte englische
     * Text als `Relation::$name` mit, und ein blindes Schreiben machte ihn zum **deutschen** Namen.*
     *
     * ⚠️ *Also: in einer anderen Sprache als der Standardsprache wird nur geschrieben, **wenn der
     * Name sich von dem der Standardsprache unterscheidet**. Gleichheit heisst «der Rückfall war
     * es», und ein Rückfall ist eine Anzeige, keine Eingabe.*
     *
     * ⚠️ **Der Unterschied zum Knoten steht in der ersten Bedingung: die Kante darf namenlos sein**
     * (D-580). *Ein leerer Name ist deshalb **keine** Gleichheit mit dem Rückfall, sondern die
     * Ansage «diese Sprache hat hier keinen Text» — er räumt die Zeile der gewählten Sprache weg und
     * legt keine an. Wo gar keine steht, räumt er nichts; das ist die namenlose Kante, die durch
     * jedes Speichern namenlos hindurchgeht.*
     */
    private function writeName(Relation $relation, bool $beimAnlegen = false): void
    {
        $ablage   = new WpdbLabelRepository();
        $standard = SettingsScreen::neutralLocale();
        // ⚠️ **Eine neue Kante bekommt ihren Namen in der Standardsprache, gleich welche oben gewählt
        // ist** — *derselbe Grund wie am Knoten: der Name in der Standardsprache ist der **Boden**
        // der Rückfallkette (D-387, D-645), und eine Übersetzung ist etwas, das man einer benannten
        // Kante gibt, nicht ihr erster Name. **Dasselbe gilt für das Zurückholen aus dem Schatten**
        // ({@see self::unpark()}): der Name dort ist der, der einmal der Boden war.*
        $sprache = $beimAnlegen ? $standard : $this->readLocale();

        if ($relation->name === '') {
            $ablage->forget(
                $relation->id,
                IdentitySpace::Relation,
                SeededRole::Name,
                Label::BASE_NUMBER,
                $sprache
            );

            return;
        }

        if ($sprache !== $standard && $relation->name === $this->standardName($relation->id)) {
            return;
        }

        $ablage->put(new Label(
            $relation->id,
            IdentitySpace::Relation,
            SeededRole::Name,
            Label::BASE_NUMBER,
            $sprache,
            $relation->name
        ));
    }

    /**
     * Wie die Kante in der Standardsprache heisst — der letzte Schritt der Rückfallkette.
     *
     * ⚠️ *Eine eigene Frage und nicht `byId()` mit anderer Sprache: `byId()` fällt selbst zurück und
     * könnte deshalb nie «nichts» antworten. Hier wird genau das gebraucht — **steht da eine Zeile,
     * und was steht darin**. Bei einer namenlosen Kante steht keine, und die leere Zeichenkette, die
     * dann herauskommt, wird oben nie verglichen.*
     */
    private function standardName(int $relationId): string
    {
        global $wpdb;

        return (string) Query::value('Kantenname in der Standardsprache lesen', $wpdb->prepare(
            'SELECT t.text_name FROM ' . Schema::table('relations') . ' r'
            . ' JOIN ' . Schema::table('label_texts') . ' t'
            . ' ON t.label_id = r.label_id AND t.locale = %s AND t.number = %s'
            . ' WHERE r.id = %d',
            SettingsScreen::neutralLocale(),
            Label::BASE_NUMBER,
            $relationId
        ));
    }

    /**
     * ⚠️ **Die Id kommt aus dem `AUTO_INCREMENT` dieser Tabelle** (TASK-004) — dieselbe Zusage wie
     * bei {@see WpdbNodeRepository::add()}. *Id `0` heisst «vergib eine», jede andere bleibt.*
     */
    public function add(Relation $relation): Relation
    {
        global $wpdb;

        if ($relation->id === 0) {
            $wpdb->insert(
                Schema::table('relations'),
                [
                    'version'  => $relation->version,
                    'from_node_id'  => $relation->fromNodeId,
                    'to_node_id'    => $relation->toNodeId,
                    'kind'     => $relation->kind->value,
                    'sort_order' => $relation->sortOrder,
                    'hide'     => $relation->hide ? 1 : 0,
                    'multiplicity' => $relation->multiplicity->value,
                    'read_only'    => $relation->readOnly ? 1 : 0,
                    'is_unique'    => $relation->unique ? 1 : 0,
                    'created_by_group_id' => ActStamp::for('relations', 'created_by_group_id'),
                ],
                ['%d', '%d', '%d', '%s', '%d', '%d', '%s', '%d', '%d', '%d']
            );

            $relation = $relation->withAssignedId((int) $wpdb->insert_id);

            $this->writeName($relation, true);

            return $relation;
        }

        $wpdb->insert(
            Schema::table('relations'),
            [
                'id'       => $relation->id,
                'version'  => $relation->version,
                'from_node_id'  => $relation->fromNodeId,
                'to_node_id'    => $relation->toNodeId,
                'kind'     => $relation->kind->value,
                'sort_order' => $relation->sortOrder,
                'hide'     => $relation->hide ? 1 : 0,
                'multiplicity' => $relation->multiplicity->value,
                'read_only'    => $relation->readOnly ? 1 : 0,
                'is_unique'    => $relation->unique ? 1 : 0,
                'created_by_group_id' => ActStamp::for('relations', 'created_by_group_id'),
            ],
            ['%d', '%d', '%d', '%d', '%s', '%d', '%d', '%s', '%d', '%d', '%d']
        );

        $this->writeName($relation, true);

        return $relation;
    }

    public function save(Relation $relation, int $expectedVersion): void
    {
        global $wpdb;

        $arguments = [
            $relation->version,
            $relation->fromNodeId,
            $relation->toNodeId,
            $relation->kind->value,
            $relation->sortOrder,
            $relation->hide ? 1 : 0,
            // ⚠️ *Aus demselben Grund direkt hinter `hide`: `multiplicity = %s` steht dort im SQL
            // ([D-528](../../../docs/NewConcept/90-decision-log.md)).*
            $relation->multiplicity->value,
            // ⚠️ *Und dahinter `read_only` (Fassung 48, [D-714](../../../docs/NewConcept/90-decision-log.md)).*
            $relation->readOnly ? 1 : 0,
            $relation->unique ? 1 : 0,
        ];

        $arguments[] = $relation->id;
        $arguments[] = $expectedVersion;

        // The expected version rides in the WHERE, so the guard is the write itself rather
        // than a read followed by a hopeful update (P4c).
        // ⚠️ *Vor dem Schreiben in den Schatten ([D-536](../../../docs/NewConcept/90-decision-log.md)).*
        Shadow::keepOne('relations', $relation->id);

        $written = $wpdb->query(
            $wpdb->prepare(
                // ⚠️ *Das Parken steht hier nicht mehr* ([D-619](../../../docs/NewConcept/90-decision-log.md),
                // TASK-013): **eine geparkte Kante hat gar keine lebende Zeile** — sie steht im
                // Schatten. Siehe {@see self::park()}.
                'UPDATE ' . Schema::table('relations') . '
                 SET version = %d, from_node_id = %d, to_node_id = %d, kind = %s, sort_order = %d,
                     hide = %d,
                     multiplicity = %s,
                     read_only = %d,
                     is_unique = %d
                 WHERE id = %d AND version = %d',
                ...$arguments
            )
        );

        $this->writeName($relation);

        if ($written === 1) {
            return;
        }

        // MySQL reports 0 changed rows for a write that matched but altered nothing, so only
        // a version that actually moved on is a collision.
        $current = (int) Query::value('Version der Kante lesen', $wpdb->prepare(
            'SELECT version FROM ' . Schema::table('relations') . ' WHERE id = %d',
            $relation->id
        ));

        if ($current !== 0 && $current !== $expectedVersion) {
            throw ConcurrentChange::on($relation->id, $expectedVersion, $current);
        }
    }

    /**
     * @var array<string, array{at: string, byId: array<int, ?Relation>, owners: array<int, list<Relation>>, targets: array<int, list<Relation>>}> locale → the fields read in
     *      this request, by id and by owner
     *
     * ⚠️ *Revisionen-Seite 13.12. (4,95 s, 455 Abfragen): one record form asked the fields 142 times, each time for another handful
     * of ids or owners — the exact-text memory of {@see Query} never met the same statement twice. A field changes only with a write
     * to the model's shape ({@see Query::modelShapeWrites()}), so what was read stays until then; a locking read is not served here.*
     */
    private static array $gelesen = [];

    /** @return array{at: string, byId: array<int, ?Relation>, owners: array<int, list<Relation>>, targets: array<int, list<Relation>>} */
    private function memo(): array
    {
        $locale = $this->readLocale();
        $lauf   = Query::rememberingRun();

        // Only within one drawing run ({@see Query::remembering()}), like the exact-text memory: outside it every read asks the
        // database, and a new run starts empty — a guard writes through a second process this one does not see.
        $now = $lauf === null ? '' : $lauf . '|' . Query::modelShapeWrites();

        if ($now === '' || (self::$gelesen[$locale]['at'] ?? '') !== $now) {
            self::$gelesen[$locale] = ['at' => $now, 'byId' => [], 'owners' => [], 'targets' => []];
        }

        return self::$gelesen[$locale];
    }

    /** Forgets every field read in this request — for tests that change the tables behind the repository's back. */
    public static function forgetRead(): void
    {
        self::$gelesen = [];
    }

    public function byIds(array $relationIds): array
    {
        $relationIds = array_values(array_unique(array_map(intval(...), $relationIds)));

        if ($relationIds === []) {
            return [];
        }

        $memo   = $this->memo();
        $fehlt  = array_values(array_filter($relationIds, static fn (int $id): bool => ! array_key_exists($id, $memo['byId'])));
        $locale = $this->readLocale();

        if ($fehlt !== []) {
            $neu = $this->byIdsRead($fehlt);

            foreach ($fehlt as $id) {
                self::$gelesen[$locale]['byId'][$id] = $neu[$id] ?? null;
            }
        }

        $aus = [];

        // Keyed by id, in the order of the ids.
        foreach ($relationIds as $id) {
            $kante = self::$gelesen[$locale]['byId'][$id] ?? null;

            if ($kante !== null) {
                $aus[$id] = $kante;
            }
        }

        ksort($aus);

        return $aus;
    }

    /**
     * @param  list<int>            $relationIds
     * @return array<int, Relation>
     */
    private function byIdsRead(array $relationIds): array
    {
        global $wpdb;

        $places = implode(',', array_fill(0, count($relationIds), '%d'));
        $rows   = Query::rows('Kanten lesen', $wpdb->prepare(
            'SELECT ' . self::COLUMNS . self::fromRelations() . "WHERE r.id IN ({$places})",
            [...$this->nameArgs(), ...$relationIds]
        ));

        $aus = [];

        foreach ($rows ?: [] as $row) {
            $kante            = $this->hydrate($row);
            $aus[$kante->id] = $kante;
        }

        return $aus;
    }

    public function byId(int $relationId): ?Relation
    {
        return $this->byIds([$relationId])[$relationId] ?? null;
    }

    // ⚠️ **Hier standen die fünf Leser des Baumes** — `inheritanceRelationTo()`, `childRelationsOf()`,
    // `nextPositionUnder()`, `allInheritanceRelations()` und `reparentChildRelations()` (TASK-018,
    // [D-581](../../../docs/NewConcept/90-decision-log.md)). *Vererbung ist keine Kantenart mehr,
    // sondern `nodes.parent_node_id` mit `nodes.sort_order`; ihre Ablösung steht in
    // {@see WpdbNodeRepository}. **Damit fällt auch jede `kind <> inheritance`-Bedingung hier**:
    // eine lebende Zeile dieser Tabelle ist nie mehr eine Vererbung.*

    public function nextFieldPositionUnder(int $ownerId): int
    {
        global $wpdb;

        $highest = Query::value('naechste Stelle der Felder lesen', $wpdb->prepare(
            'SELECT MAX(sort_order) FROM ' . Schema::table('relations') . ' WHERE from_node_id = %d',
            $ownerId
        ));

        return $highest === null ? 0 : (int) $highest + 1;
    }

    public function fieldRelationsOf(array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }

        // The owners in the caller's order, each once — the first place an owner is named is its rank, as in the CASE below.
        $ids    = array_values(array_unique(array_map(intval(...), $ownerIds)));
        $memo   = $this->memo();
        $fehlt  = array_values(array_filter($ids, static fn (int $id): bool => ! isset($memo['owners'][$id])));
        $locale = $this->readLocale();

        if ($fehlt !== []) {
            $jeBesitzer = array_fill_keys($fehlt, []);

            foreach ($this->fieldRelationsRead($fehlt) as $kante) {
                $jeBesitzer[$kante->fromNodeId][] = $kante;
                self::$gelesen[$locale]['byId'][$kante->id] = $kante;
            }

            foreach ($jeBesitzer as $besitzer => $kanten) {
                self::$gelesen[$locale]['owners'][$besitzer] = $kanten;
            }
        }

        $aus = [];

        foreach ($ids as $besitzer) {
            array_push($aus, ...self::$gelesen[$locale]['owners'][$besitzer]);
        }

        return $aus;
    }

    /**
     * @param  list<int>      $ownerIds
     * @return list<Relation>
     */
    private function fieldRelationsRead(array $ownerIds): array
    {
        global $wpdb;

        // The id list is built from integers we cast ourselves, so it carries no user input —
        // but it is still assembled with placeholders rather than glued in (`CD-6`).
        $places = implode(',', array_fill(0, count($ownerIds), '%d'));

        // ⚠️ **Parked attributes are left out here**, because D-128 says a parked one is *hidden by
        // default in its owning node — a model full of ghost attributes is unreadable*. Whoever
        // wants to see them asks {@see parkedFieldRelationsOf()} instead, which is the *show
        // deleted* toggle rather than a second reading of the same query.
        //
        // ⚠️ *Seit [D-619](../../../docs/NewConcept/90-decision-log.md) braucht das keine Bedingung
        // mehr: **eine geparkte Kante steht im Schatten und nicht hier**. Die Auslassung ist die
        // Tabelle selbst.*
        // ⚠️ **Erst der Besitzer, dann seine Reihenfolge — und das war ein Fehler, den er gesehen hat**
        // (2026-09-06: *«auch scheint order nicht richtig zu funktionieren»*). *`sort_order` zählt **je
        // Besitzer** ab eins. Wer über mehrere Besitzer hinweg allein danach sortiert, **verzahnt sie**:
        // gemessen an seinem `Integer` trägt `Root` die Reihen 1, 2, 3 (`validator`, `read_only`,
        // `renderer`) und `Integer` ebenfalls 1, 2, 3 (`max`, `min`, `step`) — auf dem Schirm stand
        // abwechselnd eine geerbte und eine eigene Zeile.*
        //
        // ⚠️ **Die Reihenfolge der Besitzer ist die, in der der Aufrufer sie hereingibt** — bei der
        // Vererbungskette von fern nach nah ({@see FrameworkNodes::inheritanceOwnersOf()}). *Damit
        // steht jede Angabe dort, wo sie **erklärt** wurde
        // ([D-376](../../../docs/NewConcept/90-decision-log.md)): die geerbten zuerst, in der
        // Reihenfolge ihres Erklärers, die eigenen zuletzt.*
        $ids     = array_map(intval(...), $ownerIds);
        $rang    = 'CASE r.from_node_id';
        $ranglos = [];

        foreach ($ids as $stelle => $id) {
            $rang     .= ' WHEN %d THEN %d';
            $ranglos[] = $id;
            $ranglos[] = $stelle;
        }

        $rang .= ' ELSE ' . count($ids) . ' END';

        $rows = Query::rows('Feldkanten des Knotens lesen', $wpdb->prepare(
            'SELECT ' . self::COLUMNS . self::fromRelations() . "WHERE r.from_node_id IN ({$places})
             ORDER BY {$rang} ASC, r.sort_order ASC, r.id ASC",
            [...$this->nameArgs(), ...$ids, ...$ranglos]
        ));

        return array_map($this->hydrate(...), $rows ?: []);
    }

    /**
     * Every live field of every node in one read, by owner and order — the field list of the Feldkatalog migration
     * (konzept.md §8 M-b), so a caller does not read node after node. Parked fields stand in the shadow table and not here (D-619).
     *
     * @return list<Relation>
     */
    public function everyFieldRelation(): array
    {
        global $wpdb;

        $rows = Query::rows('Alle Feldkanten lesen', $wpdb->prepare(
            'SELECT ' . self::COLUMNS . self::fromRelations() . 'ORDER BY r.from_node_id ASC, r.sort_order ASC, r.id ASC',
            $this->nameArgs()
        ));

        return array_map($this->hydrate(...), $rows ?: []);
    }

    public function fieldRelationsTo(array $targetIds): array
    {
        if ($targetIds === []) {
            return [];
        }

        $ids    = array_values(array_unique(array_map(intval(...), $targetIds)));
        $memo   = $this->memo();
        $fehlt  = array_values(array_filter($ids, static fn (int $id): bool => ! isset($memo['targets'][$id])));
        $locale = $this->readLocale();

        if ($fehlt !== []) {
            $jeZiel = array_fill_keys($fehlt, []);

            foreach ($this->fieldRelationsToRead($fehlt) as $kante) {
                $jeZiel[$kante->toNodeId][] = $kante;
                self::$gelesen[$locale]['byId'][$kante->id] = $kante;
            }

            foreach ($jeZiel as $ziel => $kanten) {
                self::$gelesen[$locale]['targets'][$ziel] = $kanten;
            }
        }

        $aus = [];

        foreach ($ids as $ziel) {
            array_push($aus, ...self::$gelesen[$locale]['targets'][$ziel]);
        }

        // The order the statement gave: by owner, then the owner's order (see below).
        usort($aus, static fn (Relation $a, Relation $b): int => [$a->fromNodeId, $a->sortOrder, $a->id] <=> [$b->fromNodeId, $b->sortOrder, $b->id]);

        return $aus;
    }

    /**
     * @param  list<int>      $targetIds
     * @return list<Relation>
     */
    private function fieldRelationsToRead(array $targetIds): array
    {
        global $wpdb;

        $places = implode(',', array_fill(0, count($targetIds), '%d'));

        // ⚠️ **`to_node_id` and not `from_node_id` — that one word is the whole method** ([D-199]). *Ordered by
        // the owning node so the section reads as «who uses me», grouped, rather than as a pile of
        // relation ids.*
        $rows = Query::rows('Feldkanten auf das Ziel lesen', $wpdb->prepare(
            'SELECT ' . self::COLUMNS . self::fromRelations() . "WHERE r.to_node_id IN ({$places})
             ORDER BY r.from_node_id ASC, r.sort_order ASC, r.id ASC",
            [...$this->nameArgs(), ...array_map(intval(...), $targetIds)]
        ));

        return array_map($this->hydrate(...), $rows ?: []);
    }

    /**
     * @return list<Relation> The removed ones, for D-128's *show deleted*.
     *
     * ⚠️ **Aus dem Schatten gelesen, seit [D-619](../../../docs/NewConcept/90-decision-log.md).**
     * *Geparkt heisst jetzt: die Zeile steht in `relations_history` mit einer Änderungsgruppe und
     * hat lebend keine Entsprechung mehr. **Beide Hälften werden gebraucht** — ohne die zweite käme
     * eine zurückgeholte Kante doppelt zurück, einmal lebend und einmal als Geist.*
     */
    public function parkedFieldRelationsOf(array $ownerIds): array
    {
        global $wpdb;

        if ($ownerIds === []) {
            return [];
        }

        $places   = implode(',', array_fill(0, count($ownerIds), '%d'));
        $schatten = Schema::table('relations_history');
        $lebend   = Schema::table('relations');

        // ⚠️ *Der jüngste Schattenstand je Id — beim Parken wächst die Version nicht, aber eine Kante,
        // die schon einmal geparkt und zurückgeholt wurde, hat mehrere.*
        $rows = Query::rows('geparkte Feldkanten aus dem Schatten lesen', $wpdb->prepare(
            "SELECT h.id, h.version, h.from_node_id, h.to_node_id, h.kind, h.name, h.sort_order,
                    h.parked_by_group_id, h.hide, h.multiplicity, h.read_only, h.is_unique
             FROM {$schatten} h
             INNER JOIN (
                 SELECT id, MAX(version) AS version FROM {$schatten}
                 WHERE from_node_id IN ({$places}) AND parked_by_group_id IS NOT NULL
                 GROUP BY id
             ) neuste ON neuste.id = h.id AND neuste.version = h.version
             WHERE h.parked_by_group_id IS NOT NULL
               AND h.kind <> %s
               AND NOT EXISTS (SELECT 1 FROM {$lebend} l WHERE l.id = h.id)
             ORDER BY h.sort_order ASC, h.id ASC",
            [...array_map(intval(...), $ownerIds), self::RETIRED_INHERITANCE_KIND]
        ));

        return array_map($this->hydrate(...), $rows ?: []);
    }

    /**
     * Eine Kante parken — **sie und ihre Wertzeilen wandern in den Schatten**.
     *
     * ⚠️ **[D-619](../../../docs/NewConcept/90-decision-log.md), sein Wort auf drei vorgelegte Wege:**
     * *«1»* — mitwandern. *«Stehenbleiben» hiesse Wertzeilen ohne ihre Kante, und das ist derselbe
     * Schaden, den `id-space-check` seit Wochen als «Datensatz ohne Knoten» meldet.*
     *
     * ```mermaid
     * flowchart LR
     *   K["relations · die Kante"] --> H[("relations_history · mit Gruppe")]
     *   W["relation_records · ihre Werte"] --> V[("relation_records_history")]
     *   H --> Z["lebend gelöscht — eine Gruppe, ein Akt"]
     * ```
     *
     * ⚠️ **Parken ist kein Löschen** ([D-604](../../../docs/NewConcept/90-decision-log.md)): der
     * Schatten hält alles, und {@see self::unpark()} ist die Umkehrung und keine zweite Mechanik.
     */
    public function park(int $relationId, int $changeGroupId): void
    {
        global $wpdb;

        // 1 · Die Kante in den Schatten, dort mit der Gruppe gestempelt.
        Shadow::keepOne('relations', $relationId, true);

        Query::run('Parkgruppe im Schatten vermerken', $wpdb->prepare(
            'UPDATE ' . Schema::table('relations_history') . '
             SET parked_by_group_id = %d
             WHERE id = %d AND version = (SELECT * FROM (SELECT MAX(version) FROM '
                . Schema::table('relations_history') . ' WHERE id = %d) AS neuste)',
            $changeGroupId,
            $relationId,
            $relationId
        ));

        // 2 · Die Wertzeilen der Kante gehen denselben Weg — **eine Gruppe, ein Akt**.
        Shadow::keep('relation_records', 'relation_id = %d', [$relationId], true);

        // ⚠️ **Und sie tragen dieselbe Gruppe wie die Kante** (Fassung 40, `INF-062`,
        // [D-676](../../../docs/NewConcept/90-decision-log.md)). *Ohne diese Zeile ist im Schatten
        // nicht zu sehen, **welche** Wertzeile das Parken mitgenommen hat: eine, die der Benutzer
        // vorher geleert hatte, trägt dort dasselbe `deleted = 1`, und
        // {@see self::unparkValues()} belebte darum beide wieder. **Gemessen am 2026-09-07 auf
        // eigener Wiese:** `put` → `clear` → `put` → parken → zurückholen ergab **zwei** lebende
        // Wertzeilen statt einer; mit dieser Zeile ist es genau eine.*
        //
        // ⚠️ **Vor dem Löschen der lebenden Zeilen, und das ist die ganze Vorsicht:** *die
        // Verbindung sagt «genau die Zeilen, die es jetzt noch lebend gibt». Nach dem `DELETE`
        // gäbe es nichts mehr zu verbinden.*
        Query::run('Parkgruppe an den Wertzeilen vermerken', $wpdb->prepare(
            'UPDATE ' . Schema::table('relation_records_history') . ' h
             INNER JOIN ' . Schema::table('relation_records') . ' l ON l.id = h.id AND l.version = h.version
             SET h.parked_by_group_id = %d
             WHERE l.relation_id = %d',
            $changeGroupId,
            $relationId
        ));

        TileCounts::forget(TileCounts::MODEL);

        Query::run('Wertzeilen der geparkten Kante entfernen', $wpdb->prepare(
            'DELETE FROM ' . Schema::table('relation_records') . ' WHERE relation_id = %d',
            $relationId
        ));

        // 3 · Und erst jetzt die lebende Zeile.
        // ⚠️ **Die Einstellungen an der Kante gehen mit in den Schatten** — sein Fund am 2026-09-12 beim Schieben des Weg-Feldes
        // «Path»: *«Cannot delete or update a parent row: a foreign key constraint fails (settings_value … relation_id)»*. Eine Kante
        // mit Einstellungen an ihrer Stelle liess sich nie parken; erst ein Schalter am Weg-Feld hat es gezeigt. Zurück kommen sie
        // mit der Kante ({@see self::unparkSettings()}).
        // ⚠️ *Und die Einstellungen, die das Feld als Wert nennen (`wert_kante_id`, etwa `summary_fields`) — gemessen am 2026-11-02 an
        // der LED-Farbe: «Cannot delete or update a parent row … settings_value». Sie gehen mit in den Schatten und kommen mit zurück.*
        Shadow::keep('settings_value', 'relation_id = %d OR wert_kante_id = %d', [$relationId, $relationId], true);

        Query::run('Einstellungen der geparkten Kante entfernen', $wpdb->prepare(
            'DELETE FROM ' . Schema::table('settings_value') . ' WHERE relation_id = %d OR wert_kante_id = %d',
            $relationId,
            $relationId
        ));

        Query::run('geparkte Kante lebend entfernen', $wpdb->prepare(
            'DELETE FROM ' . Schema::table('relations') . ' WHERE id = %d',
            $relationId
        ));
    }
    public function handOverSettingReferences(int $fromRelationId, int $toRelationId): void
    {
        global $wpdb;

        // *Der alte Stand in den Schatten, dann vorwärts geschrieben (D-172) — zurückzunehmen wie jede Änderung.*
        Shadow::keep('settings_value', 'wert_kante_id = %d', [$fromRelationId]);

        Query::run('Feldverweise in Einstellungen übergeben', $wpdb->prepare(
            'UPDATE ' . Schema::table('settings_value') . ' SET wert_kante_id = %d, version = version + 1 WHERE wert_kante_id = %d',
            $toRelationId,
            $fromRelationId
        ));
    }

    /**
     * Die Einstellungen einer geparkten Kante zurückholen — die Zeilen, die beim Parken in den Schatten gingen.
     *
     * ⚠️ *Der Schatten der Einstellungen kennt keine Parkgruppe; was zählt, ist der Augenblick: nur Zeilen, die nicht früher
     * als die Kante selbst archiviert wurden. Eine Zeile, die jemand vor dem Parken gelöscht hat, ist älter und bleibt fort.*
     */
    private function unparkSettings(int $relationId, string $archivedAt): void
    {
        global $wpdb;

        $schatten = Schema::table('settings_value_history');
        $lebend   = Schema::table('settings_value');

        if (Schema::tableMissing($schatten)) {
            return;
        }

        $zeilen = Query::rows('Einstellungen der geparkten Kante suchen', $wpdb->prepare(
            "SELECT h.* FROM {$schatten} h
             INNER JOIN (
                 SELECT id, MAX(version) AS version FROM {$schatten} WHERE relation_id = %d OR wert_kante_id = %d GROUP BY id
             ) neuste ON neuste.id = h.id AND neuste.version = h.version
             WHERE (h.relation_id = %d OR h.wert_kante_id = %d) AND h.deleted = 1 AND h.archived_at >= %s
               AND NOT EXISTS (SELECT 1 FROM {$lebend} l WHERE l.id = h.id)",
            $relationId,
            $relationId,
            $relationId,
            $relationId,
            $archivedAt
        ));

        foreach ($zeilen as $zeile) {
            $spalten = [];

            foreach ($zeile as $name => $wert) {
                if (in_array($name, Schema::SHADOW_ONLY, true)) {
                    continue;
                }

                $spalten[$name] = $wert;
            }

            $spalten['version'] = (int) $zeile['version'] + 1;
            // *Zurückgeholt ist angelegt: das Undo dieses Akts parkt sie wieder (D-1410).*
            $spalten['created_by_group_id'] = ActStamp::for('settings_value', 'created_by_group_id');

            $wpdb->insert($lebend, $spalten, array_fill(0, count($spalten), '%s'));

            if ($wpdb->last_error !== '') {
                throw new \RuntimeException('Eine Einstellung der geparkten Kante liess sich nicht zurückholen: ' . $wpdb->last_error);
            }
        }
    }
    /**
     * Eine geparkte Kante zurückholen — **mit ihren Wertzeilen**, in umgekehrter Reihenfolge.
     *
     * ⚠️ *Vorwärts geschrieben und nicht zurückgespult ([D-172](../../../docs/NewConcept/90-decision-log.md)):
     * die Version zählt weiter, der Schatten wird nicht kürzer.*
     *
     * @return Relation|null `null`, wenn dort nichts geparkt liegt.
     */
    public function unpark(int $relationId): ?Relation
    {
        global $wpdb;

        $schatten = Schema::table('relations_history');

        $zeile = Query::row('geparkte Kante im Schatten suchen', $wpdb->prepare(
            "SELECT * FROM {$schatten}
             WHERE id = %d AND parked_by_group_id IS NOT NULL
             ORDER BY version DESC LIMIT 1",
            $relationId
        ));

        if ($zeile === null) {
            return null;
        }

        $lebt = Query::value('lebt die Kante schon wieder', $wpdb->prepare(
            'SELECT id FROM ' . Schema::table('relations') . ' WHERE id = %d',
            $relationId
        ));

        if ($lebt !== null) {
            return $this->byId($relationId);
        }

        $spalten = [];

        foreach ($zeile as $name => $wert) {
            // ⚠️ *`parked_by_group_id` bleibt im Schatten stehen — dort ist sie die Aussage «hier
            // wurde geparkt». Lebend gibt es die Spalte seit TASK-013 nicht mehr, und
            // {@see Schema::SHADOW_ONLY_IN} ist die eine Stelle, die das sagt.*
            if (in_array($name, [...Schema::SHADOW_ONLY, ...(Schema::SHADOW_ONLY_IN['relations_history'] ?? [])], true)) {
                continue;
            }

            $spalten[$name] = $wert;
        }

        $spalten['version'] = (int) $zeile['version'] + 1;
        // *Zurückgeholt ist angelegt: das Undo dieses Akts parkt sie wieder (D-1410).*
        $spalten['created_by_group_id'] = ActStamp::for('relations', 'created_by_group_id');

        $wpdb->insert(Schema::table('relations'), $spalten, array_fill(0, count($spalten), '%s'));

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Die geparkte Kante liess sich nicht zurückholen: ' . $wpdb->last_error);
        }

        // ⚠️ **Der Name kommt aus dem Schatten zurueck in die Beschriftungen** (TASK-019,
        // [D-580](../../../docs/NewConcept/90-decision-log.md)). *Lebend gibt es die Spalte nicht mehr,
        // im Schatten schon — sie wird darum oben uebersprungen, und **ohne diese Zeile kaeme eine
        // zurueckgeholte Kante namenlos wieder**.*
        // ⚠️ *Eine namenlose Kante bleibt namenlos — `renamedTo('')` waere ein Fehler und nicht ein
        // leerer Name.*
        $ausDemSchatten = (string) ($zeile['name'] ?? '');
        $zurueck        = $ausDemSchatten === '' ? null : $this->byId($relationId);

        // ⚠️ *Und zwar in die **Standardsprache**, gleich welche oben gewählt ist (TASK-065): der Name
        // im Schatten ist der, der einmal der Boden der Rückfallkette war, und ein Zurückholen ist
        // ein Anlegen und keine Übersetzung.*
        if ($zurueck !== null) {
            $this->writeName($zurueck->renamedTo($ausDemSchatten), true);
        }

        // ⚠️ **Mit der Gruppe, mit der geparkt wurde** (`INF-062`,
        // [D-676](../../../docs/NewConcept/90-decision-log.md)): *sie ist die Klammer, und ohne sie
        // käme jede je gelöschte Wertzeile mit zurück.*
        $this->unparkValues($relationId, (int) ($zeile['parked_by_group_id'] ?? 0));
        $this->unparkSettings($relationId, (string) ($zeile['archived_at'] ?? ''));

        return $this->byId($relationId);
    }

    /**
     * Die Wertzeilen einer zurückgeholten Kante wieder lebend hinstellen.
     *
     * ⚠️ *Der jüngste Schattenstand je Wertzeile, und nur der als gelöscht markierte — eine Zeile,
     * die es lebend noch gibt, wird nicht ein zweites Mal eingefügt.*
     *
     * ⚠️ **Und nur, was **beim Parken** lebendig war** (Fassung 40, `INF-062`,
     * [D-676](../../../docs/NewConcept/90-decision-log.md)): *gefragt wird die Parkgruppe, nicht
     * `deleted`. **Ein Wert, den der Benutzer vorher geleert hat, bleibt geleert** — das
     * Zurückholen einer Kante ist die Umkehrung des Parkens und nicht die des ganzen Lebenslaufs.*
     *
     * ⚠️ *Eine Kante, die vor Fassung 40 geparkt wurde, trägt an ihren Schattenwertzeilen keine
     * Gruppe und kommt darum ohne sie zurück. **Gemessen am 2026-09-07 kostet das nichts:** die 24
     * Schattenwertzeilen der 487 geparkten Kanten sind alle vor der Parkzeit ihrer Kante archiviert
     * worden, waren zum Parken also längst gelöscht.*
     */
    private function unparkValues(int $relationId, int $changeGroupId): void
    {
        if ($changeGroupId === 0) {
            return;
        }

        global $wpdb;

        $schatten = Schema::table('relation_records_history');
        $lebend   = Schema::table('relation_records');

        $zeilen = Query::rows('Wertzeilen der geparkten Kante suchen', $wpdb->prepare(
            "SELECT h.* FROM {$schatten} h
             INNER JOIN (
                 SELECT id, MAX(version) AS version FROM {$schatten} WHERE relation_id = %d GROUP BY id
             ) neuste ON neuste.id = h.id AND neuste.version = h.version
             WHERE h.relation_id = %d AND h.deleted = 1 AND h.parked_by_group_id = %d
               AND NOT EXISTS (SELECT 1 FROM {$lebend} l WHERE l.id = h.id)",
            $relationId,
            $relationId,
            $changeGroupId
        ));

        foreach ($zeilen as $zeile) {
            $spalten = [];

            foreach ($zeile as $name => $wert) {
                // ⚠️ *`path` bleibt im Schatten stehen — lebend gibt es die Spalte seit Fassung 39
                // nicht mehr (TASK-002), und {@see Schema::SHADOW_ONLY_IN} ist die eine Stelle, die
                // das sagt. **Dieselbe Auslassung wie eine Ebene höher bei `parked_by_group_id`.***
                if (in_array($name, [...Schema::SHADOW_ONLY, ...(Schema::SHADOW_ONLY_IN['relation_records_history'] ?? [])], true)) {
                    continue;
                }

                $spalten[$name] = $wert;
            }

            $spalten['version'] = (int) $zeile['version'] + 1;
            // *Zurückgeholt ist angelegt: das Undo dieses Akts parkt sie wieder (D-1410).*
            $spalten['created_by_group_id'] = ActStamp::for('relation_records', 'created_by_group_id');

            $wpdb->insert($lebend, $spalten, array_fill(0, count($spalten), '%s'));

            if ($wpdb->last_error !== '') {
                throw new \RuntimeException(
                    'Eine Wertzeile der geparkten Kante liess sich nicht zurückholen: ' . $wpdb->last_error
                );
            }
        }
    }

    /**
     * Every relation with one end on any of these nodes — both ends, every kind.
     *
     * ⚠️ *One statement for the whole set, because a purge over forty parked nodes must not be forty
     * queries (`CD-7`). Ids are cast here, so nothing user-written reaches the SQL, and placeholders
     * are used anyway (`CD-6`).*
     */
    public function relationsTouching(array $nodeIds): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_map(intval(...), $nodeIds)));

        if ($ids === []) {
            return [];
        }

        $places = implode(",", array_fill(0, count($ids), "%d"));

        $rows = Query::rows('Kanten am Knoten lesen', $wpdb->prepare(
            'SELECT ' . self::COLUMNS . self::fromRelations()
                . "WHERE r.from_node_id IN ({$places}) OR r.to_node_id IN ({$places})",
            ...[...$this->nameArgs(), ...$ids, ...$ids]
        ));

        return array_map($this->hydrate(...), $rows ?: []);
    }

    public function purgeRelationsTouching(int $nodeId): void
    {
        global $wpdb;

        // ⚠️ *Erst in den Schatten ([D-536](../../../docs/NewConcept/90-decision-log.md)): eine Kante,
        // die verschwindet, nimmt sonst mit, **warum** sie da war.*
        Shadow::keep('relations', 'from_node_id = %d OR to_node_id = %d', [$nodeId, $nodeId], true);

        // ⚠️ **Die Beschriftungen gehen mit** (TASK-019, [D-580](../../../docs/NewConcept/90-decision-log.md)):
        // *eine Kante mit Namen hat seither eine Beschriftungszeile, und eine, auf die niemand mehr
        // zeigt, ist eine Waise. **Der Schatten behält den Namen** — dort ist er eingefrorene
        // Geschichte ([D-065](../../../docs/NewConcept/90-decision-log.md)).*
        $labelIds = array_values(array_filter(array_map(intval(...), Query::column(
            'Beschriftungen der weggeraeumten Kanten lesen',
            $wpdb->prepare(
                'SELECT label_id FROM ' . Schema::table('relations') . ' WHERE from_node_id = %d OR to_node_id = %d',
                $nodeId,
                $nodeId
            )
        ))));

        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Schema::table('relations') . ' WHERE from_node_id = %d OR to_node_id = %d',
            $nodeId,
            $nodeId
        ));

        if ($labelIds !== []) {
            $slots = implode(',', array_fill(0, count($labelIds), '%d'));

            $wpdb->query($wpdb->prepare(
                'DELETE FROM ' . Schema::table('label_texts') . " WHERE label_id IN ({$slots})",
                ...$labelIds
            ));

            $wpdb->query($wpdb->prepare(
                'DELETE FROM ' . Schema::table('labels') . " WHERE id IN ({$slots})",
                ...$labelIds
            ));
        }
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): Relation
    {
        return Relation::fromStorage(
            (int) $row['id'],
            (int) $row['version'],
            (int) $row['from_node_id'],
            (int) $row['to_node_id'],
            (string) $row['kind'],
            (string) $row['name'],
            (int) $row['sort_order'],
            isset($row['parked_by_group_id']) ? (int) $row['parked_by_group_id'] : null,
            (bool) ($row['hide'] ?? false),
            (string) ($row['multiplicity'] ?? '1..1'),
            (bool) ($row['read_only'] ?? false),
            (bool) ($row['is_unique'] ?? false),
        );
    }
}
