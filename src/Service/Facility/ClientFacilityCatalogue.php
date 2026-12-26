<?php

declare(strict_types=1);

namespace App\Service\Facility;

use App\Entity\FacilityTemplate;
use App\EventSubscriber\ClientVersionGateSubscriber;
use App\Repository\FacilityTemplateRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The facility catalogue as the app making this request can use it.
 *
 * The stadium expansion (2026-12-25) added facilities that need the app's help: executive boxes are locked
 * behind their stand, and stands go past level 10. An app from before it would offer boxes to a level 1 club
 * and draw a level 20 stand at 10, so those apps keep getting the catalogue they were built for. Both places
 * that send templates (GET /api/game-config and the sync response) go through here.
 */
final class ClientFacilityCatalogue
{
    /** `X-Client-Api-Version` of the first app that draws stands above LEGACY_MAX_LEVEL. */
    public const STADIUM_EXPANSION_VERSION = 3;
    public const LEGACY_MAX_LEVEL          = 10;

    public function __construct(
        private readonly FacilityTemplateRepository $templates,
        private readonly RequestStack $requestStack,
    ) {}

    /** @return list<array<string, mixed>> FacilityTemplate::toArray() rows, in catalogue order */
    public function forRequest(): array
    {
        $sent = trim((string) $this->requestStack->getMainRequest()?->headers->get(ClientVersionGateSubscriber::HEADER));

        return $this->forVersion(ctype_digit($sent) ? (int) $sent : ClientVersionGateSubscriber::LEGACY_VERSION);
    }

    /** @return list<array<string, mixed>> */
    public function forVersion(int $version): array
    {
        $rows = [];

        foreach ($this->templates->getActiveTemplates() as $template) {
            /** @var FacilityTemplate $template */
            if (($template->getMinClientApiVersion() ?? 0) > $version) {
                continue;
            }

            $row = $template->toArray();
            if ($version < self::STADIUM_EXPANSION_VERSION) {
                $row['maxLevel'] = min(self::LEGACY_MAX_LEVEL, $row['maxLevel']);
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
