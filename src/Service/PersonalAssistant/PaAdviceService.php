<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

use App\Entity\User;
use App\Repository\GameConfigRepository;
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
 * CACHE HITS DON'T SPEND A PAID CALL (2026-11-27). An identical request (PaAdviceCache) returns
 * the stored reply before the paid-call cap is consumed, so it never counts toward
 * `paAdviceDailyCallLimit` or the global cap.
 *
 * EVERY REQUEST COUNTS TOWARD THE REQUEST CAP (2026-11-30, before AI wording goes live on prod).
 * `paAdviceDailyRequestLimit` is spent by every valid request that would reach the AI path,
 * cached replies included, so one owner can't hammer the endpoint even with repeat requests.
 * `paAdviceGlobalDailyCallLimit` is the spend ceiling: paid calls across all owners per day.
 *
 * Any of the three limits at 0 turns AI wording off entirely, cached replies included.
 */
final class PaAdviceService
{
    public function __construct(
        private readonly PersonalAssistantRepository $personalAssistants,
        private readonly GameConfigRepository $gameConfigRepository,
        private readonly PaAdvicePromptBuilder $promptBuilder,
        private readonly PaAdviceGeneratorInterface $generator,
        private readonly PaAdviceRateLimiter $rateLimiter,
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

        $callLimit    = $config->getPaAdviceDailyCallLimit();
        $requestLimit = $config->getPaAdviceDailyRequestLimit();
        $globalLimit  = $config->getPaAdviceGlobalDailyCallLimit();
        if ($callLimit <= 0 || $requestLimit <= 0 || $globalLimit <= 0) {
            return self::unavailable('rate_limited');
        }

        $userKey = (string) $user->getId();

        // Every request counts here, before the cache, so repeats are capped too.
        $retryAfter = $this->rateLimiter->consume(PaAdviceRateLimiter::REQUESTS, $userKey, $requestLimit);
        if ($retryAfter !== null) {
            return $this->rateLimited($retryAfter, 'requests', $pa->getSlug());
        }

        // Who the PA is talking to comes from the account, never the request. It shapes the reply
        // (the PA uses the name), so it is part of the cache key as well as the prompt.
        $owner    = PaAdviceOwner::fromUser($user);
        $system   = $this->promptBuilder->system($pa, $request->topic);
        $cacheKey = $this->replyCache->key($system, $request, $owner);
        $cached   = $this->replyCache->get($cacheKey);
        if ($cached !== null) {
            return ['status' => 'ok', 'personalityId' => $pa->getSlug(), 'message' => $cached];
        }

        $retryAfter = $this->rateLimiter->consume(PaAdviceRateLimiter::CALLS, $userKey, $callLimit);
        if ($retryAfter !== null) {
            return $this->rateLimited($retryAfter, 'calls', $pa->getSlug());
        }

        $retryAfter = $this->rateLimiter->consume(PaAdviceRateLimiter::GLOBAL, PaAdviceRateLimiter::GLOBAL_KEY, $globalLimit);
        if ($retryAfter !== null) {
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
            $this->logger->warning('Personal Assistant advice reply was empty or too long', [
                'personality' => $pa->getSlug(),
                'length'      => mb_strlen($message),
            ]);

            return self::unavailable(PaAdviceUnavailableException::PROVIDER_ERROR);
        }

        $this->replyCache->set($cacheKey, $message);

        return ['status' => 'ok', 'personalityId' => $pa->getSlug(), 'message' => $message];
    }

    /**
     * Same body shape the app already reads (`rate_limited` + `retryAfterSeconds`), whichever cap
     * was hit; the app shows the PA's out-of-office message. Which cap is logged, not sent.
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
