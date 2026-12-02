<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\RecordTable;

final class RecordTableTest extends TestCase
{
    #[Test]
    public function it_answers_what_the_modules_asked_their_own_copies(): void
    {
        $table = new RecordTable([7 => [3 => ['a', 'b'], 4 => ['12']], 9 => []]);

        self::assertSame([7, 9], $table->ids());
        self::assertTrue($table->has(9));
        self::assertFalse($table->has(8));
        self::assertSame('a', $table->first(7, 3));
        self::assertNull($table->first(9, 3));
        self::assertSame(['a', 'b'], $table->all(7, 3));
        self::assertSame([], $table->all(8, 3));
        self::assertSame([3 => ['a', 'b'], 4 => ['12']], $table->valuesOf(7));
    }

    #[Test]
    public function with_replaces_one_value_and_leaves_the_table_it_came_from(): void
    {
        $table   = new RecordTable([7 => [3 => ['a', 'b']]]);
        $changed = $table->with(7, 3, 'c');

        self::assertSame(['c'], $changed->all(7, 3));
        self::assertSame(['a', 'b'], $table->all(7, 3));
    }
}
