<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Addon\CalculationOperation;
use Taxmod\Core\Addon\CalculationStep;
use Taxmod\Core\Addon\ChosenAddon;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\RelationKind;
use Taxmod\Core\Model\RelationRecord;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Repository\FrameworkNodes;
use Taxmod\Core\Repository\NodeRepository;
use Taxmod\Core\Repository\RecordRepository;
use Taxmod\Core\Repository\RelationRepository;
use Taxmod\Core\Repository\TypeNodes;

/**
 * Schreibt die gerechneten Felder neu — nach jeder Änderung an einem Satz oder an einem seiner Teile
 * ([D-1022](../../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ *Gespeichert, nicht beim Lesen gerechnet: so lesen Maske, Block, `read-node`, Filter und die Module den Wert wie jeden anderen —
 * derselbe Weg wie die Zusammenfassung ([D-885](../../../docs/NewConcept/90-decision-log.md), {@see SummaryWriter}) und wie
 * [D-140](../../../docs/NewConcept/90-decision-log.md) es für Rechnungen über Felder desselben Satzes vorsah.*
 *
 * ```mermaid
 * flowchart LR
 *   W["Wert geschrieben"] --> H["Halter gesucht: der Teil meldet seinen Satz"]
 *   H --> S["Rechenschritte der Kanten am Knoten des Satzes"]
 *   S --> R["0 + a + b ÷ c, in Zehntausendsteln"]
 *   R --> E["geschrieben, nur wenn es sich ändert; nicht rechenbar heisst leer"]
 * ```
 *
 * *Ein Betrag mit Einheit (Einheitenwert) rechnet mit seiner Zahl; das Ergebnis bekommt Einheit, Präfix und Kurs des ersten Summanden
 * (`+`, `−`) mit Einheit, ohne einen solchen des ersten Faktors. Stehen zwei Summanden in verschiedenen Einheiten, ist das Feld nicht
 * rechenbar und bleibt leer — umgerechnet wird nicht. Ein Faktor (`×`, `÷`) skaliert nur: «÷ Anzahl» in Stück teilt Euro (D-1669).*
 */
final class CalculationWriter
{
    /** Wie viele Stufen nach oben ein Teil seinen Satz meldet — wie bei {@see SummaryWriter}. */
    private const STUFEN = 3;

    /** Zehntausendstel, wie der Import Beträge schreibt ({@see \Taxmod\Core\Import\Money}). */
    private const SCALE = 10000;

    /** Wie viele Verweis-Stufen ein Lauf weiterrechnet (Kauf → Posten → …), [D-1627](../../../docs/NewConcept/90-decision-log.md). */
    private const VERWEIS_STUFEN = 3;

    /** @var array<int, Node|null> Knoten → wie dieser Lauf ihn gelesen hat (ein Lauf ändert keinen Knoten). */
    private array $knotenMerk = [];

    /** @var array<int, int> Satz → Knoten, wie dieser Lauf sie gelesen hat. */
    private array $gelesenerKnoten = [];

    public function __construct(
        private readonly RecordRepository $records,
        private readonly RelationRepository $relations,
        private readonly NodeRepository $nodes,
        private readonly FrameworkNodes $framework,
        private readonly TypeNodes $typeNodes,
        private readonly SettingsResolver $resolver,
        private readonly DataEntry $data,
        /** Die versteckte Kante `kurs` am Einheitenwert ([D-966](../../../docs/NewConcept/90-decision-log.md)) — sie ist keine Zahl, mit der gerechnet wird. */
        private readonly ?int $rateFieldId = null,
        /**
         * Die Zielknoten aller Kanten, über die ein Rechenschritt liest ([D-1627](../../../docs/NewConcept/90-decision-log.md)) — an der
         * Kante in derselben Anweisung gelesen wie «Vertraulich», damit ein Speichern keine Abfrage mehr stellt (Prüftor 01.12.,
         * save-record-reads-check). Ohne ihn fragt der Schreiber den Auflöser.
         *
         * @var (\Closure(): list<int>)|null
         */
        private readonly ?\Closure $viaTargets = null,
        /**
         * D-1629: the edges a backward step sums over, with their from node — read with {@see self::$viaTargets}. Without it the writer
         * asks the resolver.
         *
         * @var (\Closure(): array<int, int>)|null
         */
        private readonly ?\Closure $fromEdges = null,
        /**
         * Stage 2.0 item B17 (D-1770): the conversions of unit and prefix nodes, node → factor, offset and quantity — summands in
         * different units of one quantity meet over its reference unit. Without it two units stay not reckonable.
         *
         * @var (\Closure(list<int>): array<int, array{factor: string, offset: string, quantity?: int, reference?: bool}>)|null
         */
        private readonly ?\Closure $conversions = null,
    ) {
    }

    /** @var array<int, array{factor: string, offset: string, quantity?: int, reference?: bool}|false> */
    private array $conversionCache = [];

