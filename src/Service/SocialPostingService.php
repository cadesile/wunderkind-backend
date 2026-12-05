<?php

namespace App\Service;

use App\Entity\SocialAccountConnection;
use App\Enum\SocialPlatform;
use App\Exception\SocialPostingException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SocialPostingService
{
    // Keep in sync with SocialAuthController::FB_GRAPH_VERSION.
    private const FB_GRAPH_VERSION = 'v19.0';
    private const TWITTER_MAX_CHARS = 280;
    private const TWITTER_TOKEN_URL = 'https://api.twitter.com/2/oauth2/token';
    /** Refresh this long before the stored expiry, so a token never dies mid-request. */
    private const TWITTER_REFRESH_MARGIN_SECONDS = 300;

    public function __construct(
        private readonly TokenEncryptionService $tokenEncryption,
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly ?EntityManagerInterface $em = null,
        private readonly string $twitterClientId = '',
        private readonly string $twitterClientSecret = '',
    ) {
    }

    /** @throws SocialPostingException */
    public function post(SocialAccountConnection $connection, string $text): void
    {
        match ($connection->getPlatform()) {
            SocialPlatform::FACEBOOK => $this->postToFacebook($connection, $text),
            SocialPlatform::TWITTER  => $this->postToTwitter($connection, $text),
        };
    }

    private function postToFacebook(SocialAccountConnection $connection, string $text): void
    {
        $pageId = $connection->getExternalAccountId();

        try {
            $accessToken = $this->tokenEncryption->decrypt($connection->getAccessToken());
            $response = $this->httpClient->request(
                'POST',
                'https://graph.facebook.com/' . self::FB_GRAPH_VERSION . "/{$pageId}/feed",
                ['body' => ['access_token' => $accessToken, 'message' => $text]],
            );
            $data = $response->toArray();

            if (!isset($data['id'])) {
                throw new SocialPostingException('Facebook did not return a post id.');
            }
        } catch (SocialPostingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logPostingError('Facebook', $connection, $e);
            throw new SocialPostingException('Failed to post to Facebook. See logs for details.', previous: $e);
        }
    }

    private function postToTwitter(SocialAccountConnection $connection, string $text): void
    {
        if (mb_strlen($text) > self::TWITTER_MAX_CHARS) {
            throw new SocialPostingException(sprintf(
                'X post is %d characters, exceeds the %d character limit.',
                mb_strlen($text),
                self::TWITTER_MAX_CHARS,
            ));
        }

        try {
            // X user access tokens (OAuth 2) only live about 2 hours. Refresh
            // ahead of expiry, and once more if X still answers 401.
            $refreshed = false;
            if ($this->twitterTokenIsDue($connection)) {
                $this->refreshTwitterToken($connection);
                $refreshed = true;
            }

            $response = $this->sendTweet($connection, $text);

            if ($response->getStatusCode() === 401 && !$refreshed && $connection->getRefreshToken() !== null) {
                $this->refreshTwitterToken($connection);
                $response = $this->sendTweet($connection, $text);
            }

            $data = $response->toArray();

            if (!isset($data['data']['id'])) {
                throw new SocialPostingException('X did not return a tweet id.');
            }
        } catch (SocialPostingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logPostingError('X', $connection, $e);
            throw new SocialPostingException('Failed to post to X. See logs for details.', previous: $e);
        }
    }

    private function sendTweet(SocialAccountConnection $connection, string $text): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        $accessToken = $this->tokenEncryption->decrypt($connection->getAccessToken());

        return $this->httpClient->request('POST', 'https://api.twitter.com/2/tweets', [
            'auth_bearer' => $accessToken,
            'json'        => ['text' => $text],
        ]);
    }

    private function twitterTokenIsDue(SocialAccountConnection $connection): bool
    {
        if ($connection->getRefreshToken() === null) {
            return false;
        }
        $expiresAt = $connection->getTokenExpiresAt();
        if ($expiresAt === null) {
            return false;
        }

        return $expiresAt->getTimestamp() - self::TWITTER_REFRESH_MARGIN_SECONDS <= time();
    }

    /**
     * Exchange the stored refresh token for a new access token. X rotates the
     * refresh token on every use (the old one stops working), so the new pair
     * is saved and flushed straight away.
     *
     * @throws SocialPostingException
     */
    private function refreshTwitterToken(SocialAccountConnection $connection): void
    {
        $encryptedRefresh = $connection->getRefreshToken();
        if ($encryptedRefresh === null) {
            throw new SocialPostingException('X access token expired and there is no refresh token. Reconnect the X account in admin.');
        }

        try {
            $response = $this->httpClient->request('POST', self::TWITTER_TOKEN_URL, [
                'auth_basic' => [$this->twitterClientId, $this->twitterClientSecret],
                'body'       => [
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $this->tokenEncryption->decrypt($encryptedRefresh),
                    'client_id'     => $this->twitterClientId,
                ],
            ]);
            $data = $response->toArray();

            if (!isset($data['access_token'])) {
                throw new \RuntimeException('X did not return an access_token on refresh.');
            }
        } catch (\Throwable $e) {
            $this->logPostingError('X token refresh', $connection, $e, 'X token refresh failed');
            throw new SocialPostingException('Could not refresh the X access token. Reconnect the X account in admin.', previous: $e);
        }

        $now = new \DateTimeImmutable();
        $connection->setAccessToken($this->tokenEncryption->encrypt((string) $data['access_token']));
        if (isset($data['refresh_token'])) {
            $connection->setRefreshToken($this->tokenEncryption->encrypt((string) $data['refresh_token']));
        }
        $connection->setTokenExpiresAt(
            isset($data['expires_in']) ? $now->modify('+' . (int) $data['expires_in'] . ' seconds') : null,
        );
        $connection->setLastRefreshedAt($now);

        $this->em?->flush();
    }

    /**
     * Mirrors SocialAuthController::logSocialAuthError() — log status code +
     * response body for HTTP failures, never the raw exception message
     * (which can embed secrets for GET-based calls elsewhere in this app;
     * kept consistent here even though these are POST requests).
     */
    private function logPostingError(string $platform, SocialAccountConnection $connection, \Throwable $e, ?string $message = null): void
    {
        $context = [
            'exception_class'  => $e::class,
            'connection_id'    => (string) $connection->getId(),
            'external_account' => $connection->getExternalAccountId(),
        ];

        if ($e instanceof HttpExceptionInterface) {
            $context['status_code'] = $e->getResponse()->getStatusCode();
            try {
                $context['response_body'] = $e->getResponse()->getContent(false);
            } catch (\Throwable) {
                // Transport-level failures may not have a readable body.
            }
        } else {
            $context['message'] = $e->getMessage();
        }

        $this->logger->error($message ?? "{$platform} post failed", $context);
    }
}
