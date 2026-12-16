<?php

namespace App\Controller\Api;

use App\Dto\OwnerAvatarRequest;
use App\Entity\User;
use App\Repository\CurrencyRepository;
use App\Enum\Appearance\AppearanceRole;
use App\Service\Appearance\AppearanceGeneratorService;
use App\Service\StartingGrantService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reads/sets/updates the real account holder's own owner identity (name,
 * nationality, gender, DOB, default currency) and avatar — the single owner profile every club
 * that account creates reads live via `Club::getUser()`, replacing the old
 * per-club `Club::$managerProfile`/ad hoc `User::$managerProfile` blobs.
 */
#[Route('/api/owner-avatar')]
class OwnerAvatarController extends AbstractController
{
    /** Fallback age when dob is null — matches AppearanceLifecycleSubscriber::DEFAULT_STAFF_AGE. */
    private const DEFAULT_OWNER_AGE = 40;

    #[Route('', name: 'api_owner_avatar_get', methods: ['GET'])]
    #[IsGranted('ROLE_CLUB')]
    public function get(): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->serialize($user));
    }

    #[Route('', name: 'api_owner_avatar_set', methods: ['POST'])]
    #[IsGranted('ROLE_CLUB')]
    public function set(
        Request $request,
        #[MapRequestPayload] OwnerAvatarRequest $dto,
        AppearanceGeneratorService $generator,
        EntityManagerInterface $em,
        StartingGrantService $startingGrant,
        CurrencyRepository $currencies,
    ): JsonResponse {
        /** @var User $user */
        $user = $this->getUser();

        // Partial update: only keys actually present in the JSON body are
        // applied — the validated $dto alone can't distinguish "omitted"
        // from "explicitly null", since every property defaults to null.
        $submitted = (array) $request->toArray();

        // Checked before anything is written, so a bad code changes nothing.
        if (array_key_exists('defaultCurrency', $submitted)) {
            $code = $dto->defaultCurrency === null ? '' : strtoupper(trim($dto->defaultCurrency));
            if ($code !== '') {
                $currency = $currencies->findByCode($code);
                if ($currency === null || !$currency->isEnabled()) {
                    return $this->json(['error' => 'unknown_currency', 'message' => sprintf('%s is not an available currency.', $code)], 422);
                }
            }
            $user->setDefaultCurrency($code);
        }

        $identityChanged = false;
        if (array_key_exists('name', $submitted)) {
            $user->setName($dto->name);
        }
        if (array_key_exists('gender', $submitted)) {
            $user->setGender($dto->gender);
        }
        if (array_key_exists('nationality', $submitted)) {
            $user->setNationality($dto->nationality);
            $identityChanged = true;
        }
        if (array_key_exists('dob', $submitted)) {
            $user->setDob(self::parseDob($dto->dob));
            $identityChanged = true;
        }

        if (array_key_exists('avatar', $submitted)) {
            // Client-supplied avatar config — stored verbatim, the app's own
            // avatar builder is the source of truth here.
            $user->setAppearance($dto->avatar);
        } elseif ($identityChanged && $user->getAppearance() === null) {
            // First-time fill only — never silently overwrite an existing
            // saved look just because name/nationality/dob changed later.
            $user->setAppearance($generator->generate(
                (string) $user->getId(),
                AppearanceRole::OWNER,
                $this->ageFromDob($user->getDob()),
                $user->getNationality(),
            ));
        }

        $em->flush();

        // The account's opening credit, granted here because this is the first point at which
        // there is a PLAYER rather than just a login. Idempotent on the user id, so the repeated
        // calls this partial-update endpoint receives write exactly one grant — there is no
        // "first save" heuristic to get wrong. Never throws: being unable to write a grant must
        // not block the one screen a new account cannot skip, and the next save retries it.
        $startingGrant->grantIfDue($user);

        return $this->json($this->serialize($user));
    }

    /**
     * POST /api/owner-avatar/tips — the owner pressed DON'T SHOW AGAIN on a PA screen tip
     * (Courtney, 2026-12-16), or a debug tool undid it. Body {slug, dismissed?: bool = true}.
     * Stored on the account so it holds across saves and devices. Idempotent. Any slug of the
     * right shape is accepted (the tip may since have been deleted in admin; harmless).
     */
    #[Route('/tips', name: 'api_owner_avatar_tips', methods: ['POST'])]
    #[IsGranted('ROLE_CLUB')]
    public function tips(Request $request, EntityManagerInterface $em): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        try {
            $body = $request->toArray();
        } catch (\Throwable) {
            $body = [];
        }
        $slug = is_string($body['slug'] ?? null) ? trim($body['slug']) : '';
        if ($slug === '' || strlen($slug) > 60 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            return $this->json(['error' => 'invalid_slug', 'message' => 'slug must be a tip slug, e.g. tournament-cards-intro.'], 422);
        }
        $dismissed = array_key_exists('dismissed', $body) ? (bool) $body['dismissed'] : true;
        if ($user->setTipDismissed($slug, $dismissed)) {
            $em->flush();
        }

        return $this->json(['dismissedTips' => $user->getDismissedTips()]);
    }

    /** @return array{name: ?string, nationality: ?string, gender: ?string, dob: ?string, avatar: ?array, defaultCurrency: ?string, dismissedTips: list<string>} */
    private function serialize(User $user): array
    {
        return [
            'name'        => $user->getName(),
            'nationality' => $user->getNationality(),
            'gender'      => $user->getGender(),
            'dob'         => $user->getDob()?->format('Y-m-d'),
            'avatar'      => $user->getAppearance(),
            // The hub's display currency (2026-12-01); null = GBP.
            'defaultCurrency' => $user->getDefaultCurrency(),
            // PA screen tips this owner turned off with DON'T SHOW AGAIN (2026-12-16).
            'dismissedTips' => $user->getDismissedTips(),
        ];
    }

    /**
     * The date part of an accepted `dob`, or null to clear it.
     *
     * Takes the leading `Y-m-d` and drops any time component the client sent (see
     * OwnerAvatarRequest::$dob — an ISO-8601 datetime is a valid input), and treats an
     * empty string as a cleared field rather than letting it reach
     * `new \DateTimeImmutable('')`, which resolves to today.
     */
    private static function parseDob(?string $dob): ?\DateTimeImmutable
    {
        if ($dob === null || trim($dob) === '') {
            return null;
        }

        return new \DateTimeImmutable(substr(trim($dob), 0, 10));
    }

    private function ageFromDob(?\DateTimeImmutable $dob): int
    {
        if ($dob === null) {
            return self::DEFAULT_OWNER_AGE;
        }
        return (int) $dob->diff(new \DateTimeImmutable('now'))->y;
    }
}