    /**
     * Stage 2.0 item B17 (D-1770): a part's way to its quantity's reference unit — value × factor + offset, the prefix first. `null`
     * where one of its nodes has no conversion or the unit names no quantity.
     *
     * @param  array<int, list<RelationRecord>> $teile
     * @return array{quantity: int, factor: float, offset: float}|null
     */
    private function zurBezugseinheit(int $teilId, array $teile): ?array
    {
        if ($this->conversions === null) {
            return null;
        }

        $knoten = [];

        foreach ($teile[$teilId] ?? [] as $zeile) {
            if ($zeile->relationId !== $this->rateFieldId && $zeile->locale === '' && $zeile->value->reference !== null && $zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Node) {
                $knoten[] = (int) $zeile->value->reference;
            }
        }

        $fehlen = array_values(array_filter($knoten, fn (int $id): bool => ! isset($this->conversionCache[$id])));

        if ($fehlen !== []) {
            $gelesen = ($this->conversions)($fehlen);

            foreach ($fehlen as $id) {
                $this->conversionCache[$id] = $gelesen[$id] ?? false;
            }
        }

        $menge = null;
        $faktor = 1.0;
        $offset = 0.0;

        foreach ($knoten as $id) {
            $c = $this->conversionCache[$id];

            if ($c === false) {
                return null;
            }

            $faktor *= (float) $c['factor'];

            if (isset($c['quantity'])) {
                $menge = (int) $c['quantity'];
                $offset = (float) $c['offset'];
            }
        }

        return $menge === null ? null : ['quantity' => $menge, 'factor' => $faktor, 'offset' => $offset];
    }

    /**
     * Die Rechenschritte einer Kante, in ihrer Reihenfolge — leer heisst: das Feld wird eingegeben, nicht gerechnet.
     *
     * ⚠️ *Nur Schritte **an der Kante** zählen: ein Schritt nennt Felder des Knotens, von dem die Kante ausgeht, und am Zieltyp
     * (Einheitenwert, Zahl) hätte er keine.*
     *
     * @return list<array{0: CalculationOperation, 1: int}>
     */
    public function stepsOf(Relation $relation): array
    {
        if ($relation->isSetting() || $relation->kind === RelationKind::Aggregation) {
            return [];
        }

        $ziel = $this->nodes->find($relation->toNodeId);

        if ($ziel === null) {
            return [];
        }

        $schritte = [];

        foreach ($this->resolver->addonsAt($ziel, $relation) as $gewaehlt) {
            $schritt = $this->schritt($gewaehlt);

            if ($schritt !== null) {
                $schritte[] = $schritt;
            }
        }

        return $schritte;
    }

    /**
     * Die gerechneten Felder dieser Sätze und ihrer Besitzer neu schreiben.
     *
     * @param  list<int> $recordIds
     * @return int Wie viele Felder sich geändert haben.
     */
    public function refresh(array $recordIds): int
    {
        $gesehen = [];

        return $this->refreshStufe($recordIds, 0, $gesehen);
    }

    /**
     * Eine Stufe: die Sätze selbst, dann die Sätze, deren Rechenschritt über einen Verweis auf sie liest ([D-1627](../../../docs/NewConcept/90-decision-log.md)).
     *
     * ```mermaid
     * flowchart LR
     *   K["Kauf geändert"] --> E["Einstandspreis gerechnet"]
     *   E --> V["Verweiser mit Schritt via «Kauf»"]
     *   V --> P["Posten: Wert je Stück neu"]
     *   P --> W["deren Verweiser, bis VERWEIS_STUFEN"]
     * ```
     *
     * @param list<int>        $recordIds
     * @param array<int, true> $gesehen   Sätze, die in diesem Lauf schon gerechnet wurden — ein Kreis endet hier.
     */
    private function refreshStufe(array $recordIds, int $stufe, array &$gesehen): int
    {
        $betroffen = array_values(array_filter($this->mitBesitzern($recordIds), static fn (int $id): bool => ! isset($gesehen[$id])));

        if ($betroffen === []) {
            return 0;
        }

        foreach ($betroffen as $id) {
            $gesehen[$id] = true;
        }

        $geaendert = $this->rechneSaetze($betroffen);

        if ($stufe + 1 >= self::VERWEIS_STUFEN) {
            return $geaendert;
        }

        $weiter = [...$this->verweiserMitVia($this->amZielEinesVia($betroffen)), ...$this->zieleUeberFrom($betroffen)];
        // Material 141433 (Stefan 30.12., «Wert» 94 € for 40 × 0,235 €): a receipt converting packs writes the purchase and creates
        // its lot in one act — both reckoned in this stage, the lot from the values read before it, so from the purchase's old
        // Einstandspreis (2,35 € per pack). A referrer reckoned in this very stage is reckoned once more in the next when this stage
        // changed a value; one seen in an earlier stage still ends a circle.
        $nochmal   = $geaendert > 0 ? array_fill_keys($betroffen, true) : [];
        $verweiser = array_values(array_unique(array_filter($weiter, static fn (int $id): bool => ! isset($gesehen[$id]) || isset($nochmal[$id]))));

        foreach ($verweiser as $id) {
            unset($gesehen[$id]);
        }

        return $verweiser === [] ? $geaendert : $geaendert + $this->refreshStufe($verweiser, $stufe + 1, $gesehen);
    }

