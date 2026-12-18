<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\TournamentCard\CardPack;
use App\Entity\User;
use App\Enum\TournamentCard\CardBand;
use App\Repository\TournamentCard\CardPackRepository;
use App\Service\TournamentCard\CardPackService;
use App\Service\TournamentCard\TournamentCardService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Tournament cards for the owner account (docs/api/tournament-cards.md).
 *
 *  GET  /api/tournament-cards/config          catalogue + this week's shop, cached on device at boot
 *  GET  /api/tournament-cards/collection      the owner's cards and unopened packs, plus balance
 *  POST /api/tournament-cards/packs           buy one pack {band, requestId} → 202, pack QUEUED
 *  GET  /api/tournament-cards/packs/{id}      one pack's status (poll until sealed)
 *  POST /api/tournament-cards/packs/{id}/open open a sealed pack → its cards
 *
 * Every one of these is online-only by nature; the app shows the shop disabled offline.
 */
#[Route('/api/tournament-cards')]
final class TournamentCardController extends AbstractController
{
    public function __construct(
        private readonly TournamentCardService $cardService,
        private readonly CardPackService $packService,
        private readonly CardPackRepository $packRepository,
    ) {}

    #[Route('/config', name: 'api_tournament_cards_config', methods: ['GET'])]
    public function config(): JsonResponse
    {
        if (!$this->getUser() instanceof User) {
            return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json($this->cardService->config(new \DateTimeImmutable()));
    }

    #[Route('/collection', name: 'api_tournament_cards_collection', methods: ['GET'])]
    public function collection(): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json($this->cardService->collection($user));
    }

    #[Route('/packs', name: 'api_tournament_cards_purchase', methods: ['POST'])]
    public function purchase(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
        }

        $body = json_decode($request->getContent() ?: '{}', true);
        $band = is_array($body) ? CardBand::tryFrom((string) ($body['band'] ?? '')) : null;
        $requestId = is_array($body) ? (string) ($body['requestId'] ?? '') : '';
        if ($band === null || $requestId === '') {
            return $this->json(['error' => 'bad_request'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $pack = $this->packService->purchase($user, $band, $requestId);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'insufficient_credit' => $this->json(['error' => 'insufficient_credit'], Response::HTTP_PAYMENT_REQUIRED),
                'not_on_sale'         => $this->json(['error' => 'not_on_sale'], Response::HTTP_CONFLICT),
                default               => $this->json(['error' => 'bad_request'], Response::HTTP_BAD_REQUEST),
            };
        }

        return $this->json([
            'pack'         => $this->packService->packToArray($pack),
            'pricePence'   => $pack->getPricePence(),
            'balancePence' => $this->cardService->collection($user)['balancePence'],
        ], Response::HTTP_ACCEPTED);
    }

    #[Route('/packs/{id}', name: 'api_tournament_cards_pack', methods: ['GET'])]
    public function pack(string $id): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
        }

        $pack = Uuid::isValid($id) ? $this->packRepository->find($id) : null;
        if (!$pack instanceof CardPack || (string) $pack->getOwner()->getId() !== (string) $user->getId()) {
            return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['pack' => $this->packService->packToArray($pack, withCards: true)]);
    }

    #[Route('/packs/{id}/open', name: 'api_tournament_cards_open', methods: ['POST'])]
    public function open(string $id): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
        }
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $cards = $this->packService->open($user, $id);
        } catch (\DomainException $e) {
            return $e->getMessage() === 'not_ready'
                ? $this->json(['error' => 'not_ready'], Response::HTTP_CONFLICT)
                : $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['cards' => array_map(static fn ($c) => $c->toArray(), $cards)]);
    }
}
