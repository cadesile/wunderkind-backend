<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

use App\Entity\User;
use App\Repository\GameConfigRepository;
use App\Repository\PaAdviceUsageRepository;
use App\Repository\PersonalAssistantRepository;
use Psr\Log\LoggerInterface;

/**
 * Personal Assistant advice: the device's findings, put in the chosen PA's voice by the AI.
 *
 * DISPLAY ONLY. The answer is a sentence or three of text; nothing here reads or writes any
 * club, ledger or money state (finance rule: all financial calculation happens on the device).
 *
 * EVERY FAILURE IS AN ANSWER. The app always shows its own template advice first and only swaps
 * in this text on `ok`, so anything that goes wrong becomes `unavailable` with a reason, never
 * an exception the controller has to turn into a 500.
 *
 * Order matters for the cap: only a call that is actually about to reach the provider spends
 * one. A bad request, an unknown PA, an unsupported locale or an unconfigured provider costs
 * the owner nothing.
 *
 * THE DAILY ALLOWANCE (Courtney, 2026-12-01). `paAdviceDailyRequestLimit` (default 6) is how
 * many advice requests one ACCOUNT, guest or confirmed, may make per UTC day. It is counted in
 * the database against the account (`pa_advice_usage`), so it survives a deploy, a cache clear
 * and an app restart, and it is back to zero the moment the UTC date changes. Every valid
 * request that would reach the AI path spends one, server-cached replies included; the one
 * exception is the `welcome` greeting, which is free (but is refused like anything else once
 * the allowance is spent). Once it is
 * spent the answer is `rate_limited` until tomorrow, and the app shows the PA as out.
 * Replies say what is left (`remaining`, `resetsAt`) so the app can show that without asking.
 *
 * NO ANSWER, NO CHARGE (Courtney, 2027-01-02). The request is taken before the provider is asked,
 * so parallel requests can't slip past the limit, and given back when the owner gets no AI answer:
 * the call failed or timed out, the reply was unusable, or the global cap was reached. The global
 * cap is NOT given back: a timed-out call may still have been billed, and it is what bounds retries.
 *
 * CACHE HITS DON'T SPEND A PAID CALL (2026-11-27). An identical request (PaAdviceCache) returns
 * the stored reply before the global cap is consumed. `paAdviceGlobalDailyCallLimit` is the
 * spend ceiling: paid calls across all accounts per day (still a rolling window in the cache).
 *
 * Either limit at 0 turns AI wording off entirely, cached replies included.
 */
