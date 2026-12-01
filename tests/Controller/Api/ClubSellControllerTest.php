<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Club;
use App\Entity\Club\ClubSale;
use App\Entity\ClubFacility;
use App\Entity\League;
use App\Entity\NpcClub;
use App\Entity\User;
use App\Enum\Club\ClubSaleStatus;
use App\Enum\UserLedgerEntryType;
use App\Repository\Club\ClubSaleRepository;
use App\Repository\UserLedgerRepository;
use App\Service\Club\ClubSaleService;
use App\Service\WorldPackClubGenerationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A player sells their club from the app (Courtney, 2026-12-01): the sale is queued, the
 * worker credits the owner and deletes the club, and the club replaces an NPC club in its
 * division, flagged as player-built, with its squad used by world packs.
 */
class ClubSellControllerTest extends WebTestCase
{
    /** A country code no seeded data uses, so the division holds only this test's NPC club. */
    private const COUNTRY = 'ZQ';
    private const TIER    = 7;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function seed(): array
    {
        $user = new User('sell-' . uniqid('', true) . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $club = new Club('Sold Rovers', $user);
        $club->setBalance(100_000);
        $club->setCountry(self::COUNTRY);
        $npc = new NpcClub('Old Athletic', self::COUNTRY, self::TIER, 30, '#111111', '#eeeeee', 5_000, ['training_pitch' => 1]);

        $this->em->persist($user);
        $this->em->persist($club);
        $this->em->persist($npc);
        $this->em->flush();

        return [$user, $club, $npc];
    }

    private function post(User $user, Club $club, array $body): array
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);
        $this->client->loginUser($this->em->find(User::class, $user->getId()), 'api');
        $this->client->request('POST', '/api/club/sell', server: [
            'CONTENT_TYPE'   => 'application/json',
            'HTTP_X_CLUB_ID' => (string) $club->getId(),
        ], content: json_encode($body));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    private function payload(): array
    {
        return [
            'idempotencyKey' => 'k-1',
            'pricePence'     => 7_654_321,
            'breakdown'      => ['totalPlayerValue' => 5_000_000, 'landValue' => 1_000_000],
            'owner'          => ['name' => 'Courtney', 'nationality' => 'English'],
            'club'           => [
                'name'         => 'Sold Rovers',
                'country'      => self::COUNTRY,
                'tier'         => self::TIER,
                'reputation'   => 44,
                'stadiumName'  => 'Rovers Park',
                'balancePence' => 321_000,
                'formation'    => '4-3-3',
                'playingStyle' => 'COUNTER',
                'identity'     => [
                    'badgeShape' => 'round', 'badgePattern' => 'plain', 'badgeCentre' => 'star', 'initials' => 'SR',
                    'badgeFill' => '#123456', 'badgeTrim' => '#ffffff', 'badgeSymbol' => '#ffcc00',
                    'home' => ['kit' => 'stripes', 'primary' => '#123456', 'secondary' => '#ffffff', 'shorts' => 'white', 'socks' => 'primary'],
                    'away' => ['kit' => 'plain', 'primary' => '#ffffff', 'secondary' => '#123456', 'shorts' => 'black', 'socks' => 'secondary'],
                ],
                'facilities'   => ['training_pitch' => 4, 'north_stand' => 2],
                'trophies'     => [['type' => 'league_title', 'season' => 2]],
                'createdAt'    => '2026-11-30T10:00:00+00:00',
                'seasonsPlayed' => 2,
            ],
            'squad'          => [
                'players' => [['id' => 'p1', 'firstName' => 'Ada', 'lastName' => 'Kick', 'position' => 'MID', 'pace' => 50, 'potential' => 70, 'currentAbility' => 55]],
                'staff'   => [['id' => 's1', 'firstName' => 'Jo', 'lastName' => 'Coach', 'role' => 'manager', 'coachingAbility' => 40]],
                'scouts'  => [],
            ],
        ];
    }

