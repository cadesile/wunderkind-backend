<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Monitoring\SentryBeforeSend;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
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

    /** WUNDERKIND-BACKEND-W/-X: Postgres unreachable during a deploy, seen from a messenger worker. */
    public function testAMessengerWorkerThatCannotReachTheDatabaseIsDropped(): void
    {
        $refused = new ConnectionException($this->createStub(DriverException::class), null);
        $event = Event::createEvent();
        $event->setTag('console.command', 'messenger:consume');

        self::assertNull((new SentryBeforeSend())($event, EventHint::fromArray(['exception' => $refused])));
    }

    public function testAnyOtherCommandThatCannotReachTheDatabaseStillReports(): void
    {
        $refused = new ConnectionException($this->createStub(DriverException::class), null);
        $event = Event::createEvent();
        $event->setTag('console.command', 'app:some-cron');
        $argv = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['bin/console', 'app:some-cron'];

        try {
            self::assertSame($event, (new SentryBeforeSend())($event, EventHint::fromArray(['exception' => $refused])));
        } finally {
            $_SERVER['argv'] = $argv;
        }
    }
}
