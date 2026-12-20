<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Club;
use App\Entity\User;
use App\Repository\GameConfigRepository;
use App\Service\Exchange\ExchangeService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Transfer Exchange (Courtney, 2026-12-20): owner-to-owner auctions.
 *
 * What matters: listing rules (contract weeks, price order, live limit), bids must beat the
 * step and the current top, a late bid extends the clock, buy now ends it at once and is gone
 * once bids reach it, withdraw only without bids unless the contract block forces it, and the
 * close job hands the player to the top bidder.
 */
class ExchangeControllerTest extends WebTestCase
{
    /** @var array<string, array{user: string, club: string}> */
    private array $owners = [];
    private ?array $savedTuning = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $config = self::getContainer()->get(GameConfigRepository::class)->getConfig();
        $this->savedTuning = $config->getClientTuning();
        $config->setClientTuning(array_merge($this->savedTuning, ['exchangeEnabled' => true, 'exchangeMaxLiveListings' => 2]));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->owners['seller'] = $this->owner('Seller', 'Seller United', 'ES');
        $this->owners['alice']  = $this->owner('Alice', 'Alice Rovers', 'GB');
        $this->owners['bob']    = $this->owner('Bob', 'Bob Athletic', 'IT');
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = self::getContainer();
        if ($this->savedTuning !== null) {
            $config = $container->get(GameConfigRepository::class)->getConfig();
            $config->setClientTuning($this->savedTuning);
            $container->get(EntityManagerInterface::class)->flush();
        }
        $c = $container->get(Connection::class);
        $owners = 'SELECT id FROM "user" WHERE email LIKE \'exchange-%@example.com\'';
        $c->executeStatement("DELETE FROM exchange_listing WHERE seller_id IN ($owners)");
        $c->executeStatement('DELETE FROM exchange_player WHERE id NOT IN (SELECT exchange_player_id FROM exchange_listing)');
        $c->executeStatement("DELETE FROM club WHERE user_id IN ($owners)");
        $c->executeStatement("DELETE FROM \"user\" WHERE email LIKE 'exchange-%@example.com'");
        parent::tearDown();
    }

    public function testListingRules(): void
    {
        $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['contractWeeksLeft' => 40]), 422, 'contract_too_short');
        $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['buyNowPence' => 50_000_00]), 422, 'invalid_price');
        $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['durationHours' => 5]), 422, 'invalid_duration');
        $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['weeksSinceSigning' => 3]), 422, 'signed_too_recently');

        $first = $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['idempotencyKey' => 'k1']), 201)['listing'];
        self::assertSame('live', $first['status']);
        self::assertSame('SELLER', $first['viewer']);
        self::assertSame(100_000_00, $first['minimumBidPence']);
        self::assertNotEmpty($first['exchangePlayerId']);
        self::assertSame($first['exchangePlayerId'], $first['snapshot']['exchangePlayerId']);

        // A resend with the same key answers with the same listing.
        $again = $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['idempotencyKey' => 'k1']), 201)['listing'];
        self::assertSame($first['id'], $again['id']);

        $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(), 409, 'already_listed');
        $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['player' => $this->snapshot('p2')]), 201);
        $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(['player' => $this->snapshot('p3')]), 409, 'too_many_listings');
    }

    public function testBiddingStepOwnListingAndOutbid(): void
    {
        $id = $this->list();

        $this->call('seller', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 200_000_00], 409, 'own_listing');
        $this->call('alice', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 99_000_00], 409, 'bid_too_low');

        $l = $this->call('alice', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 100_000_00, 'idempotencyKey' => 'a1'])['listing'];
        self::assertSame('WINNING', $l['viewer']);
        self::assertSame(105_000_00, $l['minimumBidPence'], '5% step');

        // Resend of the same bid is a no-op.
        $l = $this->call('alice', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 100_000_00, 'idempotencyKey' => 'a1'])['listing'];
        self::assertSame(1, $l['bidCount']);

        $this->call('alice', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 120_000_00], 409, 'already_winning');
        $err = $this->call('bob', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 104_000_00], 409, 'bid_too_low');
        self::assertSame(105_000_00, $err['minimumBidPence']);
        self::assertSame(100_000_00, $err['listing']['currentBidPence']);

        $l = $this->call('bob', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 105_000_00])['listing'];
        self::assertSame('WINNING', $l['viewer']);
        self::assertCount(2, $l['bids']);

        $mine = $this->call('alice', 'GET', '/api/exchange/mine');
        self::assertSame('OUTBID', $mine['buying'][0]['viewer']);
        self::assertSame(100_000_00, $mine['buying'][0]['myBestBidPence']);

        $browse = $this->call('alice', 'GET', '/api/exchange/listings?position=MID');
        self::assertContains($id, array_column($browse['listings'], 'id'));
        $browse = $this->call('alice', 'GET', '/api/exchange/listings?position=GK');
        self::assertNotContains($id, array_column($browse['listings'], 'id'));
    }

    public function testLateBidExtendsTheClock(): void
    {
        $id = $this->list();
        $this->sql('UPDATE exchange_listing SET ends_at = NOW() + INTERVAL \'30 seconds\' WHERE id = :id', $id);

        $l = $this->call('alice', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 100_000_00])['listing'];
        $left = (new \DateTimeImmutable($l['endsAt']))->getTimestamp() - time();
        self::assertGreaterThanOrEqual(115, $left, 'a bid in the last 2 minutes puts 2 minutes back');
    }

    public function testBuyNowAndBidAtBuyNowPrice(): void
    {
        $id = $this->list();
        $l = $this->call('alice', 'POST', "/api/exchange/listings/$id/buy-now", [])['listing'];
        self::assertSame('sold', $l['status']);
        self::assertSame('buy_now', $l['method']);
        self::assertSame(150_000_00, $l['finalFeePence']);
        self::assertSame('WON', $l['viewer']);
        self::assertSame('Alice Rovers', $l['winner']['clubName']);
        $this->call('bob', 'POST', "/api/exchange/listings/$id/buy-now", [], 409, 'auction_ended');

        $id2 = $this->list('p2');
        $l = $this->call('bob', 'POST', "/api/exchange/listings/$id2/bids", ['amountPence' => 900_000_00])['listing'];
        self::assertSame('sold', $l['status'], 'a bid at or over buy now is a buy now');
        self::assertSame(150_000_00, $l['finalFeePence']);
    }

    public function testBuyNowGoneOnceBidsReachIt(): void
    {
        $id = $this->list('p1', ['buyNowPence' => 110_000_00]);
        $this->call('alice', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 100_000_00]);
        $l = $this->call('bob', 'GET', "/api/exchange/listings/$id")['listing'];
        self::assertTrue($l['buyNowAvailable']);
        self::assertSame(105_000_00, $l['minimumBidPence']);
        // Bob bids 105k (still under buy now), then Alice's next step (110.25k) reaches it.
        $this->call('bob', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 105_000_00]);
        $l = $this->call('alice', 'POST', "/api/exchange/listings/$id/bids", ['amountPence' => 110_250_00])['listing'];
        self::assertSame('sold', $l['status']);
        self::assertSame(110_000_00, $l['finalFeePence']);
    }

    public function testWithdrawRules(): void
    {
        $free = $this->list('p1');
        $l = $this->call('seller', 'DELETE', "/api/exchange/listings/$free", [])['listing'];
        self::assertSame('withdrawn', $l['status']);

        $bid = $this->list('p2');
        $this->call('alice', 'POST', "/api/exchange/listings/$bid/bids", ['amountPence' => 100_000_00]);
        $this->call('alice', 'DELETE', "/api/exchange/listings/$bid", [], 409, 'not_yours');
        $this->call('seller', 'DELETE', "/api/exchange/listings/$bid", [], 409, 'has_bids');
        $l = $this->call('seller', 'DELETE', "/api/exchange/listings/$bid", ['reason' => 'contract_block'])['listing'];
        self::assertSame('withdrawn', $l['status']);
        self::assertSame('contract_block', $l['withdrawReason']);
    }

    public function testCloseHandsThePlayerToTheTopBidderAndCollect(): void
    {
        $sold = $this->list('p1');
        $unsold = $this->list('p2');
        $this->call('alice', 'POST', "/api/exchange/listings/$sold/bids", ['amountPence' => 100_000_00]);
        $this->call('bob', 'POST', "/api/exchange/listings/$sold/bids", ['amountPence' => 120_000_00]);
        $this->sql('UPDATE exchange_listing SET ends_at = NOW() - INTERVAL \'1 minute\' WHERE id IN (:id)', $sold);
        $this->sql('UPDATE exchange_listing SET ends_at = NOW() - INTERVAL \'1 minute\' WHERE id IN (:id)', $unsold);

        self::bootKernel();
        self::assertSame(2, self::getContainer()->get(ExchangeService::class)->closeEnded());
        self::ensureKernelShutdown();

        $l = $this->call('bob', 'GET', "/api/exchange/listings/$sold")['listing'];
        self::assertSame('sold', $l['status']);
        self::assertSame('bid', $l['method']);
        self::assertSame(120_000_00, $l['finalFeePence']);
        self::assertSame('WON', $l['viewer']);
        self::assertSame('LOST', $this->call('alice', 'GET', "/api/exchange/listings/$sold")['listing']['viewer']);
        self::assertSame('unsold', $this->call('seller', 'GET', "/api/exchange/listings/$unsold")['listing']['status']);

        $this->call('alice', 'POST', "/api/exchange/listings/$sold/collect", ['role' => 'buyer'], 409, 'not_yours');
        self::assertTrue($this->call('bob', 'POST', "/api/exchange/listings/$sold/collect", ['role' => 'buyer'])['listing']['buyerCollected']);
        self::assertTrue($this->call('seller', 'POST', "/api/exchange/listings/$sold/collect", ['role' => 'seller'])['listing']['sellerCollected']);

        $mine = $this->call('bob', 'GET', '/api/exchange/mine');
        self::assertSame('WON', $mine['buying'][0]['viewer']);

        // The same footballer relisted by his new owner keeps his Exchange identity.
        $snap = $this->snapshot('bob-local-9');
        $snap['exchangePlayerId'] = $l['exchangePlayerId'];
        $relisted = $this->call('bob', 'POST', '/api/exchange/listings', $this->listingBody(['player' => $snap], 'bob'), 201)['listing'];
        self::assertSame($l['exchangePlayerId'], $relisted['exchangePlayerId']);
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────

    private function list(string $localId = 'p1', array $over = []): string
    {
        return $this->call('seller', 'POST', '/api/exchange/listings', $this->listingBody(array_merge(['player' => $this->snapshot($localId)], $over)), 201)['listing']['id'];
    }

    private function snapshot(string $localId): array
    {
        return ['id' => $localId, 'name' => 'Leo Marsh ' . $localId, 'position' => 'MID', 'nationality' => 'English', 'currentAbility' => 70, 'potential' => 85, 'dateOfBirth' => '2005-03-01'];
    }

    private function listingBody(array $over = [], string $who = 'seller'): array
    {
        return array_merge([
            'clubId' => $this->owners[$who]['club'],
            'player' => $this->snapshot('p1'),
            'age' => 21,
            'contractWeeksLeft' => 80,
            'weeksSinceSigning' => 30,
            'startingBidPence' => 100_000_00,
            'buyNowPence' => 150_000_00,
            'durationHours' => 24,
        ], $over);
    }

    private function owner(string $name, string $clubName, string $country): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User('exchange-' . strtolower($name) . '-' . uniqid() . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $user->setName($name);
        $club = new Club($clubName, $user);
        $club->setCountry($country);
        $em->persist($user);
        $em->persist($club);
        $em->flush();
        return ['user' => (string) $user->getId(), 'club' => (string) $club->getId()];
    }

    private function sql(string $sql, string $id): void
    {
        self::bootKernel();
        self::getContainer()->get(Connection::class)->executeStatement($sql, ['id' => $id]);
        self::ensureKernelShutdown();
    }

    /** @return array<string, mixed> */
    private function call(string $who, string $method, string $uri, array $body = [], int $status = 200, ?string $error = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $user = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $this->owners[$who]['user']);
        $client->loginUser($user, 'api');
        if ($method !== 'GET' && !isset($body['clubId'])) {
            $body['clubId'] = $this->owners[$who]['club'];
        }
        $client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CLUB_ID' => $this->owners[$who]['club']], $method === 'GET' ? null : json_encode($body));
        $data = json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        self::assertSame($status, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        if ($error !== null) {
            self::assertSame($error, $data['error'] ?? null);
        }
        return $data;
    }
}
