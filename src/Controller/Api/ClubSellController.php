<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Club\ClubSale;
use App\Entity\User;
use App\Message\Club\SellClubMessage;
use App\Repository\Club\ClubSaleRepository;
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
