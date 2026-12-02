<?php declare(strict_types=1);

namespace Taxmod\Core\Addon;

use Taxmod\Core\Model\NodeClass\Attribut;
use Taxmod\Core\Model\NodeClass\FieldSource;

/**
 * Ein Textschritt an einem Feld: das Feld wird aus anderen Feldern desselben Satzes als Text gebildet, beim Zeichnen, nie gespeichert
 * ([D-1641](../../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ *Sein Wort auf die Frage «Soll das Rechenfeld auch Text bilden können (Vorlage + Zuordnung), allgemein für alle Felder nutzbar?»:
 * «ja». Mehrere Schritte an derselben Kante sind die Vorlage, von oben nach unten wie bei {@see CalculationStep}: jeder hängt den Wert
 * seines Feldes an, nach seiner Zuordnung, und dann seinen Text. Ein Schritt ohne Feld ordnet den Text bis hierher zu — so wird aus
 * «2P2T» «DPDT», und was die Zuordnung nicht nennt, bleibt, wie es ist.*
 *
 * ```mermaid
 * flowchart LR
 *   P["Pole: 2"] --> A["«2» + «P»"]
 *   S["Stellungen: 2"] --> B["«2P» + «2» + «T»"]
 *   B --> Z["ohne Feld: 2P2T=DPDT → «DPDT»"]
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1641
 */
final class TextStep implements Addon
{
    public const NAME = 'compose_text';

    /** Das Feld des Satzes, dessen Wert angehängt wird. Leer: der Schritt ordnet den Text bis hierher zu. */
    #[Attribut(refersTo: 'relation', fieldsFrom: FieldSource::Owner)]
    public ?int $field = null;

    /** Die Zuordnung, `wert=text` je Eintrag, getrennt durch `;` oder Zeilenumbruch. Ein Wert, den sie nicht nennt, bleibt. */
    #[Attribut]
    public string $mapping = '';

    /** Was danach angehängt wird, so wie es dasteht. */
    #[Attribut]
    public string $text = '';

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