    public function testASaleIsQueuedPaidAndTheClubJoinsTheNpcList(): void
    {
        [$user, $club, $npc] = $this->seed();
        $clubId = (string) $club->getId();
        $npcId  = $npc->getId();

        [$status, $body] = $this->post($user, $club, $this->payload());
        self::assertSame(202, $status, json_encode($body));
        self::assertTrue($body['accepted']);
        self::assertFalse($body['replayed']);
        self::assertSame(7_654_321, $body['pricePence']);

        // A resend answers with the same sale.
        [$status2, $body2] = $this->post($user, $club, $this->payload());
        self::assertSame(202, $status2);
        self::assertTrue($body2['replayed']);
        self::assertSame($body['saleId'], $body2['saleId']);

        // The worker (in-memory transport in test): run the sale.
        $sale = self::getContainer()->get(ClubSaleRepository::class)->find($body['saleId']);
        self::assertInstanceOf(ClubSale::class, $sale);
        $service = self::getContainer()->get(ClubSaleService::class);
        $service->execute($sale);
        $service->execute($sale); // idempotent

        self::assertSame(ClubSaleStatus::COMPLETED, $sale->getStatus());
        self::assertSame(UserLedgerEntryType::CLUB_SALE, $sale->getLedgerEntry()?->getType());
        self::assertSame('Club sale — Sold Rovers', $sale->getLedgerEntry()?->getDescription());
        self::assertSame((string) $npcId, $sale->getScrubCountsJson()['npc_club_replaced'] ?? null);

        $this->em->clear();
        self::assertNull($this->em->find(Club::class, $clubId), 'the player club is gone');
        self::assertSame(7_654_321, self::getContainer()->get(UserLedgerRepository::class)
            ->getCurrentBalance($this->em->find(User::class, $user->getId())));

        $converted = $this->em->find(NpcClub::class, $npcId);
        self::assertTrue($converted->isCreatedByPlayer());
        self::assertSame('Sold Rovers', $converted->getName());
        self::assertSame(self::TIER, $converted->getTier(), 'same division');
        self::assertSame(44, $converted->getReputation());
        self::assertSame('Rovers Park', $converted->getStadiumName());
        self::assertSame(321_000, $converted->getBalance());
        self::assertSame(['training_pitch' => 4, 'north_stand' => 2], $converted->getFacilities());
        self::assertSame('#123456', $converted->getPrimaryColor());
        self::assertSame('4-3-3', $converted->getFormation()->value);
        self::assertSame('COUNTER', $converted->getPlayingStyle());

        $origin = $converted->getPlayerOrigin();
        self::assertSame($body['saleId'], $origin['saleId']);
        self::assertSame('Courtney', $origin['owner']['name']);
        self::assertSame('2026-11-30T10:00:00+00:00', $origin['clubCreatedAt']);
        self::assertNotEmpty($origin['soldAt']);
        self::assertSame('Old Athletic', $origin['replaced']['name']);
        self::assertCount(1, $origin['squad']['players']);

        // World packs play the club with its own squad, under fresh ids.
        $snapshot = WorldPackClubGenerationService::withPlayerBuiltSquad($converted, ['players' => [['id' => 'gen']], 'staff' => [['id' => 'gen']], 'scouts' => [['id' => 'gen']]]);
        self::assertSame('Ada', $snapshot['players'][0]['firstName']);
        self::assertNotSame('p1', $snapshot['players'][0]['id']);
        self::assertSame('manager', $snapshot['staff'][0]['role']);
        self::assertSame([['id' => 'gen']], $snapshot['scouts'], 'an empty stored list keeps the generated one');

        $this->em->remove($converted);
        $this->em->flush();
    }

    /**
     * A club not saved on the device (Courtney, 2026-12-01: hybrid, device first): the backend
     * quotes it from its last sync and sells it at that figure; the NPC keeps its generated squad.
     */
    public function testAClubNotOnTheDeviceIsQuotedAndSoldFromItsLastSync(): void
    {
        [$user, $club, $npc] = $this->seed();
        $league = $this->em->getRepository(League::class)->findOneBy(['country' => self::COUNTRY, 'tier' => self::TIER])
            ?? new League(self::COUNTRY, self::TIER, 'ZQ Seven');
        $this->em->persist($league);
        $club->setCurrentLeague($league);
        $club->setCurrentSeason(3);
        $club->setReputation(20);
        $this->em->persist(new ClubFacility($club, 'training_pitch', 3));
        $this->em->flush();
        $clubId = (string) $club->getId();
        $npcId  = $npc->getId();

        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);
        $this->client->loginUser($this->em->find(User::class, $user->getId()), 'api');

