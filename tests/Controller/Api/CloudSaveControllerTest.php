<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Club;
use App\Entity\CloudSaveRevision;
use App\Entity\User;
use App\Service\CloudSave\CloudSaveService;
use App\Tests\Double\InMemoryCloudSaveStorage as Storage;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Two phones, one account, over HTTP. */
class CloudSaveControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private User $user;
    private string $clubId;
    /** Who the next request is signed in as. */
    private string $actor;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        Storage::reset();
        [$this->user, $this->clubId] = $this->account('player-' . uniqid() . '@example.com');
    }

    protected function tearDown(): void
    {
        $db = $this->em()->getConnection();
        foreach ([
            'sync_record WHERE club_id IN (SELECT id FROM club WHERE user_id = :u)',
            'leaderboard_entry WHERE club_id IN (SELECT id FROM club WHERE user_id = :u)',
            'club WHERE user_id = :u',
            '"user" WHERE id = :u',
        ] as $from) {
            $db->executeStatement("DELETE FROM {$from}", ['u' => (string) $this->user->getId()]);
        }
        parent::tearDown();
    }

    public function testPushThenPullOntoAnotherPhone(): void
    {
        $save = $this->push('phone-a', 'week 10');
        $this->assertSame(1, $save['revision']);
        $this->assertSame('phone-a', $save['holder']['deviceId']);
        $this->assertSame(['week' => 10], $save['meta']);

        $overview = $this->send('GET', '');
        $this->assertTrue($overview['enabled']);
        $this->assertSame(2, $overview['limit']);
        $this->assertCount(1, $overview['saves']);

        $pull = $this->send('GET', "/{$this->clubId}/download");
        $this->assertSame('week 10', Storage::$files[substr($pull['url'], 4)]['body']);
        $this->assertSame(md5('week 10'), $pull['save']['md5']);

        // Looking at the download does not move the club; installing it does.
        $this->assertSame('phone-a', $this->send('GET', '')['saves'][0]['holder']['deviceId']);
        $claimed = $this->claim('phone-b', 1);
        $this->assertSame('phone-b', $claimed['save']['holder']['deviceId']);
    }

    public function testOnlyThePhonePlayingTheClubMaySyncIt(): void
    {
        $this->sync(1, 'phone-a');
        $this->assertResponseIsSuccessful();
        $this->sync(2, 'phone-b');
        $this->assertResponseIsSuccessful('no cloud save yet, so no rule');

        $this->push('phone-a', 'week 2');
        $this->claim('phone-b', 1);

        $this->assertSame('cloud_save_held_elsewhere', $this->sync(3, 'phone-a')['error']);
        $this->assertResponseStatusCodeSame(409);
        $this->concludeSeason('phone-a');
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame(2, $this->em()->find(Club::class, $this->clubId)->getLastSyncedWeek());

        $this->sync(3, 'phone-b');
        $this->assertResponseIsSuccessful();
        $this->sync(4, null);
        $this->assertResponseIsSuccessful('builds from before cloud saves carry on');

        // Taking the club out of the cloud ends the rule.
        $this->send('DELETE', "/{$this->clubId}");
        $this->assertResponseIsSuccessful();
        $this->assertSame([], Storage::$files);
        $this->sync(5, 'phone-a');
        $this->assertResponseIsSuccessful();
    }

    public function testReplacingAnotherPhonesCopyNeedsTheTakeOverAnswer(): void
    {
        $this->push('phone-a', 'week 10');
        $refused = $this->begin('phone-b', 'week 3');
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('held_elsewhere', $refused['error']);
        $this->assertSame('phone-a', $refused['save']['holder']['deviceId']);

        $save = $this->push('phone-b', 'week 3', takeOver: true);
        $this->assertSame(2, $save['revision']);
        $this->assertSame('phone-b', $save['holder']['deviceId']);

        // The same phone on an old copy (its last push's answer was lost) is asked too.
        $this->assertSame('conflict', $this->begin('phone-b', 'week 4', base: 1)['error']);
        $this->push('phone-b', 'week 4', base: 2);
        $this->assertResponseIsSuccessful();

        // A pull that finished after a newer push has the wrong copy.
        $this->assertSame('conflict', $this->claim('phone-a', 2)['error']);
    }

    public function testThePhoneThatLostTheClubDuringItsUploadIsRefused(): void
    {
        $this->push('phone-a', 'week 10');
        $begun = $this->begin('phone-a', 'week 11', base: 1);
        Storage::put($begun['uploadUrl'], 'week 11');
        $this->claim('phone-b', 1);

        $this->assertSame('held_elsewhere', $this->complete($begun['uploadId'])['error']);
        $this->assertSame(1, $this->send('GET', '')['saves'][0]['revision']);
    }

    public function testAnIncompleteUploadChangesNothingAndAFinishedOneCanBeRepeated(): void
    {
        $begun = $this->begin('phone-a', 'week 10');
        $this->assertSame('upload_incomplete', $this->complete($begun['uploadId'])['error']);
        Storage::put($begun['uploadUrl'], 'week 1X');
        $this->assertSame('upload_incomplete', $this->complete($begun['uploadId'])['error']);
        $this->assertSame([], $this->send('GET', '')['saves']);

        Storage::put($begun['uploadUrl'], 'week 10');
        $this->assertSame(1, $this->complete($begun['uploadId'])['save']['revision']);
        $this->assertSame(1, $this->complete($begun['uploadId'])['save']['revision']);
    }

    public function testPushingNeedsTheSwitchButPullingDoesNot(): void
    {
        $this->push('phone-a', 'week 10');

        $this->access(true, '-1 hour');
        $this->assertSame('cloud_saves_off', $this->begin('phone-a', 'week 11', base: 1)['error']);
        $this->assertResponseStatusCodeSame(402);
        $this->assertFalse($this->send('GET', '')['enabled']);
        $this->send('GET', "/{$this->clubId}/download");
        $this->assertResponseIsSuccessful();
        $this->claim('phone-b', 1);
        $this->assertResponseIsSuccessful();

        $this->access(true, '+1 hour');
        $this->push('phone-b', 'week 11', base: 1);
        $this->assertResponseIsSuccessful();
    }

    public function testTheLimitCountsClubsAndLetsThoseAlreadyInTheCloudContinue(): void
    {
        $first = $this->clubId;
        $this->push('phone-a', 'one');
        $this->clubId = $this->club('Second FC');
        $this->push('phone-a', 'two');
        $this->clubId = $this->club('Third FC');
        $this->assertSame('limit_reached', $this->begin('phone-a', 'three')['error']);

        $this->clubId = $first;
        $this->push('phone-a', 'one again', base: 1);
        $this->assertResponseIsSuccessful();
    }

    public function testOldCopiesAndStrayFilesAreDeleted(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->push('phone-a', "copy {$i}", base: $i - 1);
        }
        $this->assertSame(['copy 3', 'copy 4', 'copy 5'], array_column(array_values(Storage::$files), 'body'));

        $abandoned = $this->begin('phone-a', 'never finished', base: 5);
        Storage::put($abandoned['uploadUrl'], 'never finished', '-2 days');
        Storage::put('put:u/gone/gone/old.db', 'deleted club', '-2 days');
        Storage::put('put:u/gone/gone/new.db', 'still uploading');
        $this->em()->createQuery('UPDATE ' . CloudSaveRevision::class . ' r SET r.createdAt = :old WHERE r.revision IS NULL')
            ->execute(['old' => new \DateTimeImmutable('-2 days')]);

        $this->assertSame(2, static::getContainer()->get(CloudSaveService::class)->sweep());
        $this->assertCount(4, Storage::$files);
    }

    public function testGuestsStrangersAndUnconfiguredStorageAreRefused(): void
    {
        $owner = $this->user;
        $this->push('phone-a', 'week 10');

        [$guest] = $this->account('guest-' . uniqid() . User::GUEST_EMAIL_DOMAIN);
        $this->send('GET', "/{$this->clubId}/download");
        $this->assertResponseStatusCodeSame(403, 'club_mismatch, as everywhere else');
        $this->assertSame('register_first', $this->begin('phone-a', 'x', clubId: $this->club('Guest FC', $guest))['error']);
        $this->em()->getConnection()->executeStatement('DELETE FROM club WHERE user_id = :u', ['u' => (string) $guest->getId()]);
        $this->em()->getConnection()->executeStatement('DELETE FROM "user" WHERE id = :u', ['u' => (string) $guest->getId()]);

        $this->actor = (string) $owner->getId();
        Storage::$configured = false;
        $this->assertSame('unavailable', $this->begin('phone-a', 'x', base: 1)['error']);
        $this->assertFalse($this->send('GET', '')['available']);
    }

    // ── helpers ──

    /** @return array<string, mixed> the save */
    private function push(string $device, string $body, int $base = 0, bool $takeOver = false): array
    {
        $begun = $this->begin($device, $body, $base, $takeOver);
        $this->assertArrayHasKey('uploadUrl', $begun, json_encode($begun));
        Storage::put($begun['uploadUrl'], $body);

        return $this->complete($begun['uploadId'])['save'];
    }

    /** @return array<string, mixed> */
    private function begin(string $device, string $body, int $base = 0, bool $takeOver = false, ?string $clubId = null): array
    {
        return $this->send('POST', '/' . ($clubId ?? $this->clubId) . '/uploads', [
            'deviceId' => $device, 'deviceName' => ucfirst($device), 'baseRevision' => $base, 'takeOver' => $takeOver,
            'sizeBytes' => \strlen($body), 'md5' => md5($body), 'dbVersion' => 61, 'appVersion' => '1.3.6', 'meta' => ['week' => 10],
        ]);
    }

    /** @return array<string, mixed> */
    private function complete(string $uploadId): array
    {
        return $this->send('POST', "/{$this->clubId}/uploads/{$uploadId}/complete");
    }

    /** @return array<string, mixed> */
    private function claim(string $device, int $revision): array
    {
        return $this->send('POST', "/{$this->clubId}/claim", ['deviceId' => $device, 'deviceName' => $device, 'revision' => $revision]);
    }

    /** @return array<string, mixed> */
    private function sync(int $week, ?string $device): array
    {
        return $this->request('POST', '/api/sync', [
            'clubId' => $this->clubId, 'weekNumber' => $week, 'clientTimestamp' => "2026-12-30T10:00:0{$week}+00:00",
        ], $device);
    }

    private function concludeSeason(string $device): void
    {
        $this->request('POST', '/api/league/conclude-season', [
            'clubId' => $this->clubId, 'season' => 1, 'finalPosition' => 1, 'gamesPlayed' => 38, 'wins' => 20, 'draws' => 10,
            'losses' => 8, 'goalsFor' => 50, 'goalsAgainst' => 30, 'points' => 70, 'promoted' => false, 'relegated' => false, 'pyramidSnapshot' => [],
        ], $device);
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, ?array $body = null): array
    {
        return $this->request($method, '/api/cloud-saves' . $path, $body);
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?array $body, ?string $device = null): array
    {
        // loginUser() lasts one request on the stateless API firewall, so use a real token.
        $token = static::getContainer()->get(JWTTokenManagerInterface::class)
            ->create($this->em()->find(User::class, $this->actor));
        $this->client->request($method, $path, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}", ...($device !== null ? ['HTTP_X_DEVICE_ID' => $device] : []),
        ], content: $body === null ? null : json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @return array{0: User, 1: string} */
    private function account(string $email): array
    {
        $user = new User($email);
        $user->setPassword('x');
        $user->setRoles(['ROLE_CLUB']);
        $user->setIsVerified(true);
        $user->setCloudSavesEnabled(true);
        $this->em()->persist($user);
        $club = new Club('Keeper FC', $user);
        $this->em()->persist($club);
        $this->em()->flush();
        $this->actor = (string) $user->getId();

        return [$user, (string) $club->getId()];
    }

    private function club(string $name, ?User $owner = null): string
    {
        $club = new Club($name, $this->em()->find(User::class, ($owner ?? $this->user)->getId()));
        $this->em()->persist($club);
        $this->em()->flush();

        return (string) $club->getId();
    }

    private function access(bool $on, string $until): void
    {
        $user = $this->em()->find(User::class, $this->user->getId());
        $user->setCloudSavesEnabled($on);
        $user->setCloudSavesUntil(new \DateTimeImmutable($until));
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
