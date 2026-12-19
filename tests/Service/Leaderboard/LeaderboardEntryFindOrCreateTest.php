<?php

declare(strict_types=1);

namespace App\Tests\Service\Leaderboard;

use App\Entity\Club;
use App\Entity\LeaderboardEntry;
use App\Entity\User;
use App\Enum\LeaderboardCategory;
use App\Repository\LeaderboardEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\UuidV7;

/**
 * Two requests rebuilding the same board at once must not 500 (Sentry
 * WUNDERKIND-BACKEND-Z/G: unique violation on uq_leaderboard_club_category_period).
 *
 * The old findOrCreate() persisted a new entity and left the INSERT to a later flush(), so
 * two requests that both saw "no row" both inserted and the second flush failed. The fix
 * writes the row at once with ON CONFLICT DO NOTHING, so the database settles the race.
 */
class LeaderboardEntryFindOrCreateTest extends KernelTestCase
{
    private const CATEGORY = LeaderboardCategory::CLUB_REPUTATION;
    private const PERIOD   = '2017-M03';

    private EntityManagerInterface $em;
    private LeaderboardEntryRepository $repository;

    /** @var object[] */
    private array $cleanup = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em         = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(LeaderboardEntryRepository::class);
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        foreach (array_reverse($this->cleanup) as $entity) {
            if ($entity instanceof Club) {
                $this->em->getConnection()->executeStatement(
                    'DELETE FROM leaderboard_entry WHERE club_id = :id',
                    ['id' => $entity->getId()->toRfc4122()],
                );
            }
            $managed = $this->em->find($entity::class, $entity->getId());
            if ($managed !== null) {
                $this->em->remove($managed);
            }
            $this->em->flush();
        }
        $this->cleanup = [];
        parent::tearDown();
    }

    public function testANewRowIsWrittenStraightAwayNotLeftForALaterFlush(): void
    {
        $club = $this->persistClub();

        $entry = $this->repository->findOrCreate($club, self::CATEGORY, self::PERIOD);

        self::assertSame(1, $this->rowCount($club), 'the row exists before any flush, so a second request finds it');
        self::assertSame(0, $entry->getScore());
        self::assertFalse($entry->hasBaseline(), 'a new row must still take its baseline on first sight');

        $entry->observeCumulative(70);
        $this->em->flush();
        $this->em->refresh($entry);

        self::assertSame(70, $entry->getCumulativeScore());
        self::assertSame(1, $this->rowCount($club));
    }

    /**
     * The losing side of the race: another request committed the row after this request's
     * EntityManager last looked. findOrCreate() must hand back that row, and the flush that
     * follows must not try to insert a second one.
     */
    public function testARowAnotherRequestCommittedIsReusedAndTheFlushDoesNotConflict(): void
    {
        $club = $this->persistClub();

        $otherId = new UuidV7();
        $this->em->getConnection()->executeStatement(
            'INSERT INTO leaderboard_entry (id, club_id, category, period, score, updated_at)
             VALUES (:id, :club, :category, :period, 5, NOW())',
            [
                'id'       => $otherId->toRfc4122(),
                'club'     => $club->getId()->toRfc4122(),
                'category' => self::CATEGORY->value,
                'period'   => self::PERIOD,
            ],
        );

        $entry = $this->repository->findOrCreate($club, self::CATEGORY, self::PERIOD);
        $entry->observeCumulative(90);
        $this->em->flush();

        self::assertSame($otherId->toRfc4122(), $entry->getId()->toRfc4122());
        self::assertSame(1, $this->rowCount($club));
    }

    public function testCallingTwiceInOneRequestGivesTheSameRow(): void
    {
        $club = $this->persistClub();

        $first  = $this->repository->findOrCreate($club, self::CATEGORY, self::PERIOD);
        $second = $this->repository->findOrCreate($club, self::CATEGORY, self::PERIOD);
        $this->em->flush();

        self::assertSame($first, $second);
        self::assertSame(1, $this->rowCount($club));
    }

    private function rowCount(Club $club): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM leaderboard_entry WHERE club_id = :club AND category = :category AND period = :period',
            ['club' => $club->getId()->toRfc4122(), 'category' => self::CATEGORY->value, 'period' => self::PERIOD],
        );
    }

    private function persistClub(): Club
    {
        $user = new User(bin2hex(random_bytes(8)) . '@findorcreate.test');
        $user->setPassword('x');
        $this->em->persist($user);

        $club = new Club('Race Test FC ' . bin2hex(random_bytes(3)), $user);
        $this->em->persist($club);
        $this->em->flush();

        $this->cleanup[] = $user;
        $this->cleanup[] = $club;

        return $club;
    }
}
