<?php

declare(strict_types=1);

namespace App\Tests\Service\Competition;

use App\Entity\Club;
use App\Entity\Competition\ActiveCompetition;
use App\Entity\Competition\CompetitionTemplate;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\Competition\CompetitionDuration;
use App\Enum\DevicePlatform;
use App\Message\ResolveLastPlacesAudienceForPushMessage;
use App\Message\SendPushNotificationMessage;
use App\MessageHandler\ResolveLastPlacesAudienceForPushMessageHandler;
use App\Service\Competition\LastPlacesNudgeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\UuidV7;

/** The "last places" push: which cup, how often, and who hears about it. */
class LastPlacesNudgeTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private LastPlacesNudgeService $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em      = self::getContainer()->get(EntityManagerInterface::class);
        $this->service = self::getContainer()->get(LastPlacesNudgeService::class);
        $this->em->getConnection()->executeStatement(
            'TRUNCATE competition_entrant, active_competition, competition_template, user_device CASCADE',
        );
    }

    private function club(?User $owner = null, bool $device = true): Club
    {
        if ($owner === null) {
            $owner = new User('last-places-' . uniqid('', true) . '@example.com');
            $owner->setPassword('x');
            $owner->setRoles([User::ROLE_CLUB]);
            $this->em->persist($owner);
            if ($device) {
                $this->em->persist(new UserDevice($owner, 'token-' . uniqid('', true), DevicePlatform::ANDROID));
            }
        }
        $club = new Club('Last Places FC ' . uniqid('', true), $owner);
        $this->em->persist($club);
        $this->em->flush();

        return $club;
    }

    private function cup(int $capacity, int $entered, int $feePence = 0): ActiveCompetition
    {
        $template = new CompetitionTemplate('Nudge Cup', 'nudge-cup-' . uniqid('', true), $capacity, CompetitionDuration::ONE_DAY);
        $template->setEntryFeePerRound($feePence);
        $this->em->persist($template);
        $cup = new ActiveCompetition($template);
        $this->em->persist($cup);
        $this->em->flush();
        for ($i = 0; $i < $entered; $i++) {
            $this->enter($cup, $this->club(device: false));
        }

        return $cup;
    }

    private function enter(ActiveCompetition $cup, Club $club, string $status = 'registered'): void
    {
        $this->em->getConnection()->insert('competition_entrant', [
            'id'                    => (new UuidV7())->toRfc4122(),
            'active_competition_id' => $cup->getId()->toRfc4122(),
            'club_id'               => $club->getId()->toRfc4122(),
            'seed'                  => 0,
            'status'                => $status,
            'club_display_json'     => '{}',
            'squad_player_count'    => 11,
            'snapshot_version'      => 1,
            'registered_at'         => '2026-12-31 10:00:00',
            'squad_state'           => 'stored',
        ]);
    }

    /** @return list<SendPushNotificationMessage> */
    private function pushesFor(ActiveCompetition $cup): array
    {
        $before  = count($this->sent());
        $handler = self::getContainer()->get(ResolveLastPlacesAudienceForPushMessageHandler::class);
        $handler(new ResolveLastPlacesAudienceForPushMessage((string) $cup->getId()));

        return array_slice($this->sent(), $before);
    }

    /** @return list<SendPushNotificationMessage> */
    private function sent(): array
    {
        $out = [];
        foreach (self::getContainer()->get('messenger.transport.async')->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof SendPushNotificationMessage) {
                $out[] = $envelope->getMessage();
            }
        }

        return $out;
    }

    public function testOnlyACupWithOneOrTwoPlacesLeftIsNudged(): void
    {
        $this->cup(4, 0);
        $this->cup(8, 5);
        $this->cup(4, 4);
        $now = new \DateTimeImmutable('2026-12-31 12:00:00');
        $this->assertNull($this->service->nudgeDue($now));

        $two = $this->cup(8, 6);
        $this->assertSame((string) $two->getId(), $this->service->nudgeDue($now));
    }

    public function testAWithdrawnEntryLeavesItsPlaceOpen(): void
    {
        $cup = $this->cup(4, 1);
        $this->enter($cup, $this->club(), 'withdrawn');
        $this->assertNull($this->service->nudgeDue(new \DateTimeImmutable('2026-12-31 12:00:00')));
    }

    public function testEachCupIsNudgedOnceAndCupsAreSpacedOut(): void
    {
        $two = $this->cup(4, 2);
        $one = $this->cup(4, 3);
        $now = new \DateTimeImmutable('2026-12-31 12:00:00');

        $this->assertSame((string) $one->getId(), $this->service->nudgeDue($now), 'Fewest places first.');
        $this->assertNull($this->service->nudgeDue($now->modify('+10 minutes')), 'The second cup waits its turn.');
        $this->assertSame((string) $two->getId(), $this->service->nudgeDue($now->modify('+22 hours')));
        $this->assertNull($this->service->nudgeDue($now->modify('+3 days')), 'Neither is sent twice.');
    }

    public function testNothingIsSentAtNight(): void
    {
        $cup = $this->cup(4, 3);
        $this->assertNull($this->service->nudgeDue(new \DateTimeImmutable('2027-01-01 01:00:00')));
        $this->assertNull($this->service->nudgeDue(new \DateTimeImmutable('2027-01-01 20:00:00')));
        $this->assertSame((string) $cup->getId(), $this->service->nudgeDue(new \DateTimeImmutable('2027-01-02 10:00:00')));
    }

    public function testOnlyOwnersWhoCouldStillEnterAreTold(): void
    {
        $cup     = $this->cup(8, 3);
        $entered = $this->club();
        $this->enter($cup, $entered);
        // A second club of the same owner does not bring them back in: one club per owner.
        $this->club($entered->getUser());
        $this->enter($cup, $this->club());
        $this->enter($cup, $this->club());
        $this->enter($cup, $this->club(), 'withdrawn');
        $free = $this->club();
        $this->club(device: false);

        $pushes = $this->pushesFor($cup);

        $this->assertCount(1, $pushes);
        $this->assertSame([(string) $free->getUser()->getId()], $pushes[0]->userIds);
        $this->assertSame('Two places left!', $pushes[0]->title);
        $this->assertSame(['type' => 'LAST_PLACES', 'competitionId' => (string) $cup->getId(), 'placesLeft' => '2'], $pushes[0]->data);
    }

    public function testAnOwnerWhoCannotAffordTheFeeIsNotTold(): void
    {
        $cup = $this->cup(4, 3, 100_000);
        $this->club();
        $this->assertSame([], $this->pushesFor($cup));

        $rich = $this->club();
        $this->em->getConnection()->executeStatement(
            'UPDATE club SET balance = 100000 WHERE id = :id',
            ['id' => $rich->getId()->toRfc4122()],
        );
        $this->em->clear();
        $pushes = $this->pushesFor($cup);
        $this->assertCount(1, $pushes);
        $this->assertSame([(string) $rich->getUser()->getId()], $pushes[0]->userIds);
        $this->assertSame('Last place left!', $pushes[0]->title);
    }

    public function testACupThatFilledWhileQueuedIsSkipped(): void
    {
        $cup = $this->cup(4, 4);
        $this->club();
        $this->assertSame([], $this->pushesFor($cup));
    }
}
