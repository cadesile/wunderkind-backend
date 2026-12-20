<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Exchange\ExchangeListing;
use App\Repository\Exchange\ExchangeBidRepository;
use App\Repository\Exchange\ExchangeListingRepository;
use App\Repository\Exchange\ExchangePlayerRepository;
use App\Service\Exchange\ExchangeService;
use App\Twig\PublicDirectoryExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The website's Transfers section (Courtney, 2026-12-20): live Exchange auctions with the clubs
 * and owners bidding, the sale history with a simple search, the most traded players, and one
 * player's journey between clubs.
 *
 * NOTHING SHOWS until `exchangeWebsiteMinSales` sales (default 50) have completed: every page
 * here is a 404 and the header link is hidden until then.
 *
 * PLAYER ABILITY IS NEVER SHOWN on the website. Owners judge ability in the app through their
 * own manager and scouting; these pages only read names, positions, ages, clubs and prices.
 */
class PublicExchangeController extends AbstractController
{
    private const PER_PAGE = 30;

    public const AGE_BANDS = ['u21' => [null, 20, 'Under 21'], '21-25' => [21, 25, '21–25'], '26-30' => [26, 30, '26–30'], '31' => [31, null, '31+']];
    public const PRICE_BANDS = ['u250k' => 250_000_00, 'u1m' => 1_000_000_00];
    public const SORTS = ['ending' => 'Ending soon', 'newest' => 'Newest', 'bids' => 'Most bids', 'price' => 'Lowest price'];

    public function __construct(
        private readonly ExchangeService $service,
        private readonly ExchangeListingRepository $listings,
        private readonly ExchangeBidRepository $bids,
        private readonly ExchangePlayerRepository $players,
    ) {}

    #[Route('/transfers', name: 'public_transfers', methods: ['GET'])]
    public function live(Request $request): Response
    {
        $this->gate();
        $this->service->closeEnded(null, 50);
        $now = new \DateTimeImmutable();

        $position = $this->position($request);
        $age = (string) $request->query->get('age', '');
        $age = isset(self::AGE_BANDS[$age]) ? $age : '';
        $price = (string) $request->query->get('price', '');
        $price = isset(self::PRICE_BANDS[$price]) ? $price : '';
        $sort = (string) $request->query->get('sort', 'ending');
        $sort = isset(self::SORTS[$sort]) ? $sort : 'ending';

        $rows = $this->listings->findLive([
            'position'      => $position,
            'minAge'        => $age !== '' ? self::AGE_BANDS[$age][0] : null,
            'maxAge'        => $age !== '' ? self::AGE_BANDS[$age][1] : null,
            'maxPricePence' => $price !== '' ? self::PRICE_BANDS[$price] : null,
            'sort'          => $sort,
        ], $now, 60);
        $bidders = $this->bids->findBiddersByListing(array_map(static fn (ExchangeListing $l) => (string) $l->getId(), $rows));

        return $this->render('landing/exchange/live.html.twig', [
            'listings' => $rows,
            'bidders'  => $bidders,
            'stats'    => $this->stats($now),
            'filters'  => ['position' => $position, 'age' => $age, 'price' => $price, 'sort' => $sort],
            'ageBands' => self::AGE_BANDS,
            'sorts'    => self::SORTS,
        ]);
    }

    #[Route('/transfers/history', name: 'public_transfers_history', methods: ['GET'])]
    public function history(Request $request): Response
    {
        $this->gate();
        $query = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
        $position = $this->position($request);
        $page = max(1, $request->query->getInt('page', 1));
        $total = $this->listings->countSoldHistory($query, $position);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);

        return $this->render('landing/exchange/history.html.twig', [
            'sales'    => $this->listings->findSoldHistory($query, $position, self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'total'    => $total,
            'page'     => $page,
            'pages'    => $pages,
            'query'    => $query,
            'position' => $position,
            'stats'    => $this->stats(new \DateTimeImmutable()),
        ]);
    }

    #[Route('/transfers/players', name: 'public_transfers_players', methods: ['GET'])]
    public function players(): Response
    {
        $this->gate();
        return $this->render('landing/exchange/players.html.twig', [
            'players' => $this->players->findMostActive(50),
            'stats'   => $this->stats(new \DateTimeImmutable()),
        ]);
    }

    #[Route('/transfers/players/{id}/{slug}', name: 'public_transfers_player', methods: ['GET'], requirements: ['id' => '[1-9A-HJ-NP-Za-km-z]{20,24}', 'slug' => '[a-z0-9-]*'], defaults: ['slug' => ''])]
    public function player(string $id, string $slug): Response
    {
        $this->gate();
        $uuid = PublicDirectoryExtension::longId($id) ?? throw new NotFoundHttpException();
        $player = $this->players->find($uuid) ?? throw new NotFoundHttpException();
        $canonical = PublicDirectoryExtension::slug($player->getName());
        if ($slug !== $canonical) {
            return $this->redirectToRoute('public_transfers_player', ['id' => $id, 'slug' => $canonical], Response::HTTP_MOVED_PERMANENTLY);
        }
        $listings = $this->listings->findForPlayer($player);
        $bidders = $this->bids->findBiddersByListing(array_map(static fn (ExchangeListing $l) => (string) $l->getId(), $listings));

        return $this->render('landing/exchange/player.html.twig', [
            'player'   => $player,
            'listings' => $listings,
            'bidders'  => $bidders,
        ]);
    }

    private function gate(): void
    {
        if (!$this->service->isWebsiteOpen()) {
            throw new NotFoundHttpException();
        }
    }

    private function position(Request $request): ?string
    {
        $p = strtoupper((string) $request->query->get('position', ''));
        return in_array($p, ['GK', 'DEF', 'MID', 'ATT'], true) ? $p : null;
    }

    /** @return array{live: int, sold: int} */
    private function stats(\DateTimeImmutable $now): array
    {
        return ['live' => $this->listings->countLive($now), 'sold' => $this->listings->countSold()];
    }
}
