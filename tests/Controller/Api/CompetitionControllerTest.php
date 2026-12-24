<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Club;
use App\Entity\Competition\ActiveCompetition;
use App\Entity\Competition\CompetitionEntrant;
use App\Entity\Competition\CompetitionRound;
use App\Entity\Competition\CompetitionTemplate;
use App\Entity\Competition\RewardTemplate;
use App\Entity\User;
use App\Enum\Competition\ActiveCompetitionStatus;
use App\Enum\Competition\CompetitionDuration;
use App\Message\SendPushNotificationMessage;
use App\Service\Competition\CompetitionDrawService;
use App\Service\Competition\CompetitionResultsService;
use App\Service\Competition\HallOfFameService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use App\Tests\Support\EntrantFixtureTrait;
use App\Tests\Support\PlayedCupFixtureTrait;

class CompetitionControllerTest extends WebTestCase
{
    use EntrantFixtureTrait;
    use PlayedCupFixtureTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private mixed $currentUserId = null;
    private mixed $currentClubId = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);

        $this->em->getConnection()->executeStatement(
            'TRUNCATE competition_entrant, competition_fixture, competition_result,
                      competition_round, active_competition, competition_template_reward_template,
                      entrant_reward_claim, competition_template, reward_template CASCADE',
        );
    }

    private function createClub(string $name, int $reputation = 0, int $balance = 1_000_000): Club
    {
        $user = new User('cup-' . uniqid('', true) . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);

        $club = new Club($name, $user);
        $club->setReputation($reputation);
        $club->setBalance($balance);
        $club->setAbbreviation('TST');
        $club->setCountry('EN');

        $this->em->persist($user);
        $this->em->persist($club);
        $this->em->flush();

        return $club;
    }

    private function createTemplate(int $capacity = 4, int $minReputation = 0): CompetitionTemplate
    {
        $template = new CompetitionTemplate('Test Cup', 'test-cup-' . uniqid('', true), $capacity, CompetitionDuration::TEN_HOURS);
        $template->setMinClubReputation($minReputation);

        $this->em->persist($template);
        $this->em->flush();

        return $template;
    }

    private function createOpenInstance(CompetitionTemplate $template): ActiveCompetition
    {
        $instance = new ActiveCompetition($template);
        $this->em->persist($instance);
        $this->em->flush();

        return $instance;
    }

    /** @return array<string, mixed> A minimal but structurally valid snapshot envelope. */
    private function validSnapshotPayload(string $clubId, string $clubName): array
    {
        $players = [];
        for ($i = 0; $i < 11; $i++) {
            $players[] = ['id' => "player-$i", 'position' => 'MID', 'currentAbility' => 10];
        }

        return [
            'club'       => ['id' => $clubId, 'name' => $clubName],
            'players'    => $players,
            'staff'      => [],
            'facilities' => [],
        ];
    }

    /**
     * The 2026 client expansion (see SnapshotValidator's class doc comment) — full club/
     * players/staff shape including every new field from the handoff, to prove they
     * persist verbatim end-to-end and don't trip validation.
     *
     * @return array<string, mixed>
     */
    private function snapshotPayloadWithNewFields(string $clubId, string $clubName): array
    {
        $players = [];
        for ($i = 0; $i < 11; $i++) {
            $players[] = [
                'id'             => "player-$i",
                'position'       => 'MID',
                'currentAbility' => 10,
                'name'           => "Player $i",
                'dateOfBirth'    => '2010-01-01',
                'age'            => 16,
                'nationality'    => 'Testland',
                'potential'      => 80,
                'personality'    => [
                    'determination' => 15, 'professionalism' => 10, 'ambition' => 12,
                    'loyalty' => 8, 'adaptability' => 14, 'pressure' => 9,
                    'temperament' => 11, 'consistency' => 13,
                ],
                'morale'         => 60,
                'motivation'     => 70,
                'condition'      => 90,
                'squadRole'      => 'first_team',
            ];
        }

        return [
            'club' => [
                'id'            => $clubId,
                'name'          => $clubName,
                'reputation'    => 42,
                'tier'          => 'regional',
                'stadiumName'   => 'Test Arena',
                'homePrimary'   => '#E53935',
                'homeSecondary' => '#FFFFFF',
                'awayPrimary'   => '#000000',
                'awaySecondary' => '#CCCCCC',
                'badgeShape'    => 'shield',
            ],
            'players' => $players,
            'staff'   => [
                ['id' => 'coach-1', 'role' => 'COACH', 'name' => 'Coach Name', 'nationality' => 'Testland', 'ability' => 70, 'specialisms' => ['pace' => 80]],
                ['id' => 'scout-1', 'role' => 'SCOUT', 'name' => 'Scout Name', 'nationality' => 'Testland', 'ability' => 65, 'judgements' => ['potential' => 75]],
            ],
            'facilities' => [],
        ];
    }

    private function login(Club $club): void
    {
        $this->currentUserId = $club->getUser()->getId();
        $this->currentClubId = $club->getId();
    }

    /** See AdminMessageControllerTest::authenticatedRequest() for why the kernel reboots per request. */
    private function authenticatedRequest(string $method, string $uri, ?string $content = null, array $extraHeaders = []): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);

        $user = $this->em->find(User::class, $this->currentUserId);
        $this->client->loginUser($user, 'api');

        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($this->currentClubId !== null && !array_key_exists('HTTP_X_CLUB_ID', $extraHeaders)) {
            $server['HTTP_X_CLUB_ID'] = (string) $this->currentClubId;
        }
        foreach ($extraHeaders as $k => $v) {
            if ($v !== null) {
                $server[$k] = $v;
            }
        }

        $this->client->request(
            $method,
            $uri,
            server: $server,
            content: $content,
        );
    }

    /** @return array<string, mixed> */
    private function responseJson(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true);
    }

    /**
     * Drives one round through the real two-phase draw -> resolve path, backdating each
     * phase's due-timestamp so it fires immediately rather than waiting out the real
     * schedule — the decoupled-lifecycle equivalent of what a single
     * CompetitionRoundProcessorService::processDueRounds() call used to do in one pass.
     */
    private function drawAndResolveRound(CompetitionRound $round): void
    {
        $round->setScheduledAt(new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        $drawn = self::getContainer()->get(CompetitionDrawService::class)->drawDueRounds(new \DateTimeImmutable());
        $this->assertGreaterThan(0, $drawn, 'Round should have been due and drawn.');

        $this->em->refresh($round);
        $round->setMatchesResolveAt(new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        $resolved = self::getContainer()->get(CompetitionResultsService::class)->publishDueResults(new \DateTimeImmutable());
        $this->assertGreaterThan(0, $resolved, 'Round should have been due and resolved.');
    }

    public function testAvailableIsPublicAndListsOpenInstance(): void
    {
        $template = $this->createTemplate();
        $this->createOpenInstance($template);

        $this->client->request('GET', '/api/competitions/available');
        $this->assertResponseStatusCodeSame(200);

        $body = $this->responseJson();
        $this->assertCount(1, $body['open']);
        $this->assertSame((string) $template->getId(), $body['open'][0]['templateId']);
        $this->assertSame($template->getName(), $body['open'][0]['templateName']);
        $this->assertArrayNotHasKey('eligibility', $body['open'][0], 'No club context on an anonymous request.');

        $this->assertSame(CompetitionDuration::TEN_HOURS->value, $body['open'][0]['durationOption']);
        $this->assertSame([
            'minClubReputation' => 0,
            'minClubAgeSeasons' => 0,
            'allowedTiers'      => null,
        ], $body['open'][0]['entryConditions']);
        $this->assertNull($body['open'][0]['nextRoundLabel'], 'A REGISTERING instance has no rounds yet.');
        $this->assertNull($body['open'][0]['nextRoundAt']);
    }

    public function testActiveExcludesOpenIncludesLockedAndExcludesCompleted(): void
    {
        // Still REGISTERING (not full) — must never appear in /active.
        $openTemplate = $this->createTemplate(capacity: 4);
        $this->createOpenInstance($openTemplate);

        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);
        $clubs    = [
            $this->createClub('Alpha FC'),
            $this->createClub('Bravo FC'),
            $this->createClub('Charlie FC'),
            $this->createClub('Delta FC'),
        ];
        foreach ($clubs as $club) {
            $this->login($club);
            $this->authenticatedRequest(
                'POST',
                "/api/competitions/{$instance->getId()}/register",
                json_encode($this->validSnapshotPayload((string) $club->getId(), $club->getName())),
            );
            $this->assertResponseStatusCodeSame(201);
        }

        $this->client->request('GET', '/api/competitions/active');
        $this->assertResponseStatusCodeSame(200);
        $body = $this->responseJson();

        $this->assertCount(1, $body['active'], 'Only the filled (SCHEDULED) instance should appear — the still-open one is not full.');
        $activeEntry = $body['active'][0];
        $this->assertSame((string) $instance->getId(), $activeEntry['instanceId']);
        $this->assertSame((string) $template->getId(), $activeEntry['templateId']);
        $this->assertSame('scheduled', $activeEntry['status']);
        $this->assertSame(4, $activeEntry['entrantCapacity']);
        $this->assertSame(4, $activeEntry['registeredCount']);
        $this->assertSame(CompetitionDuration::TEN_HOURS->value, $activeEntry['durationOption']);
        $this->assertArrayHasKey('entryConditions', $activeEntry);
        $this->assertArrayHasKey('trophy', $activeEntry);
        $this->assertArrayHasKey('entryFeePerRound', $activeEntry);
        $this->assertArrayHasKey('victorPrize', $activeEntry['prizes']);
        $this->assertArrayHasKey('bonusRewards', $activeEntry['prizes']);

        // Process both rounds to completion (4-capacity -> [SF, FINAL]) and confirm the
        // instance drops out of /active once it's COMPLETED, despite still being "full".
        // The GET above reboots the kernel (KernelBrowser's default per-request behavior), so
        // $this->em must be refreshed before resuming direct entity manipulation — same reason
        // authenticatedRequest() re-fetches it after every request.
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        for ($i = 0; $i < 2; $i++) {
            $instance = $this->em->getRepository(ActiveCompetition::class)->find($instance->getId());
            $round    = $this->em->getRepository(CompetitionRound::class)
                ->findByCompetitionOrderedByIndex($instance)[$i];
            $this->drawAndResolveRound($round);
        }

        $instance = $this->em->getRepository(ActiveCompetition::class)->find($instance->getId());
        $this->assertSame(ActiveCompetitionStatus::COMPLETED, $instance->getStatus());

        $this->client->request('GET', '/api/competitions/active');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame([], $this->responseJson()['active'], 'A COMPLETED instance must not appear in /active.');
    }

    public function testShowIsPublicAndReturns404ForUnknownInstance(): void
    {
        $this->client->request('GET', '/api/competitions/00000000-0000-0000-0000-000000000000');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testRegisterRequiresAuth(): void
    {
        $template = $this->createTemplate();
        $instance = $this->createOpenInstance($template);

        $this->client->request(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{}',
        );
        $this->assertResponseStatusCodeSame(401);
    }

    public function testRegisterRejectsIneligibleClub(): void
    {
        $template = $this->createTemplate(minReputation: 90);
        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Low Rep FC', reputation: 0);

        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->validSnapshotPayload((string) $club->getId(), 'Low Rep FC')),
        );

        $this->assertResponseStatusCodeSame(403);
        $body = $this->responseJson();
        $this->assertSame('not_eligible', $body['error']);
        $this->assertContains('min_reputation', $body['reasons']);
    }

    public function testRegisterRejectsInvalidSnapshot(): void
    {
        $template = $this->createTemplate();
        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Sparse FC');

        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode(['club' => ['id' => (string) $club->getId()], 'players' => [['id' => 'p1']]]),
        );

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('invalid_snapshot', $this->responseJson()['error']);
    }

    public function testRegisterUnknownInstanceReturns404(): void
    {
        $club = $this->createClub('Nowhere FC');
        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            '/api/competitions/00000000-0000-0000-0000-000000000000/register',
            json_encode($this->validSnapshotPayload((string) $club->getId(), 'Nowhere FC')),
        );

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDuplicateRegistrationIsIdempotent(): void
    {
        $template = $this->createTemplate(capacity: 8);
        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Repeat FC');

        $this->login($club);
        $payload = json_encode($this->validSnapshotPayload((string) $club->getId(), 'Repeat FC'));

        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/register", $payload);
        $this->assertResponseStatusCodeSame(201);
        $firstEntrantId = $this->responseJson()['entrantId'];

        $this->login($club);
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/register", $payload);
        $this->assertResponseStatusCodeSame(200, 'A repeat registration replays idempotently, not an error.');
        $this->assertSame($firstEntrantId, $this->responseJson()['entrantId']);
    }

    public function testAnOwnerCanOnlyHaveOneClubInACupAtATime(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $template->setEntryFeePence(1_000);
        $instance = $this->createOpenInstance($template);
        $first    = $this->createClub('First FC');
        $second   = new Club('Second FC', $first->getUser());
        $second->setBalance(50_000);
        $this->em->persist($second);
        $this->em->flush();

        $firstId    = (string) $first->getId();
        $secondId   = (string) $second->getId();
        $register   = sprintf('/api/competitions/%s/register', $instance->getId());
        $firstBody  = json_encode($this->validSnapshotPayload($firstId, 'First FC'), JSON_THROW_ON_ERROR);
        $secondBody = json_encode($this->validSnapshotPayload($secondId, 'Second FC'), JSON_THROW_ON_ERROR);

        $this->login($first);
        $this->authenticatedRequest('POST', $register, $firstBody);
        self::assertResponseStatusCodeSame(201);

        // The hub tells the second club that the first one holds the owner's place.
        $asSecond = ['HTTP_X_CLUB_ID' => $secondId];
        $this->authenticatedRequest('GET', '/api/club/hub', null, $asSecond);
        self::assertResponseIsSuccessful();
        $open = json_decode((string) $this->client->getResponse()->getContent(), true)['open'];
        self::assertCount(1, $open);
        self::assertSame('none', $open[0]['viewer']['relation']);
        self::assertSame(['clubId' => $firstId, 'clubName' => 'First FC'], $open[0]['viewer']['ownerEntry']);

        // Refused, and nothing charged.
        $this->authenticatedRequest('POST', $register, $secondBody, $asSecond);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('owner_already_entered', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
        self::assertSame(50_000, $this->em->find(Club::class, $secondId)->getBalance());

        // Withdrawing the first club frees the owner's place.
        $this->authenticatedRequest('POST', sprintf('/api/competitions/%s/withdraw', $instance->getId()), '{}');
        self::assertResponseIsSuccessful();
        $this->authenticatedRequest('POST', $register, $secondBody, $asSecond);
        self::assertResponseStatusCodeSame(201);
    }

    public function testCapacityFillLocksInstanceGeneratesRoundsAndAllowsResubmit(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);

        $clubs = [
            $this->createClub('Alpha FC'),
            $this->createClub('Bravo FC'),
            $this->createClub('Charlie FC'),
            $this->createClub('Delta FC'),
        ];

        foreach ($clubs as $i => $club) {
            $this->login($club);
            $this->authenticatedRequest(
                'POST',
                "/api/competitions/{$instance->getId()}/register",
                json_encode($this->validSnapshotPayload((string) $club->getId(), $club->getName())),
            );
            $this->assertResponseStatusCodeSame(201, "Registration {$i} should succeed");
        }

        // Re-fetch the instance through a fresh EM (kernel rebooted on every request above).
        $instance = $this->em->getRepository(ActiveCompetition::class)->find($instance->getId());
        $this->assertSame(ActiveCompetitionStatus::SCHEDULED, $instance->getStatus(), 'Capacity fill should lock the instance synchronously.');
        $this->assertNotNull($instance->getStartsAt());
        $this->assertNotNull($instance->getEndsAt());

        $this->client->request('GET', "/api/competitions/{$instance->getId()}");
        $this->assertResponseStatusCodeSame(200);
        $body = $this->responseJson();
        $this->assertSame('scheduled', $body['status']);
        // 4-entrant capacity -> [SF, FINAL].
        $this->assertCount(2, $body['rounds']);
        $this->assertSame('SF', $body['rounds'][0]['label']);
        $this->assertSame('FINAL', $body['rounds'][1]['label']);
        $this->assertSame('F', $body['rounds'][1]['key']);
        $this->assertSame('draw_pending', $body['rounds'][0]['status'], 'Round 1 no longer draws synchronously at lock time.');
        $this->assertCount(2, $body['rounds'][0]['fixtures'], 'Undrawn rounds expose placeholder TBD slots matching the bracket slot count.');
        $this->assertSame('tbd', $body['rounds'][0]['fixtures'][0]['status']);

        // A resubmission is allowed immediately after lock — round 1 exists and hasn't started.
        $club = $clubs[0];
        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/resubmit",
            json_encode(array_merge(
                $this->validSnapshotPayload((string) $club->getId(), $club->getName()),
                ['clubId' => (string) $club->getId()],
            )),
        );
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(2, $this->responseJson()['snapshotVersion']);

        // `status` carries the entrant's standing, the same as register()'s does — it used to
        // be the string 'accepted', a second vocabulary under a shared key. Acceptance is the
        // 200 itself; the refusals are 404/409.
        $this->assertSame('active', $this->responseJson()['status']);

        // And `entrant.submissionStatus` is read identically on both endpoints. 'confirmed'
        // because a resubmit writes inline instead of queueing.
        $this->assertSame('confirmed', $this->responseJson()['entrant']['submissionStatus']);
    }

    /**
     * Each authenticatedRequest() reboots the kernel (see its own docblock), so the in-memory
     * transport must be read immediately after the request whose dispatch it's proving —
     * a later request's reboot gives back a fresh, empty transport instance.
     *
     * @return list<SendPushNotificationMessage>
     */
    private function sentPushMessages(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');

        return array_map(
            static fn (Envelope $envelope) => $envelope->getMessage(),
            $transport->getSent(),
        );
    }

    public function testNewRegistrantNotifiesExistingEntrantsButNotTheFirstOne(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);

        $alpha = $this->createClub('Alpha FC');
        $this->login($alpha);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->validSnapshotPayload((string) $alpha->getId(), $alpha->getName())),
        );
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame([], $this->sentPushMessages(), 'The first registrant has no one to notify.');

        $bravo = $this->createClub('Bravo FC');
        $this->login($bravo);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->validSnapshotPayload((string) $bravo->getId(), $bravo->getName())),
        );
        $this->assertResponseStatusCodeSame(201);

        $messages = $this->sentPushMessages();
        $this->assertCount(1, $messages);
        $this->assertSame([(string) $alpha->getUser()->getId()], $messages[0]->userIds);
        $this->assertSame('NEW_REGISTRANT', $messages[0]->data['type']);
        $this->assertSame((string) $instance->getId(), $messages[0]->data['competitionId']);
    }

    public function testCapacityFillAlsoNotifiesEveryEntrantThatTheirRoundIsDrawn(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);

        $clubs = [
            $this->createClub('Alpha FC'),
            $this->createClub('Bravo FC'),
            $this->createClub('Charlie FC'),
            $this->createClub('Delta FC'),
        ];

        foreach ($clubs as $club) {
            $this->login($club);
            $this->authenticatedRequest(
                'POST',
                "/api/competitions/{$instance->getId()}/register",
                json_encode($this->validSnapshotPayload((string) $club->getId(), $club->getName())),
            );
            $this->assertResponseStatusCodeSame(201);
        }

        // The 4th (capacity-filling) registration's request fires the NEW_REGISTRANT push
        // (to the other 3) and locks the instance — but drawing round 1 is now
        // CompetitionDrawService's job on a later tick, not something lock() does
        // synchronously, so no ROUND_DRAWN push fires here yet.
        $messages   = $this->sentPushMessages();
        $roundDrawn = array_values(array_filter($messages, static fn ($m) => $m->data['type'] === 'ROUND_DRAWN'));
        $this->assertCount(0, $roundDrawn, 'Round 1 is not drawn synchronously at lock time.');

        // Drawing it (via the cron path, exercised through CompetitionDrawService directly
        // here) sends exactly that push to all 4 entrants placed into round 1.
        $instance = $this->em->getRepository(ActiveCompetition::class)->find($instance->getId());
        $round1   = $this->em->getRepository(CompetitionRound::class)->findByCompetitionOrderedByIndex($instance)[0];
        self::getContainer()->get(CompetitionDrawService::class)->forceDrawRound($round1);

        $roundDrawnAfterDraw = array_values(array_filter(
            array_map(static fn (Envelope $e) => $e->getMessage(), self::getContainer()->get('messenger.transport.async')->getSent()),
            static fn ($m) => $m instanceof SendPushNotificationMessage && $m->data['type'] === 'ROUND_DRAWN',
        ));
        $this->assertCount(1, $roundDrawnAfterDraw);
        $this->assertCount(4, $roundDrawnAfterDraw[0]->userIds, 'All 4 entrants placed into round 1 must be notified.');

        $expectedUserIds = array_map(static fn (Club $c) => (string) $c->getUser()->getId(), $clubs);
        sort($expectedUserIds);
        $actualUserIds = $roundDrawnAfterDraw[0]->userIds;
        sort($actualUserIds);
        $this->assertSame($expectedUserIds, $actualUserIds);
    }

    public function testResubmitUnknownClubReturns404NotRegistered(): void
    {
        $template = $this->createTemplate();
        $instance = $this->createOpenInstance($template);
        $outsider = $this->createClub('Outsider FC');

        $this->login($outsider);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/resubmit",
            json_encode(array_merge(
                $this->validSnapshotPayload((string) $outsider->getId(), 'Outsider FC'),
                ['clubId' => (string) $outsider->getId()],
            )),
        );

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame('not_registered', $this->responseJson()['error']);
    }

    public function testRegisterPersistsNewSnapshotFieldsVerbatim(): void
    {
        $template = $this->createTemplate();
        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Rich Snapshot FC');

        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->snapshotPayloadWithNewFields((string) $club->getId(), 'Rich Snapshot FC')),
        );
        $this->assertResponseStatusCodeSame(201);

        $entrant = $this->em->getRepository(CompetitionEntrant::class)->findOneBy([
            'activeCompetition' => $instance,
            'club'              => $club,
        ]);
        $snapshot = $this->entrantEnvelope($this->em, $entrant);

        $this->assertSame(42, $snapshot['club']['reputation']);
        $this->assertSame('regional', $snapshot['club']['tier']);
        $this->assertSame('shield', $snapshot['club']['badgeShape']);
        $this->assertSame(80, $snapshot['players'][0]['potential']);
        $this->assertSame('first_team', $snapshot['players'][0]['squadRole']);
        $this->assertSame(15, $snapshot['players'][0]['personality']['determination']);
        $this->assertSame(['pace' => 80], $snapshot['staff'][0]['specialisms']);
        $this->assertSame(['potential' => 75], $snapshot['staff'][1]['judgements']);
    }

    public function testPublicBracketViewNeverExposesPotentialToRivalClubs(): void
    {
        // potential is explicitly flagged sensitive by the client team (normally hidden
        // from opponents, only discoverable via in-game scouting) — this pins the current
        // safe behavior: the public GET /{id} view only ever returns a hand-picked summary
        // per entrant, never the raw snapshot.
        $template = $this->createTemplate();
        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Guarded FC');

        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->snapshotPayloadWithNewFields((string) $club->getId(), 'Guarded FC')),
        );
        $this->assertResponseStatusCodeSame(201);

        $this->client->request('GET', "/api/competitions/{$instance->getId()}");
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringNotContainsString('potential', $this->client->getResponse()->getContent());
    }

    public function testAvailableAndShowExposeEntryFeePrizesAndEntrantBadgeKitData(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $template->setEntryFeePerRound(500);
        $template->setVictorPrize(10000);
        $reward = new RewardTemplate('champions-medal', 'Champions Medal', [
            ['type' => 'unique_asset_grant', 'assetType' => 'medal'],
        ]);
        $this->em->persist($reward);
        $template->addRewardTemplate($reward);
        $this->em->flush();

        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Kit FC');

        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->snapshotPayloadWithNewFields((string) $club->getId(), 'Kit FC')),
        );
        $this->assertResponseStatusCodeSame(201);

        // /available: the open entry carries the fee, prizes, and the registering entrant's badge/kit.
        $this->client->request('GET', '/api/competitions/available');
        $this->assertResponseStatusCodeSame(200);
        $open = $this->responseJson()['open'][0];
        $this->assertSame(500, $open['entryFeePerRound']);
        $this->assertSame(10000, $open['prizes']['victorPrize']);
        $this->assertSame('champions-medal', $open['prizes']['bonusRewards'][0]['slug']);
        $this->assertCount(1, $open['entrants'], 'One club has registered so far, before the bracket is drawn.');
        $this->assertSame('Kit FC', $open['entrants'][0]['clubName']);
        $this->assertSame('shield', $open['entrants'][0]['badgeShape']);
        $this->assertSame('#E53935', $open['entrants'][0]['homePrimary']);
        $this->assertArrayHasKey('registeredAt', $open['entrants'][0]);
        $this->assertSame('registered', $open['entrants'][0]['status']);

        // /{id}: same fee/prizes/entrants exposure, still before the bracket is drawn.
        $this->client->request('GET', "/api/competitions/{$instance->getId()}");
        $this->assertResponseStatusCodeSame(200);
        $body = $this->responseJson();
        $this->assertSame(500, $body['entryFeePerRound']);
        $this->assertSame(500, $body['entryFeePence']);
        $this->assertSame(10000, $body['prizes']['victorPrize']);
        $this->assertCount(1, $body['entrants']);
        $this->assertSame('shield', $body['entrants'][0]['badgeShape']);
        $this->assertCount(2, $body['rounds'], 'Full bracket structure is emitted even while registering (status: future).');
        $this->assertSame('future', $body['rounds'][0]['status']);
    }

    /**
     * The bracket exposes played scores, and match detail lives behind `matchId`.
     *
     * Originally a regression test for show() hardcoding `result => null` so a completed
     * round showed "result not yet available" forever. The bracket no longer carries a
     * `result` block at all — detail is served per match — so the test now asserts both
     * halves of that split: the bracket carries enough to draw itself with no further
     * request, and GET /api/matches/{id} carries everything that moved.
     */
    public function testShowIncludesResultsOnceRoundsAreProcessed(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);

        $clubs = [
            $this->createClub('Alpha FC'),
            $this->createClub('Bravo FC'),
            $this->createClub('Charlie FC'),
            $this->createClub('Delta FC'),
        ];

        foreach ($clubs as $club) {
            $this->login($club);
            $this->authenticatedRequest(
                'POST',
                "/api/competitions/{$instance->getId()}/register",
                json_encode($this->validSnapshotPayload((string) $club->getId(), $club->getName())),
            );
            $this->assertResponseStatusCodeSame(201);
        }

        $instance = $this->em->getRepository(ActiveCompetition::class)->find($instance->getId());

        // Draw round 1 then resolve it — the decoupled equivalent of what a single
        // CompetitionRoundProcessorService::processDueRounds() call used to do in one pass.
        $round1 = $this->em->getRepository(CompetitionRound::class)
            ->findByCompetitionOrderedByIndex($instance)[0];
        $this->drawAndResolveRound($round1);

        $this->client->request('GET', "/api/competitions/{$instance->getId()}");
        $this->assertResponseStatusCodeSame(200);
        $body = $this->responseJson();

        // Round 1 (SF) just completed and flipped the instance to RUNNING; FINAL is next up.
        $this->assertSame('running', $body['status']);
        $this->assertSame((string) $template->getId(), $body['templateId']);
        $this->assertSame(4, $body['entrantCapacity']);
        $this->assertSame(4, $body['registeredCount']);
        $this->assertSame(CompetitionDuration::TEN_HOURS->value, $body['durationOption']);
        $this->assertSame([
            'minClubReputation' => 0,
            'minClubAgeSeasons' => 0,
            'allowedTiers'      => null,
        ], $body['entryConditions']);
        $this->assertSame('FINAL', $body['nextRoundLabel']);
        $this->assertSame($body['rounds'][1]['scheduledAt'], $body['nextRoundAt']);

        // The same instance, now RUNNING, must carry the same new fields via /available.
        $this->client->request('GET', '/api/competitions/available');
        $this->assertResponseStatusCodeSame(200);
        $availableBody = $this->responseJson();
        $runningEntry  = current(array_filter($availableBody['running'], fn ($r) => $r['instanceId'] === (string) $instance->getId()));
        $this->assertNotFalse($runningEntry, 'The RUNNING instance must appear in /available\'s running list.');
        $this->assertSame((string) $template->getId(), $runningEntry['templateId']);
        $this->assertSame(4, $runningEntry['entrantCapacity']);
        $this->assertSame(4, $runningEntry['registeredCount']);
        $this->assertSame(CompetitionDuration::TEN_HOURS->value, $runningEntry['durationOption']);
        $this->assertSame('FINAL', $runningEntry['nextRoundLabel']);
        $this->assertSame($body['nextRoundAt'], $runningEntry['nextRoundAt']);

        // --- Bracket level: scores and a handle, no embedded match detail ---------------
        //
        // The bracket used to carry a full `result` block per fixture — both lineups, the
        // commentary timeline and the frozen club copies. app:competition:benchmark measured
        // that at ~74% of an 805KB response at capacity 64, and GET /api/matches/{id} already
        // served exactly the same thing, so the bracket now carries the scoreline and the
        // `matchId` to fetch detail with. These assertions are the contract: enough to draw a
        // bracket with no further request, and nothing more.
        $round1Fixtures = $body['rounds'][0]['fixtures'];
        $this->assertNotEmpty($round1Fixtures);

        $matchIds = [];
        foreach ($round1Fixtures as $fixture) {
            $this->assertSame('complete', strtolower($fixture['status']));
            $this->assertArrayNotHasKey('result', $fixture, 'the bracket must not embed per-fixture match detail');

            // A bracket is renderable from this alone.
            $this->assertIsInt($fixture['score']['home']);
            $this->assertIsInt($fixture['score']['away']);
            $this->assertArrayHasKey('extraTime', $fixture['score']);
            $this->assertNotNull($fixture['winnerEntrantId']);
            $this->assertNotEmpty($fixture['home']['clubName']);
            $this->assertNotEmpty($fixture['away']['clubName']);

            // And this is the handle for everything the bracket no longer carries.
            $this->assertNotNull($fixture['matchId'], 'a completed fixture must expose a matchId to fetch detail with');

            // A cup fixture's own id IS its match id, and the app depends on that beyond the
            // bracket: a MATCH_RESULT push carries fixtureId and the client routes it straight
            // to GET /api/matches/{id} without fetching a bracket to look a matchId up in. If
            // these two ever diverge, every result push stops resolving — so assert the
            // equality here rather than only that the endpoint answers for `matchId`.
            $this->assertSame(
                $fixture['fixtureId'],
                $fixture['matchId'],
                'a completed fixture\'s matchId must be its own fixtureId — MATCH_RESULT pushes are routed on it',
            );
            $matchIds[] = $fixture['matchId'];
        }

        // --- Match level: the detail that moved, asserted where it now lives --------------
        foreach ($matchIds as $matchId) {
            $this->authenticatedRequest('GET', '/api/matches/' . $matchId);
            $this->assertResponseIsSuccessful();
            $match = $this->responseJson();

            $this->assertSame('cup', $match['kind']);
            $this->assertIsInt($match['score']['home']);
            $this->assertIsInt($match['score']['away']);

            // Club display data, so the client renders kits/badges/names without a further
            // lookup — and with no club id, because a tournament opponent may not exist in
            // any local store (see docs/api/tournament-match-result-payload.md).
            $this->assertNotEmpty($match['home']['clubName']);
            $this->assertNotEmpty($match['away']['clubName']);
            $this->assertArrayNotHasKey('id', $match['home']);
            $this->assertArrayNotHasKey('id', $match['away']);

            // Match report v2 (2026-12-18): stored with the result and served beside the score.
            $this->assertSame(2, $match['report']['version']);
            $this->assertSame(
                $match['score']['home'] + $match['score']['away'],
                count(array_filter($match['report']['events'], static fn ($e) => $e['type'] === 'goal')),
            );
            $this->assertArrayHasKey('possession', $match['report']['stats']['home']);
            $this->assertSame($match['score']['penalties'] !== null, $match['report']['shootout'] !== null);
            foreach ($match['report']['events'] as $e) {
                $this->assertArrayNotHasKey('playerId', $e, 'report events carry names, never player ids');
            }

            $this->assertNotEmpty($match['narrativePayload'], 'a freshly generated result must carry a non-empty narrative timeline');
            foreach ($match['narrativePayload'] as $item) {
                $this->assertArrayHasKey('side', $item, 'narrative events identify a side (HOME/AWAY/null), never a club id');
                $this->assertArrayNotHasKey('teamId', $item);
                if ($item['side'] !== null) {
                    $this->assertContains($item['side'], ['HOME', 'AWAY']);
                }
            }

            // The starting XI, with this match's goals/assists/cards/rating, no player id.
            $this->assertCount(11, $match['homeLineup']);
            $this->assertCount(11, $match['awayLineup']);
            foreach (array_merge($match['homeLineup'], $match['awayLineup']) as $player) {
                $this->assertArrayNotHasKey('id', $player);
                $this->assertArrayHasKey('name', $player);
                $this->assertArrayHasKey('position', $player);
                $this->assertArrayHasKey('goals', $player);
                $this->assertArrayHasKey('assists', $player);
                $this->assertArrayHasKey('yellowCards', $player);
                $this->assertArrayHasKey('redCards', $player);
                // A whole-number rating (e.g. 6.0) round-trips through JSON as an int, not a
                // float, so assert numeric rather than assertIsFloat to avoid a flaky test.
                $this->assertIsNumeric($player['rating']);
                $this->assertGreaterThanOrEqual(1.0, $player['rating']);
                $this->assertLessThanOrEqual(10.0, $player['rating']);
            }

            // Self-contained: a match handed to MatchUX on its own still knows what it is a
            // match of, without walking back up to the bracket.
            $this->assertSame((string) $instance->getId(), $match['competition']['instanceId']);
            $this->assertSame($body['templateName'], $match['competition']['templateName']);
            $this->assertArrayHasKey('roundLabel', $match['competition']);
        }
    }

    public function testEntryFeeDeductedOnRegisterAndRefundedOnWithdraw(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $template->setEntryFeePence(25_000);
        $this->em->flush();

        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Fee FC', reputation: 20, balance: 100_000);

        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->validSnapshotPayload((string) $club->getId(), 'Fee FC')),
        );
        $this->assertResponseStatusCodeSame(201);
        $regBody = $this->responseJson();
        $this->assertSame(75_000, $regBody['club']['balance']);
        $this->assertSame('registered', $regBody['competition']['viewer']['relation']);
        $this->assertSame(10, $regBody['entrant']['ovr']);

        // Withdraw while still registering -> refunds fee, keeps row with status=withdrawn
        $this->login($club);
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/withdraw", '{}');
        $this->assertResponseStatusCodeSame(200);
        $withdrawBody = $this->responseJson();
        $this->assertSame('withdrawn', $withdrawBody['status']);

        // Nested entrant, as on /register and /resubmit — all three write endpoints answer in
        // the same shape. submissionStatus comes back as it stood rather than reset, so a club
        // withdrawing a failed entry can confirm it withdrew the thing it meant to.
        $this->assertSame('withdrawn', $withdrawBody['entrant']['status']);
        $this->assertSame('confirmed', $withdrawBody['entrant']['submissionStatus']);
        $this->assertSame(100_000, $withdrawBody['club']['balance']);
        $this->assertSame(0, $withdrawBody['competition']['registeredCount']);
        $this->assertSame('withdrawn', $withdrawBody['competition']['viewer']['relation']);

        // Re-registering after withdrawal succeeds and re-deducts fee
        $this->login($club);
        $this->authenticatedRequest(
            'POST',
            "/api/competitions/{$instance->getId()}/register",
            json_encode($this->validSnapshotPayload((string) $club->getId(), 'Fee FC')),
        );
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(75_000, $this->responseJson()['club']['balance']);
    }

    public function testMyEntryReturnsOnlyTheViewersOwnXi(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);
        $alpha    = $this->createClub('Alpha FC');
        $bravo    = $this->createClub('Bravo FC');

        $this->login($alpha);
        $payload = $this->validSnapshotPayload((string) $alpha->getId(), $alpha->getName());
        $payload['players'][0]['name'] = 'Ada Keeper';
        $payload['players'][0]['position'] = 'GK';
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/register", json_encode($payload));
        $this->assertResponseStatusCodeSame(201);

        $this->authenticatedRequest('GET', "/api/competitions/{$instance->getId()}/entry");
        $this->assertResponseStatusCodeSame(200);
        $body = $this->responseJson();
        $this->assertSame('registered', $body['status']);
        $this->assertCount(11, $body['players']);
        $this->assertSame(['id' => 'player-0', 'name' => 'Ada Keeper', 'position' => 'GK'], $body['players'][0]);
        // Display fields only: no ratings leave the server.
        $this->assertArrayNotHasKey('currentAbility', $body['players'][1]);

        // Another club with no entry gets 404, never Alpha's squad.
        $this->login($bravo);
        $this->authenticatedRequest('GET', "/api/competitions/{$instance->getId()}/entry");
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame('not_registered', $this->responseJson()['error']);
    }

    public function testWithdrawRejectedWhenCompetitionAlreadyLocked(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);
        $clubs    = [
            $this->createClub('Alpha FC'),
            $this->createClub('Bravo FC'),
            $this->createClub('Charlie FC'),
            $this->createClub('Delta FC'),
        ];
        foreach ($clubs as $club) {
            $this->login($club);
            $this->authenticatedRequest(
                'POST',
                "/api/competitions/{$instance->getId()}/register",
                json_encode($this->validSnapshotPayload((string) $club->getId(), $club->getName())),
            );
            $this->assertResponseStatusCodeSame(201);
        }

        $this->login($clubs[0]);
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/withdraw", '{}');
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('withdrawal_closed', $this->responseJson()['error']);
    }

    public function testCancelCompetitionRefundsAllNonWithdrawnEntrants(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $template->setEntryFeePence(30_000);
        $this->em->flush();

        $instance = $this->createOpenInstance($template);
        $alpha    = $this->createClub('Alpha FC', balance: 100_000);
        $bravo    = $this->createClub('Bravo FC', balance: 100_000);

        foreach ([$alpha, $bravo] as $club) {
            $this->login($club);
            $this->authenticatedRequest(
                'POST',
                "/api/competitions/{$instance->getId()}/register",
                json_encode($this->validSnapshotPayload((string) $club->getId(), $club->getName())),
            );
            $this->assertResponseStatusCodeSame(201);
        }

        // Alpha withdraws before cancel (already refunded to 100_000)
        $this->login($alpha);
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/withdraw", '{}');
        $this->assertResponseStatusCodeSame(200);

        // Admin cancels competition -> Bravo is refunded 30_000; Alpha is NOT double-refunded
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->em->getRepository(ActiveCompetition::class)->find($instance->getId());
        self::getContainer()->get(\App\Service\Competition\CompetitionRegistrationService::class)->cancel($instance, 'admin_cancelled');

        $alphaReloaded = $this->em->getRepository(Club::class)->find($alpha->getId());
        $bravoReloaded = $this->em->getRepository(Club::class)->find($bravo->getId());
        $this->assertSame(100_000, $alphaReloaded->getBalance());
        $this->assertSame(100_000, $bravoReloaded->getBalance());
    }

    public function testResubmitRejectsStaleSnapshotTimestamp(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);
        $club     = $this->createClub('Timestamp FC');

        $this->login($club);
        $payload                     = $this->validSnapshotPayload((string) $club->getId(), 'Timestamp FC');
        $payload['clientSnapshotAt'] = '2026-10-23T12:00:00+00:00';
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/register", json_encode($payload));
        $this->assertResponseStatusCodeSame(201);

        // Older timestamp -> 409 stale_snapshot
        $this->login($club);
        $stalePayload                     = $this->validSnapshotPayload((string) $club->getId(), 'Timestamp FC');
        $stalePayload['clientSnapshotAt'] = '2026-10-23T11:00:00+00:00';
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/resubmit", json_encode($stalePayload));
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('stale_snapshot', $this->responseJson()['error']);
    }

    public function testShowSupportsEtagAnd304NotModified(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);

        $this->client->request('GET', "/api/competitions/{$instance->getId()}");
        $this->assertResponseStatusCodeSame(200);
        $etag = $this->client->getResponse()->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->client->request('GET', "/api/competitions/{$instance->getId()}", server: ['HTTP_IF_NONE_MATCH' => $etag]);
        $this->assertResponseStatusCodeSame(304);
    }

    public function testConsolidatedListAndChampionsEndpoints(): void
    {
        $template = $this->createTemplate(capacity: 4);
        $instance = $this->createOpenInstance($template);

        $this->client->request('GET', '/api/competitions?status=registering&capacity=4');
        $this->assertResponseStatusCodeSame(200);
        $listBody = $this->responseJson();
        $this->assertCount(1, $listBody['competitions']);
        $this->assertSame((string) $instance->getId(), $listBody['competitions'][0]['instanceId']);

        $this->client->request('GET', '/api/competitions/champions');
        $this->assertResponseStatusCodeSame(200);
        $championsBody = $this->responseJson();
        // Counted, not just key-checked. This assertion used to be assertArrayHasKey() alone,
        // which is how `champions[]` returning a single row for five played cups went
        // unnoticed: the key was always there and the shape was always an array.
        $this->assertSame([], $championsBody['champions'], 'nothing has completed, so nobody holds anything');
        $this->assertSame([], $championsBody['history'], 'and no cup has been won');
        $this->assertNull($championsBody['nextCursor']);
    }

    /**
     * The regression this endpoint was reported for: three runnings of ONE template, three
     * different champions, and the app seeing only one of them.
     *
     * `champions[]` is one row per active template and always was — so it stays at one here,
     * and `history[]` is the key that carries the other two. Both are asserted together
     * because the tempting fix, widening `champions[]`, would satisfy the history assertion
     * while repeating templateId down a list existing clients key on.
     */
    public function testChampionsHistoryListsEveryCompletedInstanceOfOneTemplate(): void
    {
        $first  = $this->playedCup($this->em, 'First Winners FC', new \DateTimeImmutable('2026-03-01 18:00:00'));
        $second = $this->playedCup($this->em, 'Second Winners FC', new \DateTimeImmutable('2026-04-01 18:00:00'), templateId: $first->templateId);
        $third  = $this->playedCup($this->em, 'Third Winners FC', new \DateTimeImmutable('2026-05-01 18:00:00'), templateId: $first->templateId);

        $this->client->request('GET', '/api/competitions/champions');
        $this->assertResponseStatusCodeSame(200);
        $body = $this->responseJson();

        $this->assertCount(1, $body['champions'], 'one active template, one current holder — unchanged');
        $this->assertCount(3, $body['history'], 'three cups were won, so three rows');

        $this->assertSame(
            ['Third Winners FC', 'Second Winners FC', 'First Winners FC'],
            array_column(array_column($body['history'], 'champion'), 'clubName'),
            'three DISTINCT champions, newest first — not the latest one repeated',
        );
        $this->assertSame(
            [$third->instanceId, $second->instanceId, $first->instanceId],
            array_column($body['history'], 'instanceId'),
        );
        $this->assertSame(
            $body['champions'][0]['instanceId'],
            $body['history'][0]['instanceId'],
            'the holder is the newest row of the history, never a fourth opinion',
        );
        $this->assertSame('Home Losers FC', $body['history'][0]['runnerUp']['clubName']);
        $this->assertTrue($body['history'][0]['templateIsActive']);
    }

    /**
     * The additive contract, pinned against what production actually served before the
     * change: every key a shipped client could already be reading is still there, under the
     * same name, on both the row and the nested champion.
     *
     * The list is literal on purpose. The backend deploys well ahead of the app, so a key
     * quietly renamed here reaches live clients with nothing in between to catch it, and
     * `champions[]` is read by an app build that has no idea `history[]` exists.
     */
    public function testChampionsRowsKeepEveryKeyTheyShippedWith(): void
    {
        $this->playedCup($this->em, 'Contract Winners FC', new \DateTimeImmutable('2026-05-05 18:00:00'));

        $this->client->request('GET', '/api/competitions/champions');
        $body = $this->responseJson();

        foreach (['templateId', 'templateName', 'entrantCapacity', 'trophy', 'instanceId', 'completedAt', 'champion', 'runnerUp'] as $key) {
            $this->assertArrayHasKey($key, $body['champions'][0], "champions[] lost the shipped key '$key'");
            $this->assertArrayHasKey($key, $body['history'][0], "history[] must carry the same row shape, missing '$key'");
        }

        foreach ([
            'entrantId', 'clubId', 'clubName', 'name', 'abbreviation', 'country', 'ovr',
            'reputation', 'reputationTier', 'tier', 'seed', 'formation', 'playingStyle',
            'homeKitConfig', 'awayKitConfig', 'badgeConfig', 'badgeShape', 'identity',
            'homePrimary', 'homeSecondary', 'awayPrimary', 'awaySecondary',
            'stadium', 'stadiumName',
        ] as $key) {
            $this->assertArrayHasKey($key, $body['champions'][0]['champion'], "the champion block lost '$key'");
        }

        // championPair() was extracted from serializeInstanceSummary() during this change, and
        // the same method feeds the CACHED bracket document — where a COMPLETED competition's
        // state never moves again, so a drift there would be served forever. Identical output
        // on both paths is the thing that makes that safe.
        $instanceId = $body['champions'][0]['instanceId'];
        $this->client->request('GET', '/api/competitions/' . $instanceId);
        $bracket = $this->responseJson();
        $this->assertSame($body['champions'][0]['champion'], $bracket['champion']);
        $this->assertSame($body['champions'][0]['runnerUp'], $bracket['runnerUp']);
    }

    /** `limit`/`cursor` behave as they do on GET /api/competitions, and the ceiling holds. */
    public function testChampionsHistoryPaginatesWithLimitAndCursor(): void
    {
        $template = null;
        for ($i = 1; $i <= 3; $i++) {
            $cup = $this->playedCup(
                $this->em,
                sprintf('Winners %02d FC', $i),
                new \DateTimeImmutable(sprintf('2026-04-%02d 18:00:00', $i)),
                templateId: $template,
            );
            $template ??= $cup->templateId;
        }

        $this->client->request('GET', '/api/competitions/champions?limit=2');
        $pageOne = $this->responseJson();
        $this->assertCount(2, $pageOne['history']);
        $this->assertSame('2', $pageOne['nextCursor']);

        $this->client->request('GET', '/api/competitions/champions?limit=2&cursor=' . $pageOne['nextCursor']);
        $pageTwo = $this->responseJson();
        $this->assertCount(1, $pageTwo['history']);
        $this->assertNull($pageTwo['nextCursor'], 'the last page says so rather than offering an empty one');

        $this->assertSame(
            [],
            array_intersect(array_column($pageOne['history'], 'instanceId'), array_column($pageTwo['history'], 'instanceId')),
            'the pages must not overlap',
        );

        // The endpoint is PUBLIC_ACCESS, so the ceiling cannot be a client's to choose.
        $this->client->request('GET', '/api/competitions/champions?limit=999');
        $this->assertLessThanOrEqual(HallOfFameService::MAX_HISTORY_LIMIT, count($this->responseJson()['history']));
    }

    /**
     * Retiring a template must not erase who won it. `champions[]` drops the template — there
     * is no current holder of a cup nobody can enter — while the history keeps every final it
     * ever had, flagged so a client can label it.
     */
    public function testChampionsHistoryKeepsARetiredTemplatesChampions(): void
    {
        $cup = $this->playedCup($this->em, 'Retired Cup Winners FC', new \DateTimeImmutable('2026-05-02 18:00:00'));

        $template = $this->em->find(CompetitionTemplate::class, $cup->templateId);
        $template->setIsActive(false);
        $this->em->flush();

        $this->client->request('GET', '/api/competitions/champions');
        $body = $this->responseJson();

        $this->assertSame([], $body['champions'], 'a retired cup has no current holder');
        $this->assertCount(1, $body['history'], 'but its champion is still on the record');
        $this->assertSame('Retired Cup Winners FC', $body['history'][0]['champion']['clubName']);
        $this->assertFalse($body['history'][0]['templateIsActive']);
    }

    /**
     * COMPLETED with no completedAt is one admin form save away — the CRUD page offers
     * `status` and `completedAt` independently — and Postgres orders `completed_at DESC`
     * NULLS FIRST, so that row would outrank every real date and be named as the champion.
     */
    public function testChampionsIgnoresACompletedInstanceWithNoCompletedAt(): void
    {
        $older  = $this->playedCup($this->em, 'Older Winners FC', new \DateTimeImmutable('2026-01-01 18:00:00'));
        $newest = $this->playedCup($this->em, 'Newest Winners FC', new \DateTimeImmutable('2026-02-01 18:00:00'), templateId: $older->templateId);
        $undated = $this->playedCup($this->em, 'Undated Winners FC', completedAt: null, templateId: $older->templateId);

        $this->client->request('GET', '/api/competitions/champions');
        $body = $this->responseJson();

        $this->assertSame(
            $newest->instanceId,
            $body['champions'][0]['instanceId'],
            'the holder is the newest DATED cup, not the undated row sorting ahead of it',
        );
        $this->assertNotContains(
            $undated->instanceId,
            array_column($body['history'], 'instanceId'),
            'an instance that cannot be dated is excluded outright, not merely demoted',
        );
        $this->assertCount(2, $body['history']);
    }

    /**
     * A completed instance whose final never produced a winner is still a completed
     * competition. It keeps its row with a null champion rather than being filtered out:
     * dropping rows after LIMIT would return short pages while the cursor advanced by the
     * full page, leaving a hole no client could detect.
     */
    public function testChampionsHistoryKeepsARowWhoseFinalWasNeverSettled(): void
    {
        $unsettled = $this->playedCup($this->em, 'No Winner FC', new \DateTimeImmutable('2026-06-01 18:00:00'), settleFinal: false);

        $this->client->request('GET', '/api/competitions/champions');
        $body = $this->responseJson();

        $this->assertCount(1, $body['history']);
        $this->assertSame($unsettled->instanceId, $body['history'][0]['instanceId']);
        $this->assertNull($body['history'][0]['champion']);
        $this->assertNull($body['history'][0]['runnerUp']);

        // `champions[]` keeps the row too, with a null champion — the instance IS this
        // template's latest completed one, there just is no club to name. That is the
        // behaviour the endpoint already had (the old loop pushed its row before reading the
        // champion out of it), and preserving it exactly is the point of the additive shape.
        $this->assertCount(1, $body['champions']);
        $this->assertSame($unsettled->instanceId, $body['champions'][0]['instanceId']);
        $this->assertNull($body['champions'][0]['champion']);
    }

    // ---------------------------------------------------------------------------------
    // Contract-doc sync
    // ---------------------------------------------------------------------------------

    /**
     * Asserts every key `docs/api/competition-registration-status.md` shows actually exists
     * in the response it claims to describe.
     *
     * This exists because that document drifted three times in one day. Each edit was
     * correct where it was made and left something elsewhere false — at one point it
     * promised `entrant.submissionStatus` from `/resubmit`, an endpoint that had no
     * `entrant` object at all, so a client following it would have read `undefined` on the
     * exact call used to recover a failed entry. Nothing caught that but reading the two
     * side by side, which is not a thing anyone does reliably.
     *
     * It lives in this class rather than its own file purely to reuse the request helpers —
     * `authenticatedRequest()` reboots the kernel per call for the reason its docblock
     * gives, and duplicating that is how two copies of it start disagreeing.
     *
     * **Presence, not values.** The doc's register example says `"submissionStatus":
     * "pending"`, which is right in production and wrong here: the `registration` transport
     * is `sync://` under test, so the queued write runs inside the request and the entrant
     * is already `confirmed` by the time the response is built. Asserting values would
     * therefore fail on a document that is correct. This catches the failure that actually
     * happened — a documented key that does not exist — and deliberately not more.
     */
    public function testTheRegistrationStatusContractMatchesTheRealResponses(): void
    {
        $club     = $this->createClub('Contract FC');
        $instance = $this->createOpenInstance($this->createTemplate(4));
        $this->login($club);

        $payload = json_encode(array_merge(
            $this->validSnapshotPayload((string) $club->getId(), $club->getName()),
            ['clubId' => (string) $club->getId()],
        ));

        $actual = [];

        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/register", $payload);
        $this->assertResponseStatusCodeSame(201);
        $actual['register'] = $this->responseJson();

        $this->authenticatedRequest('GET', "/api/competitions/{$instance->getId()}");
        $this->assertResponseStatusCodeSame(200);
        $actual['viewer'] = $this->responseJson();

        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/resubmit", $payload);
        $this->assertResponseStatusCodeSame(200);
        $actual['resubmit'] = $this->responseJson();

        // Last: it ends the entry, so everything above has to happen first.
        $this->authenticatedRequest('POST', "/api/competitions/{$instance->getId()}/withdraw", $payload);
        $this->assertResponseStatusCodeSame(200);
        $actual['withdraw'] = $this->responseJson();

        $examples = $this->registrationStatusDocExamples();

        // Guards against the quieter failure: a heading renamed or an example deleted, which
        // would otherwise make this test pass by checking nothing at all.
        self::assertSame(
            ['register', 'resubmit', 'viewer', 'withdraw'],
            array_keys($examples),
            'docs/api/competition-registration-status.md should carry exactly one jsonc example per endpoint, plus viewer.snapshot',
        );

        foreach ($examples as $target => $documented) {
            $this->assertDocumentedKeysExist($documented, $actual[$target], '', $target);
        }
    }

    /**
     * Pulls the ```jsonc examples out of the contract doc, keyed by which response each one
     * describes.
     *
     * The blocks are jsonc, not json — comments are what make the document readable — so
     * they are normalised before decoding: line comments dropped, `{ … }` elisions collapsed
     * to `{}`, trailing commas removed, and a fragment starting at a key (the
     * `"viewer": {…}` one) wrapped so it parses as an object.
     *
     * @return array<string, array<string, mixed>>
     */
    private function registrationStatusDocExamples(): array
    {
        $path = \dirname(__DIR__, 3) . '/docs/api/competition-registration-status.md';
        self::assertFileExists($path, 'the contract this test guards has moved or been deleted');

        $heading  = null;
        $inBlock  = false;
        $buffer   = [];
        $examples = [];

        foreach (explode("\n", file_get_contents($path)) as $line) {
            if (str_starts_with($line, '### ')) {
                $heading = $line;
                continue;
            }

            if (str_starts_with(trim($line), '```jsonc')) {
                $inBlock = true;
                $buffer  = [];
                continue;
            }

            if ($inBlock && str_starts_with(trim($line), '```')) {
                $inBlock = false;
                $target  = match (true) {
                    $heading === null                        => null,
                    str_contains($heading, '/register')      => 'register',
                    str_contains($heading, '/resubmit')      => 'resubmit',
                    str_contains($heading, '/withdraw')      => 'withdraw',
                    str_contains($heading, 'viewer.snapshot') => 'viewer',
                    default                                  => null,
                };

                if ($target !== null) {
                    $examples[$target] = $this->decodeJsonc(implode("\n", $buffer), $heading);
                }
                continue;
            }

            if ($inBlock) {
                $buffer[] = $line;
            }
        }

        ksort($examples);

        return $examples;
    }

    /** @return array<string, mixed> */
    private function decodeJsonc(string $block, string $heading): array
    {
        // Only strip `//` when it opens a comment rather than sitting inside a string — no
        // example carries a URL today, but one will eventually and silently losing half a
        // line would be a confusing way to find out.
        $block = preg_replace('~(^|\s)//.*$~m', '', $block);
        // `{ … }` marks "the rest of this object, unchanged" — an empty object asserts the
        // key exists without claiming anything about what is inside it.
        $block = preg_replace('~\{\s*…\s*\}~u', '{}', $block);
        $block = preg_replace('~,(\s*[}\]])~', '$1', $block);
        $block = trim($block);

        // The viewer example starts at a key rather than a brace, because it is a fragment of
        // a larger document.
        if (!str_starts_with($block, '{')) {
            $block = '{' . rtrim($block, ',') . '}';
        }

        $decoded = json_decode($block, true);
        self::assertIsArray(
            $decoded,
            sprintf('the jsonc example under "%s" does not parse: %s', trim($heading), json_last_error_msg()),
        );

        return $decoded;
    }

    /**
     * Every key the doc shows must exist in the real response. Extra real keys are fine —
     * the examples are explicitly abbreviated to the fields the document is about.
     *
     * @param array<string, mixed> $documented
     * @param array<string, mixed> $actual
     */
    private function assertDocumentedKeysExist(array $documented, array $actual, string $path, string $target): void
    {
        foreach ($documented as $key => $value) {
            $here = $path === '' ? (string) $key : $path . '.' . $key;

            self::assertArrayHasKey($key, $actual, sprintf(
                'docs/api/competition-registration-status.md documents `%s` on the %s response, but the API does not return it. '
                . 'Either the endpoint changed and the doc was not updated, or the doc describes a field that never existed.',
                $here,
                $target,
            ));

            if (is_array($value) && $value !== [] && is_array($actual[$key])) {
                $this->assertDocumentedKeysExist($value, $actual[$key], $here, $target);
            }
        }
    }
}
