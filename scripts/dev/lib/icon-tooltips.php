<?php declare(strict_types=1);

/**
 * D-1614 on drawn markup: what in `$html` breaks «every icon-only control carries a tooltip» — a focusable element without
 * a word of its own and without a title, or one whose title an inner title covers (Live-Check 79: «Abbrechen» over the
 * label's «Auftrag abbrechen; nichts wird gelöscht.»).
 *
 * @return list<string>
 */
function iconTooltipFindings(string $html): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
    libxml_clear_errors();
    $xpath    = new DOMXPath($doc);
    $findings = [];

    foreach ($xpath->query('//a[@href] | //button | //label[@for] | //summary') ?: [] as $control) {
        assert($control instanceof DOMElement);

        if ($xpath->query('ancestor::a[@href] | ancestor::button | ancestor::label[@for] | ancestor::summary', $control)?->length) {
            continue;
        }

        $words = '';

        foreach ($xpath->query('.//text()[not(ancestor::*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")])]', $control) ?: [] as $text) {
            $words .= $text->textContent;
        }

        $name  = trim($control->getAttribute('title'));
        $shown = '<' . $control->tagName . ' class="' . $control->getAttribute('class') . '">';

        if (preg_match('/[\p{L}\p{N}]/u', $words) === 1) {
            continue;
        }

        if ($name === '') {
            $findings[] = 'kein Tooltip: ' . $shown;
            continue;
        }

        // The same words inside cover nothing; other words do, since the innermost title is the one that shows.
        foreach ($xpath->query('.//*[@title]', $control) ?: [] as $inner) {
            assert($inner instanceof DOMElement);

            if (trim($inner->getAttribute('title')) !== $name) {
                $findings[] = 'innerer title «' . $inner->getAttribute('title') . '» überdeckt «' . $name . '»: ' . $shown;
                break;
            }
        }
    }

    return $findings;
}