    /**
     * D-1629: the records these point at through an edge a backward step sums over — their sum changed with these. Asked only for records
     * at the from node of such an edge (`CD-7`: an ordinary save keeps its reads); one query for their values.
     *
     * ⚠️ *A deleted record no longer says where it pointed; its target is reckoned again at its next own write.*
     *
     * @param  list<int> $recordIds
     * @return list<int>
     */
    private function zieleUeberFrom(array $recordIds): array
    {
        if ($this->fromEdges !== null) {
            $kanten = ($this->fromEdges)();
        } else {
            $kanten = [];

            foreach ($this->resolver->calculationFromRelations() as $kante) {
                $kanten[$kante->id] = $kante->fromNodeId;
            }
        }

        if ($kanten === [] || $recordIds === []) {
            return [];
        }

        $fehlt = array_values(array_diff($recordIds, array_keys($this->gelesenerKnoten)));

        foreach ($fehlt === [] ? [] : $this->records->byIds($fehlt) as $satz) {
            $this->gelesenerKnoten[$satz->id] = $satz->nodeId;
        }

        $vonKnoten = array_fill_keys(array_values($kanten), true);
        $dort = [];

        foreach ($recordIds as $id) {
            $knoten = isset($this->gelesenerKnoten[$id]) ? $this->nodes->find($this->gelesenerKnoten[$id]) : null;

            if ($knoten !== null && array_intersect_key($vonKnoten, array_flip([$knoten->id, ...$knoten->ancestorIds()])) !== []) {
                $dort[] = $id;
            }
        }

        if ($dort === []) {
            return [];
        }

        $ziele = [];

        foreach ($this->records->valuesOfMany($dort) as $zeilen) {
            foreach ($zeilen as $zeile) {
                if (isset($kanten[$zeile->relationId]) && $zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $zeile->value->reference !== null) {
                    $ziele[$zeile->value->reference] = true;
                }
            }
        }

        return array_map('intval', array_keys($ziele));
    }

    /**
     * Nur die Sätze, die am Ziel einer Kante liegen, über die ein Rechenschritt liest — die anderen kann kein Verweiser lesen, und für
     * sie wird nicht nach Verweisern gefragt (`CD-7`: ein gewöhnliches Speichern bleibt bei seinen Abfragen).
     *
     * @param  list<int> $recordIds
     * @return list<int>
     */
    private function amZielEinesVia(array $recordIds): array
    {
        $ziele = [];

        if ($this->viaTargets !== null) {
            $ziele = array_fill_keys(($this->viaTargets)(), true);
        } else {
            foreach ($this->resolver->calculationViaRelations() as $kante) {
                $ziele[$kante->toNodeId] = true;
            }
        }

        if ($ziele === [] || $recordIds === []) {
            return [];
        }

        // *Der Knoten je Satz steht schon aus dem Rechnen fest — nicht noch einmal lesen.*
        $fehlt = array_values(array_diff($recordIds, array_keys($this->gelesenerKnoten)));

        foreach ($fehlt === [] ? [] : $this->records->byIds($fehlt) as $satz) {
            $this->gelesenerKnoten[$satz->id] = $satz->nodeId;
        }

        $aus = [];

        foreach ($recordIds as $id) {
            $knotenId = $this->gelesenerKnoten[$id] ?? null;
            $knoten   = $knotenId === null ? null : ($this->knotenMerk[$knotenId] ??= $this->nodes->find($knotenId));

            if ($knoten !== null && array_intersect_key($ziele, array_flip([$knoten->id, ...$knoten->ancestorIds()])) !== []) {
                $aus[] = $id;
            }
        }

        return $aus;
    }

    /**
     * Die Sätze, die auf einen dieser Sätze zeigen, und zwar über genau die Kante, über die ein Rechenschritt an ihrem Knoten liest.
     *
     * ⚠️ *Vorher (D-1393) rechnete ein solcher Satz erst bei seinem nächsten eigenen Schreiben nach — ein später im Kauf nachgetragener
     * Preis kam am Posten nie an (Stefan 01.12.).*
     *
     * @param  list<int> $recordIds
     * @return list<int>
     */
    private function verweiserMitVia(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        $kantenJeSatz = [];

        foreach ($this->records->referrersOfMany($recordIds) as $zeilen) {
            foreach ($zeilen as $zeile) {
                $kantenJeSatz[$zeile->recordId][$zeile->relationId] = true;
            }
        }

        if ($kantenJeSatz === []) {
            return [];
        }

        $viaJeKnoten = [];
        $aus         = [];

        foreach ($this->records->byIds(array_keys($kantenJeSatz)) as $satz) {
            if (! array_key_exists($satz->nodeId, $viaJeKnoten)) {
                $knoten = $this->nodes->find($satz->nodeId);
                $via    = [];

                foreach ($knoten === null ? [] : $this->formelnAn($knoten) as ['steps' => $schritte]) {
                    foreach ($schritte as $schritt) {
                        if (isset($schritt[2])) {
                            $via[$schritt[2]] = true;
                        }
                    }
                }

                $viaJeKnoten[$satz->nodeId] = $via;
            }

            if (array_intersect_key($kantenJeSatz[$satz->id] ?? [], $viaJeKnoten[$satz->nodeId]) !== []) {
                $aus[] = $satz->id;
            }
        }

        return $aus;
    }

