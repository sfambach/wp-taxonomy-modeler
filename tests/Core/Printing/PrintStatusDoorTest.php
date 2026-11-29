<?php declare(strict_types=1);

namespace Taxmod\Tests\Core\Printing;

use PHPUnit\Framework\TestCase;
use Taxmod\WordPress\ModelDoor;

/** D-1517: the label module asks a job's state through the door; without it every postage job also printed in the browser (29.11.). */
final class PrintStatusDoorTest extends TestCase
{
    public function testTheDoorAnswersAJobsState(): void
    {
        $method = new \ReflectionMethod(ModelDoor::class, 'printStatus');

        self::assertTrue($method->isPublic());
        self::assertSame('int', (string) $method->getParameters()[0]->getType());
        self::assertSame('?array', (string) $method->getReturnType());
        self::assertStringContainsString('->statusOf($job)', (string) file_get_contents((string) $method->getFileName()));
    }
}
