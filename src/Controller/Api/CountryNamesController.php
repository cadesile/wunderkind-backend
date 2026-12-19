<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Enum\Country;
use App\Service\CountryContent\NamePoolProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public, unauthenticated: one country's person-name pool, for the new-game owner form's
 * RANDOM button (Courtney, 2026-12-19: owner names follow the chosen nationality).
 *
 * The same pool the player generator draws from (operator override, else the shipped list),
 * read through NamePoolProvider like every other caller. Covered by the existing
 * `^/api/countries` PUBLIC_ACCESS rule.
 *
 * A country with no pool answers 200 with `pooled: false` and empty lists, so the client can
 * fall back to its own mixed list rather than treat "no names" as an error.
 */
#[Route('/api/countries/{code}/names', name: 'api_country_names', methods: ['GET'])]
class CountryNamesController extends AbstractController
{
    public function __construct(private readonly NamePoolProvider $pools) {}

    public function __invoke(string $code): JsonResponse
    {
        $country = Country::tryFrom(strtoupper(trim($code)));

        if ($country === null) {
            return new JsonResponse(['error' => 'unknown_country'], 404);
        }

        $nationality = $country->nationality();
        $pooled      = $this->pools->has($nationality);

        $response = new JsonResponse([
            'code'        => $country->value,
            'nationality' => $nationality,
            'pooled'      => $pooled,
            'firstNames'  => $pooled ? array_values(array_unique($this->pools->firstNames($nationality))) : [],
            'lastNames'   => $pooled ? array_values(array_unique($this->pools->lastNames($nationality))) : [],
        ]);
        $response->setMaxAge(3600);
        $response->setPublic();

        return $response;
    }
}
