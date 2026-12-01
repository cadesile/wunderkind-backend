<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Club\ClubSale;
use App\Entity\User;
use App\Message\Club\SellClubMessage;
use App\Entity\Club;
use App\Entity\ClubFacility;
use App\Repository\Club\ClubSaleRepository;
use App\Repository\GameConfigRepository;
use App\Repository\Location\PlotClaimRepository;
use App\Service\Club\ClubSaleValuationService;
use App\Service\Club\PlayerClubNpcConversionService;
use App\Service\ClubResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `POST /api/club/sell` — the player sells the club named by `X-Club-Id` (Courtney, 2026-12-01).
 *
 * THE DEVICE PRICES IT. All financial calculation happens on the device: the price is the club
 * value the Club screen shows, sent with its breakdown, and that is the figure the account is
 * credited. The server's own valuation is stored beside it as `estimatePence`, for comparison
 * only.
 *
 * QUEUED, NOT DONE HERE. This writes a `club_sale` work order (source `player`) holding the whole
 * payload — the club as it stands, its squad, the price and its breakdown — and dispatches
 * SellClubMessage. The `clubsale` worker then credits the account (`club_sale` ledger entry with
 * a "Club sale" note), deletes the player's club, and writes the club into the NPC club list in
 * place of an NPC club in the same division (PlayerClubNpcConversionService).
 *
 * Idempotent: while a sale for this club is pending or done, a resend answers with that sale.
 */
#[Route('/api/club')]
#[IsGranted('ROLE_CLUB')]
class ClubSellController extends AbstractController
{
    private const MAX_PLAYERS = 120;
    private const MAX_STAFF   = 60;
    private const MAX_SCOUTS  = 40;

    public function __construct(
        private readonly ClubResolver             $clubResolver,
        private readonly ClubSaleRepository       $saleRepository,
        private readonly PlotClaimRepository      $claimRepository,
        private readonly ClubSaleValuationService $valuation,
        private readonly EntityManagerInterface   $em,
        private readonly MessageBusInterface      $bus,
        private readonly LoggerInterface          $logger,
        private readonly GameConfigRepository     $configRepository,
    ) {}

    #[Route('/sell', name: 'api_club_sell', methods: ['POST'])]
    public function sell(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return $this->error('invalid_body', 'The sale could not be read.', 400);
        }

        $club = $this->clubResolver->resolveRequiredFromRequest($user, is_string($body['clubId'] ?? null) ? $body['clubId'] : null);

        $existing = $this->saleRepository->findLiveForClub((string) $club->getId());
        if ($existing !== null) {
            return $this->accepted($existing, true);
        }

        $price = $body['pricePence'] ?? null;
        if (!is_int($price) && !(is_float($price) && floor($price) === $price)) {
            return $this->error('invalid_price', 'The sale price is missing.', 422);
        }
        $price = max(0, (int) $price);

        $clubData = is_array($body['club'] ?? null) ? $body['club'] : [];
        $squad    = is_array($body['squad'] ?? null) ? $body['squad'] : [];
        $players  = array_values(array_filter(is_array($squad['players'] ?? null) ? $squad['players'] : [], 'is_array'));
        $staff    = array_values(array_filter(is_array($squad['staff'] ?? null) ? $squad['staff'] : [], 'is_array'));
        $scouts   = array_values(array_filter(is_array($squad['scouts'] ?? null) ? $squad['scouts'] : [], 'is_array'));

        if (count($players) > self::MAX_PLAYERS || count($staff) > self::MAX_STAFF || count($scouts) > self::MAX_SCOUTS) {
            return $this->error('squad_too_large', 'The squad is larger than a club can hold.', 422);
        }

        $tier = $clubData['tier'] ?? null;
        if (!is_int($tier) || $tier < 1 || $tier > 20) {
            return $this->error('invalid_tier', 'The club\'s division is missing.', 422);
        }

        // The country the club plays in: the server's record wins over the payload.
        $country = strtoupper((string) ($club->getCountry() ?? ($clubData['country'] ?? '')));
        if (strlen($country) !== 2) {
            return $this->error('invalid_country', 'The club\'s country is missing.', 422);
        }

