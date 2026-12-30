<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Club;
use App\Entity\User;
use App\Service\PublicDirectory\ShareImageService;
use App\Service\PublicDirectory\PublicDirectoryService;
use App\Twig\PublicDirectoryExtension;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Process\ExecutableFinder;

/** The club and owner pages' link previews: their tags, and the pictures behind them. */
class PublicShareImageTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $clubId;
    private string $ownerId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em    = self::getContainer()->get(EntityManagerInterface::class);
        $owner = new User('clubimg-' . uniqid() . '@example.com');
        $owner->setPassword('x');
        $owner->setName('Éduardo <Alves>');
        $em->persist($owner);
        $club = new Club('São Petrolina & Sons', $owner);
        $em->persist($club);
        $em->flush();
        $this->clubId  = (string) $club->getId();
        $this->ownerId = (string) $owner->getId();
    }

    protected function tearDown(): void
    {
        $c = self::getContainer()->get(Connection::class);
        $c->executeStatement("DELETE FROM club WHERE user_id IN (SELECT id FROM \"user\" WHERE email LIKE 'clubimg-%@example.com')");
        $c->executeStatement("DELETE FROM \"user\" WHERE email LIKE 'clubimg-%@example.com'");
        parent::tearDown();
    }

    public function testClubAndOwnerPagesPreviewWithTheirOwnPictures(): void
    {
        $this->needsNode();
        $club  = '/clubs/' . PublicDirectoryExtension::shortId($this->clubId);
        $owner = '/owners/' . PublicDirectoryExtension::shortId($this->ownerId);

        foreach ([$club => 'sao-petrolina-sons', $owner => 'eduardo-alves'] as $page => $slug) {
            $crawler = $this->client->request('GET', "$page/$slug");
            self::assertResponseIsSuccessful();

            $image = (string) $crawler->filter('meta[property="og:image"]')->attr('content');
            self::assertMatchesRegularExpression("#^https?://[^/]+$page/share\\.png\\?v=[0-9a-f]{12}$#", $image);
            self::assertSame($image, $crawler->filter('meta[name="twitter:image"]')->attr('content'));
            self::assertSame('summary_large_image', $crawler->filter('meta[name="twitter:card"]')->attr('content'));

            $this->client->request('GET', $image);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'image/png');
            $size = getimagesizefromstring((string) $this->client->getResponse()->getContent());
            self::assertSame([1200, 630], [$size[0], $size[1]]);
        }
    }

    public function testOtherDirectoryPagesKeepTheCrest(): void
    {
        $crawler = $this->client->request('GET', '/owners');
        self::assertStringEndsWith('/logo-512.png', (string) $crawler->filter('meta[property="og:image"]')->attr('content'));
        self::assertSame('summary', $crawler->filter('meta[name="twitter:card"]')->attr('content'));
    }

    public function testAnUnknownClubOrOwnerHasNoPicture(): void
    {
        $this->client->request('GET', '/clubs/1111111111111111111111/share.png');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/owners/1111111111111111111111/share.png');
        self::assertResponseStatusCodeSame(404);
    }

    public function testThePictureIsKeptUntilTheClubChangesAndAFailedRedrawKeepsTheOldOne(): void
    {
        $this->needsNode();
        $club  = self::getContainer()->get(PublicDirectoryService::class)->getClub($this->clubId);
        $cache = new ArrayAdapter();
        $script = dirname(__DIR__, 2) . '/resources/share-image/render.mjs';
        $works  = new ShareImageService($cache, new NullLogger(), $script);
        $broken = new ShareImageService($cache, new NullLogger(), $script, 'no-such-node');

        self::assertNull((new ShareImageService(new ArrayAdapter(), new NullLogger(), $script, 'no-such-node'))->png(ShareImageService::CLUB, $club));

        $first = $works->png(ShareImageService::CLUB, $club);
        self::assertNotNull($first);
        self::assertSame($first, $broken->png(ShareImageService::CLUB, $club), 'served from the cache, not drawn again');

        $moreFans = ['fans' => $club['fans'] + 1000] + $club;
        self::assertNotSame($works->version(ShareImageService::CLUB, $club), $works->version(ShareImageService::CLUB, $moreFans));
        self::assertSame($first, $broken->png(ShareImageService::CLUB, $moreFans));
        self::assertNotSame($first, $works->png(ShareImageService::CLUB, $moreFans));
    }

    private function needsNode(): void
    {
        if ((new ExecutableFinder())->find('node') === null) {
            self::markTestSkipped('Node is not installed.');
        }
    }
}
