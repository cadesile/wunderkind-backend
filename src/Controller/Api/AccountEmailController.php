<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Service\AccountEmailService;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A signed-in guest registers, or a registered player changes their email, on the same account.
 * See docs/api/account-email.md.
 *
 * Never answers 403: the app reads that as "account refused" and signs the player out.
 */
#[Route('/api/account/email')]
class AccountEmailController extends AbstractController
{
    private const CODE_LIFETIME_SECONDS = 900;

    public function __construct(private readonly AccountEmailService $accountEmail) {}

    #[Route('', name: 'api_account_email', methods: ['POST'])]
    public function change(Request $request): JsonResponse
    {
        $result = $this->accountEmail->request(
            $this->account(),
            $this->field($request, 'email'),
            $this->field($request, 'password'),
        );

        return $result === 'ok'
            ? $this->json(['message' => 'verification_sent', 'expiresIn' => self::CODE_LIFETIME_SECONDS])
            : $this->refuse($result);
    }

    #[Route('/resend', name: 'api_account_email_resend', methods: ['POST'])]
    public function resend(): JsonResponse
    {
        $result = $this->accountEmail->resend($this->account());

        return $result === 'ok'
            ? $this->json(['message' => 'code_resent', 'expiresIn' => self::CODE_LIFETIME_SECONDS])
            : $this->refuse($result);
    }

    #[Route('/verify', name: 'api_account_email_verify', methods: ['POST'])]
    public function verify(
        Request $request,
        JWTTokenManagerInterface $jwtManager,
        EventDispatcherInterface $eventDispatcher,
    ): JsonResponse {
        $user   = $this->account();
        $result = $this->accountEmail->confirm($user, trim($this->field($request, 'code')));

        if ($result !== 'ok') {
            return $this->refuse($result === 'invalid' ? 'invalid_code' : $result);
        }

        // The old access token names the old email, so the app needs new ones. Same shape as
        // POST /api/login: the event is what makes gesdinet attach the refresh_token.
        $event = new AuthenticationSuccessEvent(['token' => $jwtManager->create($user)], $user, new JsonResponse());
        $eventDispatcher->dispatch($event, Events::AUTHENTICATION_SUCCESS);

        return new JsonResponse([...$event->getData(), 'email' => $user->getEmail()]);
    }

    private function account(): User
    {
        /** @var User $user the ^/api access rule requires a signed-in account */
        $user = $this->getUser();

        return $user;
    }

    private function field(Request $request, string $name): string
    {
        $data = json_decode($request->getContent(), true);

        return \is_array($data) && \is_string($data[$name] ?? null) ? $data[$name] : '';
    }

    private function refuse(string $error): JsonResponse
    {
        return $this->json(['error' => $error], match ($error) {
            'email_taken'                  => Response::HTTP_CONFLICT,
            'rate_limited', 'max_attempts' => Response::HTTP_TOO_MANY_REQUESTS,
            default                        => Response::HTTP_UNPROCESSABLE_ENTITY,
        });
    }
}
