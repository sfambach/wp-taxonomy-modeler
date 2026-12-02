<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

/**
 * Bildet den Text eines Feldes aus seinen Textschritten ({@see \Taxmod\Core\Addon\TextStep}) und den Wörtern der genannten Felder
 * ([D-1641](../../../docs/NewConcept/90-decision-log.md)).
 *
 * ⚠️ *Nichts hier kennt einen Knoten, ein Feld oder einen Namen: was gebildet wird, steht ganz in den Schritten (`CD-9`, keine
 * Sonderlogik je Knoten). Fehlt ein genanntes Feld im Satz, ist der Text nicht bildbar und bleibt leer — wie ein Rechenfeld ohne
 * Zahl (D-1022).*
 *
 * ```mermaid
 * flowchart LR
 *   S["Schritte in Reihenfolge"] --> F{"Feld?"}
 *   F -->|ja| W["Wort, zugeordnet, angehängt"]
 *   F -->|nein| G["Text bis hier zugeordnet"]
 *   W --> T["Text angehängt"]
 *   G --> T
 * ```
 */
final class TextComposer
{
    /**
     * @param list<array{field: ?int, mapping: string, text: string}> $steps
     * @param \Closure(int): ?string                                  $wordOf Das Wort eines Feldes des Satzes; `null` oder leer: kein Wert.
     */
    public static function compose(array $steps, \Closure $wordOf): ?string
    {
        if ($steps === []) {
            return null;
        }

        $aus = '';

        foreach ($steps as $schritt) {
            $zuordnung = self::mapping($schritt['mapping']);

            if ($schritt['field'] === null) {
                $aus = $zuordnung[$aus] ?? $aus;
            } else {
                $wort = $wordOf($schritt['field']);

                if ($wort === null || $wort === '') {
                    return null;
                }

                $aus .= $zuordnung[$wort] ?? $wort;
            }

            $aus .= $schritt['text'];
        }

        return $aus === '' ? null : $aus;
    }

    /**
     * `1=S; 2=D` — je Eintrag `wert=text`, getrennt durch `;` oder Zeilenumbruch; Leerraum aussen zählt nicht.
     *
     * @return array<string, string>
     */
    public static function mapping(string $mapping): array
    {
        $aus = [];

        foreach (preg_split('/[;\r\n]+/', $mapping) ?: [] as $eintrag) {
            $teile = explode('=', $eintrag, 2);

            if (count($teile) === 2 && trim($teile[0]) !== '') {
                $aus[trim($teile[0])] = trim($teile[1]);
            }
        }

        return $aus;
    }
}