    /**
     * Die gerechneten Felder genau dieser Sätze neu schreiben.
     *
     * @param list<int> $betroffen
     */
    private function rechneSaetze(array $betroffen): int
    {

        $knotenJeSatz = [];

        foreach ($this->records->byIds($betroffen) as $satz) {
            $knotenJeSatz[$satz->id] = $satz->nodeId;
        }

        $this->gelesenerKnoten = $knotenJeSatz + $this->gelesenerKnoten;

        // *Je Knoten einmal fragen, welche Felder gerechnet werden (`CD-7`).*
        $formelnJeKnoten = [];

        foreach (array_unique(array_values($knotenJeSatz)) as $knotenId) {
            $knoten = $this->nodes->find($knotenId);

            if ($knoten !== null) {
                $formelnJeKnoten[$knotenId] = $this->formelnAn($knoten);
            }
        }

        $saetze = array_keys(array_filter($knotenJeSatz, static fn (int $knotenId): bool => ($formelnJeKnoten[$knotenId] ?? []) !== []));

        if ($saetze === []) {
            return 0;
        }

        $werte = $this->records->valuesOfMany($saetze);
        $teile = $this->records->valuesOfMany($this->teilVerweise($werte));

        // D-1393: a step through a reference reads the referenced record's field, often itself a part (a unit value) — one level more,
        // loaded once for all (`CD-7`).
        $mitVia = false;

        foreach ($formelnJeKnoten as $formeln) {
            foreach ($formeln as ['steps' => $schritte]) {
                foreach ($schritte as $schritt) {
                    $mitVia = $mitVia || isset($schritt[2]);
                }
            }
        }

        if ($mitVia) {
            $teile += $this->records->valuesOfMany(array_values(array_diff($this->teilVerweise($teile), array_keys($teile))));
        }

        $rueck = $this->rueckwaerts($saetze, $formelnJeKnoten, $teile);
        $teilKnoten = [];

        foreach ($this->records->byIds(array_keys($teile)) as $teil) {
            $teilKnoten[$teil->id] = $teil->nodeId;
        }

        $geaendert = 0;

        foreach ($saetze as $satzId) {
            $nachFeld = $this->nachFeld($werte[$satzId] ?? []);

            foreach ($formelnJeKnoten[$knotenJeSatz[$satzId]] as ['relation' => $kante, 'steps' => $schritte]) {
                $ergebnis = $this->rechnen($schritte, $nachFeld, $teile, $teilKnoten, $rueck[$satzId] ?? []);

                if ($this->schreiben($satzId, $kante, $ergebnis, $nachFeld[$kante->id] ?? null, $teile, $teilKnoten)) {
                    ++$geaendert;
                }
            }
        }

        return $geaendert;
    }

    /**
     * D-1629: for the backward steps, the records pointing at these through each `from` edge — read once for all (`CD-7`): one query for
     * who points here, one for their values, one for their parts; added to `$teile`.
     *
     * @param  list<int>                                                  $saetze
     * @param  array<int, list<array{relation: Relation, steps: list<array>}>> $formelnJeKnoten
     * @param  array<int, list<RelationRecord>>                            $teile
     * @return array<int, array<int, list<int>>> Satz → Kante → die Sätze, die über sie auf ihn zeigen
     */
    private function rueckwaerts(array $saetze, array $formelnJeKnoten, array &$teile): array
    {
        $kanten = [];

        foreach ($formelnJeKnoten as $formeln) {
            foreach ($formeln as ['steps' => $schritte]) {
                foreach ($schritte as $schritt) {
                    if (isset($schritt[3])) {
                        $kanten[$schritt[3]['from']] = true;
                    }
                }
            }
        }

        if ($kanten === [] || $saetze === []) {
            return [];
        }

        $aus = [];

        foreach ($this->records->referrersOfMany($saetze) as $ziel => $zeilen) {
            foreach ($zeilen as $zeile) {
                if (isset($kanten[$zeile->relationId])) {
                    $aus[(int) $ziel][$zeile->relationId][] = $zeile->recordId;
                }
            }
        }

        $verweiser = [];

        foreach ($aus as $jeKante) {
            foreach ($jeKante as $ids) {
                foreach ($ids as $id) {
                    $verweiser[$id] = true;
                }
            }
        }

        $neu = array_values(array_diff(array_keys($verweiser), array_keys($teile)));

        if ($neu !== []) {
            $teile += $this->records->valuesOfMany($neu);
            $teile += $this->records->valuesOfMany(array_values(array_diff($this->teilVerweise($teile), array_keys($teile))));
        }

        return array_map(static fn (array $jeKante): array => array_map(static fn (array $ids): array => array_values(array_unique($ids)), $jeKante), $aus);
    }

    /**
     * D-1629: what a backward step contributes — the sum of `field` over the pointing records that pass `where` = `equals`, as one
     * operand. `null`: none contributes (an empty field); `false`: two units, not reckonable.
     *
     * @param  array{from: int, where: ?int, equals: string} $rueckwaerts
     * @param  list<int>                                     $verweiser
     * @param  array<int, list<RelationRecord>>              $teile
     * @return array{0: ?int, 1: ?int, 2: ?string}|null|false
     */
    private function rueckSumme(int $feld, array $rueckwaerts, array $verweiser, array $teile): array|null|false
    {
        $summe = null;
        $teilId = null;
        $form = null;

        foreach ($verweiser as $id) {
            $werte = $this->nachFeld($teile[$id] ?? []);

            if ($rueckwaerts['where'] !== null && (($werte[$rueckwaerts['where']] ?? null)?->rawValue() ?? '') !== $rueckwaerts['equals']) {
                continue;
            }

            $wert = $werte[$feld] ?? null;

            if ($wert === null || $wert->isNothing()) {
                continue;
            }

            $operand = $this->operand($wert, $teile);

            if ($operand === null) {
                return false;
            }

            [$zahl, $teil, $art] = $operand;

            if ($zahl === null) {
                continue;
            }

            if ($teil !== null && $form !== null && $form !== $art) {
                return false;
            }

            $form ??= $art;
            $teilId ??= $teil;
            $summe = ($summe ?? 0) + $zahl;
        }

        return $summe === null ? null : [$summe, $teilId, $form];
    }

