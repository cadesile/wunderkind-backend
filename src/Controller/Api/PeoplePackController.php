<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Enum\Country;
use App\Enum\PeoplePackKind;
use App\Service\ClubResolver;
use App\Service\PeoplePack\PeoplePackService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Youth and staff packs (Courtney, 2026-12-04). See CountryPeoplePack and PeoplePackService.
 */
#[Route('/api/packs')]
class PeoplePackController extends AbstractController
{
    /**
     * POST /api/packs/{kind}/claim   body: { "claimKey": "youth-s3-n120", "country": "SC" } (both optional)
     *
     * Claims one pre-built pack for the save's country: `country` when the device sends a valid
     * code, else the calling club's own country. The device sends it because a new game builds
     * its hire market before its server club exists, when the resolved club is still the previous
     * save's. The same claimKey from the same club for the same country replays the same pack, so
     * a retry after a lost response can never hand the device a second batch.
     *
     * youth → { packId, country, kind, payloadVersion, amount, players: [...] }
     * staff → { packId, country, kind, payloadVersion, amount, coaches, scouts, agents }
     *
     * No money anywhere in the payload: the device prices everyone. The device treats any failure
     * as "nothing new this time" and carries on with what it holds.
     */
    #[Route('/{kind}/claim', name: 'api_people_pack_claim', requirements: ['kind' => 'youth|staff'], methods: ['POST'])]
    #[IsGranted('ROLE_CLUB')]
    public function claim(
        string $kind,
        Request $request,
        PeoplePackService $packs,
        ClubResolver $clubResolver,
    ): JsonResponse {
        $club = $clubResolver->resolveFromRequest($this->getUser());
        if ($club === null) {
            return $this->json(['error' => 'No club found for this user.'], Response::HTTP_NOT_FOUND);
        }

        $body     = json_decode($request->getContent() ?: '{}', true);
        $claimKey = is_array($body) && isset($body['claimKey']) && is_string($body['claimKey']) && $body['claimKey'] !== ''
            ? substr($body['claimKey'], 0, 64)
            : null;

        $country = null;
        if (is_array($body) && isset($body['country']) && is_string($body['country'])) {
            $country = Country::tryFrom(strtoupper(trim($body['country'])))?->value;
            if ($country === null) {
                return $this->json(['error' => "Unknown country code '{$body['country']}'."], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $pack = $packs->claim($club, PeoplePackKind::from($kind), $claimKey, $country);
        if ($pack === null) {
            return $this->json(['error' => 'Club has no country.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'packId'         => (string) $pack->getId(),
            'country'        => $pack->getCountry(),
            'kind'           => $pack->getKind()->value,
            'payloadVersion' => $pack->getPayloadVersion(),
            'amount'         => $pack->getPersonCount(),
        ] + ($pack->getPayload() ?? []));
    }
}
