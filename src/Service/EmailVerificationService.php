<?php

namespace App\Service;

use App\Entity\EmailVerification;
use App\Entity\GameConfig;
use App\Entity\User;
use App\Enum\VerificationPurpose;
use App\Repository\EmailVerificationRepository;
use App\Service\Mail\BrandedEmailLayout;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class EmailVerificationService
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly EntityManagerInterface $em,
        private readonly EmailVerificationRepository $verificationRepo,
        private readonly string $mailerFrom,
        private readonly string $mailerFromName,
        private readonly string $betaInviteMailerFrom,
        private readonly BrandedEmailLayout $layout,
    ) {}

    public function sendVerificationEmail(User $user): void
    {
        $this->softExpireActive($user, VerificationPurpose::REGISTRATION);

        $code         = $this->generateCode();
        $verification = new EmailVerification($user, $code, VerificationPurpose::REGISTRATION);
        $this->em->persist($verification);
        $this->em->flush();

        $this->mailer->send(
            $this->baseEmail($user)
                ->subject('Your Build My Club verification code')
                ->html($this->renderHtml(
                    'Verify Your Account',
                    $this->verificationBlock($code),
                    "This code expires in <strong style='color:#E8CF59'>15 minutes</strong>.<br><br>" .
                    "<span style='color:#9bb0c4;font-size:8px'>If you didn't register for Build My Club, you can safely ignore this email.</span>"
                ))
                ->text(
                    "Your verification code is: {$code}\n\n" .
                    "This code expires in 15 minutes.\n\n" .
                    "If you didn't register for Build My Club, you can safely ignore this email."
                )
        );
    }

    /**
     * Code for a guest registering, or a player changing their email. Goes to the address they
     * typed, not the one on the account, and carries the login to switch to. A null password
     * hash keeps the current password.
     */
    public function sendEmailChangeCode(User $user, string $newEmail, ?string $passwordHash): void
    {
        $this->softExpireActive($user, VerificationPurpose::EMAIL_CHANGE);

        $code         = $this->generateCode();
        $verification = new EmailVerification($user, $code, VerificationPurpose::EMAIL_CHANGE);
        $verification->setPendingLogin($newEmail, $passwordHash);
        $this->em->persist($verification);
        $this->em->flush();

        $isGuest = User::isGuestEmail($user->getEmail());
        $lead    = $isGuest
            ? 'Enter this code in the game to finish registering. Your clubs, money and plots stay exactly as they are.'
            : 'Enter this code in the game to change the email address on your account.';

        $this->mailer->send(
            (new Email())
                ->from(new Address($this->mailerFrom, $this->mailerFromName))
                ->to($newEmail)
                ->subject('Your Build My Club verification code')
                ->html($this->renderHtml(
                    $isGuest ? 'Register Your Account' : 'Change Your Email',
                    $this->verificationBlock($code),
                    "{$lead}<br><br>" .
                    "This code expires in <strong style='color:#E8CF59'>15 minutes</strong>.<br><br>" .
                    "<span style='color:#9bb0c4;font-size:8px'>If you didn't register for Build My Club, you can safely ignore this email.</span>"
                ))
                ->text(
                    "Your verification code is: {$code}\n\n" .
                    "{$lead}\n\n" .
                    "This code expires in 15 minutes.\n\n" .
                    "If you didn't register for Build My Club, you can safely ignore this email."
                )
        );
    }

    /** Tells the OLD address that the account's email changed, in case the owner didn't do it. */
    public function sendEmailChangedNotice(string $oldEmail): void
    {
        $this->mailer->send(
            (new Email())
                ->from(new Address($this->mailerFrom, $this->mailerFromName))
                ->to($oldEmail)
                ->subject('Your Build My Club email address has been changed')
                ->html($this->renderHtml(
                    'Email Address Changed',
                    '',
                    "The email address on your account has been changed. Use the new one to log in from now on.<br><br>" .
                    "<span style='color:#C44747;font-size:8px'>If you didn't make this change, please contact support immediately.</span>"
                ))
                ->text(
                    "The email address on your account has been changed. Use the new one to log in from now on.\n\n" .
                    "If you didn't make this change, please contact support immediately."
                )
        );
    }

    public function sendPasswordResetEmail(User $user): void
    {
        $this->softExpireActive($user, VerificationPurpose::PASSWORD_RESET);

        $code         = $this->generateCode();
        $verification = new EmailVerification($user, $code, VerificationPurpose::PASSWORD_RESET);
        $this->em->persist($verification);
        $this->em->flush();

        $this->mailer->send(
            $this->baseEmail($user)
                ->subject('Reset your Build My Club password')
                ->html($this->renderHtml(
                    'Password Reset',
                    $this->verificationBlock($code),
                    "This code expires in <strong style='color:#E8CF59'>15 minutes</strong>.<br><br>" .
                    "<span style='color:#9bb0c4;font-size:8px'>If you didn't request a password reset, you can safely ignore this email.</span>"
                ))
                ->text(
                    "Your password reset code is: {$code}\n\n" .
                    "This code expires in 15 minutes.\n\n" .
                    "If you didn't request a password reset, you can safely ignore this email."
                )
        );
    }

    public function sendPasswordResetConfirmationEmail(User $user): void
    {
        $this->mailer->send(
            $this->baseEmail($user)
                ->subject('Your Build My Club password has been changed')
                ->html($this->renderHtml(
                    'Password Updated',
                    "<div style='text-align:center;padding:20px 0'>
                        <div style='display:inline-block;background:#0f1420;border:1px solid #E8CF59;padding:16px 24px'>
                            <span style='color:#E8CF59;font-size:10px;letter-spacing:2px'>&#10003; SUCCESS</span>
                        </div>
                    </div>",
                    "Your password has been successfully updated.<br><br>" .
                    "<span style='color:#C44747;font-size:8px'>If you didn't make this change, please contact support immediately.</span>"
                ))
                ->text(
                    "Your password has been successfully updated.\n\n" .
                    "If you didn't make this change, please contact support immediately."
                )
        );
    }

    public function sendBetaVerificationEmail(string $toEmail, string $code): void
    {
        $email = (new Email())
            ->from(new Address($this->mailerFrom, $this->mailerFromName))
            ->to($toEmail)
            ->subject('Your Build My Club beta access code')
            ->html($this->renderHtml(
                'Beta Access Verification',
                $this->verificationBlock($code),
                "Enter this code to confirm your place on the beta list.<br><br>" .
                "<span style='color:#9bb0c4;font-size:8px'>This code expires in <strong style='color:#E8CF59'>15 minutes</strong>. " .
                "If you didn't request beta access, you can safely ignore this email.</span>"
            ))
            ->text(
                "Your beta access verification code is: {$code}\n\n" .
                "Enter this code to confirm your place on the beta list.\n\n" .
                "This code expires in 15 minutes.\n\n" .
                "If you didn't request beta access, you can safely ignore this email."
            );

        $this->mailer->send($email);
    }

    public function sendBetaInviteEmail(string $toEmail): void
    {
        $name = $this->greetingNameFromEmail($toEmail);

        $email = (new Email())
            ->from(new Address($this->betaInviteMailerFrom, $this->mailerFromName))
            ->to($toEmail)
            ->subject("You're in — Build My Club beta")
            ->html($this->renderHtml(
                'Welcome To The Beta',
                $this->betaInviteBody($name),
                "<span style='color:#9bb0c4;font-size:8px'>Just reply to this email — a real person on our end will read it.</span>"
            ))
            ->text(
                "Hi {$name},\n\n" .
                "Thanks for putting your hand up to test Build My Club. We're officially opening up the beta and would love to have you on board.\n\n" .
                "Before we get your build sorted, let us know what device you'll be testing on:\n\n" .
                "- iOS (TestFlight)\n" .
                "- Android (live now on Google Play, no invite needed: " . GameConfig::ANDROID_STORE_URL . ")\n\n" .
                "Simply reply directly to this email with:\n\n" .
                "- Your device platform (iOS or Android)\n" .
                "- The email address tied to your Apple ID or Google Play account (if different from this one)\n\n" .
                "Once we have that, we'll fire over your access link and setup instructions so you can start taking the reins.\n\n" .
                "Looking forward to hearing your thoughts and breaking a few save files together.\n\n" .
                "Best regards,\n" .
                "admin@buildmyclub.co.uk\n" .
                "Build My Club\n" .
                "buildmyclub.co.uk"
            );

        $this->mailer->send($email);
    }

    /**
     * Validate a submitted registration code.
     *
     * @return 'ok'|'invalid'|'expired'|'max_attempts'
     */
    public function verifyCode(User $user, string $code): string
    {
        return $this->verifyForPurpose($user, $code, VerificationPurpose::REGISTRATION, function (EmailVerification $v, User $u): void {
            $u->setIsVerified(true);
            $u->setVerifiedAt(new \DateTimeImmutable());
        });
    }

    /**
     * Validate a submitted password-reset code.
     *
     * @return 'ok'|'invalid'|'expired'|'max_attempts'
     */
    public function verifyPasswordResetCode(User $user, string $code): string
    {
        return $this->verifyForPurpose($user, $code, VerificationPurpose::PASSWORD_RESET);
    }

    /**
     * Validate an email-change code. $onSuccess applies the pending login.
     *
     * @param callable(EmailVerification, User): void $onSuccess
     * @return 'ok'|'invalid'|'expired'|'max_attempts'
     */
    public function verifyEmailChangeCode(User $user, string $code, callable $onSuccess): string
    {
        return $this->verifyForPurpose($user, $code, VerificationPurpose::EMAIL_CHANGE, $onSuccess);
    }

    // -------------------------------------------------------------------------

    /**
     * @param callable(EmailVerification, User): void $onSuccess  Side-effects on success.
     * @return 'ok'|'invalid'|'expired'|'max_attempts'
     */
    private function verifyForPurpose(User $user, string $code, VerificationPurpose $purpose, ?callable $onSuccess = null): string
    {
        $verification = $this->verificationRepo->findActiveForUser($user, $purpose);

        if ($verification === null) {
            $any = $this->verificationRepo->findLatestUnverifiedForUser($user, $purpose);

            if ($any !== null && $any->isLockedOut()) {
                return 'max_attempts';
            }
            if ($any !== null && $any->isExpired()) {
                return 'expired';
            }

            return 'invalid';
        }

        if ($verification->isLockedOut()) {
            return 'max_attempts';
        }

        if ($verification->isExpired()) {
            return 'expired';
        }

        if ($verification->getCode() !== $code) {
            $verification->incrementAttempts();
            $this->em->flush();
            return 'invalid';
        }

        $verification->markVerified();
        if ($onSuccess !== null) {
            $onSuccess($verification, $user);
        }
        $this->em->flush();

        return 'ok';
    }

    private function softExpireActive(User $user, VerificationPurpose $purpose): void
    {
        $existing = $this->verificationRepo->findActiveForUser($user, $purpose);
        if ($existing !== null) {
            $existing->setExpiresAt(new \DateTimeImmutable());
            $this->em->persist($existing);
        }
    }

    private function baseEmail(User $user): Email
    {
        return (new Email())
            ->from(new Address($this->mailerFrom, $this->mailerFromName))
            ->to($user->getEmail());
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function greetingNameFromEmail(string $email): string
    {
        $localPart = strstr($email, '@', true) ?: $email;
        $firstToken = preg_replace('/[0-9]+/', '', strtok($localPart, '._+-') ?: $localPart);

        return $firstToken !== '' ? ucfirst(strtolower($firstToken)) : 'there';
    }

    private function betaInviteBody(string $name): string
    {
        return "
            <p style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 12px'>Hi {$name},</p>
            <p style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 12px'>Thanks for putting your hand up to test Build My Club. We're officially opening up the beta and would love to have you on board.</p>
            <p style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 8px'>Before we get your build sorted, let us know what device you'll be testing on:</p>
            <ul style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 12px;padding-left:18px'>
                <li>iOS (TestFlight)</li>
                <li>Android (live now on <a href='" . GameConfig::ANDROID_STORE_URL . "' style='color:#E8CF59'>Google Play</a>, no invite needed)</li>
            </ul>
            <p style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 8px'>Simply reply directly to this email with:</p>
            <ul style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 12px;padding-left:18px'>
                <li>Your device platform (iOS or Android)</li>
                <li>The email address tied to your Apple ID or Google Play account (if different from this one)</li>
            </ul>
            <p style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 12px'>Once we have that, we'll fire over your access link and setup instructions so you can start taking the reins.</p>
            <p style='color:#e8f0f4;font-size:9px;line-height:2;margin:0 0 12px'>Looking forward to hearing your thoughts and breaking a few save files together.</p>
            <p style='color:#e8f0f4;font-size:9px;line-height:2;margin:0'>Best regards,<br>admin@buildmyclub.co.uk<br>Build My Club<br>buildmyclub.co.uk</p>";
    }

    private function verificationBlock(string $code): string
    {
        return "
            <div style='text-align:center;padding:20px 0'>
                <p style='color:#9bb0c4;font-size:8px;letter-spacing:2px;margin:0 0 12px;text-transform:uppercase'>Your Code</p>
                <div style='display:inline-block;background:#0f1420;border:2px solid #E8CF59;padding:16px 32px;box-shadow:0 0 20px rgba(232,207,89,0.15)'>
                    <span style='color:#E8CF59;font-size:32px;letter-spacing:16px;font-weight:bold;font-family:\"Courier New\",monospace'>{$code}</span>
                </div>
            </div>";
    }

    private function renderHtml(string $heading, string $body, string $footer): string
    {
        return $this->layout->render($heading, $body, $footer);
    }
}
