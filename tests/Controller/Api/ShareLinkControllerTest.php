<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Club;
use App\Entity\User;
use App\Repository\GameConfigRepository;
use App\Service\Share\ShareRewardService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\UuidV7;

/**
 * Share rewards (phase 2 of owner profiles and club sharing): POST/GET /api/share-links and
 * the public POST /share/visit.
 *
 * What matters: the flat reward pays once per cooldown, each new visitor pays once per link,
 * repeats and bots never pay, the caps hold, and an account can't share a club it doesn't own.
 */
class ShareLinkControllerTest extends WebTestCase
{
    private const BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';

    private ?UuidV7 $userId = null;
    private ?string $clubId = null;

    /** @var array<string, int> settings to put back after the test */
    private array $savedConfig = [];

    protected function tearDown(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);

        if ($this->savedConfig !== []) {
            $config = $container->get(GameConfigRepository::class)->getConfig();
            $config->setShareRewardPounds($this->savedConfig['share']);
            $config->setShareRewardCooldownHours($this->savedConfig['cooldown']);
            $config->setShareVisitRewardPounds($this->savedConfig['visit']);
            $config->setShareVisitRewardsPerLink($this->savedConfig['perLink']);
            $config->setShareVisitRewardsPerDay($this->savedConfig['perDay']);
            $container->get(EntityManagerInterface::class)->flush();
        }

        $owners = 'SELECT id FROM "user" WHERE email LIKE \'share-%@example.com\'';
        $connection->executeStatement("DELETE FROM user_ledger WHERE user_id IN ($owners)");
        $connection->executeStatement("DELETE FROM share_link WHERE user_id IN ($owners)");
        $connection->executeStatement("DELETE FROM club WHERE user_id IN ($owners)");
        $connection->executeStatement("DELETE FROM \"user\" WHERE email LIKE 'share-%@example.com'");

