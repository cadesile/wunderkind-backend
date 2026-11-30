<?php

declare(strict_types=1);

namespace App\MessageHandler\Club;

use App\Entity\Admin;
use App\Entity\Club\ClubSale;
use App\Entity\User;
use App\Enum\Club\ClubSaleStatus;
use App\Enum\MessageDisplayType;
use App\Message\Club\NotifyOwnerAfterSalesMessage;
use App\Repository\Club\ClubSaleRepository;
use App\Service\Notification\OwnerNoticeService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Sends the bulk "Sell clubs + notify" notice to one owner, after their sales have completed.
 *
 * Anything that means the notice would be WRONG (a sale failed, a placeholder could not be
 * filled, sales still pending after ~an hour of re-checks) is thrown as Unrecoverable, so it lands
 * once in `messenger:failed:show` instead of being retried, and nothing half-filled is sent.
 */
#[AsMessageHandler]
final class NotifyOwnerAfterSalesMessageHandler
{
    /** Re-checks while sales are still queued: one a minute for an hour. */
    public const MAX_ATTEMPTS = 60;
    private const RETRY_DELAY_MS = 60_000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClubSaleRepository $saleRepository,
        private readonly OwnerNoticeService $notices,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(NotifyOwnerAfterSalesMessage $message): void
    {
        $user = $this->em->find(User::class, $message->userId);

        if (!$user instanceof User) {
            $this->logger->info('[club-sale-notify] user no longer exists; nothing sent', ['userId' => $message->userId]);

            return;
        }

        foreach ($message->saleIds as $saleId) {
            $sale = $this->saleRepository->find($saleId);

            if (!$sale instanceof ClubSale) {
                throw new UnrecoverableMessageHandlingException(sprintf('Sale %s for %s is missing; notice not sent.', $saleId, $user->getEmail()));
            }

            // Re-read, not the identity-map copy: the sale may have completed in another process.
            $this->em->refresh($sale);

            if ($sale->getStatus() === ClubSaleStatus::FAILED) {
                throw new UnrecoverableMessageHandlingException(sprintf('Sale %s (%s) failed; notice to %s not sent.', $saleId, $sale->getClubName(), $user->getEmail()));
            }

            if ($sale->getStatus() === ClubSaleStatus::PENDING) {
                if ($message->attempt >= self::MAX_ATTEMPTS) {
                    throw new UnrecoverableMessageHandlingException(sprintf('Sale %s still pending after %d checks; notice to %s not sent.', $saleId, $message->attempt, $user->getEmail()));
                }

                $this->bus->dispatch($message->nextAttempt(), [new DelayStamp(self::RETRY_DELAY_MS)]);

                return;
            }
        }

        $subject  = $this->notices->fillFor($user, $message->subject);
        $body     = $this->notices->fillFor($user, $message->body);
        $pushBody = $this->notices->fillFor($user, $message->pushBody);

        $unfilled = $this->notices->unfilledPlaceholders($subject, $body, $message->sendPush ? $pushBody : '');

        if ($unfilled !== []) {
            throw new UnrecoverableMessageHandlingException(sprintf('Could not fill %s for %s; notice not sent.', implode(', ', $unfilled), $user->getEmail()));
        }

        $admin = $message->adminId !== null ? $this->em->find(Admin::class, $message->adminId) : null;

        if ($message->sendEmail) {
            $this->notices->sendEmail($user, $subject, $body);
        }

        if ($message->sendDevice) {
            $this->notices->sendDeviceMessage(
                $user,
                $subject,
                $body,
                MessageDisplayType::tryFrom($message->displayType) ?? MessageDisplayType::MODAL_BLOCKING,
                $message->sendPush,
                $pushBody,
                $admin instanceof Admin ? $admin : null,
            );
        }

        $this->logger->info('[club-sale-notify] notice sent', [
            'userId' => $message->userId,
            'sales'  => count($message->saleIds),
            'email'  => $message->sendEmail,
            'device' => $message->sendDevice,
            'push'   => $message->sendPush,
        ]);
    }
}
