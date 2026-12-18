<?php declare(strict_types=1);

namespace Taxmod\WordPress\Draw;

use Taxmod\Core\Renderer\ScanCode;
use Taxmod\WordPress\Admin\ListPage;

/**
 * The camera button beside an input that may be scanned (Stefan 2026-12-18, list S1–S12): one round icon button, the same on a
 * record form, a search box and a record picker. A click opens the camera dialog of `assets/scan.js`; the code it reads lands
 * in the input as if typed, so the page goes on as with the hand scanner (a scanner is a keyboard, D-1206).
 *
 * ```mermaid
 * flowchart LR
 *   I["input + 📷"] -->|click| D["camera dialog (scan.js)"]
 *   D -->|"BarcodeDetector, else ZXing"| C[code]
 *   C -->|"checked against the kind"| I
 * ```
 *
 * ⚠️ *The button is invisible until the script marks the page as able to ask for a camera (HTTPS, `mediaDevices`): a browser
 * without one never shows a button that cannot work.*
 */
final class ScanButton
{
    /** The script action the button announces ({@see ListPage::iconButton()}, D-1661). */
    public const ACTION = 'taxmod-scan';

    /**
     * The input wrapped with its button; `$id` is the input's id, `$kind` a {@see ScanCode} value. `$submit`: the code sends the
     * input's form at once, as Enter after a hand scan does (a search, the scanner page). Escaped.
     */
    public static function around(string $input, string $id, string $kind, bool $submit = false): string
    {
        $code = ScanCode::tryFrom($kind) ?? ScanCode::Off;

        if (! $code->isOn() || $id === '') {
            return $input;
        }

        return '<span class="taxmod-scan-field">' . $input
            . ListPage::iconButton('camera', __('Scan with the camera', 'taxmod'), action: self::ACTION, attributes: [
                'class'               => 'taxmod-scan-button',
                'data-taxmod-scan'    => $code->value,
                'data-taxmod-scan-for' => $id,
            ] + ($submit ? ['data-taxmod-scan-submit' => ''] : [])) . '</span>';
    }

    /** An id for an input that has none, unique on the page — the button finds its input by it. */
    public static function idFor(string $name): string
    {
        static $count = 0;

        return 'taxmod-scan-' . (string) preg_replace('/[^a-z0-9_-]/i', '-', $name) . '-' . (string) ++$count;
    }
}
