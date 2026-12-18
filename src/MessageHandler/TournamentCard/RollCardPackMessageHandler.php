<?php

declare(strict_types=1);

namespace App\MessageHandler\TournamentCard;

use App\Entity\TournamentCard\CardPack;
use App\Message\TournamentCard\RollCardPackMessage;
use App\Repository\TournamentCard\CardPackRepository;
use App\Service\TournamentCard\CardPackService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Rolls one pack's cards. A missing or already-rolled pack is a no-op, so duplicates and
 * redeliveries are free; a failure reaches Messenger and the `failed` transport, and the
 * replay is safe because roll() only acts on a QUEUED pack and is seeded from its id.
 */
#[AsMessageHandler]
final class RollCardPackMessageHandler
{
    public function __construct(
        private readonly CardPackRepository $packRepository,
        private readonly CardPackService $packService,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(RollCardPackMessage $message): void
    {
        $pack = $this->packRepository->find($message->packId);
        if (!$pack instanceof CardPack) {
            $this->logger->info('[cards] roll message for a pack that no longer exists', ['packId' => $message->packId]);

            return;
        }

        $this->packService->roll($pack);
    }
}
