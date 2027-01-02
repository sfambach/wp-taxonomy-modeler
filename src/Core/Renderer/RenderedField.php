<?php declare(strict_types=1);

namespace Taxmod\Core\Renderer;

use Taxmod\Core\Model\Relation;
use Taxmod\Core\Model\SimpleType;

/**
 * One drawn attribute, with what was used to draw it.
 *
 * ⚠️ **The type and the renderer travel out with the markup on purpose.** A caller that had to
 * re-derive *which renderer drew this* in order to say anything about it would be resolving the
 * chain a second time, and the second answer is the one that drifts. Same reason
 * {@see RenderResult} carries its relations rather than only its string (D-021).
 *
 * @see docs/NewConcept/30-renderer.md
 */
final class RenderedField
{
    /**
     * @param bool $readOnly What the chain resolved for `read_only` — carried because the
     *                       **layout** needs it: R75 puts read-only values first, as *context*
     *                       rather than as something to fill in. Re-deriving it in a container
     *                       would mean resolving the chain a second time.
     */
    public function __construct(
        public readonly Relation $relation,
        public readonly ?SimpleType $type,
        public readonly string $rendererName,
        public readonly RenderResult $result,
        public readonly bool $readOnly = false,
        /**
         * Wo dieser Wert unter seinem Feld sitzt — leer für den einzigen.
         *
         * ⚠️ **Es gibt ihn, weil mehrere Werte mehrere Pfade sind**
         * ([D-530](../../../docs/NewConcept/90-decision-log.md)): drei Werte eines Feldes teilen sich
         * **eine Kante und einen Pfad**, also kann keines von beiden sie auseinanderhalten — **die
         * Zeilen-Id kann es**, und sie war immer da. *Und {@see RepeatableRenderer} ordnet jedem
         * Eintrag sein «entfernen» darüber zu — **nicht über die Stellung in der Liste**, denn die
         * verschiebt sich beim Entfernen und der nächste Klick träfe den falschen.*
         */
        public readonly string $valueId = '',
        /**
         * Die Hilfe zu diesem Feld — leer heisst: keine, und dann steht kein Fragezeichen da.
         *
         * ⚠️ **[D-662](../../../docs/NewConcept/90-decision-log.md):** *«überall dort, wo help label
         * ist, sollte auch ein kleines Fragezeichen hinter dem Feld stehen.»* *Es ist die
         * Beschriftung in der Rolle `help` am Ziel der Kante, in dieser Sprache — **Modellinhalt**,
         * den er selbst schreibt, und darum kein Software-Text
         * ([D-580](../../../docs/NewConcept/90-decision-log.md), [D-646](../../../docs/NewConcept/90-decision-log.md)).*
         *
         * ⚠️ **Sie reist mit dem Teil, aus demselben Grund wie `$readOnly` daneben:** *ein Behälter
         * legt aus, was er bekommen hat, und darf nichts nachschlagen
         * ([D-159](../../../docs/NewConcept/90-decision-log.md)). Der waagerechte `compact` braucht
         * **alle** Hilfen der Zeile auf einmal, um **ein** Zeichen daraus zu machen — die einzige
         * Stelle, die sie alle sieht, ist der Behälter.*
         */
        public readonly string $hint = '',
        /**
         * Die Zeilen eines zusammengesetzten Feldes, wie der Abstieg sie gezeichnet hat — leer für ein einfaches.
         *
         * ⚠️ *Für {@see ComplexRenderer} ([D-758](../../../docs/NewConcept/90-decision-log.md)): er legt die Felder des
         * Teils selbst als Formular oder Tabelle aus und braucht sie dazu einzeln, nicht als fertiges Markup.*
         *
         * @var list<list<RenderedField>>
         */
        public readonly array $rows = [],
        /**
         * Der Wert in einfachen Worten, ohne Bedienelement — die Zusammenfassung eines tiefer liegenden Teils (D-758).
         */
        public readonly string $summary = '',
        /**
         * Je Zeile in {@see $rows} ihr Knopf zum Entfernen, beschrieben — `null`, wo keiner gilt (D-758).
         *
         * @var list<\Taxmod\Core\Description\Describes|null>
         */
        public readonly array $rowActs = [],
        /** Was hinter den Zeilen steht — der Knopf, der eine hinzufügt (D-758). */
        public readonly ?\Taxmod\Core\Description\Describes $after = null,
        /**
         * Was an dieser Stelle selbst eingestellt ist, für die Zeilen in {@see $rows} — etwa eine Tabelle ohne Kopfzeile (D-999).
         *
         * ⚠️ *Mitgegeben, weil {@see ComplexRenderer} die Zeilen selbst auslegt und nichts nachschlagen darf
         * ([D-159](../../../docs/NewConcept/90-decision-log.md)); ohne sie galt dort nur, was am Halter eingestellt war.*
         *
         * @var array<string, \Taxmod\Core\Model\ResolvedSetting>
         */
        public readonly array $siteSettings = [],
    ) {
    }

    /** The same field, showing another piece — a result redrawn after the descent (D-1890). */
    public function showing(?\Taxmod\Core\Description\Describes $piece): self
    {
        if ($piece === null || $piece === $this->result->piece) {
            return $this;
        }

        return new self($this->relation, $this->type, $this->rendererName, $this->result->showing($piece), $this->readOnly, $this->valueId,
            $this->hint, $this->rows, $this->summary, $this->rowActs, $this->after, $this->siteSettings);
    }

    /**
     * Whether the model asked for this not to appear at all.
     *
     * ⚠️ **Showing nothing is the answer, not a flag beside it** (asked of the edge, A20). `hide` is resolved in the renderer
     * (R11), and a second boolean saying the same thing would be the same fact twice — and the
     * two would eventually disagree.
     */
    public function isHidden(): bool
    {
        return ! Shows::anything($this->result->piece);
    }

    /** Drawn by the fallback: nobody chose, and the type has no default either (R14b). */
    public function hasNoRenderer(): bool
    {
        return $this->rendererName === PlainRenderer::NAME;
    }
}
