<?php declare(strict_types=1);

namespace Taxmod\Tests\Core\Import;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\AwinShopList;

/** Plan 2.0 item 48: further Awin shops by name — the key, the refusals and the stored list read back. */
final class AwinShopListTest extends TestCase
{
    public function testTheKeyComesFromTheName(): void
    {
        self::assertSame('pollin-electronic', AwinShopList::slug(' Pollin Electronic '));
        self::assertSame('voelkner', AwinShopList::slug('Völkner'));
        self::assertSame('TAXMOD_AWIN_FEED_POLLIN_ELECTRONIC', AwinShopList::constant('pollin-electronic'));
    }

    public function testAShopIsAddedOnceAndNeverOverAModuleOfItsOwn(): void
    {
        [$shops, $why] = AwinShopList::add([], 'Pollin');
        self::assertNull($why);
        self::assertSame([['slug' => 'pollin', 'merchant' => 'Pollin']], $shops);
        self::assertSame('twice', AwinShopList::add($shops, 'pollin')[1]);
        self::assertSame('own_module', AwinShopList::add($shops, 'Conrad')[1]);
        self::assertSame('own_module', AwinShopList::add($shops, 'Mouser', ['mouser'])[1]);
        self::assertSame('empty', AwinShopList::add($shops, ' – ')[1]);
    }

    public function testRemoveAndReadKeepOnlyWholeEntries(): void
    {
        $shops = [['slug' => 'pollin', 'merchant' => 'Pollin'], ['slug' => 'voelkner', 'merchant' => 'Völkner']];
        self::assertSame([['slug' => 'voelkner', 'merchant' => 'Völkner']], AwinShopList::remove($shops, ['pollin']));
        self::assertSame($shops, AwinShopList::read([...$shops, ['slug' => 'pollin', 'merchant' => 'again'], ['slug' => '', 'merchant' => 'x'], 'junk']));
        self::assertSame([], AwinShopList::read('nothing'));
    }
}
