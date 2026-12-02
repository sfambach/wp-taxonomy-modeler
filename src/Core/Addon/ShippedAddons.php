<?php declare(strict_types=1);

namespace Taxmod\Core\Addon;

/** Die Zusatzfunktionen, die mitkommen ([D-845](../../../docs/NewConcept/90-decision-log.md)). */
final class ShippedAddons
{
    public static function registry(): AddonRegistry
    {
        $registry = new AddonRegistry();
        $registry->add(new PresetAddon());
        $registry->add(new PickRowsAddon());
        $registry->add(new RangeValidator());
        $registry->add(new ShapeValidator());
        $registry->add(new SyntaxValidator());
        $registry->add(new CalculationStep());
        $registry->add(new TextStep());
        $registry->add(new MetricAddon());
        $registry->add(new VariantAddon());
        $registry->add(new VariantOfAddon());
        $registry->add(new ChoiceFromFieldAddon());
        $registry->add(new ConfidentialAddon());
        $registry->add(new SubstituteAddon());

        return $registry;
    }
}
