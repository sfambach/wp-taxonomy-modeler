<?php declare(strict_types=1);

namespace Taxmod\Core\Renderer;

use Taxmod\Core\Description\FormView;
use Taxmod\Core\Model\Identity;
use Taxmod\Core\Model\LivePresets;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\SimpleType;

/**
 * A node's attributes stacked as a form ([D-098](../../../docs/NewConcept/90-decision-log.md),
 * [D-091](../../../docs/NewConcept/90-decision-log.md)) — the first **structural** renderer.
 *
 * ⚠️ **Structural means chosen for what a subject *is*, not for what it holds**, so `handles()` is
 * empty. Until this class existed, `eligibleFor()` on a node with no simple type honestly returned
 * nothing at all — a supplier could be given no renderer, because none fitted a supplier.
 *
 * ⚠️ **It lays out parts the descent drew; it does not draw them.**
 * [R46](../../../docs/NewConcept/30-renderer.md#r46r47--a-container-renderer-is-the-same-recursion)
 * wants *every cell back through the registry*, and a renderer reaches out to nothing (D-159) — so
 * the container cannot be what asks. The members arrive in {@see RenderContext::$parts}.
 *
 * ⚠️ **The order is [R75](../../../docs/NewConcept/30-renderer.md#the-default-layout) /
 * [D-118](../../../docs/NewConcept/90-decision-log.md), reasons and all, and it is written down
 * there so nobody improves it away:**
 *
 * ```mermaid
 * flowchart TD
 *   A["1 · read-only values<br/>context, not something to fill in"] --> B["2 · ordinary fields"]
 *   B --> C["3 · booleans, collected"]
 *   C --> D["4 · multi-valued attributes"]
 * ```
 *
 * ⚠️ **And `position` orders *within* a group** ([D-082](../../../docs/NewConcept/90-decision-log.md)):
 * *the rule defines the groups, and position orders within a group* — so an author who ordered
 * attributes carefully does not find them rearranged.
 *
 * @see docs/NewConcept/30-renderer.md
 */
final class FormRenderer extends RendererNode
{
    public const NAME = 'form';

    public function supports(): array
    {
        return [Purpose::Display, Purpose::Edit];
    }

    /** @return list<SimpleType> Empty: it is chosen for what a subject **is**. */
    public function handles(): array
    {
        return [];
    }

    /**
     * ⚠️ **A node, not a use site.** D-098 says *a node's attributes*; what a form of an **relation**
     * would mean — the target's attributes, or the relation's own — is not decided, and answering it
     * here by accident is how a concept acquires a rule nobody wrote.
     */
    public function fits(Renderable $subject): bool
    {
        return $subject instanceof Node;
    }

    public function render(Renderable $subject, RenderContext $context): RenderResult
    {
        $rows      = [];
        $usedRelations = [];

        foreach ($this->grouped($context->surroundings->parts) as $part) {
            if ($part->isHidden()) {
                // R11, and R75's level dependency: `hide` overrides the layout wherever it
                // matters. A hidden member takes no row at all.
                continue;
            }

            $usedRelations = [...$usedRelations, ...$part->result->usedRelations];
            $rows      = [...$rows, ...$this->row($part, $context->surroundings->addable, $context->purpose === Purpose::Edit)];
        }

        // ⚠️ *Für Leser fällt eine leere Zeile weg (Stefan 05.12.2026, Beitrag 10732: «Herkunft», «Oberfläche» … standen leer da);
        // in der Eingabe und in der Admin-Vorschau bleibt sie — dort ist sie der Ort, an dem der Wert hingehört.*
        $fuerLeser = $context->purpose === Purpose::Display && $context->level === Level::FrontEnd;

        return RenderResult::described(new FormView($rows, $context->surroundings->addWords, $fuerLeser), ...array_values(array_unique($usedRelations)));
    }

    /**
     * R75's four groups, with `position` inside each.
     *
     * ⚠️ **Group four is empty in practice and that is not a bug.** Multiplicity above one is not
     * storable yet — [D-232](../../../docs/NewConcept/90-decision-log.md)'s path index is designed
     * and not built — so nothing reaches it. The group exists because the order is decided, and
     * leaving it out would mean rediscovering it later.
     *
     * @param  list<RenderedField> $parts
     * @return list<RenderedField>
     */
    private function grouped(array $parts): array
    {
        $groups = [1 => [], 2 => [], 3 => [], 4 => []];

        foreach ($parts as $part) {
            $groups[$this->groupOf($part)][] = $part;
        }

        $ordered = [];

        // ⚠️ **Innerhalb der Gruppe bleibt die Reihenfolge, in der die Felder ankommen** — sein Befund am
        // 2026-09-12: *«Reihenfolge stimmt nicht»*, die Feldliste zeigte Name vor Vorname, die Vorschau
        // Vorname vor Name. *Hier stand ein Sortieren nach `sort_order` der Kante, und das ist die
        // Stellung beim **Besitzer** — die Anordnung, die am Kind gilt (D-698), kennt nur der Aufrufer,
        // und er hat sie schon hergestellt. Ein Renderer, der neu sortiert, wirft sie weg.*
        foreach ($groups as $group) {
            $ordered = [...$ordered, ...$group];
        }

        return $ordered;
    }