        // The ground it stands on, recorded now: the claim is released when the club is deleted,
        // and the new NPC club is seated on the same plot afterwards.
        $claim = $this->claimRepository->findActiveForClub($club)[0] ?? null;

        try {
            $estimate = (int) ($this->valuation->breakdown($club)['estimatePence'] ?? $price);
        } catch (\Throwable $e) {
            $this->logger->info('[club-sale] server estimate unavailable for a player sale', ['error' => $e->getMessage()]);
            $estimate = $price;
        }

        $working = [
            'source'          => PlayerClubNpcConversionService::SOURCE_PLAYER,
            'idempotencyKey'  => is_string($body['idempotencyKey'] ?? null) ? mb_substr($body['idempotencyKey'], 0, 64) : null,
            'soldAt'          => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'pricePence'      => $price,
            'breakdown'       => is_array($body['breakdown'] ?? null) ? $body['breakdown'] : null,
            'owner'           => [
                'userId'      => (string) $user->getId(),
                'name'        => is_array($body['owner'] ?? null) ? ($body['owner']['name'] ?? null) : null,
                'nationality' => is_array($body['owner'] ?? null) ? ($body['owner']['nationality'] ?? null) : null,
            ],
            'club'            => array_merge($clubData, [
                'serverClubId'     => (string) $club->getId(),
                'serverCreatedAt'  => $club->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'country'          => $country,
                'tier'             => $tier,
            ]),
            'ground'          => $claim === null ? null : [
                'claimId'    => (string) $claim->getId(),
                'plotId'     => (string) $claim->getPlot()->getId(),
                'locationId' => (string) $claim->getLocation()->getId(),
                'town'       => $claim->getLocation()->getTown(),
            ],
            'squad'           => ['players' => $players, 'staff' => $staff, 'scouts' => $scouts],
        ];

        $sale = new ClubSale(
            $user,
            (string) $club->getId(),
            $club->getName(),
            $estimate,
            $price,
            $working,
            sprintf('Club sale — %s', $club->getName()),
        );

        $this->em->persist($sale);
        $this->em->flush();

        // After the flush: the row is the work order, the message is only its id.
        $this->bus->dispatch(new SellClubMessage((string) $sale->getId()));

        $this->logger->info('[club-sale] player sale queued', [
            'saleId'     => (string) $sale->getId(),
            'clubId'     => (string) $club->getId(),
            'pricePence' => $price,
            'players'    => count($players),
        ]);

