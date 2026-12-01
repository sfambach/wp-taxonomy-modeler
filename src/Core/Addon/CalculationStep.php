<?php declare(strict_types=1);

namespace Taxmod\Core\Addon;

use Taxmod\Core\Model\NodeClass\Attribut;
use Taxmod\Core\Model\NodeClass\FieldSource;

/**
 * Ein Rechenschritt an einem Feld: das Feld wird aus anderen Feldern desselben Satzes gerechnet statt eingegeben — oder, rückwärts
 * (D-1629), als Summe über die Sätze, die auf ihn zeigen
 * ([D-1022](../../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ *Sein Wort: «Lieferkosten und Steuern anteilig als Feld … und daraus dann den Einstandspreis berechnest». Mehrere Schritte an
 * derselben Kante sind die Formel, gelesen von oben nach unten wie ein Rechenstreifen — `+ Preis gesamt`, `+ Versand anteilig`,
 * `÷ Anzahl`. Der erste Schritt beginnt bei null.*
 *
 * ```mermaid
 * flowchart LR
 *   S["Schritte der Kante, in ihrer Reihenfolge"] --> R["0 + a + b ÷ c"]
 *   R --> W["Feld geschrieben, nur wenn es sich ändert"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1022
 */
final class CalculationStep implements Addon
{
    public const NAME = 'calculate';

    #[Attribut]
    public CalculationOperation $operation = CalculationOperation::Plus;

    /** Das Feld des Satzes, mit dem gerechnet wird — nur Felder des Knotens, von dem die Kante ausgeht. */
    #[Attribut(refersTo: 'relation', fieldsFrom: FieldSource::Owner)]
    public ?int $field = null;

    /**
     * D-1393: a reference field of this record — the step then reads `field` on the record it points at (the material of a BOM line).
     * Empty: the field of this record itself.
     */
    #[Attribut(refersTo: 'relation', fieldsFrom: FieldSource::Owner)]
    public ?int $via = null;

    /**
     * D-1629 (Stefan 2026-12-01 «Gesamtzeit, das errechnet wird aus den Zeiten»): backwards — an edge of another node that points at
     * this record; the step then sums `field` over every record pointing here through it (the time entries of an order). Empty: no.
     */
    #[Attribut(refersTo: 'relation')]
    public ?int $from = null;

    /** D-1629: with `from`, only the pointing records whose field `where` holds `equals` (the kind «build»). Empty: all. */
    #[Attribut(refersTo: 'relation')]
    public ?int $where = null;

    #[Attribut]
    public string $equals = '';

    public function name(): string
    {
        return self::NAME;
    }

    public function sites(): array
    {
        return [AddonSite::Edge];
    }

    public function requirements(): array
    {
        return [];
    }
}
