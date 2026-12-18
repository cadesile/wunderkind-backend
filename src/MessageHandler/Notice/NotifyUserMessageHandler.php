<?php

declare(strict_types=1);

namespace App\MessageHandler\Notice;

use App\Entity\Admin;
use App\Entity\User;
use App\Enum\MessageDisplayType;
use App\Message\Notice\NotifyUserMessage;
use App\Service\Notification\OwnerNoticeService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends one account its copy of a bulk notice (see NotifyUserMessage). [OWNER_NAME] falls back
 * to "Chairman" for an account without a profile name; any other placeholder still unfilled
 * stops this account's copy rather than sending brackets to a player.
 *
 * Email is skipped for guest and spoof accounts: their addresses are made up, so a send would
 * only bounce. They still get the device message and push.
 */
#[AsMessageHandler]
final class NotifyUserMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OwnerNoticeService $notices,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(NotifyUserMessage $message): void
    {
        $user = $this->em->find(User::class, $message->userId);

        if (!$user instanceof User) {
            $this->logger->info('[version-notify] user no longer exists; nothing sent', ['userId' => $message->userId]);

            return;
        }

        $fill = fn (string $t): string => str_replace('[OWNER_NAME]', 'Chairman', $this->notices->fillFor($user, $t));

        $subject  = $fill($message->subject);
        $body     = $fill($message->body);
        $pushBody = $fill($message->pushBody);

        $unfilled = $this->notices->unfilledPlaceholders($subject, $body, $message->sendPush ? $pushBody : '');
        if ($unfilled !== []) {
            throw new UnrecoverableMessageHandlingException(sprintf('Could not fill %s for %s; notice not sent.', implode(', ', $unfilled), $user->getEmail()));
        }

        $emailed = false;
        if ($message->sendEmail && !User::isGuestEmail($user->getEmail()) && !User::isSpoofEmail($user->getEmail())) {
            $this->notices->sendEmail($user, $subject, $body);
            $emailed = true;
        }

        if ($message->sendDevice) {
            $admin = $message->adminId !== null ? $this->em->find(Admin::class, $message->adminId) : null;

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

        $this->logger->info('[version-notify] notice sent', [
            'userId'     => $message->userId,
            'appVersion' => $user->getLastAppVersion(),
            'email'      => $emailed,
            'device'     => $message->sendDevice,
            'push'       => $message->sendPush,
        ]);
    }
}
