<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Repository\Exchange\ExchangeBidRepository;
use App\Repository\Exchange\ExchangeListingRepository;
use App\Service\ClubResolver;
use App\Service\Exchange\ExchangeException;
use App\Service\Exchange\ExchangeSerializer;
use App\Service\Exchange\ExchangeService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Transfer Exchange API (Courtney, 2026-12-20). Owner-to-owner player auctions.
 *
 * The app fetches BROWSE once when the tab opens (and on pull to refresh), `mine` at boot and
 * after each action; pushes tell it when something changed. No polling. Every action answers
 * with the listing as it now stands, so the device never needs a second call.
 */
#[Route('/api/exchange')]
#[IsGranted('ROLE_CLUB')]
class ExchangeController extends AbstractController
{
    public function __construct(
        private readonly ExchangeService $service,
        private readonly ExchangeSerializer $serializer,
        private readonly ExchangeListingRepository $listings,
        private readonly ExchangeBidRepository $bids,
        private readonly ClubResolver $clubResolver,
    ) {}

    #[Route('/listings', name: 'api_exchange_listings', methods: ['GET'])]
    public function browse(Request $request): JsonResponse
    {
        $user = $this->user();
        $this->service->closeEnded(null, 50);
        $now = new \DateTimeImmutable();
        $q = $request->query;
        $position = strtoupper((string) $q->get('position', ''));
        $filters = [
            'position'      => in_array($position, ['GK', 'DEF', 'MID', 'ATT'], true) ? $position : null,
            'minAge'        => $q->has('minAge') ? $q->getInt('minAge') : null,
            'maxAge'        => $q->has('maxAge') ? $q->getInt('maxAge') : null,
            'maxPricePence' => $q->has('maxPricePence') ? $q->getInt('maxPricePence') : null,
            'sort'          => (string) $q->get('sort', 'ending'),
        ];
        $limit  = max(1, min(100, $q->getInt('limit', 60)));
        $offset = max(0, $q->getInt('offset', 0));
        $rows = $this->listings->findLive($filters, $now, $limit, $offset);

        return $this->json([
            'listings'   => $this->serializer->many($rows, $user, $this->step()),
            'total'      => $this->listings->countLive($now),
            'serverTime' => $now->format(\DateTimeInterface::ATOM),
        ]);
    }

    #[Route('/listings/{id}', name: 'api_exchange_listing', methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        $user = $this->user();
        $this->service->closeEnded(null, 50);
        $listing = $this->service->find($id);
        if ($listing === null) {
            return $this->error(new ExchangeException('not_found', 'That listing no longer exists.', 404));
        }
        return $this->json(['listing' => $this->serializer->detail($listing, $user, $this->step()), 'serverTime' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM)]);
    }

    #[Route('/listings', name: 'api_exchange_listing_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        $club = $this->clubResolver->resolveRequiredFromRequest($user, is_string($body['clubId'] ?? null) ? $body['clubId'] : null);
        try {
            $listing = $this->service->createListing($user, $club, $body);
        } catch (ExchangeException $e) {
            return $this->error($e);
        }
        return $this->json(['listing' => $this->serializer->detail($listing, $user, $this->step())], 201);
    }

    #[Route('/listings/{id}/bids', name: 'api_exchange_bid', methods: ['POST'])]
    public function bid(string $id, Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        $club = $this->clubResolver->resolveRequiredFromRequest($user, is_string($body['clubId'] ?? null) ? $body['clubId'] : null);
        $amount = $body['amountPence'] ?? null;
        if (!is_int($amount) && !(is_float($amount) && floor($amount) === $amount)) {
            return $this->error(new ExchangeException('invalid_bid', 'The bid could not be read.', 400));
        }
        try {
            $listing = $this->service->bid($id, $user, $club, (int) $amount, is_string($body['idempotencyKey'] ?? null) ? $body['idempotencyKey'] : null);
        } catch (ExchangeException $e) {
            return $this->error($e);
        }
        return $this->json(['listing' => $this->serializer->detail($listing, $user, $this->step())]);
    }

    #[Route('/listings/{id}/buy-now', name: 'api_exchange_buy_now', methods: ['POST'])]
    public function buyNow(string $id, Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        $club = $this->clubResolver->resolveRequiredFromRequest($user, is_string($body['clubId'] ?? null) ? $body['clubId'] : null);
        try {
            $listing = $this->service->buyNow($id, $user, $club, is_string($body['idempotencyKey'] ?? null) ? $body['idempotencyKey'] : null);
        } catch (ExchangeException $e) {
            return $this->error($e);
        }
        return $this->json(['listing' => $this->serializer->detail($listing, $user, $this->step())]);
    }

    #[Route('/listings/{id}', name: 'api_exchange_withdraw', methods: ['DELETE'])]
    public function withdraw(string $id, Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : (is_string($request->query->get('reason')) ? $request->query->get('reason') : null);
        try {
            $listing = $this->service->withdraw($id, $user, $reason);
        } catch (ExchangeException $e) {
            return $this->error($e);
        }
        return $this->json(['listing' => $this->serializer->detail($listing, $user, $this->step())]);
    }

    #[Route('/listings/{id}/collect', name: 'api_exchange_collect', methods: ['POST'])]
    public function collect(string $id, Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        try {
            $listing = $this->service->collect($id, $user, (string) ($body['role'] ?? ''));
        } catch (ExchangeException $e) {
            return $this->error($e);
        }
        return $this->json(['listing' => $this->serializer->detail($listing, $user, $this->step())]);
    }

    /**
     * Everything this owner is part of: their listings and the auctions they bid on. Cached on
     * the device at boot and refreshed after every action. The device filters by its own club.
     */
    #[Route('/mine', name: 'api_exchange_mine', methods: ['GET'])]
    public function mine(): JsonResponse
    {
        $user = $this->user();
        $this->service->closeEnded(null, 50);
        $now = new \DateTimeImmutable();
        $selling = $this->listings->findForSeller($user, $now->modify('-30 days'));
        $bidIds  = $this->bids->findListingIdsForBidder($user, $now->modify('-7 days'));
        $buying  = $this->listings->findForBuyer($user, $bidIds);

        return $this->json([
            'selling'    => $this->serializer->many($selling, $user, $this->step()),
            'buying'     => $this->serializer->many($buying, $user, $this->step()),
            'serverTime' => $now->format(\DateTimeInterface::ATOM),
        ]);
    }

    private function user(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        return $user;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent() ?: '{}', true);
        return is_array($body) ? $body : [];
    }

    private function step(): float
    {
        return (float) ($this->service->tuning()['exchangeBidStepPercent'] ?? 5);
    }

    private function error(ExchangeException $e): JsonResponse
    {
        $extra = $e->extra;
        if (isset($extra['listing'])) {
            $extra['listing'] = $this->serializer->detail($extra['listing'], $this->getUser() instanceof User ? $this->getUser() : null, $this->step());
        }
        return $this->json(array_merge(['error' => $e->errorCode, 'message' => $e->getMessage()], $extra), $e->status);
    }
}
