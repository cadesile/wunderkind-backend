<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Club;
use App\Entity\EmailVerification;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Goes through the real login and bearer tokens: the login changing under a live session is the risk here. */
class AccountEmailControllerTest extends WebTestCase
{
    private const GUEST_PASSWORD = 'device-made-password';
    private const PASSWORD       = 'my-own-password';

    private KernelBrowser $client;
    private string $guestEmail;
    private string $newEmail;
    /** @var array{token: string, refresh_token: string} */
    private array $session;

    protected function setUp(): void
    {
        $this->client     = static::createClient();
        $id               = uniqid();
        $this->guestEmail = "guest-{$id}" . User::GUEST_EMAIL_DOMAIN;
        $this->newEmail   = "player-{$id}@example.com";

        $this->send('/api/register', ['email' => $this->guestEmail, 'password' => self::GUEST_PASSWORD]);
        $this->assertResponseStatusCodeSame(201);
        $this->session = $this->login($this->guestEmail, self::GUEST_PASSWORD);
        $this->assertResponseIsSuccessful();
    }

    public function testGuestKeepsTheSameAccountUnderTheNewLogin(): void
    {
        $guest = $this->user($this->guestEmail);
        $id    = (string) $guest->getId();
        $this->em()->persist(new Club('Keeper FC', $guest));
        $this->em()->flush();

        $this->request();
        $this->assertResponseIsSuccessful();
        $this->assertEmailCount(1);
        $this->assertEmailAddressContains($this->getMailerMessage(), 'To', $this->newEmail);

        // Nothing has changed yet: the guest login still works.
        $this->assertNotNull($this->user($this->guestEmail));

        $answer = $this->verify($this->code($id));
        $this->assertResponseIsSuccessful();
        $this->assertSame($this->newEmail, $answer['email']);
        $this->assertNotEmpty($answer['refresh_token']);

        $user = $this->user($this->newEmail);
        $this->assertSame($id, (string) $user->getId(), 'same account row');
        $this->assertTrue($user->isVerified());
        $this->assertSame(1, $this->em()->getRepository(Club::class)->count(['user' => $user]));
        $this->assertNull($this->user($this->guestEmail));

        // The new tokens work, and so does the new login.
        $this->send('/api/club/check', null, $answer['token'], 'GET');
        $this->assertResponseIsSuccessful();
        $this->login($this->newEmail, self::PASSWORD);
        $this->assertResponseIsSuccessful();

        // The guest login is gone.
        $this->login($this->guestEmail, self::GUEST_PASSWORD);
        $this->assertResponseStatusCodeSame(401);

        $this->assertSame(0, (int) $this->db()->fetchOne(
            'SELECT COUNT(*) FROM email_verification WHERE user_id = :id AND pending_password_hash IS NOT NULL',
            ['id' => $id],
        ));
    }

    /** An app that never got the answer must renew into the same account, not be signed out. */
    public function testTheOldSessionRenewsIntoTheRegisteredAccount(): void
    {
        $id = (string) $this->user($this->guestEmail)->getId();
        $this->request();
        $this->verify($this->code($id));

        $this->send('/api/club/check', null, $this->session['token'], 'GET');
        $this->assertResponseStatusCodeSame(401);

        $renewed = $this->send('/api/token/refresh', ['refresh_token' => $this->session['refresh_token']]);
        $this->assertResponseIsSuccessful();
        $claims = json_decode(base64_decode(strtr(explode('.', $renewed['token'])[1], '-_', '+/')), true);
        $this->assertSame($id, $claims['uid']);

        // Sending the used code again is safe; any other code is not accepted.
        $this->verify($this->code($id), $renewed['token']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('invalid_code', $this->verify('wrong', $renewed['token'])['error']);
    }

    public function testAConfirmedAccountsEmailIsRefused(): void
    {
        $this->account($this->newEmail, verified: true);

        $this->assertSame('email_taken', $this->request()['error']);
        $this->assertResponseStatusCodeSame(409);
    }

    public function testAnEmailTakenAfterTheCodeWasSentIsRefused(): void
    {
        $id = (string) $this->user($this->guestEmail)->getId();
        $this->request();
        $this->account($this->newEmail, verified: true);

        $this->assertSame('email_taken', $this->verify($this->code($id))['error']);
        $this->assertNotNull($this->user($this->guestEmail));
    }

    public function testAnAbandonedSignUpDoesNotBlockTheEmail(): void
    {
        $this->account($this->newEmail, verified: false);
        $id = (string) $this->user($this->guestEmail)->getId();

        $this->request();
        $this->assertResponseIsSuccessful();
        $this->verify($this->code($id));
        $this->assertResponseIsSuccessful();
        $this->assertSame($id, (string) $this->user($this->newEmail)->getId());
    }

    public function testWrongCodesLockAndChangeNothing(): void
    {
        $id = (string) $this->user($this->guestEmail)->getId();
        $this->request();
        $code  = $this->code($id);
        $wrong = $code === '111111' ? '222222' : '111111';

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('invalid_code', $this->verify($wrong)['error']);
        }
        $this->assertSame('max_attempts', $this->verify($code)['error']);
        $this->assertNotNull($this->user($this->guestEmail));
    }