    /**
     * Alle Sätze eines Knotens und seiner Kinder neu rechnen — nach einer geänderten Formel.
     *
     * @return int Wie viele Felder sich geändert haben.
     */
    public function refreshNode(int $nodeId): int
    {
        $knoten = $this->nodes->find($nodeId);

        if ($knoten === null) {
            return 0;
        }

        $ids = [];

        foreach ($this->records->ofNodes(array_map(static fn (Node $n): int => $n->id, [$knoten, ...$this->nodes->subtreeOf($knoten)])) as $saetze) {
            foreach ($saetze as $satz) {
                $ids[] = $satz->id;
            }
        }

        // ⚠️ *Als Nachlauf: sonst weckt jedes gerechnete Schreiben den Nachlauf für seinen Satz erneut ([D-1627](../../../docs/NewConcept/90-decision-log.md),
        // gemessen 01.12.: 3 000 Posten, 144 106 Anweisungen).*
        return $ids === [] ? 0 : $this->data->asFollowUp(fn (): int => $this->refresh(array_values(array_unique($ids))));
    }

    /**
     * Das Ergebnis der Schritte: eine Zahl in Zehntausendsteln und, wenn ein Betrag mit Einheit dabei war, dessen Teil als Muster.
     *
     * ⚠️ *Ein leeres Feld in `+` oder `−` zählt null — sein Wort: «0 plus irgendwas ergibt ja irgendwas». In `×` oder `÷` macht es das
     * Ergebnis unrechenbar, ebenso ein Text, zwei Einheiten oder eine Division durch null. Ganz ohne einen Wert gibt es nichts.*
     *
     * @param  list<array{0: CalculationOperation, 1: int, 2?: int, 3?: array{from: int, where: ?int, equals: string}}> $schritte
     * @param  array<int, TypedValue>                        $nachFeld
     * @param  array<int, list<RelationRecord>>              $teile
     * @param  array<int, int>                               $teilKnoten
     * @param  array<int, list<int>>                           $rueck    D-1629: Kante → die Sätze, die über sie auf diesen zeigen
     * @return array{units: int, shape: ?int}|null
     */
    public function rechnen(array $schritte, array $nachFeld, array $teile, array $teilKnoten = [], array $rueck = []): ?array
    {
        $summe = 0;
        $muster = null;
        $einheit = null;
        $faktorMuster = null;
        $gesehen = false;

        foreach ($schritte as $schritt) {
            [$art, $feld] = $schritt;
            $operand = null;

            if (isset($schritt[3])) {
                $operand = $this->rueckSumme($feld, $schritt[3], $rueck[$schritt[3]['from']] ?? [], $teile);

                if ($operand === false) {
                    return null;
                }

                $wert = null;
            } else {
                $wert = isset($schritt[2]) ? $this->durch($nachFeld[$schritt[2]] ?? null, $feld, $teile) : ($nachFeld[$feld] ?? null);
            }

            $zahl = null;

            // D-1393: «otherwise» counts only while no value has been seen; then it adds like «+».
            if ($art === CalculationOperation::Otherwise) {
                if ($gesehen) {
                    continue;
                }

                $art = CalculationOperation::Plus;
            }

            if ($operand !== null || ($wert !== null && ! $wert->isNothing())) {
                $operand ??= $this->operand($wert, $teile);

                if ($operand === null) {
                    return null;
                }

                [$zahl, $teilId, $form] = $operand;

                // D-1669: only summands must share a unit — a factor of × or ÷ scales («÷ Anzahl» in Stück divides
                // euros into euros per piece); its unit is the result's only where no summand brings one.
                if ($teilId !== null && $zahl !== null) {
                    if ($art->isFactor()) {
                        $faktorMuster ??= $teilId;
                    } else {
                        if ($einheit !== null && $einheit !== $form) {
                            // Stage 2.0 item B17 (D-1770): a summand of another unit of the same quantity is taken over the
                            // reference unit into the unit of the first summand; units of different quantities stay apart.
                            $von = $this->zurBezugseinheit($teilId, $teile);
                            $nach = $muster === null ? null : $this->zurBezugseinheit($muster, $teile);

                            if ($von === null || $nach === null || $von['quantity'] !== $nach['quantity'] || $nach['factor'] == 0.0) {
                                return null;
                            }

                            $zahl = (int) round((($zahl / self::SCALE * $von['factor'] + $von['offset']) - $nach['offset']) / $nach['factor'] * self::SCALE);
                        }

                        $einheit ??= $form;
                        $muster ??= $teilId;
                    }
                }

                // *Nur ein Summand trägt das Ergebnis — eine Anzahl allein ist kein Preis.*
                $gesehen = $gesehen || ($zahl !== null && ($art === CalculationOperation::Plus || $art === CalculationOperation::Minus));
            }

            if ($zahl === null && $art->isFactor()) {
                return null;
            }

            $zahl ??= 0;

            $summe = match ($art) {
                CalculationOperation::Plus      => $summe + $zahl,
                CalculationOperation::Minus     => $summe - $zahl,
                CalculationOperation::Times     => self::mal($summe, $zahl),
                CalculationOperation::DividedBy => $zahl === 0 ? null : (int) round($summe * self::SCALE / $zahl),
                CalculationOperation::TimesTwoToThe => self::malZweiHoch($summe, $zahl),
            };

            if (! is_int($summe)) {
                return null;
            }
        }

        return $gesehen ? ['units' => $summe, 'shape' => $muster ?? $faktorMuster] : null;
    }