    private function groupOf(RenderedField $part): int
    {
        return match (true) {
            // ⚠️ **Einstellungen zuletzt, auf sein Wort:** *«das verstehe ich auch nicht, aber bitte
            // hinten anhängen».* *Er hat es im Datensatzblock von `Adresse` gesehen: dort stand
            // `Street`, dann `Display Option`, dann `No.`, dann `validator` — **zwischen** den Feldern,
            // weil sie von der Wurzel geerbt sind und deren Kanten die kleineren Positionen haben.*
            //
            // ⚠️ *Die vierte Gruppe war angelegt und leer. **Und die Prüfung steht zuerst**, weil ein
            // `read_only` sonst in Gruppe 1 landet und ein `validator` in Gruppe 2 — die Einstellungen
            // wären über drei Gruppen verstreut statt hinten.*
            //
            // ⚠️ *`position` ordnet weiterhin **innerhalb** der Gruppe
            // ([D-407](../../../docs/NewConcept/90-decision-log.md)) — sie sagt die Reihenfolge unter
            // Geschwistern, nicht den Rang zwischen Feld und Einstellung.*
            $part->relation->isSetting()         => 4,
            $part->readOnly                  => 1,
            $part->type === SimpleType::Bool => 3,
            default                          => 2,
        };
    }

    /**
     * ⚠️ **The label is the attribute's name, and that is a gap named rather than filled.** A field
     * in a form should read its label in the **`form` role** ([D-196](../../../docs/NewConcept/90-decision-log.md)
     * seeds one by that name), which means the label has to arrive in the context the way a
     * reference's does (D-363). *Until it does this shows the relation's internal name, which is the
     * same honesty the chain itself ends on — a node's own name, never nothing (D-020).*
     *
     * ⚠️ **Und hinter dem Feld das Fragezeichen, wo eine Hilfe geschrieben ist**
     * ([D-662](../../../docs/NewConcept/90-decision-log.md)). *Hier je Feld und nicht gesammelt: ein
     * Formular hat je Feld eine **Zeile**, also steht das Zeichen dort, wo es hingehört. Gesammelt
     * wird nur im waagerechten `compact` ({@see CompactRenderer}), wo die Felder ein Leerzeichen
     * trennt.*
     */
    /** @return list<array{name: string, field: ?\Taxmod\Core\Description\Describes, hint: string}> */
    /** @param array<int, bool> $addable D-1571: relation id → empty (true) or holding a value (false) */
    private function row(RenderedField $part, array $addable = [], bool $editing = false): array
    {
        $stueck = $part->result->piece();

        // ⚠️ **Ein geschachteltes Formular ist eine Trennzeile mit dem Namen, und seine Felder stehen in
        // derselben Beschriftungsspalte** ([D-725](../../../docs/NewConcept/90-decision-log.md)). *Sein Wort am
        // 2026-09-11: «darstellung trennzeile mit addresse und dann labels ganz links.» Das innere Formular
        // ist schon flach — seine eigenen Teile gingen durch dieselbe Stelle —, also kommen nur seine Zeilen
        // hinter den Namen.*
        // D-1909: a field that follows the node chosen in another field is drawn anew when that choice changes (D-1551) — one part
        // to put in place, so a nested form (a unit value) stays inside its own line here.
        $folgt = $editing ? ($part->siteSettings[LivePresets::FOLLOWS] ?? null)?->value->reference : null;

        if (($folgt ?? 0) <= 0 && $part->rendererName === self::NAME && $stueck instanceof FormView && $stueck->lines !== []) {
            return [['name' => $part->relation->name, 'field' => null, 'hint' => ''], ...$stueck->lines];
        }

        $line = ['name' => $part->relation->name, 'field' => $stueck, 'hint' => $part->hint];

        if ($folgt !== null && $folgt > 0) {
            $line += ['follows' => (int) $folgt, 'follower' => $part->relation->id];
        }

        return [isset($addable[$part->relation->id]) ? $line + ['relation' => $part->relation->id, 'addable' => $addable[$part->relation->id]] : $line];
    }
}
