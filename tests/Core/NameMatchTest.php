<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\NameMatch;

final class NameMatchTest extends TestCase
{
    private const BAUFORMEN = [10 => 'TO-252', 11 => 'DO-201AD', 12 => 'DO-41', 13 => 'TO-220', 14 => 'TO-220F'];

    public function testExactNameIgnoresCaseAndSpaces(): void
    {
        self::assertSame(['id' => 13, 'word' => 'TO-220', 'candidates' => []], NameMatch::of(self::BAUFORMEN, '  to-220 '));
    }

    public function testLooseNameMatchesWithoutDash(): void
    {
        self::assertSame(10, NameMatch::of(self::BAUFORMEN, 'TO252')['id']);
    }

    public function testUnknownNameAnswersCandidatesNeverAGuess(): void
    {
        $answer = NameMatch::of(self::BAUFORMEN, 'DO-201');

        self::assertNull($answer['id']);
        self::assertSame([['id' => 11, 'word' => 'DO-201AD']], $answer['candidates']);
    }

    public function testTwoEqualNamesAreNoMatch(): void
    {
        $answer = NameMatch::of([1 => '°C', 2 => '°c'], '°C');

        self::assertNull($answer['id']);
        self::assertCount(2, $answer['candidates']);
    }

    public function testUnitSignsCount(): void
    {
        self::assertSame(3, NameMatch::of([1 => 'K', 2 => 'Ω', 3 => '°C'], '°C')['id']);
    }

    public function testNothingNear(): void
    {
        self::assertSame(['id' => null, 'word' => null, 'candidates' => []], NameMatch::of(self::BAUFORMEN, 'SOT-23'));
    }
}