    /**
     * D-1393: the value of `$feld` on the record a reference points at — from the records already loaded.
     *
     * @param array<int, list<RelationRecord>> $teile
     */
    private function durch(?TypedValue $verweis, int $feld, array $teile): ?TypedValue
    {
        if ($verweis === null || $verweis->referenceSpace !== \Taxmod\Core\Model\ReferenceSpace::Record || $verweis->reference === null) {
            return null;
        }

        return $this->nachFeld($teile[$verweis->reference] ?? [])[$feld] ?? null;
    }

    /** Eine Zahl in Zehntausendsteln als Text, ohne Nullen am Ende — wie der Import sie schreibt. */
    public static function format(int $units): string
    {
        $text = sprintf('%s%d.%04d', $units < 0 ? '-' : '', intdiv(abs($units), self::SCALE), abs($units) % self::SCALE);

        return rtrim(rtrim($text, '0'), '.');
    }

    /** Ein Dezimaltext als Zehntausendstel, kaufmännisch gerundet; `null`, wo er keine Zahl ist. */
    public static function units(string $decimal): ?int
    {
        if (preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', trim($decimal), $m) !== 1) {
            return null;
        }

        $nachkomma = str_pad(substr($m[3] ?? '', 0, 5), 5, '0');
        $units = (int) $m[2] * self::SCALE + intdiv((int) $nachkomma + 5, 10);

        return $m[1] === '-' ? -$units : $units;
    }

    /** ⚠️ *Ein Produkt, das nicht in eine Ganzzahl passt, ist nicht rechenbar — PHP machte daraus still eine Fliesskommazahl.* */
    private static function mal(int $a, int $b): ?int
    {
        $roh = $a * $b;

        return is_int($roh) ? (int) round($roh / self::SCALE) : null;
    }

    /**
     * D-1767: `$a × 2^n` — n in ten-thousandths must be a whole number from 0 to 62; a product that does not fit an integer is not
     * reckonable, like {@see self::mal()}.
     */
    private static function malZweiHoch(int $a, int $n): ?int
    {
        if ($n < 0 || $n % self::SCALE !== 0 || intdiv($n, self::SCALE) > 62) {
            return null;
        }

        $roh = $a * (1 << intdiv($n, self::SCALE));

        return is_int($roh) ? $roh : null;
    }

    /**
     * Was ein Wert zum Rechnen beiträgt: die Zahl, und bei einem Teil dessen Id und Form (Einheit, Präfix — alles ausser Zahl und Kurs).
     *
     * @param  array<int, list<RelationRecord>> $teile
     * @return array{0: ?int, 1: ?int, 2: ?string}|null
     */
    private function operand(TypedValue $wert, array $teile): ?array
    {
        if ($wert->int !== null) {
            return [$wert->int * self::SCALE, null, null];
        }

        if ($wert->decimal !== null) {
            $units = self::units($wert->decimal);

            return $units === null ? null : [$units, null, null];
        }

        if ($wert->reference === null || $wert->referenceSpace !== \Taxmod\Core\Model\ReferenceSpace::Record || ! isset($teile[$wert->reference])) {
            return null;
        }

        [$betrag, $form, $zahlen] = $this->betragUndForm($teile[$wert->reference]);

        // ⚠️ *Ein Teil ohne Zahl ist ein leeres Feld — ein Pflichtteil steht leer da, sobald der Satz entsteht.*
        if ($zahlen === 0) {
            return [null, $wert->reference, $form];
        }

        if ($betrag === null) {
            return null;
        }

        $units = self::units($betrag->value->decimal ?? '');

        return $units === null ? null : [$units, $wert->reference, $form];
    }

    /**
     * Die eine Zahl eines Teils und, als Text, was ihn sonst ausmacht.
     *
     * @param  list<RelationRecord> $zeilen
     * @return array{0: ?RelationRecord, 1: string, 2: int} die Zahl, wenn es genau eine ist; die Form; wie viele Zahlen
     */
    private function betragUndForm(array $zeilen): array
    {
        $betraege = [];
        $form = [];

        foreach ($zeilen as $zeile) {
            if ($zeile->relationId === $this->rateFieldId || $zeile->locale !== '') {
                continue;
            }

            if ($zeile->value->decimal !== null) {
                $betraege[] = $zeile;
            } else {
                $form[] = $zeile->relationId . '=' . $zeile->value->rawValue();
            }
        }

        sort($form);

        return [count($betraege) === 1 ? $betraege[0] : null, implode(';', $form), count($betraege)];
    }

