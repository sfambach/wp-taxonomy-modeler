<?php declare(strict_types=1);

namespace Taxmod\Core\Model\NodeClass;

use Taxmod\Core\Converter\Converter;
use Taxmod\Core\Renderer\Renderer;
use Taxmod\Core\Addon\Addon;

/**
 * **Die Attribute der Basisklasse Knoten** — jeder Knoten hat sie (Anforderung 2.3.3, 3.6.1).
 *
 * ⚠️ **Sein Gerüst** ([D-712](../../../../docs/NewConcept/90-decision-log.md)): *«`node` hat das
 * Attribut `renderers` vom Typ list of Renderer und `read_only` vom Typ boolean»* — `read_only` ist
 * seither Spalte der Kante ([D-714](../../../../docs/NewConcept/90-decision-log.md)); geblieben sind
 * die drei Listen und die Breite. *Alle drei als Liste, sein Wort: «im grunde haben wir alle
 * möglichkeiten, einschränken können wir es immer noch.»*
 *
 * ⚠️ *Ein Trait und keine Oberklasse, weil die Typklassen schon von {@see \Taxmod\Core\Model\Node}
 * erben ([D-620](../../../../docs/NewConcept/90-decision-log.md)) und die anderen Knotenklassen nicht.
 * Die **Adresse** eines dieser Attribute ist trotzdem eine: der Vertrag nennt als erklärende Klasse
 * diesen Trait, nicht die Klasse, die ihn benutzt.*
 *
 * ⚠️ *`display_size = 20` ist `INFERRED` — das Konzept nennt keine Vorgabe; 20 Zeichen ist die
 * Breite, die die Eingabefelder heute haben.*
 *
 * @see docs/einstellungen-anforderungen.md
 */
trait NodeAttributes
{
    /** @var list<Renderer> */
    #[Attribut(listOf: Renderer::class, allowDuplicates: false)]
    public array $renderer = [];

    /** @var list<Converter> */
    #[Attribut(listOf: Converter::class)]
    public array $converter = [];

    /**
     * Die gewählten Zusatzfunktionen ([D-845](../../../../docs/NewConcept/90-decision-log.md)) — Vorbelegung, «Mehrere hinzufügen», die
     * Prüfungen beim Speichern. *Hier stand `validator`; die Prüfungen sind jetzt Zusatzfunktionen, und gewählt war nie eine.*
     *
     * @var list<Addon>
     */
    #[Attribut(listOf: Addon::class)]
    public array $addons = [];

    /**
     * Für Leser ausblenden: im Beitrag und auf den Leserseiten der Module (Level FrontEnd, Display) erscheint das Feld nicht — im
     * Admin, in der Eingabe und in der Vorschau bleibt es. *Anders als `hide`, das das Feld überall wegnimmt.*
     *
     * ⚠️ *Stefan 05.12.2026 an Beitrag 10732, Stückliste: «Die Polzahl, Pins gesamt. Sollten standardmäßig ausgeschaltet sein. …
     * Vorgaben ist auch leer, kann raus.» Gesetzt wird es an der Stelle (Feld), wie jede Einstellung; gelesen über
     * {@see \Taxmod\Core\Renderer\Level::HIDE_FOR_READERS} (eine Trait-Konstante ist von aussen nicht lesbar).*
     */
    #[Attribut]
    public bool $hide_for_readers = false;

    /**
     * D-1909 (Polzahl aus der Bauform): the field of the same record whose chosen node gives this field its value — set at the field
     * (the use site). The chosen node (e.g. the Bauform «DIP-18») holds the value in its `default` record, in a field of the same data
     * element; one value there is fixed at the record, several are the only ones allowed, none leaves the field free. Read through
     * {@see \Taxmod\Core\Model\LivePresets::FOLLOWS} (a trait constant is not readable from outside).
     *
     * ⚠️ *Stefan 30.12.2026 on the card «Polzahl und Reihenabstand künftig fest aus der Bauform ableiten?»: «Ja, fest an der Bauform».*
     */
    #[Attribut(refersTo: 'relation')]
    public ?int $folgt_auswahl = null;

    /**
     * A «Je Variante» field whose value never goes into a variant's name — set at the field (the use site). Its value tells where the
     * data came from, not what the thing is.
     *
     * ⚠️ *Stefan 30.12.2026 on the card «Wie soll ‹abgeleitet› dauerhaft aus Variantennamen verschwinden?»: «Herkunft nie im Namen».*
     */
    #[Attribut]
    public bool $nicht_im_namen = false;

}
