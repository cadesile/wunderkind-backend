<?php

declare(strict_types=1);

namespace App\Monitoring;

use Sentry\Event;
use Sentry\EventHint;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * Last filter before an event leaves for Sentry (wired as `before_send` in config/packages/sentry.yaml).
 *
 * Symfony's kernel ErrorListener logs every uncaught HttpException at ERROR, including plain client
 * mistakes: a 404 for a stale route, a 401 from an expired token, a 422 validation failure. Those reach
 * the Monolog → Sentry handler at the same level as a real crash, so on production they would bury the
 * errors that matter. Anything carrying a 4xx status is the client's problem, not ours: drop it.
 * A 5xx HttpException, and every non-HTTP throwable, still goes through.
 *
 * Also dropped: a Messenger worker's TransportException caused by a lost DB connection
 * (WUNDERKIND-BACKEND-N). The consumers are cron-run (docker/*-consume.sh) and the database
 * restarts during every deploy, so a worker that was polling at that moment dies with this and the
 * next cron tick, under a minute later, picks the queue up again. Nothing is lost: the receive
 * failed before a message was taken. A real outage still reaches Sentry through every web request.
 *
 * Also dropped (WUNDERKIND-BACKEND-W/-X, 2026-12-14): the same deploy restart seen from a
 * `messenger:consume` worker as "could not translate host name" / "Connection refused" while
 * Postgres is down. Those arrive as a DBAL ConnectionException (not wrapped in a
 * TransportException), thrown from the worker's own unlisten/reconnect. Only inside a
 * messenger:consume process: a web request or another command that can't reach the database
 * still reports.
 */
final class SentryBeforeSend
{
    public function __invoke(Event $event, ?EventHint $hint): ?Event
    {
        $exception = $hint?->exception;

        if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
            return null;
        }

        if ($exception instanceof TransportException && self::causedByLostConnection($exception)) {
            return null;
        }

        if ($exception !== null && self::isMessengerWorker($event) && self::isDbConnectionFailure($exception)) {
            return null;
        }

        return $event;
    }

    private static function causedByLostConnection(\Throwable $e): bool
    {
        for ($cur = $e->getPrevious(); $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof ConnectionLost) {
                return true;
            }
        }

        return false;
    }

    /** A DBAL ConnectionException (ConnectionLost included) anywhere in the chain, the exception itself too. */
    private static function isDbConnectionFailure(\Throwable $e): bool
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this event comes from a `messenger:consume` process. The Sentry console listener
     * tags events with `console.command`; argv is the fallback for events raised outside it.
     */
    private static function isMessengerWorker(Event $event): bool
    {
        if (($event->getTags()['console.command'] ?? null) === 'messenger:consume') {
            return true;
        }

        $argv = $_SERVER['argv'] ?? [];

        return \PHP_SAPI === 'cli' && \is_array($argv) && \in_array('messenger:consume', $argv, true);
    }
}