    /**
     * Das Ergebnis ins Feld — nur, wenn es sich ändert. Ein Betrag geht in einen Teil derselben Art wie sein Muster.
     *
     * @param array{units: int, shape: ?int}|null $ergebnis
     * @param array<int, list<RelationRecord>>    $teile
     * @param array<int, int>                     $teilKnoten
     */
    private function schreiben(int $satzId, Relation $kante, ?array $ergebnis, ?TypedValue $steht, array $teile, array $teilKnoten): bool
    {
        $teilId = $steht !== null && $steht->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record ? $steht->reference : null;

        // ⚠️ *Ein Betrag nur in einen Teil derselben Art wie die Beträge, aus denen er kommt — sonst wäre er nicht rechenbar.*
        if ($ergebnis !== null && $ergebnis['shape'] !== null && ! $this->gleicheArt($teilKnoten[$ergebnis['shape']] ?? null, $kante->toNodeId, $teile[$ergebnis['shape']] ?? [])) {
            $ergebnis = null;
        }

        // ⚠️ *Eine blosse Zahl nur in ein Feld eines einfachen Typs. Gemessen am 2026-10-29 auf fambach.net: ein Kauf ohne Stückpreis,
        // aber mit Anzahl, ergab eine Zahl ohne Einheit, und die liess sich in den Einheitenwert nicht schreiben — das brach den Lauf ab.*
        if ($ergebnis !== null && $ergebnis['shape'] === null && $this->typeNodes->typeOf($kante->toNodeId) === null) {
            $ergebnis = null;
        }

        if ($ergebnis === null) {
            // ⚠️ *Nicht rechenbar heisst leer, nie der alte Wert: eine stehengebliebene Zahl sähe aus wie eine gerechnete (D-104).*
            if ($teilId !== null && ! $kante->multiplicity->requiresOne()) {
                $this->data->removeRecord($teilId);

                return true;
            }

            // *Ein Pflichtteil bleibt stehen, nur seine Zahl geht.*
            if ($teilId !== null) {
                [$betrag] = $this->betragUndForm($teile[$teilId] ?? $this->records->valuesOf($teilId));

                if ($betrag === null) {
                    return false;
                }

                $this->data->clear($teilId, $betrag->relationId);

                return true;
            }

            if ($steht !== null) {
                $this->data->clear($satzId, $kante->id);

                return true;
            }

            return false;
        }

        $text = self::format($ergebnis['units']);

        if ($ergebnis['shape'] === null) {
            $wert = $this->typeNodes->typeOf($kante->toNodeId) === SimpleType::Int
                ? TypedValue::ofInt((int) round($ergebnis['units'] / self::SCALE))
                : TypedValue::ofDecimal($text);

            if ($steht !== null && $steht->equals($wert)) {
                return false;
            }

            $this->data->putDerived($satzId, $kante->id, $wert);

            return true;
        }

        return $this->betragSchreiben($satzId, $kante, $text, $teile[$ergebnis['shape']] ?? [], $teilId === null ? [] : ($teile[$teilId] ?? $this->records->valuesOf($teilId)), $teilId);
    }

    /** @var array<int, array<int, true>> Zielknoten → die Felder, die er trägt (geerbte eingeschlossen), einmal je Lauf. */
    private array $felderAm = [];

    /**
     * Ob ein Teil dieses Knotens dieselbe Art Betrag ist wie das Ziel: derselbe Knoten, oder das Ziel trägt jedes Feld des Musters.
     *
     * ⚠️ *Seit dem Feldkatalog ([D-1621](../../../docs/NewConcept/90-decision-log.md)) hat jedes Betragsfeld sein eigenes Element unter
     * dem Einheitenwert. «Einstandspreis» (sein Element) in «Wert je Stück» (ein anderes) ist darum nicht mehr «derselbe Knoten»,
     * aber dieselbe Art: beide erben Wert, Präfix, Einheit und Kurs vom Einheitenwert ([D-1627](../../../docs/NewConcept/90-decision-log.md)).*
     *
     * @param list<RelationRecord> $muster
     */
    private function gleicheArt(?int $teilKnoten, int $ziel, array $muster): bool
    {
        if ($teilKnoten === null) {
            return false;
        }

        if ($teilKnoten === $ziel) {
            return true;
        }

        if (! isset($this->felderAm[$ziel])) {
            $knoten = $this->nodes->find($ziel);
            $this->felderAm[$ziel] = [];

            foreach ($knoten === null ? [] : $this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($knoten)) as $feld) {
                $this->felderAm[$ziel][$feld->id] = true;
            }
        }

        foreach ($muster as $zeile) {
            if ($zeile->locale === '' && ! isset($this->felderAm[$ziel][$zeile->relationId])) {
                return false;
            }
        }