final class PaAdviceService
{
    public function __construct(
        private readonly PersonalAssistantRepository $personalAssistants,
        private readonly GameConfigRepository $gameConfigRepository,
        private readonly PaAdvicePromptBuilder $promptBuilder,
        private readonly PaAdviceGeneratorInterface $generator,
        private readonly PaAdviceRateLimiter $rateLimiter,
        private readonly PaAdviceUsageRepository $usage,
        private readonly PaAdviceCache $replyCache,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array<string, mixed> the response body
     *
     * @throws PaAdviceNotFoundException when the PA is unknown or inactive
     */
    public function advise(User $user, PaAdviceRequest $request): array
    {
        $pa = $this->personalAssistants->findActiveBySlug($request->personalityId);
        if ($pa === null) {
            throw new PaAdviceNotFoundException($request->personalityId);
        }

        if (!\in_array($request->locale, PaAdviceRequestParser::SUPPORTED_LOCALES, true)) {
            return self::unavailable('unsupported_locale');
        }

        $config = $this->gameConfigRepository->getConfig();
        // The sham-sponsor pitch dialog only exists while the PA cheat switch is on. Checked
        // before the provider and the cap, so a refused pitch costs the owner nothing.
        if (\in_array($request->topic, PaAdviceRequestParser::CHEAT_TOPICS, true) && !$config->isPaCheatsEnabled()) {
            return self::unavailable(PaAdviceUnavailableException::DISABLED);
        }

        if (!$this->generator->isConfigured()) {
            return self::unavailable('not_configured');
        }

        $requestLimit = $config->getPaAdviceDailyRequestLimit();
        $globalLimit  = $config->getPaAdviceGlobalDailyCallLimit();
        if ($requestLimit <= 0 || $globalLimit <= 0) {
            return self::unavailable('rate_limited');
        }

        // The account's daily allowance. Every request counts here, before the cache, so repeats
        // are counted too. The day is the UTC calendar day: tomorrow starts from zero.
        $now      = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $tomorrow = $now->modify('tomorrow');
        $resetsAt = $tomorrow->format(\DateTimeInterface::ATOM);
        // The greeting is free (Courtney, 2026-12-01): the PA says hello without it costing one of
        // the owner's questions. It is still refused once the allowance is spent, because the PA
        // is out for the rest of the day, greeting included.
        $isFree = \in_array($request->topic, PaAdviceRequestParser::FREE_TOPICS, true);
        if ($isFree) {
            $used = $this->usage->used($user, $now);
            $used = $used >= $requestLimit ? null : $used;
        } else {
            $used = $this->usage->consume($user, $now, $requestLimit);
        }
        if ($used === null) {
            return $this->rateLimited(max(1, $tomorrow->getTimestamp() - $now->getTimestamp()), 'requests', $pa->getSlug())
                + ['remaining' => 0, 'resetsAt' => $resetsAt];
        }
        $refund = function () use ($isFree, $user, $now): void {
            if (!$isFree) {
                $this->usage->refund($user, $now);
            }
        };
        $allowance = ['remaining' => max(0, $requestLimit - $used), 'resetsAt' => $resetsAt];

        // Who the PA is talking to comes from the account, never the request. It shapes the reply
        // (the PA uses the name), so it is part of the cache key as well as the prompt.
        $owner    = PaAdviceOwner::fromUser($user);
        $system   = $this->promptBuilder->system($pa, $request->topic);
        $cacheKey = $this->replyCache->key($system, $request, $owner);
        $cached   = $this->replyCache->get($cacheKey);
        if ($cached !== null) {
            return ['status' => 'ok', 'personalityId' => $pa->getSlug(), 'message' => $cached] + $allowance;
        }

        $retryAfter = $this->rateLimiter->consume(PaAdviceRateLimiter::GLOBAL, PaAdviceRateLimiter::GLOBAL_KEY, $globalLimit);
        if ($retryAfter !== null) {
            $refund();
            // Worth a warning: every owner is now on template advice until the window resets.
            $this->logger->warning('Personal Assistant advice global daily cap reached', [
                'limit'             => $globalLimit,
                'retryAfterSeconds' => $retryAfter,
            ]);

            return $this->rateLimited($retryAfter, 'global', $pa->getSlug());
        }

        try {
            $message = $this->generator->generate(
                $system,
                $this->promptBuilder->user($request, $owner),
                $this->promptBuilder->schema(),
                $config->getPaAdviceTimeoutSeconds(),
            );
        } catch (PaAdviceUnavailableException $e) {
            $refund();
            $this->logger->warning('Personal Assistant advice could not be worded', [
                'reason'      => $e->reason,
                'personality' => $pa->getSlug(),
                'topic'       => $request->topic,
                'error'       => $e->getMessage(),
            ]);

            return self::unavailable($e->reason);
        }

        $message = trim((string) preg_replace('/\s+/u', ' ', $message));
        if ($message === '' || mb_strlen($message) > PaAdvicePromptBuilder::MAX_MESSAGE_CHARS) {
            $refund();
            $this->logger->warning('Personal Assistant advice reply was empty or too long', [
                'personality' => $pa->getSlug(),
                'length'      => mb_strlen($message),
            ]);

            return self::unavailable(PaAdviceUnavailableException::PROVIDER_ERROR);
        }

        $this->replyCache->set($cacheKey, $message);

        return ['status' => 'ok', 'personalityId' => $pa->getSlug(), 'message' => $message] + $allowance;
    }

    /**
     * Same body shape the app already reads (`rate_limited` + `retryAfterSeconds`), whichever cap
     * was hit; the app shows the PA as out. Which cap is logged, not sent. The caller adds
     * `remaining` and `resetsAt` when it was the account's own allowance.
     *
     * @return array{status: string, reason: string, retryAfterSeconds: int}
     */
    private function rateLimited(int $retryAfter, string $cap, string $personality): array
    {
        $this->logger->info('Personal Assistant advice rate limited', ['cap' => $cap, 'personality' => $personality]);

        return self::unavailable('rate_limited') + ['retryAfterSeconds' => $retryAfter];
    }

    /** @return array{status: string, reason: string} */
    private static function unavailable(string $reason): array
    {
        return ['status' => 'unavailable', 'reason' => $reason];
    }
}
