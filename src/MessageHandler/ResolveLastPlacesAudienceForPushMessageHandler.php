<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Enum\Competition\ActiveCompetitionStatus;
use App\Message\ResolveLastPlacesAudienceForPushMessage;
use App\Repository\ClubRepository;
use App\Repository\Competition\ActiveCompetitionRepository;
use App\Repository\Competition\CompetitionEntrantRepository;
use App\Repository\UserDeviceRepository;
use App\Service\Competition\EligibilityEvaluator;
use App\Service\Competition\LastPlacesNudgeService;
use App\Service\Notification\PushNotificationService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Who hears that a cup has one or two places left: owners with a device and at least one club
 * that could register now (tier, reputation and entry fee included). Owners already in the cup are
 * left out, and so are owners who withdrew from it: they have made their choice.
 */
#[AsMessageHandler]
class ResolveLastPlacesAudienceForPushMessageHandler
{
    /** Users per SendPushNotificationMessage dispatch: keeps any one message small. */
    private const CHUNK_SIZE = 200;

    public function __construct(
        private readonly ActiveCompetitionRepository $activeCompetitionRepository,
        private readonly CompetitionEntrantRepository $entrantRepository,
        private readonly UserDeviceRepository $deviceRepository,
        private readonly ClubRepository $clubRepository,
        private readonly EligibilityEvaluator $eligibilityEvaluator,
        private readonly PushNotificationService $pushNotificationService,
    ) {}

    /** @return int Resolved recipient count, surfaced by NotificationLoggingSubscriber via HandledStamp. */
    public function __invoke(ResolveLastPlacesAudienceForPushMessage $message): int
    {
        $cup = $this->activeCompetitionRepository->find($message->activeCompetitionId);
        if ($cup === null || $cup->getStatus() !== ActiveCompetitionStatus::REGISTERING) {
            return 0;
        }

        // Counted again here: the cup may have filled, or lost an entrant, while this was queued.
        $left = $cup->getEntrantCapacity() - $this->entrantRepository->countForCompetition($cup);
        if ($left < 1 || $left > LastPlacesNudgeService::MAX_PLACES_LEFT) {
            return 0;
        }

        $already = [];
        foreach ($this->entrantRepository->findBy(['activeCompetition' => $cup]) as $entrant) {
            if ($entrant->getClub() !== null) {
                $already[(string) $entrant->getClub()->getUser()->getId()] = true;
            }
        }

        $template = $cup->getTemplate();
        $userIds  = [];
        foreach ($this->deviceRepository->findDistinctUsersWithDevice() as $user) {
            $userId = (string) $user->getId();
            if (isset($already[$userId])) {
                continue;
            }
            foreach ($this->clubRepository->findAllByUser($user) as $club) {
                if ($this->eligibilityEvaluator->evaluate($template, $club)->eligible) {
                    $userIds[$userId] = $userId;
                    break;
                }
            }
        }

        foreach (array_chunk(array_values($userIds), self::CHUNK_SIZE) as $chunk) {
            $this->pushNotificationService->notifyUsers(
                $chunk,
                $left === 1 ? 'Last place left!' : 'Two places left!',
                sprintf(
                    $left === 1 ? 'The %s starts as soon as one more club enters.' : 'The %s starts as soon as two more clubs enter.',
                    // "The The Open" reads badly when a cup's own name has the article.
                    preg_replace('/^the\s+/i', '', $template->getName()),
                ),
                [
                    'type'          => 'LAST_PLACES',
                    'competitionId' => (string) $cup->getId(),
                    'placesLeft'    => $left,
                ],
            );
        }

        return count($userIds);
    }
}
