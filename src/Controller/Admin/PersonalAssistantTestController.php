<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\PersonalAssistant;
use App\Service\PersonalAssistant\PaAdviceRequestParser;
use App\Service\PersonalAssistant\PaAdviceTester;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * JSON endpoint behind the "Test advice" panel on the PA edit form
 * (templates/admin/personal_assistant_edit.html.twig). See PaAdviceTester for what a test does
 * and does not share with the live `POST /api/pa/advice`.
 *
 * A plain route on purpose: it returns JSON and renders no EasyAdmin template, so it does not
 * need the `/admin?routeName=` entry point.
 */
final class PersonalAssistantTestController extends AbstractController
{
    public const CSRF_ID = 'pa_advice_test';

    /** Payload, prompt and two short owner fields; anything bigger is not a test. */
    private const MAX_BODY_BYTES = 32768;

    #[Route('/admin/personal-assistant/{id}/advice-test', name: 'admin_personal_assistant_advice_test', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function test(PersonalAssistant $pa, Request $request, PaAdviceTester $tester): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return new JsonResponse(['status' => 'invalid', 'code' => 'csrf', 'error' => 'The page has expired. Reload it and try again.'], 403);
        }

        $raw = $request->getContent();
        if (\strlen($raw) > self::MAX_BODY_BYTES) {
            return new JsonResponse(['status' => 'invalid', 'code' => 'payload_too_large', 'error' => 'The test is too large.'], 413);
        }

        $body = json_decode($raw, true);
        if (!\is_array($body)) {
            return new JsonResponse(['status' => 'invalid', 'code' => 'invalid_json', 'error' => 'Bad request body.'], 400);
        }

        $payload = $body['payload'] ?? null;
        if (!\is_string($payload)) {
            return new JsonResponse(['status' => 'invalid', 'code' => 'invalid_payload', 'error' => 'Paste a sample payload first.'], 400);
        }
        if (\strlen($payload) > PaAdviceRequestParser::MAX_BODY_BYTES) {
            return new JsonResponse([
                'status' => 'invalid',
                'code'   => 'payload_too_large',
                'error'  => \sprintf('The live endpoint refuses payloads over %d bytes.', PaAdviceRequestParser::MAX_BODY_BYTES),
            ]);
        }

        $string = static fn (mixed $v): ?string => \is_string($v) ? $v : null;

        return new JsonResponse($tester->run(
            $pa,
            $payload,
            personalityPrompt: $string($body['personalityPrompt'] ?? null),
            ownerName: $string($body['ownerName'] ?? null),
            ownerGender: $string($body['ownerGender'] ?? null),
            callAi: ($body['callAi'] ?? true) === true,
        ));
    }
}
