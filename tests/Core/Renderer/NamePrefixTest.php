<?php declare(strict_types=1);

namespace Taxmod\Tests\Core\Renderer;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Renderer\SummaryRenderer;

final class NamePrefixTest extends TestCase
{
    public function testTheSettingReadsUnderscoreAsSpace(): void
    {
        self::assertSame('Rev ', SummaryRenderer::prefix('Rev_'));
        self::assertSame('', SummaryRenderer::prefix('  '));
    }

    public function testThePrefixStandsBeforeTheWord(): void
    {
        self::assertSame('Rev 1', SummaryRenderer::withPrefix('1', 'Rev '));
        self::assertSame('Rev 2.2d', SummaryRenderer::withPrefix('2.2d', 'Rev '));
    }

    public function testAWordThatBeginsWithItStays(): void
    {
        foreach (['Rev 5', 'rev. A', 'rev_10', 'rev7 (v1.0)', 'REV-3'] as $word) {
            self::assertSame($word, SummaryRenderer::withPrefix($word, 'Rev '));
        }
    }

    public function testNothingWithoutPrefixOrWord(): void
    {
        self::assertSame('1', SummaryRenderer::withPrefix('1', ''));
        self::assertSame('', SummaryRenderer::withPrefix('', 'Rev '));
    }
}
