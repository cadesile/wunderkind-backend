<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Club;
use App\Entity\User;
use App\Repository\StarterConfigRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /api/packs/{youth|staff}/claim (Courtney, 2026-12-04).
 *
 * Pack sizes are dialled down for the run so live generation stays fast, and restored after:
 * starter_config is a shared singleton in a test DB that is never rolled back.
 */
class PeoplePackControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private mixed $userId = null;
    private mixed $clubId = null;
    /** @var array{int,int,int,int} */
    private array $original;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);

        $cfg = self::getContainer()->get(StarterConfigRepository::class)->getConfig();
        $this->original = [$cfg->getYouthPackSize(), $cfg->getStaffPackCoachCount(), $cfg->getStaffPackScoutCount(), $cfg->getPeoplePackTarget()];
        $cfg->setYouthPackSize(50)->setStaffPackCoachCount(20)->setStaffPackScoutCount(5)->setPeoplePackTarget(0);
        if (!$this->em->contains($cfg)) {
            // A fresh test DB has no starter_config row; the repository hands back unsaved defaults.
            $this->em->persist($cfg);
        }

        $user = new User('packs-' . uniqid('', true) . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $club = new Club('Pack Test FC', $user);
        $club->setCountry('IT');

        $this->em->persist($user);
        $this->em->persist($club);
        $this->em->flush();

        $this->userId = $user->getId();
        $this->clubId = $club->getId();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        static::createClient();
        $em  = self::getContainer()->get(EntityManagerInterface::class);
        $cfg = self::getContainer()->get(StarterConfigRepository::class)->getConfig();
        $cfg->setYouthPackSize($this->original[0])
            ->setStaffPackCoachCount($this->original[1])
            ->setStaffPackScoutCount($this->original[2])
            ->setPeoplePackTarget($this->original[3]);
        $em->flush();
        $em->getConnection()->executeStatement('DELETE FROM country_people_pack WHERE claimed_by_club_id = :c', ['c' => (string) $this->clubId]);
        $club = $em->find(Club::class, $this->clubId);
        if ($club !== null) {
            $em->remove($club);
        }
        $user = $em->find(User::class, $this->userId);
        if ($user !== null) {
            $em->remove($user);
        }
        $em->flush();
        parent::tearDown();
    }

    public function testYouthPackIsAllTheClubsNationalityAndAgedTwelveToFourteen(): void
    {
        $body = $this->claim('youth', 'k1');

        $this->assertSame('IT', $body['country']);
        $this->assertCount(50, $body['players']);
        $today = new \DateTimeImmutable('today');
        foreach ($body['players'] as $p) {
            $this->assertSame('Italian', $p['nationality']);
            $this->assertTrue($p['isYouth']);
            $this->assertArrayHasKey('potentialTier', $p);
            $this->assertNotEmpty($p['guardians']);
            $this->assertArrayNotHasKey('contractValue', $p, 'a pack carries no money');
            $age = (int) (new \DateTimeImmutable($p['dateOfBirth']))->diff($today)->y;
            $this->assertGreaterThanOrEqual(12, $age);
            $this->assertLessThanOrEqual(14, $age);
        }
    }

    public function testSameClaimKeyReplaysTheSamePack(): void
    {
        $a = $this->claim('youth', 'same');
        $b = $this->claim('youth', 'same');
        $c = $this->claim('youth', 'other');

        $this->assertSame($a['packId'], $b['packId']);
        $this->assertSame(array_column($a['players'], 'id'), array_column($b['players'], 'id'));
        $this->assertNotSame($a['packId'], $c['packId']);
    }

    public function testStaffPackHasCoachesScoutsAndAgentsWithNoWages(): void
    {
        $body = $this->claim('staff', 's1');

        $this->assertCount(20, $body['coaches']);
        $this->assertCount(5, $body['scouts']);
        $this->assertArrayHasKey('agents', $body);
        foreach ($body['coaches'] as $c) {
            $this->assertSame('Italian', $c['nationality']);
            $this->assertArrayNotHasKey('weeklySalary', $c);
        }
        foreach ($body['scouts'] as $s) {
            $this->assertSame('Italian', $s['nationality']);
        }
        $this->assertCount(5, array_unique(array_column($body['coaches'], 'role')), 'every staff role is represented');
    }

    public function testSentCountryWinsAndTheSameKeyForAnotherCountryIsANewPack(): void
    {
        // A new Scotland save asks for its market while the server still resolves the Italy club.
        $it = $this->claim('staff', 'staff-init');
        $sc = $this->claim('staff', 'staff-init', 'sc');

        $this->assertSame('IT', $it['country']);
        $this->assertSame('SC', $sc['country']);
        $this->assertNotSame($it['packId'], $sc['packId']);
        foreach ($sc['coaches'] as $c) {
            $this->assertSame('Scottish', $c['nationality']);
        }
        $this->assertSame($sc['packId'], $this->claim('staff', 'staff-init', 'SC')['packId'], 'same key + country replays');

        $this->request('/api/packs/staff/claim', json_encode(['claimKey' => 'x', 'country' => 'ZZ']));
        $this->assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    public function testUnknownKindIs404AndAuthIsRequired(): void
    {
        $this->client->request('POST', '/api/packs/youth/claim');
        $this->assertSame(401, $this->client->getResponse()->getStatusCode());

        $this->request('/api/packs/players/claim', '{}');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    private function claim(string $kind, string $key, ?string $country = null): array
    {
        $this->request("/api/packs/{$kind}/claim", json_encode(['claimKey' => $key] + ($country !== null ? ['country' => $country] : [])));
        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode(), $response->getContent() ?: '');

        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function request(string $uri, string $content): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);

        $this->client->loginUser($this->em->find(User::class, $this->userId), 'api');
        $this->client->request('POST', $uri, server: [
            'CONTENT_TYPE'   => 'application/json',
            'HTTP_X_CLUB_ID' => (string) $this->clubId,
        ], content: $content);
    }
}
