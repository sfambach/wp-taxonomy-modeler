<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Description\TreeLine;
use Taxmod\Core\Description\TreeView;
use Taxmod\Core\Description\Words;
use Taxmod\WordPress\Draw\EdgeDrawer;

require_once dirname(__DIR__, 2) . '/scripts/dev/lib/icon-tooltips.php';

/** D-1614, Live-Check 79: the tree's fold arrow is an icon only and names itself as a tooltip. */
final class TreeFoldTooltipTest extends TestCase
{
    #[Test]
    public function the_fold_arrow_carries_its_name(): void
    {
        EdgeDrawer::foldWord('Aufklappen/Zuklappen');

        try {
            $html = (new EdgeDrawer())->draw(new TreeView([
                new TreeLine(0, new Words('Lager'), '#'),
                new TreeLine(1, new Words('Bauteile'), '?taxmod_node=2', true),
                new TreeLine(2, new Words('R'), null, false, true),
            ]));
        } finally {
            EdgeDrawer::foldWord('');
        }

        self::assertSame(2, substr_count($html, 'title="Aufklappen/Zuklappen" aria-label="Aufklappen/Zuklappen"'));
        self::assertSame([], iconTooltipFindings($html));
    }

    #[Test]
    public function the_guard_sees_a_missing_and_a_covered_tooltip(): void
    {
        $findings = iconTooltipFindings('<a href="#" class="fold">&#9662;</a>'
            . '<label for="x" title="Auftrag abbrechen"><span title="Abbrechen"></span><span class="screen-reader-text">Abbrechen</span></label>'
            . '<button>Speichern</button>');

        self::assertCount(2, $findings);
        self::assertStringStartsWith('kein Tooltip', $findings[0]);
        self::assertStringStartsWith('innerer title «Abbrechen» überdeckt', $findings[1]);
    }
}
