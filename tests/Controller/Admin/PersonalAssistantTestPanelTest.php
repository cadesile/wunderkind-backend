<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Admin;
use App\Entity\PersonalAssistant;
use App\Enum\PersonalAssistantTone;
use App\Service\PersonalAssistant\PaAdviceGeneratorInterface;
use App\Tests\Support\FakePaAdviceGenerator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The "Test advice" panel on the PA edit form (2026-12-02): the edit page carries it, and the
 * JSON endpoint behind it runs the live prompt through the (fake) generator, with no cache and
 * no caps. No test reaches a real provider.
 */
final class PersonalAssistantTestPanelTest extends WebTestCase
{
    private const ADMIN_EMAIL = 'pa-test-panel@example.com';
    private const SLUG        = 'test-pa-panel';

    private KernelBrowser $client;
    private FakePaAdviceGenerator $generator;
    private string $paId = '';
    private bool $loggedIn = false;

    protected function setUp(): void
    {
        $this->client    = static::createClient();
        $this->generator = new FakePaAdviceGenerator();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $this->purge();
        $pa = new PersonalAssistant(self::SLUG, 'Panel Pat', 'female', 'she', 'seed-p', 'desc', 'SAVED-BRIEF: brisk.', PersonalAssistantTone::Precise);
        $em->persist($pa);
        if ($em->getRepository(Admin::class)->findOneBy(['email' => self::ADMIN_EMAIL]) === null) {
            $admin = new Admin(self::ADMIN_EMAIL);
            $admin->setPassword('not-used-for-login-here');
            $em->persist($admin);
        }
        $em->flush();
        $this->paId = (string) $pa->getId();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testTheEditPageCarriesThePanel(): void
    {
        $this->login();
        $this->client->request('GET', '/admin/personal-assistant/' . $this->paId . '/edit');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#pa-advice-test[data-token]');
        self::assertSelectorTextContains('#pa-advice-test', 'Test advice');
    }

    public function testARunReturnsThePromptAndTheReplyAndSkipsTheCache(): void
    {
        $body = [
            'payload' => (string) json_encode([
                'topic'    => 'invest',
                'question' => 'Where should we invest next?',
                'context'  => ['currency' => 'GBP'],
                'findings' => [['code' => 'INVEST_SUMMARY', 'severity' => 'low', 'facts' => ['facilitiesAtMax' => 0]]],
            ]),
            'personalityPrompt' => 'DRAFT-BRIEF: chatty.',
            'ownerName'         => 'Alex Taylor',
            'ownerGender'       => 'male',
            'callAi'            => true,
        ];

        $first = $this->post($body);
        self::assertSame('ok', $first['status'], (string) json_encode($first));
        self::assertSame($this->generator->reply, $first['message']);
        self::assertStringContainsString('DRAFT-BRIEF: chatty.', $first['system']);
        self::assertStringContainsString('The owner asks you: "Where should we invest next?"', $first['user']);
        self::assertStringContainsString('facilitiesAtMax: how many facilities', $first['user']);
        self::assertSame(self::SLUG, $first['request']['personalityId']);

        // The same test again reaches the AI again: no reply cache for admin tests.
        $this->post($body);
        self::assertCount(2, $this->generator->calls);
    }

    public function testPreviewDoesNotCallTheAi(): void
    {
        $r = $this->post(['payload' => '{"topic":"welcome"}', 'callAi' => false]);

        self::assertSame('preview', $r['status']);
        self::assertStringContainsString('SAVED-BRIEF: brisk.', $r['system']);
        self::assertSame([], $this->generator->calls);
    }

    public function testABadCsrfTokenIsRefused(): void
    {
        $this->login();
        $this->client->request('POST', $this->uri(), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'nope'], content: '{"payload":"{}"}');

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->generator->calls);
    }

    /** @return array<string, mixed> */
    private function post(array $body): array
    {
        $this->login();
        // The page's token, as the panel reads it from data-token.
        $crawler = $this->client->request('GET', '/admin/personal-assistant/' . $this->paId . '/edit');
        $token   = (string) $crawler->filter('#pa-advice-test')->attr('data-token');

        $this->client->request('POST', $this->uri(), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: (string) json_encode($body));
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function login(): void
    {
        if ($this->loggedIn) {
            return;
        }
        $this->loggedIn = true;
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->client->disableReboot();
        self::getContainer()->set(PaAdviceGeneratorInterface::class, $this->generator);
        $this->client->loginUser($em->getRepository(Admin::class)->findOneBy(['email' => self::ADMIN_EMAIL]), 'admin');
    }

    private function uri(): string
    {
        return '/admin/personal-assistant/' . $this->paId . '/advice-test';
    }

    private function purge(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM personal_assistant WHERE slug = ?', [self::SLUG]);
    }
}
