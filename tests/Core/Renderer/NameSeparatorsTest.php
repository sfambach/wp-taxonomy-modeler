<?php declare(strict_types=1);

namespace Taxmod\Tests\Core\Renderer;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Renderer\SummaryRenderer;

final class NameSeparatorsTest extends TestCase
{
    public function testTheSettingReadsGapByGap(): void
    {
        self::assertSame(['', '', ' · '], SummaryRenderer::separators('||_·_'));
        self::assertSame([], SummaryRenderer::separators('  '));
    }

    public function testPartsTouchWhereTheGapIsEmpty(): void
    {
        // Serie · Familie · Nummer · Bauform → «74HCT125 · DIP-14»
        self::assertSame('74HCT125 · DIP-14', SummaryRenderer::joinParts(['74', 'HCT', '125', 'DIP-14'], [0, 1, 2, 3], ['', '', ' · ']));
    }

    public function testAnEmptyFieldTakesTheGapBeforeTheNextPart(): void
    {
        // no family: «74125 · DIP-14»; the gap before «Nummer» counts
        self::assertSame('74125 · DIP-14', SummaryRenderer::joinParts(['74', '125', 'DIP-14'], [0, 1, 1, 2], ['', '', ' · ']));
    }

    public function testWithoutSettingAsBefore(): void
    {
        self::assertSame('a · b', SummaryRenderer::joinParts(['a', 'b'], [0, 1], []));
        self::assertSame('a-b · c', SummaryRenderer::joinParts(['a', 'b', 'c'], [0, 1], ['-']));
    }
}
