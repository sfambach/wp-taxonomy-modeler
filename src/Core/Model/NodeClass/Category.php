<?php declare(strict_types=1);

namespace Taxmod\Core\Model\NodeClass;

/**
 * **Kategorie** — ein Knoten ohne besondere Funktion: er ordnet, und er trägt Felder.
 *
 * ⚠️ **Sein Wort** ([D-716](../../../../docs/NewConcept/90-decision-log.md)): *«alle anderen knoten,
 * die keine spezielle funktion haben, sind Kategorieknoten — sie dienen zur strukturierung und lassen
 * grundsätzlich alle unterklassen zu.»* Und: *«somit vielleicht der standard, bis der benutzer etwas
 * anderes auswählt.»*
 *
 * *Darum ist sie die Vorwahl, wo keine Klasse etwas anderes sagt, und erlaubt alles als Kind
 * (Anforderung 2.2.4).*
 *
 * @see docs/einstellungen-anforderungen.md
 */
final class Category implements NodeClass
{
    use NodeAttributes;

    /**
     * Welche Felder diesen Knoten in einer Zusammenfassung ausmachen ([D-753](../../../../docs/NewConcept/90-decision-log.md)) —
     * Vorgabe am Knoten, an der Kante überschreibbar. *Sein Wort: «aber wenn wirs am Knoten haben, können wirs an der
     * Kante so übernehmen».*
     *
     * @var list<int> Kanten-Ids
     */
    #[Attribut(listOf: 'relation')]
    public array $summary_fields = [];

    /**
     * N27 (2.0): what stands between the parts of the name rule above, gap by gap — «|» between entries, «_» for a space, an empty
     * entry joins the parts («74HCT125»). Empty: « · » everywhere. Read where the rule comes from.
     */
    #[Attribut]
    public string $namens_trenner = '';

    /** Text before a record's own word where it is named after its holder (D-903), «_» for a space: «Rev_» → «… · Rev 1». */
    #[Attribut]
    public string $namens_vorsatz = '';

    /**
     * Welche Felder des verwiesenen Satzes eine Tabelle als eigene Spalten neben dem Verweis zeigt ([D-955](../../../../docs/NewConcept/90-decision-log.md)) —
     * gesetzt am Ziel des Verweises, an der Kante überschreibbar. *Sein Wort: «in der bom links zu ihnen» (den Datenblättern des Bauteils).*
     *
     * @var list<int> Kanten-Ids
     */
    #[Attribut(listOf: 'relation')]
    public array $target_columns = [];

    /**
     * Zwei Felder, die im Namen als Raster stehen: das erste die Reihen, das zweite die Gesamtzahl — der Name liest
     * «Reihen×(Gesamt/Reihen)» statt der Gesamtzahl, ohne Reihen «1×Gesamt» ([D-1390](../../../../docs/NewConcept/90-decision-log.md),
     * [D-1327](../../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «reihen sieht man nicht und zeilen gibts auch nur die polzahl».*
     * Gesetzt am Knoten, geerbt nach unten; der nächste Vorfahr mit einer Angabe gewinnt.
     *
     * @var list<int> Kanten-Ids: [Reihen, Gesamt]
     */
    #[Attribut(listOf: 'relation')]
    public array $raster_felder = [];

    public const RASTER_FELDER = 'raster_felder';

    /**
     * D-1399: fields that a record's name shows as one measure — their numbers joined by « × » and the shared unit once:
     * «6 × 6 × 13 mm» instead of «6 mm · 6 mm · 13 mm». An empty field drops out; parts with different units keep their own.
     * Set at the node, inherited down; the nearest owner naming fields wins.
     *
     * @var list<int> Kanten-Ids in the order they are written, e.g. [Länge, Breite, Höhe]
     */
    #[Attribut(listOf: 'relation')]
    public array $mass_felder = [];

    public const MASS_FELDER = 'mass_felder';

    /**
     * Which fields the head of a record page shows beside the record's number and path, in this order (Stefan 2026-12-18: «der soll
     * ja die wichtigsten Daten eines Objekts zeigen. Und das Bild.»). Set at the node, inherited down; the nearest owner naming fields
     * wins. None: the head shows number, path and the pictures only.
     *
     * @var list<int> Kanten-Ids
     */
    #[Attribut(listOf: 'relation')]
    public array $head_fields = [];

    public const HEAD_FIELDS = 'head_fields';

    /**
     * D-1379: at the use site (this node, a field), which branches a choice offers — the nodes named and everything below them; empty: the
     * whole target. Inherited down, the nearest owner naming it wins. *His case: a resistor in «THT» chooses only THT packages.*
     *
     * @var list<int> Knoten
     */
    #[Attribut(listOf: 'node')]
    public array $wahl_unter = [];

    public const WAHL_UNTER = 'wahl_unter';

    /**
     * D-1379: at the use site, the choice that stands chosen while the record holds none — saved with the record, changeable.
     *
     * @var list<int> one node; the first counts
     */
    #[Attribut(listOf: 'node')]
    public array $wahl_vorgabe = [];

    public const WAHL_VORGABE = 'wahl_vorgabe';

    /**
     * D-1642: at the use site of a record choice (this node, a field), the composition of the same row that takes the choice's
     * demands — one entry per key value of the chosen record whose rule differs from its category's. Set, the tree dialog shows
     * the key values of the chosen record as chips with a rule each; unset, its chips are words as before (D-1590). Inherited
     * down, the nearest owner naming it wins.
     *
     * @var list<int> one relation id; the first counts
     */
    #[Attribut(listOf: 'relation')]
    public array $vorgaben_feld = [];

    public const VORGABEN_FELD = 'vorgaben_feld';

    public static function allowedChildClasses(): array
    {
        return [];
    }

    public static function defaultChildClass(): string
    {
        return self::class;
    }

    public static function classIcon(): string
    {
        return 'category';
    }

    public static function classKey(): string
    {
        return 'category';
    }

    public static function allowedMultiplicities(): array
    {
        return [];
    }
}
