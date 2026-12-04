<?php

namespace App\Controller\Api;

use App\Entity\Sponsor;
use App\Enum\Tier;
use App\Repository\SponsorRepository;
use App\Service\ClubResolver;
use App\Service\MarketDataService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/api/market')]
class MarketController extends AbstractController
{
    // -------------------------------------------------------------------------
    // New endpoints
    // -------------------------------------------------------------------------

    #[Route('/data', name: 'api_market_pool_data', methods: ['GET'])]
    #[IsGranted('ROLE_CLUB')]
    public function data(Request $request, MarketDataService $service, ClubResolver $clubResolver): JsonResponse
    {
        $tierParam = $request->query->get('tier');
        $tier      = $tierParam !== null ? Tier::tryFrom(strtolower($tierParam)) : null;

        // THE CLUB'S COUNTRY AND LEAGUE TIER ARE RESOLVED SERVER-SIDE, NOT ACCEPTED AS
        // PARAMETERS. They set the price of everything in this response, and a client-supplied
        // tier would be a client-supplied discount. Unlike GET /api/players/foreign — where
        // `country` is an explicit param because it SELECTS which players to show — nothing
        // here is being filtered by it.
        //
        // A club that cannot be resolved, or has no league yet, yields nulls and the snapshot
        // comes back unscaled, which is byte-identical to what this endpoint always returned.
        /** @var \App\Entity\User $user */
        $user     = $this->getUser();
        $club     = $clubResolver->resolveFromRequest($user);
        $country  = $club?->getCountry();
        $clubTier = $club?->getCurrentLeague()?->getTier();

        $response = $this->json($service->getMarketSnapshot($tier, $country, $clubTier));

        // STILL A PRIVATE HINT, AND NOW IT HAS TO BE. The body varies by the caller's club, so
        // a shared cache in front of this would serve one country's prices to another. Nothing
        // caches it today (no ETag here, no proxy_cache in docker/nginx.conf); this is what
        // keeps that true if a CDN ever lands in front of the API — same reasoning as
        // GET /api/game-config's Cache-Control: private.
        $response->setMaxAge(300);
        $response->setPrivate();

        return $response;
    }

    /**
     * GET /api/market/sponsors?ids=a,b — name and logo of specific sponsors, in or out of the pool.
     *
     * One-off use (2026-12-02): a device signed deals before it stored the sponsor's name and logo
     * on the deal, so its boot step looks those deals up once and writes them into the save. After
     * that the device reads them locally and never calls this again. Unknown or malformed ids are
     * left out. At most 20 ids.
     */
    #[Route('/sponsors', name: 'api_market_sponsor_lookup', methods: ['GET'])]
    #[IsGranted('ROLE_CLUB')]
    public function sponsorLookup(Request $request, SponsorRepository $sponsors): JsonResponse
    {
        $ids = array_slice(array_filter(array_map('trim', explode(',', (string) $request->query->get('ids', '')))), 0, 20);
        $found = [];
        foreach ($ids as $id) {
            // find() per id (at most 20): the repository's own uuid conversion, no IN-list typing.
            $s = Uuid::isValid($id) ? $sponsors->find(Uuid::fromString($id)) : null;
            if ($s instanceof Sponsor) {
                $found[] = $s;
            }
        }

        return $this->json(['sponsors' => array_map(static fn (Sponsor $s): array => [
            'id'      => $s->getId()->toRfc4122(),
            'company' => $s->getCompany(),
            'size'    => $s->getSize()->value,
            'logo'    => $s->getLogoConfig(),
        ], $found)]);
    }
}