        return $this->accepted($sale, false);
    }

    // ── Clubs not saved on the device (Courtney, 2026-12-01: hybrid, device first) ────────────
    //
    // A club whose save is not on this phone cannot be priced or described by the device, so the
    // backend resolves it from what it holds as of the club's LAST SYNC: name, country, division,
    // season, balance, reputation, facility levels, kit and badge, formation and the plot. The
    // price is the admin buyout figure (ClubSaleValuationService), never below the plot's value.
    // Players, staff, stadium name and trophies are not synced, so the NPC club keeps the
    // generated squad of the club it replaces. The club is named in the PATH, never by
    // X-Club-Id, which names whatever save is live on the device.

    #[Route('/{clubId}/sell-quote', name: 'api_club_sell_quote_remote', methods: ['GET'], requirements: ['clubId' => '[0-9a-fA-F-]{36}'])]
    public function remoteQuote(string $clubId): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $club = $this->clubResolver->resolve($user, $clubId);
        if ($club === null) {
            return $this->error('club_not_found', 'That club could not be found.', 404);
        }

        return $this->json($this->serverQuote($club));
    }

    #[Route('/{clubId}/sell', name: 'api_club_sell_remote', methods: ['POST'], requirements: ['clubId' => '[0-9a-fA-F-]{36}'])]
    public function remoteSell(string $clubId, Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $club = $this->clubResolver->resolve($user, $clubId);
        if ($club === null) {
            return $this->error('club_not_found', 'That club could not be found.', 404);
        }

        $existing = $this->saleRepository->findLiveForClub((string) $club->getId());
        if ($existing !== null) {
            return $this->accepted($existing, true);
        }

        $quote = $this->serverQuote($club);
        if (!$quote['eligible']) {
            return $this->error('too_young', sprintf('This club can be sold from season %d.', $quote['minSeasons'] + 1), 422);
        }
        if ($quote['club']['country'] === null || $quote['club']['tier'] === null) {
            return $this->error('no_division', 'This club has no division on record, so it cannot join the game\'s clubs.', 422);
        }

        $body  = json_decode($request->getContent(), true);
        $claim = $this->claimRepository->findActiveForClub($club)[0] ?? null;

        $working = [
            'source'         => PlayerClubNpcConversionService::SOURCE_PLAYER,
            'resolvedBy'     => 'server',
            'idempotencyKey' => is_array($body) && is_string($body['idempotencyKey'] ?? null) ? mb_substr($body['idempotencyKey'], 0, 64) : null,
            'soldAt'         => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'pricePence'     => $quote['pricePence'],
            'breakdown'      => $quote['breakdown'],
            'owner'          => [
                'userId'      => (string) $user->getId(),
                'name'        => is_array($body) && is_array($body['owner'] ?? null) ? ($body['owner']['name'] ?? null) : null,
                'nationality' => is_array($body) && is_array($body['owner'] ?? null) ? ($body['owner']['nationality'] ?? null) : null,
            ],
            'club'           => $quote['club'] + [
                'serverClubId'    => (string) $club->getId(),
                'serverCreatedAt' => $club->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'createdAt'       => $club->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'season'          => $club->getCurrentSeason(),
                'seasonsPlayed'   => $quote['ageSeasons'],
                'weekNumber'      => $club->getLastSyncedWeek(),
                'lastSyncedAt'    => $club->getLastSyncedAt()?->format(\DateTimeInterface::ATOM),
            ],
            'ground'         => $claim === null ? null : [
                'claimId'    => (string) $claim->getId(),
                'plotId'     => (string) $claim->getPlot()->getId(),
                'locationId' => (string) $claim->getLocation()->getId(),
                'town'       => $claim->getLocation()->getTown(),
            ],
            // Not synced: the NPC club keeps the generated squad of the club it replaces.
            'squad'          => ['players' => [], 'staff' => [], 'scouts' => []],
        ];

        $sale = new ClubSale(
            $user,
            (string) $club->getId(),
            $club->getName(),
            (int) $quote['breakdown']['estimatePence'],
            (int) $quote['pricePence'],
            $working,
            sprintf('Club sale — %s', $club->getName()),
        );
        $this->em->persist($sale);
        $this->em->flush();
        $this->bus->dispatch(new SellClubMessage((string) $sale->getId()));

        $this->logger->info('[club-sale] server-resolved player sale queued', [
            'saleId'     => (string) $sale->getId(),
            'clubId'     => (string) $club->getId(),
            'pricePence' => $quote['pricePence'],
        ]);

        return $this->accepted($sale, false);
    }

    /** Everything the backend knows about a club for a sale, as of its last sync. */
    private function serverQuote(Club $club): array
    {
        $b         = $this->valuation->breakdown($club);
        $landPence = (int) $b['landPence'];
        $tuning    = $this->configRepository->getConfig()->getResolvedClientTuning();

        // Rushed-sale decrease (Courtney, 2026-12-01): a % off the value above the land, waived
        // from the configured reputation tier up. The same rule as the app's currentClubSalePrice.
        $tier        = self::clubReputationTier($club->getReputation());
        $fullFrom    = (string) ($tuning['clubSaleFullValueReputation'] ?? 'elite');
        $waived      = self::tierRank($tier) >= self::tierRank($fullFrom);
        $decreasePct = $waived ? 0 : max(0, min(100, (int) ($tuning['clubSaleValueDecreasePercent'] ?? 30)));
        // Buyer premium (the admin buyout's generosity multiplier) only for clubs at or above the
        // full-value tier (Courtney, 2026-12-01): a club hit by the decrease loses the premium too.
        $premium     = $waived ? (int) $b['generosityPence'] : 0;
        $value       = (int) $b['estimatePence'] - (int) $b['generosityPence'] + $premium;
        $aboveLand   = max(0, $value - $landPence);
        $decrease    = (int) round($aboveLand * $decreasePct / 100);
        $price       = max(0, $landPence, $value - $decrease);

        $facilities = [];
        foreach ($this->em->getRepository(ClubFacility::class)->findBy(['club' => $club]) as $f) {
            $facilities[$f->getFacilitySlug()] = $f->getLevel();
        }

        $home  = $club->getHomeKitConfig();
        $away  = $club->getAwayKitConfig();
        $badge = $club->getBadgeConfig();
        $identity = (is_array($home) && is_array($away)) ? array_merge(is_array($badge) ? $badge : [], ['home' => $home, 'away' => $away]) : null;

        $league  = $club->getCurrentLeague();
        $country = $club->getCountry() ?? $league?->getCountry();

        $min = (int) ($tuning['clubSaleMinSeasons'] ?? 0);
        $age = max(0, $club->getCurrentSeason() - 1);

        return [
            'clubId'      => (string) $club->getId(),
            'resolvedBy'  => 'server',
            'pricePence'  => $price,
            'ageSeasons'  => $age,
            'minSeasons'  => $min,
            'eligible'    => $age >= $min,
            'lastSyncedAt' => $club->getLastSyncedAt()?->format(\DateTimeInterface::ATOM),
            'breakdown'   => [
                'estimatePence'         => $value,
                'balancePence'          => (int) $b['balancePence'],
                'facilitiesPence'       => (int) $b['facilitiesPence'],
                'landPence'             => $landPence,
                'stadiumPence'          => (int) $b['stadiumPence'],
                'basePence'             => (int) $b['basePence'],
                'reputation'            => (int) $b['reputation'],
                'reputationUpliftPence' => (int) $b['reputationUpliftPence'],
                'generosityMultiplier'  => $waived ? (float) $b['generosityMultiplier'] : 1.0,
                'generosityPence'       => $premium,
                'reputationTier'        => $tier,
                'fullValueReputation'   => $fullFrom,
                'decreaseWaived'        => $waived,
                'valueDecreasePercent'  => $decreasePct,
                'valueDecreasePence'    => $decrease,
                'floorApplied'          => $price > $value - $decrease,
                'modelVersion'          => $b['modelVersion'],
            ],
            'club'        => [
                'name'           => $club->getName(),
                'abbreviation'   => $club->getAbbreviation(),
                'country'        => $country !== null ? strtoupper($country) : null,
                'tier'           => $league?->getTier(),
                'leagueName'     => $league?->getName(),
                'reputation'     => $club->getReputation(),
                'balancePence'   => $club->getBalance(),
                'formation'      => $club->getFormation()->value,
                'primaryColor'   => is_array($home) ? ($home['primary'] ?? null) : null,
                'secondaryColor' => is_array($home) ? ($home['secondary'] ?? null) : null,
                'identity'       => $identity,
                'facilities'     => $facilities,
            ],
        ];
    }

    /** Club reputation tier, as the app's getClubReputationTier: 75+ elite, 40+ national, 15+ regional. */
    public static function clubReputationTier(int $reputation): string
    {
        return match (true) {
            $reputation >= 75 => 'elite',
            $reputation >= 40 => 'national',
            $reputation >= 15 => 'regional',
            default           => 'local',
        };
    }

    private static function tierRank(string $tier): int
    {
        return ['local' => 0, 'regional' => 1, 'national' => 2, 'elite' => 3][strtolower($tier)] ?? 3;
    }

    private function accepted(ClubSale $sale, bool $replayed): JsonResponse
    {
        return $this->json([
            'accepted'   => true,
            'replayed'   => $replayed,
            'saleId'     => (string) $sale->getId(),
            'status'     => $sale->getStatus()->value,
            'pricePence' => $sale->getAgreedPence(),
        ], 202);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return $this->json(['error' => $code, 'message' => $message], $status);
    }
}