        $this->client->request('GET', "/api/club/{$clubId}/sell-quote");
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $quote = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('server', $quote['resolvedBy']);
        self::assertSame(2, $quote['ageSeasons']);
        self::assertTrue($quote['eligible']);
        self::assertSame(self::TIER, $quote['club']['tier']);
        self::assertSame(self::COUNTRY, $quote['club']['country']);
        self::assertSame(['training_pitch' => 3], $quote['club']['facilities']);
        self::assertGreaterThanOrEqual($quote['breakdown']['landPence'], $quote['pricePence']);
        // Rushed-sale decrease: 30% off the value above the land (regional club, full value from elite).
        $b = $quote['breakdown'];
        self::assertSame('regional', $b['reputationTier']);
        self::assertSame(0, $b['generosityPence'], 'no buyer premium below the full-value tier');
        self::assertSame($b['basePence'] + $b['reputationUpliftPence'], $b['estimatePence']);
        self::assertFalse($b['decreaseWaived']);
        self::assertSame(30, $b['valueDecreasePercent']);
        self::assertSame((int) round(max(0, $b['estimatePence'] - $b['landPence']) * 0.3), $b['valueDecreasePence']);
        self::assertSame(max(0, $b['landPence'], $b['estimatePence'] - $b['valueDecreasePence']), $quote['pricePence']);
        self::assertGreaterThan(0, $quote['pricePence']);

        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);
        $this->client->loginUser($this->em->find(User::class, $user->getId()), 'api');
        $this->client->request('POST', "/api/club/{$clubId}/sell", server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['idempotencyKey' => 'k-remote', 'owner' => ['name' => 'Courtney', 'nationality' => 'English']]));
        self::assertSame(202, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame($quote['pricePence'], $body['pricePence']);

        // The worker runs in its own process: start from a clean unit of work, as it would.
        $this->em->clear();
        $sale = self::getContainer()->get(ClubSaleRepository::class)->find($body['saleId']);
        self::getContainer()->get(ClubSaleService::class)->execute($sale);
        self::assertSame(ClubSaleStatus::COMPLETED, $sale->getStatus());

        $this->em->clear();
        self::assertNull($this->em->find(Club::class, $clubId));
        self::assertSame($quote['pricePence'], self::getContainer()->get(UserLedgerRepository::class)
            ->getCurrentBalance($this->em->find(User::class, $user->getId())));

        $converted = $this->em->find(NpcClub::class, $npcId);
        self::assertTrue($converted->isCreatedByPlayer());
        self::assertSame('Sold Rovers', $converted->getName());
        self::assertSame(['training_pitch' => 3], $converted->getFacilities());
        self::assertSame(20, $converted->getReputation());
        self::assertSame('Courtney', $converted->getPlayerOrigin()['owner']['name']);

        // No synced squad: world packs keep the generated one.
        $snapshot = WorldPackClubGenerationService::withPlayerBuiltSquad($converted, ['players' => [['id' => 'gen']], 'staff' => [], 'scouts' => []]);
        self::assertSame([['id' => 'gen']], $snapshot['players']);

        $this->em->remove($converted);
        $this->em->flush();
    }

    public function testItRefusesASaleWithNoDivision(): void
    {
        [$user, $club, $npc] = $this->seed();
        $p = $this->payload();
        unset($p['club']['tier']);
        [$status, $body] = $this->post($user, $club, $p);
        self::assertSame(422, $status);
        self::assertSame('invalid_tier', $body['error']);

        $this->em->remove($this->em->find(NpcClub::class, $npc->getId()));
        $this->em->flush();
    }

    public function testTheFullValueTierIsAChoiceSetting(): void
    {
        self::assertSame('elite', \App\Service\ClientTuningCatalogue::defaults()['clubSaleFullValueReputation']);
        self::assertSame(30, \App\Service\ClientTuningCatalogue::defaults()['clubSaleValueDecreasePercent']);
        self::assertSame([true, 'national'], \App\Service\ClientTuningCatalogue::parse('clubSaleFullValueReputation', 'national'));
        self::assertFalse(\App\Service\ClientTuningCatalogue::parse('clubSaleFullValueReputation', 'galactic')[0]);
        self::assertSame('elite', \App\Service\ClientTuningCatalogue::resolve(['clubSaleFullValueReputation' => 'galactic'])['clubSaleFullValueReputation']);
        self::assertSame('local', \App\Service\ClientTuningCatalogue::resolve(['clubSaleFullValueReputation' => 'local'])['clubSaleFullValueReputation']);
        self::assertSame('national', \App\Controller\Api\ClubSellController::clubReputationTier(40));
    }
}
