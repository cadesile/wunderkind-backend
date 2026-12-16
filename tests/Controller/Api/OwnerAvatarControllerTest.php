<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Currency;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class OwnerAvatarControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private mixed $currentUserId = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createUser(): User
    {
        $user = new User('owner-avatar-' . uniqid('', true) . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);

        $this->em->persist($user);
        $this->em->flush();

        $this->currentUserId = $user->getId();

        return $user;
    }

    /** @see AdminMessageControllerTest for why this reboot dance is necessary. */
    private function authenticatedRequest(string $content, string $method = 'POST', string $path = '/api/owner-avatar'): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);

        $user = $this->em->find(User::class, $this->currentUserId);
        $this->client->loginUser($user, 'api');

        $this->client->request(
            $method,
            $path,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $method === 'GET' ? null : $content,
        );
    }

    public function testUnauthenticatedPostIsRejected(): void
    {
        $this->client->request('POST', '/api/owner-avatar', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testUnauthenticatedGetIsRejected(): void
    {
        $this->client->request('GET', '/api/owner-avatar');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testGetReturnsThePreviouslySetOwnerIdentity(): void
    {
        $this->createUser();

        $this->authenticatedRequest(json_encode(['name' => 'Alex Owner', 'nationality' => 'English']));
        $this->assertResponseStatusCodeSame(200);
        $posted = json_decode($this->client->getResponse()->getContent(), true);

        $this->authenticatedRequest('', 'GET');
        $this->assertResponseStatusCodeSame(200);
        $fetched = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertSame($posted, $fetched);
    }

    public function testSettingNameOnlyLeavesOtherFieldsUntouched(): void
    {
        $this->createUser();

        $this->authenticatedRequest(json_encode(['name' => 'Alex Owner']));
        $this->assertResponseStatusCodeSame(200);
        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Alex Owner', $data['name']);
        $this->assertNull($data['nationality']);
        $this->assertNull($data['gender']);
        $this->assertNull($data['dob']);
        // First fill: appearance is still null before this call, so it should get generated.
        $this->assertNotNull($data['avatar']);

        // A second call touching only nationality/dob shouldn't reset name or regenerate a
        // fresh avatar over one that already exists.
        $this->authenticatedRequest(json_encode(['nationality' => 'English', 'dob' => '1990-05-14']));
        $this->assertResponseStatusCodeSame(200);
        $data2 = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Alex Owner', $data2['name']);
        $this->assertSame('English', $data2['nationality']);
        $this->assertSame('1990-05-14', $data2['dob']);
        $this->assertSame($data['avatar'], $data2['avatar'], 'avatar should not silently regenerate once it already exists');
    }

    public function testClientSuppliedAvatarIsStoredVerbatim(): void
    {
        $this->createUser();

        $customAvatar = [
            'hair' => 'bun', 'hairColor' => '#e6bd55', 'headband' => true, 'skin' => 's2',
            'face' => 'cool', 'facial' => 'none', 'lip' => '#c9575e',
            'primary' => '#1f4fb8', 'secondary' => '#f4f3ee',
            'kit' => 'stripes', 'shorts' => 'black', 'socks' => 'primary',
            'outfit' => 'suit', 'trousers' => 'black', 'glasses' => true,
        ];

        $this->authenticatedRequest(json_encode(['avatar' => $customAvatar]));
        $this->assertResponseStatusCodeSame(200);
        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame($customAvatar, $data['avatar']);
    }

    public function testInvalidGenderIsRejected(): void
    {
        $this->createUser();

        $this->authenticatedRequest(json_encode(['gender' => 'unknown']));
        $this->assertResponseStatusCodeSame(422);
    }

    /**
     * The payload new-game onboarding actually sends. `gender` is deliberately absent —
     * the flow no longer asks for it — and this endpoint keys on key *presence*, so an
     * omitted field must not be treated as a missing required one.
     */
    public function testTheOnboardingPayloadShapeIsAccepted(): void
    {
        $this->createUser();

        $this->authenticatedRequest(json_encode([
            'name'        => 'Alex Owner',
            'dob'         => '2008-05-12',
            'nationality' => 'English',
            'avatar'      => ['skin' => 's3'],
        ]));

        $this->assertResponseStatusCodeSame(200);
        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('2008-05-12', $data['dob']);
        $this->assertNull($data['gender']);
    }

    /**
     * `Date.toISOString()` output. `Assert\Date` rejects it outright, and that rejection
     * is the most likely cause of Sentry `155644075` — a 422 the player could not get past,
     * mid new-game setup, before their club was ever registered. Only the date is stored;
     * a DOB has no time of day.
     */
    public function testAnIsoDatetimeDobIsAcceptedAndTruncatedToTheDate(): void
    {
        $this->createUser();

        $this->authenticatedRequest(json_encode(['dob' => '2008-05-12T00:00:00.000Z']));

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('2008-05-12', json_decode($this->client->getResponse()->getContent(), true)['dob']);
    }

    /**
     * An empty string used to reach `new DateTimeImmutable('')`, which is *today* — so
     * clearing the field set the owner's birthday to the day they signed up.
     */
    public function testAnEmptyDobClearsItRatherThanMeaningToday(): void
    {
        $this->createUser();

        $this->authenticatedRequest(json_encode(['dob' => '1990-05-14']));
        $this->assertSame('1990-05-14', json_decode($this->client->getResponse()->getContent(), true)['dob']);

        $this->authenticatedRequest(json_encode(['dob' => '']));
        $this->assertResponseStatusCodeSame(200);
        $this->assertNull(json_decode($this->client->getResponse()->getContent(), true)['dob']);
    }

    public function testAGarbledDobIsStillRejected(): void
    {
        $this->createUser();

        $this->authenticatedRequest(json_encode(['dob' => '12/05/2008']));
        $this->assertResponseStatusCodeSame(422);
    }

    /** A Currency row with this code, enabled or not, unless one already exists. */
    private function ensureCurrency(string $code, bool $enabled = true): void
    {
        $existing = $this->em->getRepository(Currency::class)->findOneBy(['code' => $code]);
        if ($existing !== null) {
            $existing->setIsEnabled($enabled);
            $this->em->flush();
            return;
        }
        $currency = new Currency($code, $code . ' test', $code);
        $currency->setIsEnabled($enabled);
        $this->em->persist($currency);
        $this->em->flush();
    }

    /** Owner default currency (2026-12-01): stored, echoed, read back, upper-cased. */
    public function testDefaultCurrencyIsStoredAndReadBack(): void
    {
        $this->createUser();
        $this->ensureCurrency('EUR');

        $this->authenticatedRequest(json_encode(['defaultCurrency' => 'eur']));
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('EUR', json_decode($this->client->getResponse()->getContent(), true)['defaultCurrency']);

        $this->authenticatedRequest('', 'GET');
        $this->assertSame('EUR', json_decode($this->client->getResponse()->getContent(), true)['defaultCurrency']);
    }

    public function testDefaultCurrencyIsLeftAloneWhenOmittedAndClearedByNull(): void
    {
        $this->createUser();
        $this->ensureCurrency('EUR');

        $this->authenticatedRequest(json_encode(['defaultCurrency' => 'EUR']));
        $this->authenticatedRequest(json_encode(['name' => 'Alex Owner']));
        $this->assertSame('EUR', json_decode($this->client->getResponse()->getContent(), true)['defaultCurrency']);

        $this->authenticatedRequest(json_encode(['defaultCurrency' => null]));
        $this->assertResponseStatusCodeSame(200);
        $this->assertNull(json_decode($this->client->getResponse()->getContent(), true)['defaultCurrency']);
    }

    public function testAnUnknownOrDisabledCurrencyIsRejectedAndChangesNothing(): void
    {
        $this->createUser();
        $this->ensureCurrency('XTS', false);

        $this->authenticatedRequest(json_encode(['defaultCurrency' => 'XTS', 'name' => 'Should Not Save']));
        $this->assertResponseStatusCodeSame(422);

        $this->authenticatedRequest(json_encode(['defaultCurrency' => 'QQQ']));
        $this->assertResponseStatusCodeSame(422);

        $this->authenticatedRequest(json_encode(['defaultCurrency' => 'EURO']));
        $this->assertResponseStatusCodeSame(422);

        $this->authenticatedRequest('', 'GET');
        $body = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertNull($body['defaultCurrency']);
        $this->assertNotSame('Should Not Save', $body['name']);
    }

    /** PA screen tips (2026-12-16): DON'T SHOW AGAIN is stored on the account and read back. */
    public function testDismissedTipsAreStoredOnTheAccountAndReadBack(): void
    {
        $this->createUser();

        $this->authenticatedRequest('', 'GET');
        $this->assertSame([], json_decode($this->client->getResponse()->getContent(), true)['dismissedTips']);

        $this->authenticatedRequest(json_encode(['slug' => 'tournament-cards-intro']), 'POST', '/api/owner-avatar/tips');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(['tournament-cards-intro'], json_decode($this->client->getResponse()->getContent(), true)['dismissedTips']);

        // Idempotent.
        $this->authenticatedRequest(json_encode(['slug' => 'tournament-cards-intro']), 'POST', '/api/owner-avatar/tips');
        $this->assertSame(['tournament-cards-intro'], json_decode($this->client->getResponse()->getContent(), true)['dismissedTips']);

        $this->authenticatedRequest('', 'GET');
        $this->assertSame(['tournament-cards-intro'], json_decode($this->client->getResponse()->getContent(), true)['dismissedTips']);

        $this->authenticatedRequest(json_encode(['slug' => 'tournament-cards-intro', 'dismissed' => false]), 'POST', '/api/owner-avatar/tips');
        $this->assertSame([], json_decode($this->client->getResponse()->getContent(), true)['dismissedTips']);
    }

    public function testABadTipSlugIsRejected(): void
    {
        $this->createUser();
        $this->authenticatedRequest(json_encode(['slug' => 'Not A Slug!']), 'POST', '/api/owner-avatar/tips');
        $this->assertResponseStatusCodeSame(422);
    }
}
