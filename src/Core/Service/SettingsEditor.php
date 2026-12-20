<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Converter\ConverterRegistry;
use Taxmod\Core\Exception\SettingDoesNotApply;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeClass\AttributeDeclaration;
use Taxmod\Core\Model\NodeClass\AttributeType;
use Taxmod\Core\Model\NodeClass\Contracts;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\Setting\SettingsObject;
use Taxmod\Core\Model\Setting\SettingsValue;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\RendererRegistry;
use Taxmod\Core\Repository\Changelog;
use Taxmod\Core\Repository\NodeRepository;
use Taxmod\Core\Repository\SettingsRepository;

/**
 * **Schreiben in das Einstellungsmodell** — Schritt 5 des Bauplans: eine Zeile je gesetztem Wert, ein
 * Objekt je komplexem Wert, und an der Kante eine Zeile mit `kante_id` (Anforderung 4.5, 5.2, 5.4).
 *
 * ```mermaid
 * flowchart LR
 *   M["Maske · attribut = 'text'"] --> E["SettingsEditor · Vertrag sagt den Typ"]
 *   E -->|"einfach"| Z["settings_value · Zeile"]
 *   E -->|"Objekt"| O["settings_object + Zeile, die es nennt"]
 *   E -->|"an der Kante"| K["dieselbe Zeile, mit kante_id"]
 * ```
 *
 * ⚠️ **Nur Gesetztes wird gespeichert** (4.5.1): *ein Wert, der der Auflösung schon entspricht und
 * keine eigene Zeile hat, schreibt keine — sonst hielte eine Kopie der Vorgabe jede spätere
 * Vorgabe fern. Ein leerer Wert nimmt die Zeile heraus: Löschen ist Wandern (4.6).*
 *
 * ⚠️ **Die Adresse kommt aus dem Vertrag** (3.3): *die Maske schickt `max`, der Vertrag sagt
 * `IntType.max` — bei einem Objektattribut die Klasse des gewählten Objekts. Ein Name, den der
 * Vertrag nicht kennt, wird abgewiesen: {@see SettingDoesNotApply}.*
 *
 * @see docs/einstellungen-anforderungen.md
 */
