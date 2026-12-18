<?php declare(strict_types=1);

namespace Taxmod\Core\Renderer;

/**
 * What a camera may scan into a text field — the property «scannbar» of a data element (Stefan 2026-12-18: «Bekommen die Felder
 * im Feldkatalog dann die Eigenschaft scannbar?» — yes). It is set at the data element and holds for every field that points at
 * it; a field may say otherwise for itself (edge → node → class, {@see \Taxmod\Core\Service\SettingsResolver}).
 *
 * ```mermaid
 * flowchart LR
 *   D["data element «EAN»: scan = gtin"] --> F1["field EAN at material"]
 *   D --> F2["field EAN at offer"]
 *   F1 --> B["input + camera button"]
 * ```
 *
 * ⚠️ *Only the exact word switches the camera on; silence, an empty value and a typo all mean «off», as {@see Orientation} reads.*
 *
 * @see /mnt/project-files/kamera-scan/scannbare-felder.md (list S1–S12, approved 2026-12-18)
 */
enum ScanCode: string
{
    case Off = 'off';
    /** A label code of a module: letter, separator, record id (O-12, K-12, M-12 …, D-1032, D-1703). */
    case Label = 'label';
    /** A manufacturer's EAN/GTIN (8, 12, 13 or 14 digits with a GS1 check digit, D-1703). */
    case Gtin = 'gtin';
    /** Any code as printed: a tracking number, a part number, a serial number. */
    case Text = 'text';

    /** The setting's key at the text type — the name of the attribute. */
    public const KEY = 'scan';

    public static function fromContext(RenderContext $context): self
    {
        return self::tryFrom($context->setting(self::KEY)?->text ?? '') ?? self::Off;
    }

    public function isOn(): bool
    {
        return $this !== self::Off;
    }
}
