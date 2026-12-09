<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Event\Dispatcher;
use Taxmod\Core\Event\ListenerProvider;
use Taxmod\Core\Event\ProposalFiled;

/** D-1742: a new inbox row reaches a listener by class, with what the push needs. */
final class ProposalFiledTest extends TestCase
{
    public function testAListenerHearsTheFiledRow(): void
    {
        $provider = new ListenerProvider();
        $heard    = [];
        $provider->listen(ProposalFiled::class, static function (ProposalFiled $e) use (&$heard): void { $heard[] = [$e->inboxId, $e->kind, $e->orderNumber]; });

        (new Dispatcher($provider))->dispatch(new ProposalFiled(7, 'ebay', 'sold', 'eBay', '12-34567-89012', 'buyer', '19.90'));

        self::assertSame([[7, 'sold', '12-34567-89012']], $heard);
    }

    public function testTwoEventsHaveTwoIds(): void
    {
        self::assertNotSame((new ProposalFiled(1, 'mail', 'delivered', 'DHL', '1'))->eventId(), (new ProposalFiled(1, 'mail', 'delivered', 'DHL', '1'))->eventId());
    }
}