final class SettingsEditor
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly NodeRepository $nodes,
        private readonly SettingsResolver $resolver,
        private readonly RendererRegistry $renderers,
        private readonly ?ConverterRegistry $converters = null,
        private readonly ?Changelog $changelog = null,
        /** ⚠️ *Damit eine Zusatzfunktion («preset», «range») einen Namen findet (D-845) — wie `renderers` und `converters`.* */
        private readonly ?\Taxmod\Core\Addon\AddonRegistry $addons = null,
        /** D-1259: the yes/no properties modules declare for groups — settable at any node, never at an edge. */
        private readonly ?\Taxmod\Core\Model\Setting\NodeProperties $properties = null,
    ) {
    }

    /** @var \Psr\EventDispatcher\EventDispatcherInterface|null Where model changes are sent; by default the one listener that writes the chronicle. */
    private ?\Psr\EventDispatcher\EventDispatcherInterface $events = null;

    /** Send model changes to this dispatcher instead of the chronicle's own (renderer plan step 3, D-1424). */
    public function sendingTo(\Psr\EventDispatcher\EventDispatcherInterface $events): static
    {
        $this->events = $events;

        return $this;
    }

    /**
     * A change in the model, sent as its event; the chronicle's listener writes it and names the act (plan step 3, D-631).
     * Same parameters as {@see \Taxmod\Core\Repository\Changelog::record()}, so every report stays row for row what it was.
     */
    private function report(int $ownerId, string $ownerKind, string $what, ?string $before, ?string $after, ?int $version, ?int $changeGroupId = null): int
    {
        return $this->dispatched(\Taxmod\Core\Event\ModelChanged::of($ownerKind, $ownerId, $what, $before, $after, $version, $changeGroupId))->act();
    }

    /** @template T of object @param T $event @return T */
    private function dispatched(object $event): object
    {
        $this->events ??= \Taxmod\Core\Event\JournalListener::dispatcherFor($this->changelog ?? throw new \LogicException('No chronicle.'));
        $this->events->dispatch($event);

        return $event;
    }

    /** Ob der Vertrag dieses Attribut an diesem Knoten kennt — am Knoten selbst oder am gewählten Renderer. */
    public function knows(Node $node, string $attribut, ?Relation $edge = null): bool
    {
        try {
            $this->declarationOf($node, $attribut, $edge);

            return true;
        } catch (SettingDoesNotApply) {
            return false;
        }
    }

    /**
     * Einen Wert setzen, wie die Maske ihn schickt — als Zeichen — am Knoten oder an dieser Kante.
     *
     * @return bool Ob etwas geschrieben wurde.
     */
    public function put(
        Node $node,
        string $attribut,
        string $characters,
        ?Relation $edge = null,
        /**
         * ⚠️ *Hier festhalten, auch wenn der Wert dem geerbten gleicht — der Haken «override» an einer gesperrten Zeile (D-798). Sein
         * Befund: «override renderer does not save». Ohne ihn blieb `compact` geerbt, und die Einstellungen darunter liessen sich an
         * der Kante nie ändern.*
         */
        bool $holdHere = false,
    ): bool {
        $erklaert = $this->declarationOf($node, $attribut, $edge);
        // D-1259: an empty property is no word of its own — the node inherits again.
        $wert     = $erklaert->declaredBy === \Taxmod\Core\Model\Setting\NodeProperties::class && trim($characters) === '' ? null : $this->parse($erklaert, $characters);

        if ($erklaert->type === AttributeType::Object) {
            return $this->putObject($node, $erklaert, $characters, $edge, $holdHere);
        }

        $traeger = $this->carrierOf($node, $erklaert, $edge);
        $rows    = $this->rowsAt($traeger, $erklaert, $edge);
        $eigene  = $rows[0] ?? null;

        if ($wert === null) {
            if ($eigene === null) {
                return false;
            }

            $this->settings->forgetValue($eigene->id);
            $this->resolver->forget();
            $this->note($node, $attribut, $edge, $eigene->value, null, $eigene->version);

            return true;
        }

        if ($eigene !== null) {
            if ($eigene->value->equals($wert)) {
                return false;
            }

            $this->settings->saveValue($eigene->withValue($wert), $eigene->version);
            $this->resolver->forget();
            $this->note($node, $attribut, $edge, $eigene->value, $wert, $eigene->version + 1);

            return true;
        }

        // ⚠️ *Was der Auflösung schon entspricht, bekommt keine Zeile (4.5.1) — es sei denn, es
        // steht an der Kante, wo eine eigene Zeile das Erbe bewusst festhält.*
        $geltend = $this->resolved($node, $edge)[$attribut] ?? null;

        if ($edge === null && $geltend !== null && $geltend->value->equals($wert)) {
            return false;
        }

        $neu = $this->settings->addValue($traeger['objectId'] !== null
            ? SettingsValue::inObject($traeger['objectId'], $erklaert->declaredBy, $attribut, $wert, $edge?->id)
            : SettingsValue::atNode($node->id, $erklaert->declaredBy, $attribut, $wert, $edge?->id));
        $this->resolver->forget();
        $this->note($node, $attribut, $edge, null, $wert, $neu->version);

        return true;
    }

    /**
     * Ein Glied einer Liste schalten oder umstellen (Schritt 6 des Bauplans, Z3/Z3a).
     *
     * Am Knoten trifft es die eigene Zeile. An der Kante trifft es die Zeile mit Kante — und ist das
     * Glied dort nur geerbt, entsteht eine Zeile mit Kante, die dasselbe Glied nennt und nur sagt, ob es
     * an ist und wo es steht. *Sein Wort: «haken raus nicht mehr aktiv» — abschalten ist nicht löschen.*
     *
     * @return bool Ob etwas geschrieben wurde.
     */
    /**
     * Die Mitglieder einer Verweisliste auf einmal setzen — eine Kaskade von Schaltern, je Kandidat einer
     * ([D-732](../../../docs/NewConcept/90-decision-log.md), sein Wort: «eine schalter kaskade netter … als jedes
     * einzeln aus der liste auszuwählen»).
     *
     * *Gewünscht und nicht da: ein neues Glied. Da und nicht gewünscht: das Glied wird «nicht aktiv», nie gelöscht
     * (Z3a). Da, nicht aktiv, gewünscht: wieder «aktiv».*
     *
     * @param  list<int> $wanted Die Knoten, die an sein sollen.
     * @return int Wie viele Glieder sich geändert haben.
     */
    /**
     * Nach einem Klassenwechsel: jede Zeile am Knoten, deren Adresse `Klasse.Attribut` der neue Vertrag nicht erklärt,
     * fällt — *sein Wort: «die einstellungen die nicht übereinstimmen gehen dabei verloren»* ([D-733](../../../docs/NewConcept/90-decision-log.md)).
     * Ein Objekt, das nur diese Zeile hielt, fällt mit.
     *
     * @return int Wie viele Zeilen gefallen sind.
     */
    public function dropWhatDoesNotApply(Node $node): int
    {
        $vertrag = Contracts::of($node->klasse);
        $weg     = 0;

        foreach ($this->settings->valuesOfNodes([$node->id])[$node->id] ?? [] as $row) {
            $erklaert = $vertrag->attribute($row->attribut);

            if ($erklaert !== null && $erklaert->declaredBy === $row->klasse) {
                continue;
            }

            // ⚠️ *Ein bedingtes Feld (D-845) gehört der Zusatzfunktion, nicht der Klasse des Knotens — ein Klassenwechsel nimmt es nicht mit.*
            if (is_subclass_of($row->klasse, \Taxmod\Core\Addon\Addon::class)) {
                continue;
            }

            $this->settings->forgetValue($row->id);

            if ($row->valueObjectId !== null) {
                $this->settings->forgetObject($row->valueObjectId);
            }

            $this->note($node, $row->attribut, null, $row->valueObjectId === null ? $row->value : null, null, $row->version);
            $weg++;
        }

        if ($weg > 0) {
            $this->resolver->forget();
        }

        return $weg;
    }

    public function setMembers(Node $node, string $attribut, array $wanted, ?Relation $edge = null): int
    {
        $erklaert = $this->declarationOf($node, $attribut, $edge);

        // ⚠️ *Knoten oder Felder — eine Liste von Verweisen, mit Haken gewählt (D-732, D-752).*
        if (! $erklaert->list || ! in_array($erklaert->type, [AttributeType::NodeRef, AttributeType::RelationRef], true)) {
            throw SettingDoesNotApply::named($attribut . ' is no list of references');
        }

        $wanted     = array_values(array_unique(array_map(intval(...), $wanted)));
        $vorhanden  = [];
        $geaendert  = 0;

        $alle = $this->resolver->listOf($node, $attribut, $edge);

        // D-1369: what is not wanted is switched off — at an edge also a member that is on only in the node's list, by an overlay.
        foreach ($alle as $glied) {
            if ($glied->reference !== null && $glied->aktiv && ! in_array($glied->reference, $wanted, true)
                && $this->setListEntry($node, $attribut, $glied->rowId, false, null, $edge)) {
                $geaendert++;
            }
        }

        foreach ($alle as $glied) {
            // D-1369: at an edge only a row of that edge counts as chosen there. A row of the node's own list (the chooser's
            // words) is not, and an unchanged overlay is never written — so a wanted member that stood only in the node's list was
            // silently left out. Measured 2026-11-14: «Kabelenden» was in Kabel's word list, the composition of «Bezeichnung» never got it.
            if ($glied->reference !== null && ($edge === null || $glied->setHere)) {
                $vorhanden[$glied->reference] = $glied;
            }
        }

        foreach ($vorhanden as $verweis => $glied) {
            if (! $glied->aktiv && in_array($verweis, $wanted, true) && $this->setListEntry($node, $attribut, $glied->rowId, true, null, $edge)) {
                $geaendert++;
            }
        }

        foreach ($wanted as $verweis) {
            if (isset($vorhanden[$verweis])) {
                continue;
            }

            $wert = $erklaert->type === AttributeType::RelationRef ? TypedValue::ofRelationReference($verweis) : TypedValue::ofReference($verweis);
            $neu  = $this->settings->addValue(SettingsValue::atNode($node->id, $erklaert->declaredBy, $erklaert->name, $wert, $edge?->id));
            $this->resolver->forget();
            $this->note($node, $attribut, $edge, null, $neu->value, $neu->version);
            $geaendert++;
        }

        // ⚠️ *Die Reihenfolge der Wahl ist die Reihenfolge der Liste ([D-1194](../../../docs/NewConcept/90-decision-log.md)). Gemessen am
        // 2026-11-06: an «Displays» kam «Auflösung» als Neues ans Ende des Namens, obwohl es an dritter Stelle gewählt war.*
        $stelle = 0;
        $danach = count($wanted);

        foreach ($this->resolver->listOf($node, $attribut, $edge) as $glied) {
            $platz = $glied->reference === null ? false : array_search($glied->reference, $wanted, true);
            $soll  = $platz === false ? $danach + $stelle++ : $platz;

            if ($glied->position !== $soll && $this->setListEntry($node, $attribut, $glied->rowId, null, $soll, $edge)) {
                $geaendert++;
            }
        }

        return $geaendert;
    }

    public function setListEntry(Node $node, string $attribut, int $rowId, ?bool $aktiv, ?int $position, ?Relation $edge = null): bool
    {
        $erklaert = $this->declarationOf($node, $attribut, $edge);

        if (! $erklaert->list) {
            throw SettingDoesNotApply::named($attribut . ' is no list');
        }

        $zeile = $this->settings->findValue($rowId);

        if ($zeile === null || $zeile->nodeId !== $node->id || $zeile->attribut !== $erklaert->name || $zeile->klasse !== $erklaert->declaredBy) {
            throw SettingDoesNotApply::named($attribut . ' #' . $rowId);
        }

        // ⚠️ **Nie zweimal derselbe Renderer an einer Stelle aktiv** ([D-800](../../../docs/NewConcept/90-decision-log.md)) — *sein Bild: «form 1»
        // zweimal angehakt. Gemessen: an `Betriebsspannung` schaltete jedes Speichern das geerbte `compact` neben dem eigenen wieder an
        // (0 → 1 → 0 → 1). Ein Glied, dessen Klasse an dieser Stelle schon aktiv steht, wird nicht angeschaltet.*
        if ($aktiv === true && ! $zeile->aktiv && $this->sameClassActiveAt($node, $erklaert, $edge, $zeile)) {
            $aktiv = null;
        }

        if ($zeile->relationId !== $edge?->id) {
            if ($edge === null || $zeile->relationId !== null) {
                throw SettingDoesNotApply::named($attribut . ' #' . $rowId . ' belongs to another edge');
            }

            $vorhanden = null;

            foreach ($this->rowsAt(['nodeId' => $node->id, 'objectId' => null], $erklaert, $edge) as $row) {
                if ($this->sameEntry($row, $zeile)) {
                    $vorhanden = $row;
                }
            }

            if ($vorhanden === null) {
                $neu = $zeile->valueObjectId !== null
                    ? SettingsValue::objectAtNode($node->id, $erklaert->declaredBy, $erklaert->name, $zeile->valueObjectId, $edge->id, $position ?? $zeile->position, $aktiv ?? $zeile->aktiv)
                    : SettingsValue::atNode($node->id, $erklaert->declaredBy, $erklaert->name, $zeile->value, $edge->id, $position ?? $zeile->position, $aktiv ?? $zeile->aktiv);

                if ($neu->aktiv === $zeile->aktiv && $neu->position === $zeile->position) {
                    return false;
                }

                $gespeichert = $this->settings->addValue($neu);
                $this->resolver->forget();
                $this->note($node, $attribut, $edge, $this->stateWord($zeile), $this->stateWord($neu), $gespeichert->version);

                return true;
            }

            $zeile = $vorhanden;
        }

        $neu = $zeile;

        if ($aktiv !== null) {
            $neu = $neu->withAktiv($aktiv);
        }

        if ($position !== null) {
            $neu = $neu->movedTo($position);
        }

        if ($neu->aktiv === $zeile->aktiv && $neu->position === $zeile->position) {
            return false;
        }

        $this->settings->saveValue($neu, $zeile->version);
        $this->resolver->forget();
        $this->note($node, $attribut, $edge, $this->stateWord($zeile), $this->stateWord($neu), $zeile->version + 1);

        return true;
    }

    /** Zwei Zeilen nennen dasselbe Glied: dasselbe Objekt, oder denselben Wert. */
    private function sameEntry(SettingsValue $a, SettingsValue $b): bool
    {
        return $a->valueObjectId !== null
            ? $a->valueObjectId === $b->valueObjectId
            : $b->valueObjectId === null && $a->value->equals($b->value);
    }

    /** Schalter und Stelle eines Glieds, als Wort für das Buch. */
    private function stateWord(SettingsValue $row): TypedValue
    {
        return TypedValue::ofText(($row->aktiv ? 'on' : 'off') . ' @' . $row->position);
    }

    /**
     * Ein Objektattribut setzen — die Maske schickt den Namen der Wertklasse (`compact`), leer
     * heisst «keines mehr».
     *
     * ⚠️ *Am Knoten ersetzt die Wahl das erste Glied der Liste. An der Kante wird das geerbte Glied
     * abgeschaltet und ein eigenes davorgesetzt (5.5.1, 5.5.3) — die Zeilen des Knotens bleiben.*
     */
    private function putObject(Node $node, AttributeDeclaration $erklaert, string $name, ?Relation $edge, bool $holdHere = false): bool
    {
        $name   = trim($name);
        $quelle = $this->sourceObject($erklaert, $name);
        $klasse = $name === '' ? null : ($quelle?->klasse ?? $this->classOf($erklaert, $name));

        if ($name !== '' && $klasse === null) {
            throw SettingDoesNotApply::named($erklaert->name . ' = ' . $name);
        }

        $amKnoten = $this->rowsAt(['nodeId' => $node->id, 'objectId' => null], $erklaert, null);
        $anKante  = $edge === null ? [] : $this->rowsAt(['nodeId' => $node->id, 'objectId' => null], $erklaert, $edge);
        $erstes   = $edge === null ? ($amKnoten[0] ?? null) : ($anKante[0] ?? null);

        // ⚠️ **Was schon gilt, wird nicht noch einmal gesetzt** (Schritt 6 des Bauplans). *Die Maske schickt den
        // Wähler mit jedem Speichern; stünde hier ein Ersetzen, wischte es an der Kante die Schalter und Stellen
        // der Glieder weg — gemessen am 2026-09-11: zwei Zeilen fort, zwei neue, das umgeordnete Glied wieder hinten.*
        // ⚠️ *Ausser an der Kante mit dem Haken «override»: dann ist «dasselbe wie geerbt» eine bewusste eigene Zeile, auf der die
        // Einstellungen des Renderers danach für diese Stelle geändert werden (D-798). Steht die Zeile schon hier, bleibt es beim Nichtstun.*
        $geltend = $this->resolved($node, $edge)[$erklaert->name] ?? null;

        // ⚠️ *Und am Knoten ohne eigene Zeile ebenso: «jeder Knoten hat seinen Renderer» ([D-808](../../../docs/NewConcept/90-decision-log.md),
        // [D-823](../../../docs/NewConcept/90-decision-log.md)) heisst eine Zeile, auch wenn sie der Vorgabe gleicht.*
        if ($quelle !== null) {
            $hier = $erstes?->valueObjectId === null ? null : $this->settings->findObject($erstes->valueObjectId);

            if ($hier !== null && $hier->klasse === $quelle->klasse && $this->innerValues($hier->id) === $this->innerValues($quelle->id)) {
                return false;
            }
        } elseif ($klasse !== null && ($geltend?->value->text ?? null) === $name && ! ($holdHere && ($edge !== null ? $anKante === [] : $amKnoten === []))) {
            return false;
        }

        if ($quelle === null && $erstes !== null && $erstes->valueObjectId !== null && $klasse !== null
            && $this->settings->findObject($erstes->valueObjectId)?->klasse === $klasse) {
            return false;
        }

        if ($klasse === null) {
            if ($erstes === null) {
                return false;
            }

            $this->settings->forgetValue($erstes->id);

            if ($erstes->valueObjectId !== null && $erstes->relationId === null) {
                $this->settings->forgetObject($erstes->valueObjectId);
            }

            $this->resolver->forget();
            $this->note($node, $erklaert->name, $edge, TypedValue::ofText($name), null, $erstes->version);

            return true;
        }

        // ⚠️ *Dieselbe Klasse steht an dieser Stelle schon aktiv (ausser im ersten Glied, das gleich ersetzt wird) — kein zweites Glied (D-800).
        // Gemessen an `Projekte`: zwei Speichern in derselben Sekunde legten zweimal `form` an.*
        foreach ($edge === null ? $amKnoten : $anKante as $vorhanden) {
            if ($edge === null && $vorhanden->id === $erstes?->id) {
                continue;
            }

            if ($vorhanden->aktiv && $vorhanden->valueObjectId !== null && $this->settings->findObject($vorhanden->valueObjectId)?->klasse === $klasse) {
                return false;
            }
        }

        // ⚠️ **Derselbe Renderer wie geerbt, hier festgehalten: dasselbe Objekt, kein neues** (D-798, berichtigt) — *sein Befund: «compact is
        // selected for all unit values, so why is rendering not working». Gemessen an `Betriebsspannung`: das neue Objekt trug die Vorgaben
        // der Klasse (`with_label` an) statt der Einstellungen von Einheitenwert (`with_label` aus), und die Stückliste zeichnete drei
        // beschriftete Zeilen. Die Kante zeigt jetzt auf das geerbte Objekt; was dort anders sein soll, überschreibt eine Zeile mit Kante.*
        $geerbtesObjekt = $quelle === null && $edge !== null && $holdHere ? ($amKnoten[0] ?? null)?->valueObjectId : null;

        if ($geerbtesObjekt !== null && $this->settings->findObject($geerbtesObjekt)?->klasse === $klasse) {
            $this->settings->addValue(SettingsValue::objectAtNode($node->id, $erklaert->declaredBy, $erklaert->name, $geerbtesObjekt, $edge->id, 0));
            $this->resolver->forget();
            $this->note($node, $erklaert->name, $edge, null, TypedValue::ofText($name), 1);

            return true;
        }

        $objekt = $this->settings->addObject(SettingsObject::create($klasse));

        if ($quelle !== null) {
            $this->copyInnerValues($quelle->id, $objekt->id);
        }

        if ($edge === null) {
            // ⚠️ *Das erste Glied wird ersetzt: alte Zeile und altes Objekt wandern.*
            // ⚠️ *Und jede weitere eigene Zeile auf derselben Stelle mit ihm — zwei erste Glieder gibt es nicht (D-904). Gemessen an
            // `PC-Konfigurationen`: zweimal `table` an Stelle 1 aus einem doppelten Speichern; «form» ersetzte nur die erste, die zweite
            // gewann weiter, und seine Wahl schien nicht übernommen.*
            foreach ($erstes === null ? [] : $amKnoten as $alt) {
                if ($alt->id !== $erstes->id && $alt->position !== $erstes->position) {
                    continue;
                }

                $this->settings->forgetValue($alt->id);

                if ($alt->valueObjectId !== null) {
                    $this->settings->forgetObject($alt->valueObjectId);
                }
            }

            $this->settings->addValue(SettingsValue::objectAtNode($node->id, $erklaert->declaredBy, $erklaert->name, $objekt->id, null, $erstes?->position ?? 1));
        } else {
            // ⚠️ *An der Kante: das geerbte erste Glied aus, das eigene davor (5.5.1, 5.5.3).*
            foreach ($anKante as $alt) {
                $this->settings->forgetValue($alt->id);

                if ($alt->valueObjectId !== null && ! $this->objectUsedAtNode($amKnoten, $alt->valueObjectId)) {
                    $this->settings->forgetObject($alt->valueObjectId);
                }
            }

            $geerbt = $amKnoten[0] ?? null;

            if ($geerbt !== null && $geerbt->valueObjectId !== null) {
                $this->settings->addValue(SettingsValue::objectAtNode($node->id, $erklaert->declaredBy, $erklaert->name, $geerbt->valueObjectId, $edge->id, max(1, $geerbt->position), false));
            }

            $this->settings->addValue(SettingsValue::objectAtNode($node->id, $erklaert->declaredBy, $erklaert->name, $objekt->id, $edge->id, 0));
        }

        $this->resolver->forget();
        $this->note($node, $erklaert->name, $edge, null, TypedValue::ofText($name), $objekt->version);

        return true;
    }

    /**
     * Die Zusatzfunktionen einer Stelle auf einmal setzen, wie die Liste im Einstellungsbereich sie schickt
     * ([D-845](../../../docs/NewConcept/90-decision-log.md)) — je Glied ein Name und seine Felder, in der Reihenfolge der Liste.
     *
     * ⚠️ *Die Liste der Stelle wird ersetzt, nicht Glied für Glied abgeglichen: zwei Vorbelegungen derselben Art unterscheiden sich nur an
     * ihren Feldern, und ein umgestelltes Paar ist dasselbe Paar an anderer Stelle. Steht schon dasselbe da, geschieht nichts.*
     *
     * @param  list<array{name?: string, fields?: array<string, string>}> $wanted
     * @return bool Ob etwas geschrieben wurde.
     */
    public function putAddons(Node $node, array $wanted, ?Relation $edge = null): bool
    {
        $erklaert = $this->declarationOf($node, \Taxmod\Core\Addon\AddonRegistry::ATTRIBUTE, $edge);
        $soll     = [];

        foreach ($wanted as $eintrag) {
            $name   = trim((string) ($eintrag['name'] ?? ''));
            $klasse = $name === '' ? null : $this->addons?->classFor($name);

            if ($klasse === null) {
                throw SettingDoesNotApply::named($erklaert->name . ' = ' . $name);
            }

            $felder = [];

            foreach (Contracts::ofValueClass($klasse)->attributes as $feldName => $innen) {
                $wert = $this->parse($innen, (string) ($eintrag['fields'][$feldName] ?? ''));

                if ($wert !== null) {
                    $felder[$feldName] = $wert;
                }
            }

            $soll[] = [$klasse, $felder];
        }

        $vorhanden = $this->rowsAt(['nodeId' => $node->id, 'objectId' => null], $erklaert, $edge);
        $gleich    = count($vorhanden) === count($soll);

        foreach ($vorhanden as $stelle => $row) {
            if (! $gleich) {
                break;
            }

            $objekt = $row->valueObjectId === null ? null : $this->settings->findObject($row->valueObjectId);
            $ist    = [];

            foreach ($objekt === null ? [] : ($this->settings->valuesOfObjects([$objekt->id])[$objekt->id] ?? []) as $innen) {
                $ist[$innen->attribut] = $innen->value;
            }

            [$klasse, $felder] = $soll[$stelle];
            $gleich = $row->aktiv && $objekt?->klasse === $klasse && count($ist) === count($felder);

            foreach ($felder as $feldName => $wert) {
                $gleich = $gleich && isset($ist[$feldName]) && $ist[$feldName]->equals($wert);
            }
        }

        if ($gleich) {
            return false;
        }

        foreach ($vorhanden as $row) {
            $this->settings->forgetValue($row->id);

            if ($row->valueObjectId !== null) {
                $this->settings->forgetObject($row->valueObjectId);
            }
        }

        foreach ($soll as $stelle => [$klasse, $felder]) {
            $objekt = $this->settings->addObject(SettingsObject::create($klasse));

            foreach ($felder as $feldName => $wert) {
                $this->settings->addValue(SettingsValue::inObject($objekt->id, $klasse, $feldName, $wert, null));
            }

            $this->settings->addValue(SettingsValue::objectAtNode($node->id, $erklaert->declaredBy, $erklaert->name, $objekt->id, $edge?->id, $stelle));
        }

        $this->resolver->forget();
        $this->note(
            $node,
            $erklaert->name,
            $edge,
            TypedValue::ofText((string) count($vorhanden)),
            TypedValue::ofText(implode(', ', array_map(static fn (array $glied): string => Contracts::shortName($glied[0]), $soll))),
            1
        );

        return true;
    }

    /** Steht an dieser Stelle (Knoten oder Kante) schon ein anderes aktives Glied derselben Objektklasse? (D-800) */
    private function sameClassActiveAt(Node $node, AttributeDeclaration $erklaert, ?Relation $edge, SettingsValue $zeile): bool
    {
        if ($zeile->valueObjectId === null) {
            return false;
        }

        $klasse = $this->settings->findObject($zeile->valueObjectId)?->klasse;

        if ($klasse === null) {
            return false;
        }

        foreach ($this->rowsAt(['nodeId' => $node->id, 'objectId' => null], $erklaert, $edge) as $row) {
            if ($row->id === $zeile->id || ! $row->aktiv || $row->valueObjectId === null) {
                continue;
            }

            if ($this->settings->findObject($row->valueObjectId)?->klasse === $klasse) {
                return true;
            }
        }

        return false;
    }

    /** @param list<SettingsValue> $amKnoten */
    private function objectUsedAtNode(array $amKnoten, int $objectId): bool
    {
        foreach ($amKnoten as $row) {
            if ($row->valueObjectId === $objectId) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, \Taxmod\Core\Model\ResolvedSetting> */
    private function resolved(Node $node, ?Relation $edge): array
    {
        return $edge === null ? $this->resolver->forNode($node) : $this->resolver->forUseSite($edge, $node);
    }

    /**
     * Die Zeilen eines Attributs an einem Träger, am Knoten (`$edge` null) oder an dieser Kante.
     *
     * @param  array{nodeId: ?int, objectId: ?int} $traeger
     * @return list<SettingsValue>
     */
    /**
     * Die Erklärung eines Attributs: aus dem Vertrag des Knotens — oder aus der Klasse eines gewählten
     * Objekts (des Renderers, des Umrechnungssatzes), denn dessen Attribute heissen wie dort (3.3).
     */
    /**
     * «settings_object_id:N», as taxmod/fields shows a stored object, names that object as the model for a copy: its class and the
     * plain values inside it. A copy, not a share, so removing the source's field later does not take this use site's settings along.
     */
    private function sourceObject(AttributeDeclaration $erklaert, string $name): ?SettingsObject
    {
        if (preg_match('/^settings_object_id:(\d+)$/', $name, $treffer) !== 1) {
            return null;
        }

        $objekt = $this->settings->findObject((int) $treffer[1]);

        if ($objekt === null || ! is_a($objekt->klasse, $erklaert->objectClass, true)) {
            throw SettingDoesNotApply::named($erklaert->name . ' = ' . $name);
        }

        foreach ($this->settings->valuesOfObjects([$objekt->id])[$objekt->id] ?? [] as $row) {
            if ($row->valueObjectId !== null) {
                throw SettingDoesNotApply::named($erklaert->name . ' = ' . $name . ' (it holds an object of its own)');
            }
        }

        return $objekt;
    }

    private function copyInnerValues(int $from, int $into): void
    {
        foreach ($this->settings->valuesOfObjects([$from])[$from] ?? [] as $row) {
            $this->settings->addValue(SettingsValue::inObject($into, $row->klasse, $row->attribut, $row->value, $row->relationId, $row->position, $row->aktiv));
        }
    }

    /** @return list<string> The plain rows inside an object, comparable between two objects. */
    private function innerValues(int $objectId): array
    {
        $aus = [];

        foreach ($this->settings->valuesOfObjects([$objectId])[$objectId] ?? [] as $row) {
            $aus[] = implode('|', [$row->klasse, $row->attribut, (string) $row->relationId, $row->position, $row->aktiv ? 1 : 0, serialize($row->value)]);
        }

        sort($aus);

        return $aus;
    }

    private function declarationOf(Node $node, string $attribut, ?Relation $edge): AttributeDeclaration
    {
        $vertrag = Contracts::of($node->klasse);

        if (($erklaert = $vertrag->attribute($attribut)) !== null) {
            return $erklaert;
        }

        // ⚠️ *Ein Feld, das eine gewählte Zusatzfunktion an diesem Knoten bedingt (D-845) — nur am Knoten, nie an einer Kante.*
        if ($edge === null && ($erklaert = $this->resolver->requirementsAt($node)[$attribut] ?? null) !== null) {
            return $erklaert;
        }

        foreach ($this->resolver->chosenObjectClasses($node, $edge) as $klasse) {
            if (($erklaert = Contracts::ofValueClass($klasse)->attribute($attribut)) !== null) {
                return $erklaert;
            }
        }

        if ($edge === null && ($erklaert = $this->properties?->declaration($attribut)) !== null) {
            return $erklaert;
        }

        throw SettingDoesNotApply::named($attribut);
    }

    /**
     * Wer die Zeile trägt: der Knoten — oder das gewählte Objekt, dessen Klasse das Attribut erklärt.
     *
     * @return array{nodeId: ?int, objectId: ?int}
     */
    private function carrierOf(Node $node, AttributeDeclaration $erklaert, ?Relation $edge): array
    {
        if (Contracts::of($node->klasse)->attribute($erklaert->name) !== null || is_subclass_of($erklaert->declaredBy, \Taxmod\Core\Addon\Addon::class)
            || $erklaert->declaredBy === \Taxmod\Core\Model\Setting\NodeProperties::class) {
            return ['nodeId' => $node->id, 'objectId' => null];
        }

        foreach (Contracts::of($node->klasse)->attributes as $objektAttribut) {
            if ($objektAttribut->type !== AttributeType::Object) {
                continue;
            }

            $amKnoten = $this->rowsAt(['nodeId' => $node->id, 'objectId' => null], $objektAttribut, null);
            $anKante  = $edge === null ? [] : $this->rowsAt(['nodeId' => $node->id, 'objectId' => null], $objektAttribut, $edge);

            foreach ([...$anKante, ...$amKnoten] as $row) {
                if (! $row->aktiv || $row->valueObjectId === null) {
                    continue;
                }

                if ($this->settings->findObject($row->valueObjectId)?->klasse === $erklaert->declaredBy) {
                    return ['nodeId' => null, 'objectId' => $row->valueObjectId];
                }

                break;
            }
        }

        throw SettingDoesNotApply::named($erklaert->name);
    }

    private function rowsAt(array $traeger, AttributeDeclaration $erklaert, ?Relation $edge): array
    {
        $alle = $traeger['objectId'] !== null
            ? ($this->settings->valuesOfObjects([$traeger['objectId']])[$traeger['objectId']] ?? [])
            : ($this->settings->valuesOfNodes([$traeger['nodeId']])[$traeger['nodeId']] ?? []);

        $aus = [];

        foreach ($alle as $row) {
            if ($row->klasse === $erklaert->declaredBy && $row->attribut === $erklaert->name && $row->relationId === $edge?->id) {
                $aus[] = $row;
            }
        }

        usort($aus, static fn (SettingsValue $a, SettingsValue $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);

        return $aus;
    }

    /**
     * Zeichen aus der Maske → Wert des Typs, den der Vertrag nennt (3.1). Leer heisst «nichts».
     *
     * @throws SettingDoesNotApply bei einem Enum-Fall, den es nicht gibt, oder einem Verweis auf nichts
     */
    private function parse(AttributeDeclaration $erklaert, string $characters): ?TypedValue
    {
        $characters = trim($characters);

        if ($characters === '' && $erklaert->type !== AttributeType::Bool) {
            return null;
        }

        return match ($erklaert->type) {
            AttributeType::Bool    => TypedValue::ofBool($characters === '1' || $characters === 'true' || $characters === 'on'),
            AttributeType::Int     => preg_match('/^-?\d+$/', $characters) === 1 ? TypedValue::ofInt((int) $characters) : throw SettingDoesNotApply::named($erklaert->name . ' = ' . $characters),
            AttributeType::Decimal => preg_match('/^-?\d+(\.\d+)?$/', $characters) === 1 ? TypedValue::ofDecimal($characters) : throw SettingDoesNotApply::named($erklaert->name . ' = ' . $characters),
            AttributeType::Text    => TypedValue::ofText($characters),
            // ⚠️ *Ein Datum kommt in jeder Genauigkeit der Werte an (D-737) und wird wie eines gelesen; abgelegt wird der Zeitstempel als Text.*
            AttributeType::Date    => TypedValue::ofText((string) (new \Taxmod\Core\Model\Type\DateTimeType())->valueFrom($characters)->date),
            AttributeType::Enum    => in_array($characters, $erklaert->enumCases(), true) ? TypedValue::ofText($characters) : throw SettingDoesNotApply::named($erklaert->name . ' = ' . $characters),
            AttributeType::NodeRef => TypedValue::ofReference($this->nodeNamed($erklaert, $characters)),
            AttributeType::RelationRef => ctype_digit($characters) ? TypedValue::ofRelationReference((int) $characters) : throw SettingDoesNotApply::named($erklaert->name . ' = ' . $characters),
            AttributeType::Object  => null,
        };
    }

    /** Der Knoten der Verweisklasse mit diesem Namen — die Maske schickt Worte (D-105). */
    private function nodeNamed(AttributeDeclaration $erklaert, string $name): int
    {
        if (ctype_digit($name) && $this->nodes->find((int) $name)?->klasse === $erklaert->refersTo) {
            return (int) $name;
        }

        foreach ($erklaert->refersTo === null ? [] : $this->nodes->ofClass($erklaert->refersTo) as $knoten) {
            if ($knoten->name === $name) {
                return $knoten->id;
            }
        }

        throw SettingDoesNotApply::named($erklaert->name . ' → ' . $name);
    }

    /** @return class-string|null */
    private function classOf(AttributeDeclaration $erklaert, string $name): ?string
    {
        if ($erklaert->objectClass === \Taxmod\Core\Renderer\Renderer::class) {
            return $this->renderers->classFor($name);
        }

        if ($erklaert->objectClass === \Taxmod\Core\Converter\Converter::class) {
            return $this->converters?->classFor($name);
        }

        if ($erklaert->objectClass === \Taxmod\Core\Addon\Addon::class) {
            return $this->addons?->classFor($name);
        }

        // ⚠️ *Eine feste Wertklasse — der Umrechnungssatz — hat keine Registratur: ihr Name ist ihr Kurzname.*
        if (! interface_exists($erklaert->objectClass) && class_exists($erklaert->objectClass) && strcasecmp($name, Contracts::shortName($erklaert->objectClass)) === 0) {
            return $erklaert->objectClass;
        }

        return null;
    }

    /** Ins Buch, mit der Version der Zeile, die der Akt erzeugt hat (D-536). */
    private function note(Node $node, string $attribut, ?Relation $edge, ?TypedValue $vorher, ?TypedValue $nachher, ?int $version = null): void
    {
        if ($this->changelog === null) {
            return;
        }

        $this->report(
            $edge?->id ?? $node->id,
            $edge === null ? 'node' : 'relation',
            'setting ' . $attribut,
            $vorher?->rawValue(),
            $nachher?->rawValue(),
            $version
        );
    }
}
