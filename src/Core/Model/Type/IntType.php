<?php declare(strict_types=1);

namespace Taxmod\Core\Model\Type;

use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\TypedValue;

/**
 * Ganze Zahlen. Nie Fliesskomma — ein Preis und eine Toleranz sind exakt
 * ([D-057](../../../../docs/NewConcept/90-decision-log.md)).
 *
 * @see docs/NewConcept/10-domain-core.md
 */
final class IntType extends SpecialisedType
{
    // ⚠️ **Die Attribute des Typs** (Anforderung 3.6.2; sein Beispiel: *«`integer_node` hat die
    // Attribute `max` vom Typ int, `min` vom Typ int»*). *Ohne Vorgabe heisst: keine Grenze.*
    // ⚠️ *Ein Band «bounds» — sein Wort am 2026-09-12: «vielleicht sollte wir eine gruppe daraus machen min, max, step» (D-736).*
    #[\Taxmod\Core\Model\NodeClass\Attribut(band: 'bounds')]
    public ?int $min = null;

    #[\Taxmod\Core\Model\NodeClass\Attribut(band: 'bounds')]
    public ?int $max = null;

    #[\Taxmod\Core\Model\NodeClass\Attribut(band: 'bounds')]
    public int $step = 1;

    public function type(): SimpleType
    {
        return SimpleType::Int;
    }

    public function nodeName(): string
    {
        return 'Integer';
    }

    public function humanName(): string
    {
        return 'integer';
    }

    public function column(): string
    {
        return 'value_int';
    }

    /** Stefan 2026-12-02 «leerzeichen waren das problem beim preis also immer trim vorsehen»: spaces at the edge pass; valueFrom() trims them. */
    public function pattern(): ?string
    {
        return '\s*[+\-]?\d+\s*';
    }

    public function inputMode(): ?string
    {
        return 'numeric';
    }

    /** ⚠️ *Die Frage des Eigentümers am 2026-09-05, und hier steht die Antwort: ja.* */
    public function hasBounds(): bool
    {
        return true;
    }

    public function valueFrom(string $characters): TypedValue
    {
        $this->mustMatchItsShape($characters);

        return TypedValue::ofInt((int) ltrim($characters, '+'));
    }
}
