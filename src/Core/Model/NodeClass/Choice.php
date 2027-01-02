<?php declare(strict_types=1);

namespace Taxmod\Core\Model\NodeClass;

/**
 * **Auswahl** — ein Knoten, dessen Kinder zur Wahl stehen: `Prefixes`, `Base units`, die Rollen.
 *
 * ⚠️ **Sein Wort** ([D-716](../../../../docs/NewConcept/90-decision-log.md)): *«Präfix: klasse
 * Auswahlknoten; kilo: klasse Konstante mit Umrechnung»* — und *«das gleiche bei selection-typen: da
 * ist der default Konstante-class.»*
 *
 * ⚠️ *Erlaubt sind Konstanten, Einheiten und Kategorien: unter `Base units` liegen `With prefix` und
 * `Without prefix` als Kategorien, die nicht wählbar sind, und darunter die Einheiten (K2, K3 auf der
 * Protokollseite). **Was gewählt werden kann, sind die Blätter** — die Kategorie dazwischen ordnet nur.*
 *
 * @see docs/einstellungen-anforderungen.md
 */
final class Choice implements NodeClass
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
     * Ob neben dem Auswahlfeld ein «+» einen neuen Wert in diese Liste legt (D-1755). *Stefan 12.12.: «Ja, ein Plus an erweiterbaren
     * Listen. Die Frage ist, wie definieren wir erweiterbar?»* — eine Eigenschaft der Liste, kein Code je Liste. Vorgabe an; aus bei
     * Listen, deren Werte der Code kennt (Status, Vorgangsarten …). Wirkt nur unter «Konstanten» und bei flachen Listen.
     */
    #[Attribut]
    public bool $extendable = true;

    public const EXTENDABLE = 'extendable';

    public static function allowedChildClasses(): array
    {
        // ⚠️ *Eine Auswahl darf Auswahlen enthalten — sein Wort am 2026-09-12: «typ choice sollte choice als untertyp
        // zulassen» ([D-731](../../../../docs/NewConcept/90-decision-log.md)). Der Wähler zeichnet dann den Baum statt der Liste.*
        return [Constant::class, Unit::class, self::class, Category::class, Quantity::class];
    }

    public static function defaultChildClass(): string
    {
        return Constant::class;
    }

    public static function classIcon(): string
    {
        return 'list-view';
    }

    public static function classKey(): string
    {
        return 'choice';
    }

    public static function allowedMultiplicities(): array
    {
        return [];
    }
}
