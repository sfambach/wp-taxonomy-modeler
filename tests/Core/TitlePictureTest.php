<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Model\TitlePicture;

/** The record head's pictures: the title picture first, each attachment once, values that are no picture left out. */
final class TitlePictureTest extends TestCase
{
    public function testTitleFieldComesFirstAndEachPictureOnce(): void
    {
        self::assertSame([7, 3, 9], TitlePicture::all('media:7', ['media:3', 'media:7', 'media:9']));
    }

    public function testWithoutTitleFieldTheFirstPictureLeads(): void
    {
        self::assertSame(3, TitlePicture::of(null, ['media:3', 'media:9']));
    }

    public function testValuesThatAreNoPictureAreLeftOut(): void
    {
        self::assertSame([], TitlePicture::all('', ['http://example.org/a.png', 'media:0', 'media:x']));
        self::assertSame(0, TitlePicture::of(null, []));
    }
}
