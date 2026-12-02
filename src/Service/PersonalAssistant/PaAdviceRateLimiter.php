<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * The daily caps on Personal Assistant advice.
 *
 * THE LIMITS ARE READ ON EVERY CALL (Courtney, 2026-11-27: backend-configured values), which is
 * why this builds its factory per call instead of using a `framework.rate_limiter` block: that
 * config is fixed at container compile time, so an admin edit to game_config would need a
 * deploy. The window state lives in the shared app cache and only stores the hit count, so a
 * changed limit applies to the current window immediately.
 *
 * ONE bucket is still in use (2026-12-01): GLOBAL, paid provider calls across ALL owners under
 * one shared key, the spend ceiling. The per-owner limit moved out of the cache into the
 * database (`pa_advice_usage`, PaAdviceUsageRepository), where it is held against the account
 * and follows the UTC calendar day. REQUESTS and CALLS are the names of the retired per-owner
 * buckets, kept only so any window still in the cache can be named.
 *
 * A fixed one-day window per key. 0 is handled by the caller (AI wording off), never here.
 */
final class PaAdviceRateLimiter
{
    public const REQUESTS = 'pa_advice_requests';
    public const CALLS    = 'pa_advice';
    public const GLOBAL   = 'pa_advice_global';

    /** The one key the global bucket counts under. */
    public const GLOBAL_KEY = 'all';

    public function __construct(private readonly CacheItemPoolInterface $cache) {}

    /**
     * Spend one from a bucket. Returns null when allowed, or the seconds until the window resets.
     */
    public function consume(string $bucket, string $key, int $dailyLimit): ?int
    {
        $limit = $this->factory($bucket, $dailyLimit)->create($key)->consume(1);
        if ($limit->isAccepted()) {
            return null;
        }

        return max(1, $limit->getRetryAfter()->getTimestamp() - time());
    }

    /** Clears one bucket's window (tests, and an admin reset if ever needed). */
    public function reset(string $bucket, string $key): void
    {
        $this->factory($bucket, 1)->create($key)->reset();
    }

    private function factory(string $bucket, int $dailyLimit): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => $bucket, 'policy' => 'fixed_window', 'limit' => max(1, $dailyLimit), 'interval' => '1 day'],
            new CacheStorage($this->cache),
        );
    }
}
