<?php

declare(strict_types=1);

namespace App\Tests\Service\Competition;

use App\Entity\Club;
use App\Entity\Competition\ActiveCompetition;
use App\Entity\Competition\CompetitionEntrant;
use App\Entity\Competition\CompetitionFixture;
use App\Entity\Competition\CompetitionTemplate;
use App\Entity\InboxMessage;
use App\Entity\User;
use App\Enum\Competition\CompetitionDuration;
use App\Enum\Competition\CompetitionEntrantStatus;
use App\Enum\Competition\CompetitionFixtureStatus;
use App\Repository\Competition\CompetitionEntrantRepository;
use App\Repository\Competition\CompetitionFixtureRepository;
use App\Repository\Competition\CompetitionRoundRepository;
use App\Service\Club\ClubScrubService;
use App\Service\Competition\CompetitionDrawService;
use App\Service\Competition\CompetitionLockService;
use App\Service\Competition\CompetitionResultsService;
use App\Tests\Support\EntrantFixtureTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A club that is sold (or otherwise removed) while entered in a tournament (Courtney, 2026-12-05).
 *
 *  - Not started yet: the entry goes and the slot opens again.
 *  - Under way: the entry stays (club-less) and its next tie is a walkover for the opponent,
 *    with no match played and no prize to the removed club.
 */
class SoldClubForfeitTest extends KernelTestCase
{
    use EntrantFixtureTrait;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->executeStatement(
            'TRUNCATE competition_entrant, competition_fixture, competition_result, competition_round,
                      active_competition, competition_template, entrant_reward_claim, inbox_message CASCADE',
        );
    }

    public function testARemovedClubLeavesARegisteringCompetitionAndItsSlotReopens(): void
    {
        $competition = $this->competition(4);
        $sold        = $this->enter($competition, 'Pitlochry Hotspur');
        $this->enter($competition, 'Stays FC');
        $this->em->flush();

        $counts = self::getContainer()->get(ClubScrubService::class)->scrub($sold);
        $this->em->clear();

        self::assertSame(1, $counts['competition_entrant']);
        self::assertSame(0, $counts['competition_entrant_forfeited']);

        $competition = $this->em->getRepository(ActiveCompetition::class)->find($competition->getId());
        self::assertSame(1, self::getContainer()->get(CompetitionEntrantRepository::class)->countForCompetition($competition));
    }

    public function testARemovedClubInARunningCompetitionLosesItsNextTieByWalkover(): void
    {
        $competition = $this->competition(4);
        $sold        = $this->enter($competition, 'Sold FC');
        $others      = [$this->enter($competition, 'Club B'), $this->enter($competition, 'Club C'), $this->enter($competition, 'Club D')];
        $this->em->flush();

        self::getContainer()->get(CompetitionLockService::class)->lock($competition);
        $this->em->flush();
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->findByCompetitionOrderedByIndex($competition)[0];
        self::getContainer()->get(CompetitionDrawService::class)->forceDrawRound($round);

        $counts = self::getContainer()->get(ClubScrubService::class)->scrub($sold);
        self::assertSame(0, $counts['competition_entrant']);
        self::assertSame(1, $counts['competition_entrant_forfeited']);
        $this->em->clear();

        $fixture = null;
        foreach (self::getContainer()->get(CompetitionFixtureRepository::class)->findAll() as $f) {
            if ($f->getHomeEntrant()?->getClub() === null || $f->getAwayEntrant()?->getClub() === null) {
                $fixture = $f;
            }
        }
        self::assertInstanceOf(CompetitionFixture::class, $fixture, 'the sold club is still drawn in the bracket');

        $result = self::getContainer()->get(CompetitionResultsService::class)->forceResolveFixture($fixture);
        self::assertNull($result, 'a walkover plays no match, so there is no result row');

        $this->em->clear();
        $fixture = $this->em->getRepository(CompetitionFixture::class)->find($fixture->getId());
        self::assertSame(CompetitionFixtureStatus::BYE, $fixture->getStatus());
        $opponent = $fixture->getWinnerEntrant()?->getClub();
        self::assertNotNull($opponent, 'the club that still exists goes through');

        $loser = $fixture->getHomeEntrant() === $fixture->getWinnerEntrant() ? $fixture->getAwayEntrant() : $fixture->getHomeEntrant();
        self::assertNull($loser?->getClub());
        self::assertSame('Sold FC', $loser->getDisplayName(), 'the bracket still names the club that withdrew');
        self::assertSame(CompetitionEntrantStatus::ELIMINATED, $loser->getStatus());

        $mail = $this->em->getRepository(InboxMessage::class)->findBy(['club' => $opponent->getId()]);
        $subjects = array_map(static fn (InboxMessage $m) => $m->getSubject(), $mail);
        self::assertNotEmpty(array_filter($subjects, static fn (string $s) => str_contains($s, 'Walkover')), implode(' | ', $subjects));
    }

    private function competition(int $capacity): ActiveCompetition
    {
        $template = new CompetitionTemplate('Forfeit Cup', 'forfeit-cup-' . uniqid('', true), $capacity, CompetitionDuration::TEN_HOURS);
        $template->setVictorPrize(100_000);
        $this->em->persist($template);
        $competition = new ActiveCompetition($template);
        $this->em->persist($competition);

        return $competition;
    }

    private function enter(ActiveCompetition $competition, string $name): Club
    {
        $user = new User('forfeit-' . uniqid('', true) . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $club = new Club($name, $user);
        $this->em->persist($user);
        $this->em->persist($club);

        $this->makeEntrantFromEnvelope($this->em, $competition, $club, 0, [
            'club'    => ['id' => (string) $club->getId(), 'name' => $name],
            'players' => [['id' => 'p1', 'position' => 'MID', 'currentAbility' => 10]],
        ]);

        return $club;
    }
}
