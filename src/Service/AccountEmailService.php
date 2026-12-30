<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Club;
use App\Entity\EmailVerification;
use App\Entity\User;
use App\Enum\VerificationPurpose;
use App\Repository\EmailVerificationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Changes the email an account logs in with (Courtney, 2026-12-30). Two uses, one flow:
 *  - a guest registers: the guest login is replaced by the player's own email and password;
 *  - a registered player changes their email: they confirm with their current password, which stays.
 *
 * The User row is kept: same id, so clubs, ledger, plots, cards, messages and the app's saves
 * (tagged with that id) all stay attached. Only the login changes. "Guest" is read from the email domain everywhere, so
 * admin filters, stats, emails and web deletion treat a guest as registered from then on.
 *
 * Two steps. request() emails a code and changes nothing on the account; confirm() switches the
 * login. A mistyped address therefore can never lock a player out.
 */
class AccountEmailService
{
    public const MIN_PASSWORD_LENGTH = 8;
    /** Codes one account may ask for in an hour: each one emails an address of the caller's choosing. */
    public const MAX_CODES_PER_HOUR = 6;
    private const RESEND_AFTER_SECONDS = 60;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EmailVerificationService $verificationService,
        private readonly EmailVerificationRepository $verificationRepo,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param string $password a guest's new password, or a registered player's current one
     *
     * @return 'ok'|'invalid_email'|'same_email'|'password_too_short'|'wrong_password'|'email_taken'|'rate_limited'
     */
    public function request(User $user, string $email, string $password): string
    {
        $email   = trim(strtolower($email));
        $isGuest = User::isGuestEmail($user->getEmail());

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || \strlen($email) > 180 || User::isGuestEmail($email) || User::isSpoofEmail($email)) {
            return 'invalid_email';
        }
        if ($isGuest && \strlen($password) < self::MIN_PASSWORD_LENGTH) {
            return 'password_too_short';
        }
        if (!$isGuest && !$this->hasher->isPasswordValid($user, $password)) {
            return 'wrong_password';
        }
        if ($email === $user->getEmail()) {
            return 'same_email';
        }
        if ($this->isTaken($email)) {
            return 'email_taken';
        }
        // A different address goes straight out, so a typo can be corrected without waiting.
        $active = $this->verificationRepo->findActiveForUser($user, VerificationPurpose::EMAIL_CHANGE);
        if ($this->isOverHourlyLimit($user) || ($active?->getPendingEmail() === $email && $this->isRecent($active))) {
            return 'rate_limited';
        }

        $this->verificationService->sendEmailChangeCode($user, $email, $isGuest ? $this->hasher->hashPassword($user, $password) : null);

        return 'ok';
    }

    /** @return 'ok'|'nothing_pending'|'rate_limited' */
    public function resend(User $user): string
    {
        $latest = $this->verificationRepo->findLatestUnverifiedForUser($user, VerificationPurpose::EMAIL_CHANGE);
        if ($latest?->getPendingEmail() === null || $latest->getPendingEmail() === $user->getEmail()) {
            return 'nothing_pending';
        }
        if ($this->isRecent($latest) || $this->isOverHourlyLimit($user)) {
            return 'rate_limited';
        }

        $this->verificationService->sendEmailChangeCode($user, $latest->getPendingEmail(), $latest->getPendingPasswordHash());

        return 'ok';
    }

    /**
     * Checks the code and switches the login. Sending the code that was already used answers `ok`,
     * so a client that lost the first answer can simply ask again.
     *
     * @return 'ok'|'invalid'|'expired'|'max_attempts'|'email_taken'
     */
    public function confirm(User $user, string $code): string
    {
        if ($this->verificationRepo->wasEmailChangedWith($user, $code)) {
            return 'ok';
        }

        // Re-checked: someone may have registered the address since the code was sent.
        $pending = $this->verificationRepo->findActiveForUser($user, VerificationPurpose::EMAIL_CHANGE)?->getPendingEmail();
        if ($pending !== null && $this->isTaken($pending)) {
            return 'email_taken';
        }

        $oldEmail = $user->getEmail();

        try {
            $result = $this->em->wrapInTransaction(
                fn (): string => $this->verificationService->verifyEmailChangeCode($user, $code, $this->applyPendingLogin(...)),
            );
        } catch (UniqueConstraintViolationException) {
            // Two accounts taking one address at the same moment: the other one won.
            $this->logger->info('An email change lost a race for its address.', ['userId' => (string) $user->getId()]);

            return 'email_taken';
        }

        if ($result === 'ok' && !User::isGuestEmail($oldEmail)) {
            try {
                $this->verificationService->sendEmailChangedNotice($oldEmail);
            } catch (\Throwable $e) {
                // The change itself is done and committed; a mail failure must not report it as failed.
                $this->logger->error('Could not send the email-changed notice.', ['userId' => (string) $user->getId(), 'exception' => $e]);
            }
        }

        return $result;
    }

    private function applyPendingLogin(EmailVerification $verification, User $user): void
    {
        $newEmail = (string) $verification->getPendingEmail();
        $oldEmail = $user->getEmail();

        // An abandoned sign-up with this address (never confirmed, so it never could log in).
        // The code has just proved whose address it is.
        $abandoned = $this->em->getRepository(User::class)->findOneBy(['email' => $newEmail]);
        if ($abandoned instanceof User) {
            $this->em->remove($abandoned);
            $this->em->flush(); // before the rename, or the unique index refuses it
        }

        $user->setEmail($newEmail);
        if ($verification->getPendingPasswordHash() !== null) {
            $user->setPassword($verification->getPendingPasswordHash());
        }
        $user->setIsVerified(true);
        $user->setVerifiedAt(new \DateTimeImmutable());
        $verification->clearPendingPassword();
        // Earlier, unused codes for this account hold a password hash too.
        $this->em->getConnection()->executeStatement(
            'UPDATE email_verification SET pending_password_hash = NULL WHERE user_id = :user',
            ['user' => $user->getId()->toRfc4122()],
        );

        // Refresh tokens are matched on the email. Moved, not deleted: the access token names the
        // old address and stops working now, and this is what lets requests already in flight, or
        // an app that never received the answer, renew into the same account and not be signed out.
        $this->em->getConnection()->executeStatement(
            'UPDATE refresh_tokens SET username = :new WHERE username = :old',
            ['new' => $newEmail, 'old' => $oldEmail],
        );

        $this->logger->info(
            User::isGuestEmail($oldEmail) ? 'Guest account registered.' : 'Account email changed.',
            ['userId' => (string) $user->getId()],
        );
    }

    /** Taken by a confirmed account, or by one that owns clubs whatever its state. */
    private function isTaken(string $email): bool
    {
        $other = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);

        return $other instanceof User
            && ($other->isVerified() || $this->em->getRepository(Club::class)->count(['user' => $other]) > 0);
    }

    private function isRecent(EmailVerification $verification): bool
    {
        return $verification->getCreatedAt() > new \DateTimeImmutable('-' . self::RESEND_AFTER_SECONDS . ' seconds');
    }

    private function isOverHourlyLimit(User $user): bool
    {
        return $this->verificationRepo->countIssuedSince($user, VerificationPurpose::EMAIL_CHANGE, new \DateTimeImmutable('-1 hour'))
            >= self::MAX_CODES_PER_HOUR;
    }
}
