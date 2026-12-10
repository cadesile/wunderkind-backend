<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Monitoring\SentryBeforeSend;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionLost;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\Messenger\Exception\TransportException;

final class SentryBeforeSendTest extends TestCase
{
    public function testAWorkerLosingItsDbConnectionIsDropped(): void
    {
        $lost = new ConnectionLost($this->createStub(DriverException::class), null);
        $hint = EventHint::fromArray(['exception' => new TransportException('server closed the connection', 0, $lost)]);

        self::assertNull((new SentryBeforeSend())(Event::createEvent(), $hint));
    }

    public function testAnyOtherTransportFailureStillReports(): void
    {
        $hint = EventHint::fromArray(['exception' => new TransportException('table missing')]);
        $event = Event::createEvent();

        self::assertSame($event, (new SentryBeforeSend())($event, $hint));
    }
}
