<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Printing\ScannedCode;

/**
 * What a scanner types is read back into the label code (D-1032, D-1206), keyboard layout and Enter included.
 */
final class ScannedCodeTest extends TestCase
{
    /** The letters the stock module registers today (D-1032, D-1223). */
    private const LETTERS = ['O', 'M', 'E', 'K', 'P'];

    /** @return array<string, array{string, ?string, int}> */
    public static function readable(): array
    {
        return [
            'material'                 => ['M-48284', 'M', 48284],
            'place'                    => ['O-43949', 'O', 43949],
            'box'                      => ['K-12', 'K', 12],
            'copy'                     => ['E-7', 'E', 7],
            'lot'                      => ['P-50573', 'P', 50573],
            'small letter'             => ['m-5', 'M', 5],
            'German layout, US scanner' => ['Mß48284', 'M', 48284],
            'question mark'            => ['O?3', 'O', 3],
            'no separator'             => ['K99', 'K', 99],
            'Enter and spaces'         => ["  M-1\r\n", 'M', 1],
            'bare id'                  => ['48284', null, 48284],
            'leading zeros'            => ['M-0042', 'M', 42],
            'record link'              => ['https://example.org/wp-admin/admin.php?page=taxmod&taxmod_open_record=31#x', null, 31],
        ];
    }

    #[Test]
    #[DataProvider('readable')]
    public function aScanIsReadBack(string $typed, ?string $kind, int $record): void
    {
        $code = ScannedCode::read($typed, self::LETTERS);

        self::assertNotNull($code);
        self::assertSame($kind, $code->kind);
        self::assertSame($record, $code->record);
    }

    /** @return array<string, array{string}> */
    public static function unreadable(): array
    {
        return [
            'empty'          => [''],
            'unknown letter' => ['X-12'],
            'zero'           => ['M-0'],
            'two letters'    => ['MM-12'],
            'text'           => ['hello'],
            'two separators' => ['M--12'],
        ];
    }

    #[Test]
    #[DataProvider('unreadable')]
    public function anythingElseIsNoCode(string $typed): void
    {
        self::assertNull(ScannedCode::read($typed, self::LETTERS));
    }

    #[Test]
    public function theCodeIsWrittenAsTheLabelPrintsIt(): void
    {
        self::assertSame('M-48284', ScannedCode::read('mß48284', self::LETTERS)?->code());
        self::assertSame('31', ScannedCode::read('31', self::LETTERS)?->code());
    }

    #[Test]
    public function onlyARegisteredLetterIsAKind(): void
    {
        // D-1632: the modeller knows no kinds; without the module that registers «P» a lot's code is no code.
        self::assertNull(ScannedCode::read('P-53221', ['M']));
        self::assertSame('P-53221', ScannedCode::read('P-53221', ['P'])?->code());
        self::assertSame('53221', ScannedCode::read('53221', [])?->code());
    }
}
