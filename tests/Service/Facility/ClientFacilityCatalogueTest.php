<?php

declare(strict_types=1);

namespace App\Tests\Service\Facility;

use App\Entity\FacilityTemplate;
use App\Repository\FacilityTemplateRepository;
use App\Service\Facility\ClientFacilityCatalogue;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** Apps from before the stadium expansion keep the catalogue they were built for. */
final class ClientFacilityCatalogueTest extends TestCase
{
    /** @return array<string, array<string, mixed>> slug => row */
    private function rows(?string $header): array
    {
        $stand = new FacilityTemplate('north_stand', 'North Stand', '', 'STADIUM', 1);
        $stand->setMaxLevel(20);
        $gym = new FacilityTemplate('strength_suite', 'Gym', '', 'TRAINING', 1);
        $gym->setMaxLevel(8);
        $boxes = new FacilityTemplate('north_boxes', 'North Executive Boxes', '', 'STADIUM', 1);
        $boxes->setMaxLevel(1);
        $boxes->setRequiredFacilitySlug('north_stand');
        $boxes->setRequiredFacilityLevel(11);
        $boxes->setMinClientApiVersion(3);

        $repository = $this->createStub(FacilityTemplateRepository::class);
        $repository->method('getActiveTemplates')->willReturn([$stand, $gym, $boxes]);

        $request = Request::create('/api/game-config');
        if ($header !== null) {
            $request->headers->set('X-Client-Api-Version', $header);
        }
        $stack = new RequestStack();
        $stack->push($request);

        return array_column((new ClientFacilityCatalogue($repository, $stack))->forRequest(), null, 'slug');
    }

    public function testTheNewAppGetsEverythingWithTheRequirement(): void
    {
        $rows = $this->rows('3');

        self::assertSame(20, $rows['north_stand']['maxLevel']);
        self::assertNull($rows['north_stand']['requiredFacilitySlug']);
        self::assertSame('north_stand', $rows['north_boxes']['requiredFacilitySlug']);
        self::assertSame(11, $rows['north_boxes']['requiredFacilityLevel']);
    }

    public function testOlderAppsGetTheOldCatalogue(): void
    {
        foreach (['2', null, 'nonsense'] as $header) {
            $rows = $this->rows($header);

            self::assertSame(['north_stand', 'strength_suite'], array_keys($rows));
            self::assertSame(10, $rows['north_stand']['maxLevel']);
            self::assertSame(8, $rows['strength_suite']['maxLevel']);
        }
    }
}
