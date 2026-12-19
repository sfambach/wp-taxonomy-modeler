<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\Type\MediaType;

/**
 * What a media field stores for what is typed: an address as sent, a bare library id as `media:<id>` (D-865).
 */
final class MediaValueTest extends TestCase
{
    private static function stored(string $typed): ?string
    {
        return (new MediaType())->valueFrom($typed)->text;
    }

    #[Test]
    public function a_bare_number_becomes_a_library_address(): void
    {
        self::assertSame('media:12042', self::stored('12042'));
        self::assertSame('media:12041', self::stored(' 12041 '));
    }

    #[Test]
    public function addresses_and_library_values_stay_as_sent(): void
    {
        self::assertSame('media:7', self::stored('media:7'));
        self::assertSame('https://github.com/x/y/blob/main/ISA%20Ram%20Board%20v1.pdf', self::stored('https://github.com/x/y/blob/main/ISA%20Ram%20Board%20v1.pdf'));
        self::assertSame('vault:' . str_repeat('a', 32), self::stored('vault:' . str_repeat('a', 32)));
        self::assertSame('0', self::stored('0'));
        self::assertSame('12a', self::stored('12a'));
        self::assertNull(self::stored('  '));
    }
}
