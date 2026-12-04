<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Location\CountryProfile;
use App\Enum\Appearance\WorldRegion;
use App\Repository\Location\CountryProfileRepository;
use App\Service\Appearance\AppearanceProfileProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The `nationalityAppearance` game-config key (Courtney, 2026-12-04): a resolved profile for
 * every nationality, admin fields over the region preset.
 */
class NationalityAppearanceConfigTest extends WebTestCase
{
    public function testEveryNationalityGetsAResolvedProfileAndAdminFieldsWin(): void
    {
        $client = static::createClient();
        $em     = self::getContainer()->get(EntityManagerInterface::class);
        $repo   = self::getContainer()->get(CountryProfileRepository::class);

        $profile = $repo->findByCode('CN');
        $created = $profile === null;
        if ($created) {
            $profile = new CountryProfile('CN', 'China');
            $em->persist($profile);
        }
        $before = $profile->getAppearanceProfile();
        $profile->setAppearanceProfile(['tattooPct' => 3]);
        $em->flush();
        self::getContainer()->get(AppearanceProfileProvider::class)->forget();

        try {
            $client->request('GET', '/api/game-config');
            self::assertResponseIsSuccessful();
            $map = json_decode((string) $client->getResponse()->getContent(), true)['nationalityAppearance'] ?? null;

            self::assertIsArray($map);
            self::assertArrayHasKey('english', $map);
            self::assertSame(WorldRegion::BRITAIN_IRELAND->appearancePreset(), $map['english']);
            self::assertSame(3, $map['chinese']['tattooPct']);
            self::assertSame(WorldRegion::EAST_ASIA->appearancePreset()['hairColor'], $map['chinese']['hairColor']);
        } finally {
            if ($created) {
                $em->remove($profile);
            } else {
                $profile->setAppearanceProfile($before);
            }
            $em->flush();
        }
    }
}
