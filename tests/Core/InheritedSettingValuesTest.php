<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\Setting\InheritedSettingValues;

/**
 * Setting-edge values along the tree (D-1259): own, else the nearest ancestor's, an empty list inherits, a list is taken whole.
 *
 * @see docs/NewConcept/90-decision-log.md D-1259
 */
final class InheritedSettingValuesTest extends TestCase
{
    private const SECTIONS = 11;
    private const PREFIX   = 12;

    /** Material 1 › Hardware 2 › Soundkarte 3, and Kabel 4 under Material. */
    private const PATHS = [1 => [1], 2 => [1, 2], 3 => [1, 2, 3], 4 => [1, 4]];

    #[Test]
    public function a_value_set_at_the_root_holds_below(): void
    {
        $out = InheritedSettingValues::resolve(self::PATHS, [1 => [self::SECTIONS => ['a', 'b']]], [self::SECTIONS]);

        self::assertSame(['a', 'b'], $out[2][self::SECTIONS]);
        self::assertSame(['a', 'b'], $out[3][self::SECTIONS]);
        self::assertSame(['a', 'b'], $out[4][self::SECTIONS]);
    }

    #[Test]
    public function the_nearest_node_wins_and_its_list_replaces_the_one_above(): void
    {
        $own = [1 => [self::SECTIONS => ['a', 'b']], 2 => [self::SECTIONS => ['c']]];
        $out = InheritedSettingValues::resolve(self::PATHS, $own, [self::SECTIONS]);

        self::assertSame(['a', 'b'], $out[1][self::SECTIONS]);
        self::assertSame(['c'], $out[2][self::SECTIONS]);
        self::assertSame(['c'], $out[3][self::SECTIONS]);
        self::assertSame(['a', 'b'], $out[4][self::SECTIONS]);
    }

    #[Test]
    public function an_empty_list_inherits(): void
    {
        $out = InheritedSettingValues::resolve(self::PATHS, [1 => [self::PREFIX => ['HW']], 3 => [self::PREFIX => []]], [self::PREFIX]);

        self::assertSame(['HW'], $out[3][self::PREFIX]);
    }

    #[Test]
    public function without_inheritance_only_the_own_value_counts(): void
    {
        $own = [1 => [self::SECTIONS => ['a']], 3 => [self::SECTIONS => ['c']]];
        $out = InheritedSettingValues::resolve([1 => [1], 2 => [2], 3 => [3]], $own, [self::SECTIONS], false);

        self::assertSame([1 => [self::SECTIONS => ['a']], 2 => [self::SECTIONS => []], 3 => [self::SECTIONS => ['c']]], $out);
    }

    #[Test]
    public function every_node_and_relation_asked_is_answered_even_when_nothing_is_set(): void
    {
        $out = InheritedSettingValues::resolve(self::PATHS, [], [self::SECTIONS, self::PREFIX]);

        self::assertSame([1, 2, 3, 4], array_keys($out));
        self::assertSame([self::SECTIONS => [], self::PREFIX => []], $out[3]);
    }

    #[Test]
    public function each_relation_inherits_on_its_own(): void
    {
        $own = [1 => [self::SECTIONS => ['a'], self::PREFIX => ['HW']], 2 => [self::PREFIX => ['SND']]];
        $out = InheritedSettingValues::resolve(self::PATHS, $own, [self::SECTIONS, self::PREFIX]);

        self::assertSame([self::SECTIONS => ['a'], self::PREFIX => ['SND']], $out[3]);
    }
}
