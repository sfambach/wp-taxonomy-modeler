<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\SiteHealthReading;

final class SiteHealthReadingTest extends TestCase
{
    #[Test]
    public function only_fatal_lines_since_the_given_time_count(): void
    {
        $log = implode("\n", [
            '[23-Dec-2026 12:00:00 UTC] PHP Fatal error:  old one in /x.php:1',
            '[23-Dec-2026 13:10:00 UTC] PHP Warning:  Undefined array key in /y.php:2',
            '[23-Dec-2026 13:20:00 UTC] PHP Fatal error:  Uncaught Error: Class "Foo" not found in /z.php:3',
            'Stack trace:',
            '#0 {main}',
            '[23-Dec-2026 13:21:00 UTC] PHP Parse error:  syntax error in /p.php:9',
        ]);

        $out = SiteHealthReading::fatalsSince($log, (int) strtotime('2026-12-23 13:00:00 UTC'));

        self::assertSame(2, $out['count']);
        self::assertStringContainsString('Class "Foo"', $out['last'][0]);
        self::assertStringContainsString('Parse error', $out['last'][1]);
    }

    #[Test]
    public function a_page_is_broken_by_status_or_by_wordpress_error_text(): void
    {
        self::assertFalse(SiteHealthReading::pageBroken(200, '<html>Stefan\'s WebBlog</html>'));
        self::assertTrue(SiteHealthReading::pageBroken(503, ''));
        self::assertTrue(SiteHealthReading::pageBroken(0, ''));
        self::assertTrue(SiteHealthReading::pageBroken(200, 'Es gab einen kritischen Fehler auf deiner Website.'));
        self::assertTrue(SiteHealthReading::pageBroken(200, 'There has been a critical error on this website.'));
        self::assertTrue(SiteHealthReading::pageBroken(200, '<br /><b>Fatal error</b>:  Uncaught Error in x.php'));
        self::assertFalse(SiteHealthReading::pageBroken(200, '<p>Ein «Fatal error» im Arduino-Compiler heißt meist …</p>'));
    }

    public function testALogNotWrittenForAWeekIsStale(): void
    {
        $now = 1_800_000_000;

        self::assertSame('none', \Taxmod\Core\Service\SiteHealthReading::logState(null, $now));
        self::assertSame('read', \Taxmod\Core\Service\SiteHealthReading::logState($now - 3600, $now));
        self::assertSame('stale', \Taxmod\Core\Service\SiteHealthReading::logState($now - 8 * 86400, $now));
    }
}
