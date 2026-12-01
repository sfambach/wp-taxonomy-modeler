<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** D-1619: the one tree dialog takes each use's options from its chooser; unknown options are not drawn. */
final class BrowseOptionsTest extends TestCase
{
    #[Test]
    public function the_search_chooser_carries_its_tree_options_and_nothing_else(): void
    {
        $mit  = \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch('v[1]', '', null, '', null, [], browse: [
            'search' => 'https://x/s', 'branch' => 'https://x/b', 'ok' => 'Übernehmen', 'choose' => 'stock', 'title' => 'Bestand', 'onclick' => 'alert(1)',
        ]));
        $ohne = \Taxmod\WordPress\Draw\Markup::of(\Taxmod\Core\Description\RecordPicker::bySearch('v[1]', '', null, '', null, []));

        self::assertStringContainsString('data-record-search="https://x/s"', $mit);
        self::assertStringContainsString('data-record-branch="https://x/b"', $mit);
        self::assertStringContainsString('data-browse-ok="Übernehmen"', $mit);
        self::assertStringContainsString('data-browse-choose="stock"', $mit);
        self::assertStringNotContainsString('onclick', $mit);
        self::assertStringNotContainsString('data-browse-', $ohne);
    }
}
