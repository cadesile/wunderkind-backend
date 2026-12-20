<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Club;
use App\Entity\User;
use App\Repository\GameConfigRepository;
use App\Service\Exchange\ExchangeService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The website's Transfers section: hidden (404, no header link) until the configured number of
 * Exchange sales; once open, live auctions show the bidding clubs and owners, the history and
 * player pages render, and no ability figure ever appears.
 */
class PublicExchangeControllerTest extends WebTestCase
{
    private ?array $savedTuning = null;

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
        $owners = 'SELECT id FROM "user" WHERE email LIKE \'pubxch-%@example.com\'';
        $c->executeStatement("DELETE FROM exchange_listing WHERE seller_id IN ($owners)");
        $c->executeStatement('DELETE FROM exchange_player WHERE id NOT IN (SELECT exchange_player_id FROM exchange_listing)');
        $c->executeStatement("DELETE FROM club WHERE user_id IN ($owners)");
        $c->executeStatement("DELETE FROM \"user\" WHERE email LIKE 'pubxch-%@example.com'");
        parent::tearDown();
    }

    public function testHiddenUntilEnoughSales(): void
    {
        $client = static::createClient();
        $this->setMinSales(1_000_000);
        $client->request('GET', '/transfers');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/owners');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/transfers"]');
    }

    public function testPagesRenderWithBiddersAndNoAbility(): void
    {
        $client = static::createClient();
        $this->setMinSales(0);
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        [$seller, $sellerClub] = $this->owner($em, 'Sella', 'Sella Town');
        [$alice, $aliceClub] = $this->owner($em, 'Alicia', 'Alicia Rovers');
        $svc = $c->get(ExchangeService::class);

        $body = ['player' => ['id' => 'x1', 'name' => 'Remy Quill', 'position' => 'ATT', 'nationality' => 'French', 'currentAbility' => 87, 'potential' => 93],
            'age' => 22, 'contractWeeksLeft' => 90, 'startingBidPence' => 50_000_00, 'buyNowPence' => 90_000_00, 'durationHours' => 24];
        $live = $svc->createListing($seller, $sellerClub, $body);
        $svc->bid((string) $live->getId(), $alice, $aliceClub, 60_000_00, null);
        $sold = $svc->createListing($seller, $sellerClub, array_merge($body, ['player' => array_merge($body['player'], ['id' => 'x2', 'name' => 'Ola Brine'])]));
        $svc->buyNow((string) $sold->getId(), $alice, $aliceClub, null);

        $client->request('GET', '/transfers');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Remy Quill', $html);
        self::assertStringContainsString('Alicia Rovers', $html);
        self::assertStringContainsString('£60k', $html);
        self::assertStringNotContainsString('87', strip_tags(preg_replace('#<script.*?</script>#s', '', $html)), 'ability never shown');
        self::assertSelectorExists('a[href="/transfers"]');

        $client->request('GET', '/transfers/history?q=ola');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ola Brine', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('£90k', (string) $client->getResponse()->getContent());

        $client->request('GET', '/transfers/players');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/transfers/players/' . $sold->getExchangePlayer()->getId()->toBase58() . '/x');
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Alicia Rovers', (string) $client->getResponse()->getContent());
    }

    private function setMinSales(int $n): void
    {
        $c = self::getContainer();
        $config = $c->get(GameConfigRepository::class)->getConfig();
        $this->savedTuning ??= $config->getClientTuning();
        $config->setClientTuning(array_merge($config->getClientTuning(), ['exchangeWebsiteMinSales' => $n]));
        $c->get(EntityManagerInterface::class)->flush();
    }

    private function owner(EntityManagerInterface $em, string $name, string $clubName): array
    {
        $user = new User('pubxch-' . strtolower($name) . '-' . uniqid() . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $user->setName($name);
        $club = new Club($clubName, $user);
        $club->setCountry('GB');
        $em->persist($user);
        $em->persist($club);
        $em->flush();
        return [$user, $club];
    }
}
