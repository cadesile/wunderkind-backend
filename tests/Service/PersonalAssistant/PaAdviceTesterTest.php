<?php

declare(strict_types=1);

namespace App\Tests\Service\PersonalAssistant;

use App\Entity\GameConfig;
use App\Entity\PersonalAssistant;
use App\Repository\GameConfigRepository;
use App\Service\Ai\AnthropicJsonClient;
use App\Service\PersonalAssistant\PaAdviceGeneratorInterface;
use App\Service\PersonalAssistant\PaAdvicePromptBuilder;
use App\Service\PersonalAssistant\PaAdviceRequestParser;
use App\Service\PersonalAssistant\PaAdviceTester;
use App\Service\PersonalAssistant\PaAdviceUnavailableException;
use PHPUnit\Framework\TestCase;

/** The admin "Test advice" panel: same prompt as the live path, no cache, no caps. */
final class PaAdviceTesterTest extends TestCase
{
    private PaAdviceGeneratorInterface $generator;

    /** @var list<array{system: string, user: string}> */
    private array $calls = [];

    private ?string $reply = 'Spend on the scouting centre, Alex.';

    private ?PaAdviceUnavailableException $failure = null;

    private function tester(bool $cheats = false): PaAdviceTester
    {
        $test = $this;
        $this->generator = new class($test) implements PaAdviceGeneratorInterface {
            public function __construct(private readonly PaAdviceTesterTest $test) {}

            public function isConfigured(): bool { return true; }

            public function generate(string $system, string $user, array $schema, int $timeoutSeconds): string
            {
                return $this->test->record($system, $user);
            }
        };

        $config = new GameConfig();
        $config->setPaCheatsEnabled($cheats);
        $repo = $this->createStub(GameConfigRepository::class);
        $repo->method('getConfig')->willReturn($config);

        return new PaAdviceTester(new PaAdviceRequestParser(), new PaAdvicePromptBuilder(), $this->generator, $repo, 'claude-haiku-5-5');
    }

    public function record(string $system, string $user): string
    {
        $this->calls[] = ['system' => $system, 'user' => $user];
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return (string) $this->reply;
    }

    private static function pa(): PersonalAssistant
    {
        return new PersonalAssistant('pa-theo', 'Theo Rush', 'male', 'he', 'pa-theo', 'desc', 'Saved voice: gruff.');
    }

    private static function payload(string $topic = 'invest', array $extra = []): string
    {
        return (string) json_encode([
            'personalityId' => 'someone-else',
            'topic'         => $topic,
            'locale'        => 'en',
            'context'       => ['currency' => 'GBP', 'clubName' => 'Harbour Town', 'tier' => 5],
            'findings'      => [
                ['code' => 'INVEST_SUMMARY', 'severity' => 'low', 'facts' => ['currentBalance' => 1000, 'lowestFacility' => 'scouting_center']],
                ...$extra,
            ],
        ]);
    }

    public function testARunShowsTheExactPromptAndTheReply(): void
    {
        $r = $this->tester()->run(self::pa(), self::payload(), null, 'Alex Taylor', 'male');

        self::assertSame('ok', $r['status']);
        self::assertSame('Spend on the scouting centre, Alex.', $r['message']);
        self::assertSame('pa-theo', $r['request']['personalityId']);
        self::assertCount(1, $this->calls);
        // The panel shows the system prompt as the client sends it: Latin rule first.
        self::assertSame(AnthropicJsonClient::LATIN_ALPHABET_RULE . "\n\n" . $this->calls[0]['system'], $r['system']);
        self::assertSame($this->calls[0]['user'], $r['user']);
        self::assertStringContainsString('Saved voice: gruff.', $r['system']);
        self::assertStringContainsString('first name: Alex', $r['user']);
        self::assertStringContainsString('The owner asks about where to invest in the club.', $r['user']);
    }

    public function testTheUnsavedFormPromptIsUsedWhenGiven(): void
    {
        $r = $this->tester()->run(self::pa(), self::payload(), 'Draft voice: cheerful.');

        self::assertStringContainsString('Draft voice: cheerful.', $r['system']);
        self::assertStringNotContainsString('Saved voice', $r['system']);
        self::assertContains('Using the unsaved personality prompt from the form.', $r['warnings']);
    }

    public function testPreviewNeverCallsTheAi(): void
    {
        $r = $this->tester()->run(self::pa(), self::payload(), callAi: false);

        self::assertSame('preview', $r['status']);
        self::assertSame([], $this->calls);
        self::assertNotSame('', $r['user']);
    }

    public function testDroppedFindingsAndCheatTopicsAreWarnedNotRefused(): void
    {
        $r = $this->tester(cheats: false)->run(self::pa(), self::payload('sponsor_pitch', [['code' => 'NOT_A_CODE', 'facts' => []]]));

        self::assertSame('ok', $r['status']);
        self::assertCount(2, $r['warnings']);
    }

    public function testABadPayloadIsRefusedWithTheParsersCode(): void
    {
        $r = $this->tester()->run(self::pa(), '{"topic":"weather"}');

        self::assertSame('invalid', $r['status']);
        self::assertSame('invalid_topic', $r['code']);
        self::assertSame([], $this->calls);
    }

    public function testAnOverlongReplyIsShownButMarkedRejected(): void
    {
        $this->reply = str_repeat('a', PaAdvicePromptBuilder::MAX_MESSAGE_CHARS + 1);
        $r = $this->tester()->run(self::pa(), self::payload());

        self::assertSame('rejected', $r['status']);
        self::assertSame(PaAdvicePromptBuilder::MAX_MESSAGE_CHARS + 1, $r['length']);
    }

    public function testAProviderFailureIsReported(): void
    {
        $this->failure = new PaAdviceUnavailableException(PaAdviceUnavailableException::TIMEOUT, 'timed out');
        $r = $this->tester()->run(self::pa(), self::payload());

        self::assertSame('unavailable', $r['status']);
        self::assertSame(PaAdviceUnavailableException::TIMEOUT, $r['reason']);
        self::assertNotSame('', $r['system']);
    }
}
