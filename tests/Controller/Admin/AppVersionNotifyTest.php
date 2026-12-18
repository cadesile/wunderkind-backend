<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Controller\Admin\AppVersionNotifyController;
use App\Entity\Admin;
use App\Entity\User;
use App\Message\Notice\NotifyUserMessage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * App release tracking (Courtney, 2026-12-18): API calls record X-App-Version on the account,
 * and Comms › Notify by app version queues one notice per account on the ticked releases.
 */
class AppVersionNotifyTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);
        // Isolate the version buckets from whatever other tests left behind.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE "user" SET last_app_version = NULL, last_app_platform = NULL, last_app_version_at = NULL');
    }

    private function user(?string $version, ?string $platform = 'android'): User
    {
        $user = new User('appver-' . uniqid('', true) . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $user->setLastAppVersion($version);
        $user->setLastAppPlatform($version === null ? null : $platform);
        $user->setLastAppVersionAt($version === null ? null : new \DateTimeImmutable());
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function loginAsAdmin(): void
    {
        $admin = $this->em->getRepository(Admin::class)->findOneBy(['email' => 'appver-admin@example.com']);
        if ($admin === null) {
            $admin = new Admin('appver-admin@example.com');
            $admin->setPassword('x');
            $this->em->persist($admin);
            $this->em->flush();
        }
        $this->client->loginUser($admin, 'admin');
    }

    public function testAnApiCallRecordsTheAppVersionAndPlatform(): void
    {
        $user = $this->user(null);
        $this->client->loginUser($user, 'api');

        $this->client->request('GET', '/api/game-config', [], [], [
            'HTTP_X_APP_VERSION'  => '1.3.2',
            'HTTP_X_APP_PLATFORM' => 'iOS',
        ]);

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT last_app_version, last_app_platform, last_app_version_at FROM "user" WHERE id = ?',
            [(string) $user->getId()],
        );
        self::assertSame('1.3.2', $row['last_app_version']);
        self::assertSame('ios', $row['last_app_platform']);
        self::assertNotNull($row['last_app_version_at']);
    }

    public function testAJunkVersionIsNotRecorded(): void
    {
        $user = $this->user(null);
        $this->client->loginUser($user, 'api');

        $this->client->request('GET', '/api/game-config', [], [], ['HTTP_X_APP_VERSION' => '<script>']);

        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT last_app_version FROM "user" WHERE id = ?',
            [(string) $user->getId()],
        ));
    }

    public function testThePageListsVersionsAndSendQueuesOneNoticePerAccount(): void
    {
        $old  = $this->user('1.3.1');
        $old2 = $this->user('1.3.1', 'ios');
        $this->user('1.3.2');
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin', ['routeName' => 'admin_notify_by_version']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bmc-title', 'NOTIFY BY APP VERSION');
        self::assertSelectorExists('input[name="versions[]"][value="1.3.1"]');
        self::assertSelectorExists('input[name="versions[]"][value="1.3.2"]');

        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $base  = [
            '_token'      => $token,
            'versions'    => ['1.3.1'],
            'subject'     => 'Update to 1.3.2',
            'body'        => 'Chairman [OWNER_NAME], please update.',
            'push_body'   => 'Please update.',
            'send_email'  => '1',
            'send_device' => '1',
            'send_push'   => '1',
            'display_type' => 'modal_blocking',
        ];

        // Count first: no send without the typed phrase.
        $this->client->request('POST', '/admin?routeName=admin_notify_by_version', $base + ['mode' => 'count']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', AppVersionNotifyController::phrase(2));

        $this->client->request('POST', '/admin?routeName=admin_notify_by_version', $base + ['mode' => 'send', 'confirmPhrase' => 'NOTIFY 3']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Type NOTIFY 2 exactly');

        $this->client->request('POST', '/admin?routeName=admin_notify_by_version', $base + ['mode' => 'send', 'confirmPhrase' => 'NOTIFY 2']);
        self::assertResponseRedirects();

        // Read after the request: the client reboots the kernel, and the in-memory transport with it.
        /** @var InMemoryTransport $async */
        $async = self::getContainer()->get('messenger.transport.async');

        $sent = array_values(array_filter(
            array_map(static fn ($e) => $e->getMessage(), $async->getSent()),
            static fn ($m) => $m instanceof NotifyUserMessage,
        ));
        $ids = array_map(static fn (NotifyUserMessage $m) => $m->userId, $sent);
        sort($ids);
        $want = [(string) $old->getId(), (string) $old2->getId()];
        sort($want);
        self::assertSame($want, $ids);
        self::assertTrue($sent[0]->sendPush);
    }

    public function testNotReportedAndPlatformFilters(): void
    {
        $this->user(null);
        $this->user('1.3.1', 'ios');
        $this->user('1.3.1', 'android');
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin', ['routeName' => 'admin_notify_by_version']);
        $token   = $crawler->filter('input[name="_token"]')->attr('value');

        $notReported = (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM "user" WHERE last_app_version IS NULL');

        $this->client->request('POST', '/admin?routeName=admin_notify_by_version', [
            '_token' => $token, 'mode' => 'count', 'versions' => [AppVersionNotifyController::NONE, '1.3.1'], 'platform' => 'android',
            'subject' => 's', 'body' => 'b',
        ]);
        self::assertSelectorTextContains('body', 'NOTIFY 1');

        $this->client->request('POST', '/admin?routeName=admin_notify_by_version', [
            '_token' => $token, 'mode' => 'count', 'versions' => [AppVersionNotifyController::NONE],
            'subject' => 's', 'body' => 'b',
        ]);
        self::assertSelectorTextContains('body', 'NOTIFY ' . $notReported);
    }
}