        return $muster !== [];
    }

    /**
     * Zahl, Einheit, Präfix und Kurs des Musters in den Teil des Feldes; ohne Teil wird einer angelegt.
     *
     * @param list<RelationRecord> $muster
     * @param list<RelationRecord> $ist
     */
    private function betragSchreiben(int $satzId, Relation $kante, string $text, array $muster, array $ist, ?int $teilId): bool
    {
        $soll = [];

        foreach ($muster as $zeile) {
            if ($zeile->locale === '') {
                $soll[$zeile->relationId] = $zeile->value;
            }
        }

        [$betrag] = $this->betragUndForm($muster);

        if ($betrag === null) {
            return false;
        }

        $soll[$betrag->relationId] = TypedValue::ofDecimal($text);

        $vorher = [];

        foreach ($ist as $zeile) {
            if ($zeile->locale === '') {
                $vorher[$zeile->relationId] = $zeile->value;
            }
        }

        $gleich = count($vorher) === count($soll);

        foreach ($soll as $feld => $wert) {
            $gleich = $gleich && isset($vorher[$feld]) && $vorher[$feld]->equals($wert);
        }

        if ($gleich) {
            return false;
        }

        $teilId ??= $this->data->createPart($satzId, $kante->id)->id;

        foreach ($soll as $feld => $wert) {
            if (! isset($vorher[$feld]) || ! $vorher[$feld]->equals($wert)) {
                $this->data->putDerived($teilId, $feld, $wert);
            }
        }

        foreach (array_diff_key($vorher, $soll) as $feld => $_) {
            $this->data->clear($teilId, $feld);
        }

        return true;
    }

    /**
     * Die gerechneten Felder eines Knotens mit ihren Schritten.
     *
     * @return list<array{relation: Relation, steps: list<array{0: CalculationOperation, 1: int}>}>
     */
    private function formelnAn(Node $knoten): array
    {
        $aus = [];

        foreach ($this->relations->fieldRelationsOf($this->framework->inheritanceOwnersOf($knoten)) as $kante) {
            $schritte = $this->stepsOf($kante);

            if ($schritte !== []) {
                $aus[] = ['relation' => $kante, 'steps' => $schritte];
            }
        }

        return $aus;
    }

    /** @return array{0: CalculationOperation, 1: int, 2?: int}|null */
    private function schritt(ChosenAddon $gewaehlt): ?array
    {
        if ($gewaehlt->klasse !== CalculationStep::class || ! $gewaehlt->setHere) {
            return null;
        }

        $feld = ($gewaehlt->settings['field'] ?? null)?->reference;
        $via  = ($gewaehlt->settings['via'] ?? null)?->reference;
        $from = ($gewaehlt->settings['from'] ?? null)?->reference;
        $art = CalculationOperation::tryFrom((string) (($gewaehlt->settings['operation'] ?? null)?->text ?? '')) ?? CalculationOperation::Plus;

        if ($feld === null) {
            return null;
        }

        // D-1629: backwards — the sum over the records pointing here through `from`, filtered by `where` = `equals`.
        if ($from !== null) {
            $where = ($gewaehlt->settings['where'] ?? null)?->reference;

            return [$art, (int) $feld, 3 => ['from' => (int) $from, 'where' => $where === null ? null : (int) $where, 'equals' => (string) (($gewaehlt->settings['equals'] ?? null)?->text ?? '')]];
        }

        return $via === null ? [$art, (int) $feld] : [$art, (int) $feld, (int) $via];
    }

    /**
     * Der letzte Wert je Feld, ohne Sprache.
     *
     * ⚠️ *Der letzte, nicht der erste: gemessen am 2026-10-29 auf fambach.net tragen 84 Käufe «Preis je Stück» und «Preis gesamt»
     * zweimal, und ihr gespeicherter Einstandspreis war aus dem zuletzt geschriebenen Teil gerechnet. Mit dem ersten änderten sich
     * 74 davon. Das Feld selbst ist einwertig — die Doppel sind ein Fehler im Bestand, kein zweiter Wert.*
     *
     * @param  list<RelationRecord>   $zeilen
     * @return array<int, TypedValue>
     */
    private function nachFeld(array $zeilen): array
    {
        $aus = [];

        foreach ($zeilen as $zeile) {
            if ($zeile->locale === '') {
                $aus[$zeile->relationId] = $zeile->value;
            }
        }

        return $aus;
    }

    /**
     * @param  array<int, list<RelationRecord>> $werte
     * @return list<int>
     */
    private function teilVerweise(array $werte): array
    {
        $ids = [];

        foreach ($werte as $zeilen) {
            foreach ($zeilen as $zeile) {
                if ($zeile->value->referenceSpace === \Taxmod\Core\Model\ReferenceSpace::Record && $zeile->value->reference !== null) {
                    $ids[$zeile->value->reference] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * Die Sätze selbst und, Stufe für Stufe, die Sätze, die sie als Teil halten.
     *
     * @param  list<int> $recordIds
     * @return list<int>
     */
    private function mitBesitzern(array $recordIds): array
    {
        $alle  = [];
        $runde = array_values(array_unique(array_filter(array_map('intval', $recordIds))));

        for ($stufe = 0; $stufe < self::STUFEN && $runde !== []; $stufe++) {
            foreach ($runde as $id) {
                $alle[$id] = true;
            }

            $halter = array_map(static fn (RelationRecord $zeile): int => $zeile->recordId, array_values($this->records->holdersOf($runde)));
            $runde  = array_values(array_diff($halter, array_keys($alle)));
        }

        return array_map('intval', array_keys($alle));
    }
}