        parent::tearDown();
    }

    public function testUnauthenticatedIsRejected(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/share-links', [], [], ['CONTENT_TYPE' => 'application/json'], '{"kind":"owner"}');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testFlatRewardPaysOncePerCooldown(): void
    {
        $this->seed(share: 5000, cooldown: 24, visit: 100, perLink: 10, perDay: 10);

        $first = $this->post(['kind' => 'club', 'clubId' => $this->clubId, 'moment' => 'promotion']);
        self::assertSame(500_000, $first['paidPence']);
        self::assertSame(500_000, $first['share']['rewardPence']);
        self::assertSame('club', $first['share']['kind']);
        self::assertSame('promotion', $first['share']['moment']);
        self::assertMatchesRegularExpression('#/clubs/[1-9A-HJ-NP-Za-km-z]+/share-fc\?s=[1-9A-HJ-NP-Za-km-z]{8}$#', $first['share']['url']);
        self::assertNotNull($first['rewards']['nextShareRewardAt']);

        $second = $this->post(['kind' => 'owner']);
        self::assertSame(0, $second['paidPence'], 'inside the cooldown: a link, no reward');
        self::assertNotSame($first['share']['code'], $second['share']['code']);
        self::assertStringContainsString('/owners/', $second['share']['url']);

        self::assertSame(500_000, $this->balance());

        $state = $this->get('/api/share-links');
        self::assertSame(2, $state['totals']['links']);
        self::assertSame(500_000, $state['totals']['earnedPence']);
        self::assertCount(2, $state['recent']);
        self::assertSame(100_00, $state['rewards']['visitPence']);
    }

    public function testZeroCooldownPaysEveryShare(): void
    {
        $this->seed(share: 10, cooldown: 0, visit: 0, perLink: 0, perDay: 0);

        self::assertSame(1000, $this->post(['kind' => 'owner'])['paidPence']);
        self::assertSame(1000, $this->post(['kind' => 'owner'])['paidPence']);
        self::assertSame(2000, $this->balance());
    }

    public function testCannotShareAClubYouDoNotOwn(): void
    {
        $this->seed(share: 10, cooldown: 0, visit: 0, perLink: 0, perDay: 0);
        $client = $this->authenticatedClient();

        $client->request('POST', '/api/share-links', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['kind' => 'club', 'clubId' => (string) new UuidV7()]));
        $this->assertResponseStatusCodeSame(404);

        $client = $this->authenticatedClient();
        $client->request('POST', '/api/share-links', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['kind' => 'nope']));
        $this->assertResponseStatusCodeSame(422);
    }

    public function testEachNewVisitorPaysOnceAndBotsAndRepeatsNever(): void
    {
        $this->seed(share: 0, cooldown: 24, visit: 100, perLink: 2, perDay: 10);
        $code = $this->post(['kind' => 'club', 'clubId' => $this->clubId])['share']['code'];

        $shares = self::getContainer()->get(ShareRewardService::class);

        self::assertSame('paid', $shares->recordVisit($code, '10.0.0.1', self::BROWSER));
        self::assertSame('repeat', $shares->recordVisit($code, '10.0.0.1', self::BROWSER));
        self::assertSame('bot', $shares->recordVisit($code, '10.0.0.2', 'facebookexternalhit/1.1'));
        self::assertSame('bot', $shares->recordVisit($code, '10.0.0.3', ''));
        self::assertSame('unknown', $shares->recordVisit('zzzzzzzz', '10.0.0.4', self::BROWSER));
        self::assertSame('paid', $shares->recordVisit($code, '10.0.0.5', self::BROWSER));
        self::assertSame('counted', $shares->recordVisit($code, '10.0.0.6', self::BROWSER), 'per-link cap of 2 reached');

        self::assertSame(20_000, $this->balance());

        $recent = $this->get('/api/share-links')['recent'][0];
        self::assertSame(3, $recent['visits']);
        self::assertSame(2, $recent['paidVisits']);
        self::assertSame(20_000, $recent['visitRewardPence']);
    }

    public function testPerDayCapSpansLinks(): void
    {
        $this->seed(share: 0, cooldown: 24, visit: 100, perLink: 10, perDay: 1);
        $a = $this->post(['kind' => 'owner'])['share']['code'];
        $b = $this->post(['kind' => 'owner'])['share']['code'];

        $shares = self::getContainer()->get(ShareRewardService::class);
        self::assertSame('paid', $shares->recordVisit($a, '10.1.0.1', self::BROWSER));
        self::assertSame('counted', $shares->recordVisit($b, '10.1.0.2', self::BROWSER));
        self::assertSame(10_000, $this->balance());
    }

    public function testPublicVisitEndpointAnswers204WhateverHappens(): void
    {
        $this->seed(share: 0, cooldown: 24, visit: 100, perLink: 10, perDay: 10);
        $code = $this->post(['kind' => 'owner'])['share']['code'];

        self::ensureKernelShutdown();
        $client = static::createClient([], ['HTTP_USER_AGENT' => self::BROWSER, 'REMOTE_ADDR' => '10.2.0.1']);
        $client->request('POST', '/share/visit', ['code' => $code]);
        $this->assertResponseStatusCodeSame(204);
        $client->request('POST', '/share/visit', ['code' => 'not a code']);
        $this->assertResponseStatusCodeSame(204);

        self::assertSame(10_000, $this->balance());
    }

    private function seed(int $share, int $cooldown, int $visit, int $perLink, int $perDay): void
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);

        $config = $container->get(GameConfigRepository::class)->getConfig();
        $this->savedConfig = [
            'share' => $config->getShareRewardPounds(), 'cooldown' => $config->getShareRewardCooldownHours(),
            'visit' => $config->getShareVisitRewardPounds(), 'perLink' => $config->getShareVisitRewardsPerLink(),
            'perDay' => $config->getShareVisitRewardsPerDay(),
        ];
        $config->setShareRewardPounds($share);
        $config->setShareRewardCooldownHours($cooldown);
        $config->setShareVisitRewardPounds($visit);
        $config->setShareVisitRewardsPerLink($perLink);
        $config->setShareVisitRewardsPerDay($perDay);

        $user = new User('share-' . uniqid() . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $user->setName('Share Owner');
        $club = new Club('Share FC', $user);

        $em->persist($user);
        $em->persist($club);
        $em->flush();

        $this->userId = $user->getId();
        $this->clubId = (string) $club->getId();
    }

    private function balance(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COALESCE(SUM(amount_pence), 0) FROM user_ledger WHERE user_id = :u',
            ['u' => (string) $this->userId],
        );
    }

    private function authenticatedClient(): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $user = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $this->userId);
        $client->loginUser($user, 'api');

        return $client;
    }

    /** @return array<string, mixed> */
    private function post(array $body): array
    {
        $client = $this->authenticatedClient();
        $client->request('POST', '/api/share-links', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        $this->assertResponseStatusCodeSame(201);

        return json_decode($client->getResponse()->getContent(), true);
    }

    /** @return array<string, mixed> */
    private function get(string $uri): array
    {
        $client = $this->authenticatedClient();
        $client->request('GET', $uri);
        $this->assertResponseIsSuccessful();

        return json_decode($client->getResponse()->getContent(), true);
    }
}
