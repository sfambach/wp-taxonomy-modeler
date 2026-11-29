<?php declare(strict_types=1);

namespace Taxmod\Core\Listing;

use Taxmod\Core\Renderer\SummaryRenderer;

/**
 * The chips a record chooser opens with (D-1590 (3)): one per part of the chosen record's computed name, each removable. A hit
 * keeps a chip only where one part of its own name is that chip, read in the search's spelling ({@see Wildcard::canonical()}) —
 * «1 kΩ» keeps «1kΩ», not «10 kΩ».
 *
 * ```mermaid
 * flowchart LR
 *   W["1 kΩ · ±1 % · 0603"] -->|split at the separator| C["[1 kΩ ×] [±1 % ×] [0603 ×]"]
 *   C --> H{"each chip a part of the hit's name?"}
 *   H -->|yes| K[kept]
 *   H -->|no| D[left out]
 * ```
 *
 * ⚠️ *INFERRED (Prüftor 29.11.): a parts-list row has no fields of its own for package, value or tolerance, so its chips come
 * from the material it names — the parts of that material's computed name (D-1540), the same chips the stock's chooser shows.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1590
 */
final class NameChips
{
    /** @return list<string> the parts of a computed name; none when it has only one */
    public static function of(string $name): array
    {
        $parts = self::parts($name);

        return count($parts) > 1 ? $parts : [];
    }

    /** @param list<string> $chips */
    public static function keeps(string $name, array $chips): bool
    {
        $own = array_map(Wildcard::canonical(...), self::parts($name));

        foreach ($chips as $chip) {
            if (! in_array(Wildcard::canonical(trim($chip)), $own, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The words the candidates are looked up with: each word of each chip of at least two signs — the exact test is {@see self::keeps()}.
     *
     * @param list<string> $chips
     * @return list<string>
     */
    public static function words(array $chips): array
    {
        $words = [];

        foreach ($chips as $chip) {
            foreach (preg_split('/\s+/u', mb_strtolower(trim($chip))) ?: [] as $word) {
                if (mb_strlen($word) >= 2) {
                    $words[] = $word;
                }
            }
        }

        return $words;
    }

    /** @return list<string> */
    private static function parts(string $name): array
    {
        return array_values(array_filter(array_map('trim', explode(trim(SummaryRenderer::SEPARATOR), $name)), static fn (string $part): bool => $part !== ''));
    }
}
