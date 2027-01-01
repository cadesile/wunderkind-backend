<?php

declare(strict_types=1);

namespace App\Service\Competition;

use App\Enum\Competition\ActiveCompetitionStatus;
use App\Enum\Competition\CompetitionEntrantStatus;
use App\Message\ResolveLastPlacesAudienceForPushMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Tells owners a cup is about to fill (Courtney, 2026-12-31): one push per cup, when one or two
 * places are left, to owners who could enter it and have not. In the app the Personal Assistant
 * makes the same case after a week advance.
 *
 * Driven by the provisioning cron rather than by the registration itself, so the spacing below can
 * hold a cup back and send it later, and a cup that was already nearly full is picked up too.
 */
class LastPlacesNudgeService
{
    public const MAX_PLACES_LEFT = 2;

    /** At most one of these pushes in this time, across all cups, so nobody gets several in a day. */
    public const HOURS_BETWEEN_PUSHES = 20;

    /** Sent only in the daytime, London time: from this hour, and before the second. */
    private const SEND_FROM_HOUR = 10;
    private const SEND_UNTIL_HOUR = 20;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $messageBus,
    ) {}

    /** @return string|null Id of the cup a push was queued for, if any. */
    public function nudgeDue(\DateTimeImmutable $now): ?string
    {
        $hour = (int) $now->setTimezone(new \DateTimeZone('Europe/London'))->format('G');
        if ($hour < self::SEND_FROM_HOUR || $hour >= self::SEND_UNTIL_HOUR) {
            return null; // Nothing is claimed, so the cup is picked up in the morning.
        }

        $connection = $this->em->getConnection();

        // Fewest places left first, then the cup that has waited longest.
        $id = $connection->fetchOne(
            <<<'SQL'
            SELECT a.id
            FROM active_competition a
            INNER JOIN competition_entrant e ON e.active_competition_id = a.id AND e.status <> :withdrawn
            WHERE a.status = :registering
              AND a.last_places_push_at IS NULL
              AND NOT EXISTS (SELECT 1 FROM active_competition recent WHERE recent.last_places_push_at > :since)
            GROUP BY a.id, a.entrant_capacity, a.registration_opened_at
            HAVING a.entrant_capacity - COUNT(e.id) BETWEEN 1 AND :maxLeft
            ORDER BY a.entrant_capacity - COUNT(e.id), a.registration_opened_at
            LIMIT 1
            SQL,
            [
                'withdrawn'   => CompetitionEntrantStatus::WITHDRAWN->value,
                'registering' => ActiveCompetitionStatus::REGISTERING->value,
                'since'       => $now->modify(sprintf('-%d hours', self::HOURS_BETWEEN_PUSHES))->format('Y-m-d H:i:s'),
                'maxLeft'     => self::MAX_PLACES_LEFT,
            ],
        );
        if ($id === false) {
            return null;
        }

        // Atomic claim, the same idiom as CompetitionRoundReminderService: overlapping ticks
        // cannot both send this cup's push.
        $claimed = $connection->executeStatement(
            'UPDATE active_competition SET last_places_push_at = :now WHERE id = :id AND last_places_push_at IS NULL',
            ['now' => $now->format('Y-m-d H:i:s'), 'id' => $id],
        );
        if ($claimed === 0) {
            return null;
        }

        $this->messageBus->dispatch(new ResolveLastPlacesAudienceForPushMessage((string) $id));

        return (string) $id;
    }
}