    public function testBadInputAndTooSoonAreRefused(): void
    {
        $this->assertSame('nothing_pending', $this->send('/api/account/email/resend', [], $this->session['token'])['error']);
        $this->assertSame('invalid_email', $this->request('nope')['error']);
        $this->assertSame('invalid_email', $this->request('x' . User::GUEST_EMAIL_DOMAIN)['error']);
        $this->assertSame('password_too_short', $this->request(password: 'short')['error']);

        $this->request('typo-' . $this->newEmail);
        $this->assertResponseIsSuccessful();
        $this->request();
        $this->assertResponseIsSuccessful('correcting the address needs no wait');
        $this->assertSame('rate_limited', $this->request()['error']);
        $this->assertSame('rate_limited', $this->send('/api/account/email/resend', [], $this->session['token'])['error']);
    }

    public function testResendCarriesTheSameLogin(): void
    {
        $id = (string) $this->user($this->guestEmail)->getId();
        $this->request();
        $this->db()->executeStatement(
            "UPDATE email_verification SET created_at = created_at - INTERVAL '2 minutes' WHERE user_id = :id",
            ['id' => $id],
        );

        $this->send('/api/account/email/resend', [], $this->session['token']);
        $this->assertResponseIsSuccessful();
        $this->verify($this->code($id));
        $this->assertResponseIsSuccessful();
        $this->login($this->newEmail, self::PASSWORD);
        $this->assertResponseIsSuccessful();
    }

    public function testARegisteredPlayerChangesEmailWithTheirCurrentPassword(): void
    {
        $id = (string) $this->user($this->guestEmail)->getId();
        $this->request();
        $token   = $this->verify($this->code($id))['token'];
        $changed = 'moved-' . $this->newEmail;
        $ask     = fn (string $email, string $password): array => $this->send('/api/account/email', ['email' => $email, 'password' => $password], $token);

        $this->assertSame('wrong_password', $ask($changed, 'not-my-password')['error']);
        $this->assertSame('same_email', $ask($this->newEmail, self::PASSWORD)['error']);

        $ask($changed, self::PASSWORD);
        $this->assertResponseIsSuccessful();
        $this->assertEmailAddressContains($this->getMailerMessage(), 'To', $changed);

        $this->verify($this->code($id), $token);
        $this->assertResponseIsSuccessful();
        $this->assertEmailCount(1);
        $this->assertEmailAddressContains($this->getMailerMessage(), 'To', $this->newEmail, 'the old address is told');

        $this->assertSame($id, (string) $this->user($changed)->getId());
        $this->login($changed, self::PASSWORD);
        $this->assertResponseIsSuccessful('the password is unchanged');
        $this->login($this->newEmail, self::PASSWORD);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testStrangersCannotUseIt(): void
    {
        $this->send('/api/account/email', ['email' => $this->newEmail, 'password' => self::PASSWORD]);
        $this->assertResponseStatusCodeSame(401);
    }

    private function request(?string $email = null, string $password = self::PASSWORD): array
    {
        return $this->send('/api/account/email', ['email' => $email ?? $this->newEmail, 'password' => $password], $this->session['token']);
    }

    private function verify(string $code, ?string $token = null): array
    {
        return $this->send('/api/account/email/verify', ['code' => $code], $token ?? $this->session['token']);
    }

    private function login(string $email, string $password): array
    {
        return $this->send('/api/login', ['email' => $email, 'password' => $password]);
    }

    private function send(string $path, ?array $body, ?string $token = null, string $method = 'POST'): array
    {
        $server = $token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        $this->client->jsonRequest($method, $path, $body ?? [], $server);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function code(string $userId): string
    {
        return $this->em()->getRepository(EmailVerification::class)
            ->findOneBy(['user' => $userId], ['id' => 'DESC'])->getCode();
    }

    private function account(string $email, bool $verified): void
    {
        $user = new User($email);
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $user->setIsVerified($verified);
        $this->em()->persist($user);
        $this->em()->flush();
    }

    private function user(string $email): ?User
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }
}
