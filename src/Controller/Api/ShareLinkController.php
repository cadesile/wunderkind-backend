<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Club;
use App\Entity\Share\ShareLink;
use App\Entity\User;
use App\Repository\GameConfigRepository;
use App\Repository\Share\ShareLinkRepository;
use App\Service\Share\ShareRewardService;
use App\Twig\PublicDirectoryExtension;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Sharing from the app (phase 2 of owner profiles and club sharing, Courtney 2026-12-18).
 *
 *   GET  /api/share-links   what sharing pays now, when it next pays, totals and recent shares
 *   POST /api/share-links   {kind: club|owner, clubId?, moment?} -> a link to put in the
 *                           phone's share sheet, and whether this share was paid
 *
 * The URL is the public page on the website (APP_URL) with `?s={code}`; visits to it are paid
 * by ShareRewardService::recordVisit(). The app shows `text` + `url` in the share sheet and
 * credits nothing itself: rewards arrive as ledger rows (share_reward, share_visit_reward)
 * through GET /api/account/ledger like any other owner money.
 *
 * Any signed-in account may share its own profile; a club share must name a current club the
 * account owns (not liquidated, not a spoof).
 */
#[Route('/api/share-links')]
class ShareLinkController extends AbstractController
{
    private const RECENT = 10;

    public function __construct(
        private readonly ShareRewardService $shares,
        private readonly ShareLinkRepository $links,
        private readonly GameConfigRepository $gameConfig,
        private readonly EntityManagerInterface $em,
        private readonly PublicDirectoryExtension $urls,
        #[Autowire('%env(APP_URL)%')]
        private readonly string $appUrl,
    ) {}

    #[Route('', name: 'api_share_links_state', methods: ['GET'])]
    public function state(): JsonResponse
    {
        $user = $this->currentUser();

        return $this->json([
            'rewards' => $this->rewards($user),
            'totals'  => $this->links->totalsForUser($user),
            'recent'  => array_map(
                fn (ShareLink $l): array => $this->present($l),
                $this->links->findRecentForUser($user, self::RECENT),
            ),
        ]);
    }

    #[Route('', name: 'api_share_links_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $kind = (string) ($body['kind'] ?? '');
        if (!in_array($kind, ShareLink::KINDS, true)) {
            return $this->json(['error' => 'invalid_kind', 'allowed' => ShareLink::KINDS], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $club = null;
        if ($kind === ShareLink::KIND_CLUB) {
            $club = $this->ownClub($user, (string) ($body['clubId'] ?? ''));
            if ($club === null) {
                return $this->json(['error' => 'club_not_found'], Response::HTTP_NOT_FOUND);
            }
        }

        $result = $this->shares->share($user, $kind, $club, (string) ($body['moment'] ?? 'manual'));

        return $this->json([
            'share'     => $this->present($result['link']),
            'paidPence' => $result['paidPence'],
            'rewards'   => $this->rewards($user),
        ], Response::HTTP_CREATED);
    }

    /** @return array<string, mixed> */
    private function rewards(User $user): array
    {
        $config = $this->gameConfig->getConfig();
        $next = $this->shares->cooldownEndsAt($user);

        return [
            'sharePence'          => $config->getShareRewardPounds() * 100,
            'cooldownHours'       => $config->getShareRewardCooldownHours(),
            'nextShareRewardAt'   => $next?->format(\DateTimeInterface::ATOM),
            'visitPence'          => $config->getShareVisitRewardPounds() * 100,
            'visitRewardsPerLink' => $config->getShareVisitRewardsPerLink(),
            'visitRewardsPerDay'  => $config->getShareVisitRewardsPerDay(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(ShareLink $link): array
    {
        $club = $link->getClub();
        $user = $link->getUser();
        $path = $link->getKind() === ShareLink::KIND_CLUB && $club !== null
            ? $this->urls->clubUrl((string) $club->getId(), $club->getName())
            : $this->urls->ownerUrl((string) $user->getId(), $user->getName());
        $url = rtrim($this->appUrl, '/') . $path . '?s=' . $link->getCode();

        $text = $club !== null
            ? sprintf('Check out %s, my club on Build My Club.', $club->getName())
            : 'Check out my clubs on Build My Club.';

        return [
            'code'             => $link->getCode(),
            'kind'             => $link->getKind(),
            'moment'           => $link->getMoment(),
            'clubId'           => $club !== null ? (string) $club->getId() : null,
            'clubName'         => $club?->getName(),
            'url'              => $url,
            'text'             => $text,
            'createdAt'        => $link->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'rewardPence'      => $link->getRewardPence(),
            'visits'           => $link->getVisitCount(),
            'paidVisits'       => $link->getPaidVisitCount(),
            'visitRewardPence' => $link->getVisitRewardPence(),
        ];
    }

    private function ownClub(User $user, string $clubId): ?Club
    {
        if (!Uuid::isValid($clubId)) {
            return null;
        }
        $club = $this->em->find(Club::class, Uuid::fromString($clubId));
        if (!$club instanceof Club
            || !$club->getUser()->getId()->equals($user->getId())
            || $club->isLiquidated()
            || $club->isSpoof()) {
            return null;
        }

        return $club;
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
