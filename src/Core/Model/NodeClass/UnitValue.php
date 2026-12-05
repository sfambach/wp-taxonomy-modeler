<?php declare(strict_types=1);

namespace Taxmod\Core\Model\NodeClass;

/**
 * **Einheitenwert** — Zahl + Einheit + Präfix, der Knoten, der «Basiseinheit» wählt.
 *
 * ⚠️ *K3 auf der Protokollseite, von ihm bestätigt ([D-719](../../../../docs/NewConcept/90-decision-log.md)):
 * «Einheitenwert — eigene Klasse: Zahl + Einheit + Präfix; die Klasse, die ‹Basiseinheit› wählt.»
 * Der Knoten selbst ist gesät ({@see \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId()},
 * [D-510](../../../../docs/NewConcept/90-decision-log.md)); hier bekommt er seine Klasse.*
 *
 * @see docs/einstellungen-anforderungen.md
 */
final class UnitValue implements NodeClass
{
    use NodeAttributes;

    /**
     * Welche Einheiten ein Feld dieses Typs anbietet — leer heisst alle; genau eine heisst vorgewählt und nicht änderbar.
     *
     * ⚠️ **Sein Wort** ([D-783](../../../../docs/NewConcept/90-decision-log.md)): *«shrink the available base units for these
     * fields in the settings so that we say only Ohms allowed, and so this is preselected and not changeable … das ist doch
     * das Gleiche wie bei den Präfixes».* *Gesetzt am Feld (der Verwendungsstelle), gelesen, wenn der Teil gezeichnet wird.*
     *
     * @var list<int> Knoten der Klasse Einheit
     */
    #[Attribut(listOf: 'node', refersTo: Unit::class, from: Anchor::Units)]
    public array $erlaubte_einheiten = [];

    public const ERLAUBTE_EINHEITEN = 'erlaubte_einheiten';

    /**
     * Welcher Präfix in der Maske vorgewählt steht, solange der Teil keinen trägt — änderbar, nicht gespeichert, bevor eine Zahl
     * dasteht ([D-1389](../../../../docs/NewConcept/90-decision-log.md)). *Sein Wort: «raster mass sollte default bei präfix milli
     * haben also mm».* Gesetzt am Feld (der Verwendungsstelle), wie {@see self::$erlaubte_einheiten}.
     */
    #[Attribut(refersTo: Constant::class, from: Anchor::Prefixes)]
    public ?int $vorgabe_praefix = null;

    public const VORGABE_PRAEFIX = 'vorgabe_praefix';

    /**
     * D-1667: welche Einheit in der Maske vorgewählt steht, solange der Teil keine trägt — wie {@see self::$vorgabe_praefix} nur
     * gezeichnet, nicht gespeichert, und nur, wenn die Verwendungsstelle sie erlaubt. *Sein Wort 2026-12-03: «aber stück sollte
     * vorbeleter standard sein».* Am Datenelement oder am Feld gesetzt; ein Kind erbt sie wie den Präfix.
     */
    #[Attribut(refersTo: Unit::class, from: Anchor::Units)]
    public ?int $vorgabe_einheit = null;

    public const VORGABE_EINHEIT = 'vorgabe_einheit';

    /**
     * D-1612: the field of the same node that holds since when a stopwatch runs for this duration — set at the field (the use
     * site), never at the data element, which knows no node. Set: the duration shows ▶/⏸; empty: no stopwatch. *His word
     * 2026-12-01: «starten und dann die Zeit läuft und stoppen und dann hat er das in dem Feld».*
     */
    #[Attribut(refersTo: 'relation')]
    public ?int $stoppuhr_seit = null;

    public const STOPPUHR_SEIT = 'stoppuhr_seit';

    /**
     * D-1643: the field of the colour table (the master data «Farben») that holds a colour's ring value — a digit 0…9, or the power of
     * ten −2…9. Set at the data element; the table is the node that owns the field. *Stefan 02.12. «1-4 ja»: ring colours refer to «Farben».*
     */
    #[Attribut(refersTo: 'relation')]
    public ?int $farbcode_wert = null;

    public const FARBCODE_WERT = 'farbcode_wert';

    /** D-1643: the field of the colour table that holds the tolerance a colour stands for (a range in %). */
    #[Attribut(refersTo: 'relation')]
    public ?int $farbcode_toleranz = null;

    public const FARBCODE_TOLERANZ = 'farbcode_toleranz';

    /**
     * D-1643: the field of the same record that holds the tolerance its rings end with — set at the field (the use site), like
     * {@see self::$stoppuhr_seit}, because the data element knows no record. *His «ja» to «ein Renderer über Wert und Toleranz».*
     */
    #[Attribut(refersTo: 'relation')]
    public ?int $toleranz_feld = null;

    public const TOLERANZ_FELD = 'toleranz_feld';

    /**
     * D-1715: how many decimals a number of this data element shows at least — 2 for a sum of money, so «2,90 €» and not «2,9 €»
     * (Stefan 05.12.2026: «Euro hätte ich immer in 2,90 und nicht 2,9»). Set at a group such as «Geldbetrag», its children inherit
     * it; the stored value does not change. Null: as stored, without trailing zeros.
     */
    #[Attribut]
    public ?int $min_nachkommastellen = null;

    public const MIN_NACHKOMMASTELLEN = 'min_nachkommastellen';

    // ⚠️ *Sein Wort zum Displaynamen «20 Zeichen · 4 Zeichen» ([D-1189](../../../../docs/NewConcept/90-decision-log.md)): «4x20 würde mir
    // reichen». Zwei Zahlen sind sonst ein Bereich «4 … 20»; ein Knoten wie «Raster» sagt hier «×».*
    #[Attribut]
    public string $zahlen_verbinder = '';

    public static function allowedChildClasses(): array
    {
        return [];
    }

    public static function defaultChildClass(): string
    {
        return Category::class;
    }

    public static function classIcon(): string
    {
        return 'editor-ol';
    }

    public static function classKey(): string
    {
        return 'unit value';
    }

    public static function allowedMultiplicities(): array
    {
        return [];
    }
}
