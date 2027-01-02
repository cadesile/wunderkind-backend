<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Club;
use App\Entity\ClubSpotlight;
use App\Entity\GameConfig;
use App\Entity\User;
use App\Repository\ClubSpotlightRepository;
use App\Tests\Support\EntrantFixtureTrait;
use App\Tests\Support\PlayedCupFixtureTrait;
use App\Twig\PublicDirectoryExtension;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Android is on Google Play: no page state may say otherwise, whatever the admin has saved. */
class LandingPageTest extends WebTestCase
{
    use EntrantFixtureTrait;
    use PlayedCupFixtureTrait;

    public function testEveryAndroidButtonIsVisibleAndLinksToTheStore(): void
    {
        $crawler = static::createClient()->request('GET', '/');

        self::assertResponseIsSuccessful();
        $buttons = $crawler->filter('[data-store-link="android"]');
        self::assertCount(2, $buttons);
        foreach ($buttons as $button) {
            self::assertSame(GameConfig::ANDROID_STORE_URL, $button->getAttribute('href'));
            self::assertSame('', $button->getAttribute('style'));
        }
        self::assertStringNotContainsStringIgnoringCase('not yet available', $crawler->html());
        self::assertStringNotContainsStringIgnoringCase('not yet available', (string) file_get_contents(__DIR__ . '/../../public/landing.js'));
    }

    public function testAppLinksAlwaysCarriesAnAndroidLink(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/app-links');

        self::assertResponseIsSuccessful();
        self::assertNotEmpty(json_decode((string) $client->getResponse()->getContent(), true)['android']);
    }

    public function testTheSpotlightLinksToTheClubAndItsOwnerWhileTheyHavePages(): void
    {
        $client = static::createClient();
        $em     = self::getContainer()->get(EntityManagerInterface::class);
        $owner  = new User('spotlink-' . uniqid() . '@example.com');
        $owner->setPassword('x');
        $owner->setName('Shahar Diamamt');
        $club = new Club('Liverpool City', $owner);
        $em->persist($owner);
        $em->persist($club);
        $this->feature(self::getContainer()->get(ClubSpotlightRepository::class)->getCurrent(), $club);
        $em->flush();

        $clubPage  = '/clubs/' . PublicDirectoryExtension::shortId((string) $club->getId()) . '/liverpool-city';
        $ownerPage = '/owners/' . PublicDirectoryExtension::shortId((string) $owner->getId()) . '/shahar-diamamt';

        try {
            $card = $client->request('GET', '/')->filter('.spotlight-card');
            self::assertSame($clubPage, $card->filter('a.spotlight-badge-kit')->attr('href'));
            self::assertCount(1, $card->filter('a.spotlight-badge-kit .spotlight-badge-slot'));
            self::assertSame($ownerPage, $card->filter('.spotlight-owner-slot')->ancestors()->first()->attr('href'));
            self::assertSame($ownerPage, $card->filter('.spotlight-fact a')->attr('href'));
            foreach ([$clubPage, $ownerPage] as $page) {
                $client->request('GET', $page);
                self::assertResponseIsSuccessful();
            }
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->getConnection()->executeStatement('DELETE FROM club WHERE id = ?', [(string) $club->getId()]);
            $em->getConnection()->executeStatement('DELETE FROM "user" WHERE id = ?', [(string) $owner->getId()]);
        }

        // The club is gone but still featured: the card stays, without dead links.
        $card = $client->request('GET', '/')->filter('.spotlight-card');
        self::assertStringContainsString('Liverpool City', $card->text());
        self::assertCount(0, $card->filter('a.spotlight-badge-kit, .name-link, .sprite-link'));
    }

    public function testTheCupFinalLinksBothClubs(): void
    {
        $client = static::createClient();
        // Later than any other final in the database, so it is the one on the board.
        $this->playedCup(self::getContainer()->get(EntityManagerInterface::class), completedAt: new \DateTimeImmutable('+1 minute'));

        $sides = $client->request('GET', '/')->filter('.cupr-side');
        self::assertStringEndsWith('/away-winners-fc', (string) $sides->eq(0)->filter('.cupr-club a')->attr('href'));
        self::assertStringEndsWith('/home-losers-fc', (string) $sides->eq(1)->filter('.cupr-club a')->attr('href'));
        self::assertCount(2, $sides->filter('a.sprite-link > .cupr-badge'));
    }

    private function feature(ClubSpotlight $spotlight, Club $club): void
    {
        $spotlight->update(
            clubName: $club->getName(),
            clubId: (string) $club->getId(),
            clubReputation: 18,
            dividendDrawsPence: 78010800,
            homeKitConfig: null,
            awayKitConfig: null,
            badgeConfig: null,
            ownerName: $club->getUser()->getName(),
            ownerNationality: null,
            ownerAppearance: null,
            stadiumConfig: null,
            recentFixtures: [],
            recentTransfers: [],
            topPerformerName: null,
            topPerformerGoals: 0,
            topPerformerAssists: 0,
            topPerformerAppearanceConfig: null,
            trophies: [],
            establishedAt: $club->getCreatedAt(),
            windowStartsAt: new \DateTimeImmutable(),
            windowEndsAt: new \DateTimeImmutable('+3 hours'),
        );
    }
}
