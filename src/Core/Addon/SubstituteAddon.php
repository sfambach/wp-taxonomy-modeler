<?php declare(strict_types=1);

namespace Taxmod\Core\Addon;

use Taxmod\Core\Model\NodeClass\Attribut;

/**
 * The substitute rule of one key value, chosen at the field of a category (D-1619 F2) and read by {@see \Taxmod\Core\Service\KeyValues}.
 *
 * ```mermaid
 * flowchart LR
 *   F["field «Nennstrom» at «Sicherung»"] -->|substitute: nearest| K[KeyValues]
 *   K --> S["250 mA statt 200 mA"]
 * ```
 *
 * ⚠️ *Stefan 01.12. 12:43: «erstmal mit gleichen Kennwerten suchen … nicht ganz klar ist, welche ich dann weglasse … ganz ohne macht
 * keinen Sinn»; 13:47 on the proposal: part number left out «ja», the rules per key value «passt», a stand-in with a deviation is
 * offered and «muss am Ende der Benutzer entscheiden». Data at the field, never a field's name in code.*
 *
 * @see /mnt/project-files/taxmod-review/bestands-baumdialog/aehnlichkeit-vorschlag.md
 */
final class SubstituteAddon implements Addon
{
    public const NAME = 'substitute';

    #[Attribut]
    public SubstituteRule $rule = SubstituteRule::Equal;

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
