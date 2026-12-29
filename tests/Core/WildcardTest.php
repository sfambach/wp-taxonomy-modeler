<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Listing\Wildcard;

/** D-1378: what a keyboard cannot type is not needed to find it. */
final class WildcardTest extends TestCase
{
    #[Test]
    public function a_unit_is_found_however_it_is_typed(): void
    {
        foreach (['10 uf', '10uF', '10 UF', '10 µF', '10μf'] as $term) {
            self::assertTrue(Wildcard::matches('Elko · 10 µF · 16 V', $term), $term);
        }

        self::assertTrue(Wildcard::matches('Widerstand 4,7 kΩ', '4.7k'));
        self::assertTrue(Wildcard::matches('Widerstand 4,7 kΩ', '4,7 kohm'));
        self::assertTrue(Wildcard::matches('Kabel · USB-A', 'kabel*usb'), 'the star of D-1357 still holds');
        self::assertFalse(Wildcard::matches('Kondensator 100 nF', '10uf'), 'a number is not cut');
        self::assertFalse(Wildcard::matches('Elko · 10 µF', '10 mf'));
    }

    #[Test]
    public function sql_gets_every_spelling_a_stored_text_may_have(): void
    {
        $spellings = Wildcard::spellings('10 uf');

        self::assertSame('10 uf', $spellings[0], 'the piece itself first');

        foreach (['10uf', '10 µf', '10µf', '10 μf'] as $one) {
            self::assertContains($one, $spellings);
        }

        self::assertContains('4,7 kΩ', Wildcard::spellings('4.7kohm'));
        self::assertSame(['usb'], Wildcard::spellings('usb'), 'a «u» not after a number stays as it is');
        self::assertLessThanOrEqual(48 + 1, count(Wildcard::spellings('1u 2u 3u 4u 5u 6u')));
    }

    #[Test]
    public function a_size_is_found_with_x_or_times_and_with_or_without_spaces(): void
    {
        foreach (['1 x 12', '1x12', '1×12', '1 × 12'] as $term) {
            self::assertTrue(Wildcard::matches('Buchsenleiste 1×12 · 2,54 mm', $term), $term);
            self::assertTrue(Wildcard::matches('Buchsenleiste 1 x 12', $term), $term);
            self::assertTrue(\Taxmod\Core\Listing\ListView::holdsEveryWord(['Buchsenleiste 1×12'], $term), 'one word: ' . $term);
        }

        self::assertFalse(\Taxmod\Core\Listing\ListView::holdsEveryWord(['1 MΩ · ±1 % · 1206', 'AUKENIEN-Box'], '1 x 12'), 'no longer three words');
        self::assertContains('1×12', Wildcard::spellings('1 x 12'));
        self::assertContains('1 x 12', Wildcard::spellings('1x12'));
        self::assertTrue(Wildcard::matches('Box', 'x'), 'an x not between numbers stays an x');
    }

    #[Test]
    public function the_words_of_a_term_stand_in_any_order(): void
    {
        self::assertTrue(Wildcard::matches('Speicher DIP-28 27C256', 'DIP-28 Speicher'), 'his case 2026-12-29');
        self::assertTrue(Wildcard::matches('Spannungsregler TO-220', 'TO-220 Regler'));
        self::assertFalse(Wildcard::matches('Speicher DIP-28', 'DIP-28 SOIC'), 'every word must be there');
        self::assertSame(['dip-28', 'speicher'], Wildcard::words('DIP-28 Speicher'), 'a number does not take the next word');
        self::assertSame(['10uf', '16v'], Wildcard::words('10 uF  16 V'), 'a number keeps its unit');
        self::assertSame(['4.7kohm'], Wildcard::words('4,7 kΩ'));
        self::assertSame(['1x12'], Wildcard::words('1 x 12'));
        self::assertFalse(Wildcard::matches('Kondensator 100 nF', '1 uf'), 'a unit is not split from its number');
        self::assertTrue(Wildcard::matches('Kabel · USB-A', 'usb kabel'));
        self::assertTrue(\Taxmod\Core\Listing\ListView::holdsEveryWord(['Speicher', 'DIP-28'], 'DIP-28 Speicher'), 'across columns too');
        self::assertSame(['47µF', 'Suchelko'], Wildcard::typedWords('47 µF Suchelko'), 'SQL keeps the typed spelling');
        self::assertContains('µf', Wildcard::spellings(Wildcard::typedWords('µf')[0]), 'a lone «µf» still looks for «µ»');
    }
}
