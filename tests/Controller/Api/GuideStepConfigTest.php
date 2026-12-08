<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\GuideStep;
use App\Enum\GuideAnchor;
use App\Enum\GuideMoment;
use App\Enum\GuideSignal;
use App\Enum\GuideTarget;
use App\Repository\GameConfigRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The `guideEnabled` + `guideSteps` game-config keys (Courtney, 2026-12-06): active lines only,
 * steps in order before moments, in the exact shape the app reads.
 */
class GuideStepConfigTest extends WebTestCase
{
    private const PREFIX = 'test-guide-';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = self::getContainer()->get(EntityManagerInterface::class);
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM guide_step WHERE slug LIKE :p', ['p' => self::PREFIX . '%']);
    }

    private function step(string $slug, int $position, bool $active = true): GuideStep
    {
        $s = new GuideStep();
        $s->setSlug(self::PREFIX . $slug);
        $s->setKind(GuideStep::KIND_STEP);
        $s->setPosition($position);
        $s->setTitle('Meet your squad');
        $s->setMessage('These are your players at {club}.');
        $s->setTarget(GuideTarget::SQUAD);
        $s->setSignal(GuideSignal::SCREEN_OPENED);
        $s->setUnlockWeek(1);
        $s->setScreenNote('  ');
        $s->setIsActive($active);
        $this->em->persist($s);

        return $s;
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $this->client->request('GET', '/api/game-config');
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    public function testServesActiveLinesStepsInOrderThenMoments(): void
    {
        $moment = new GuideStep();
        $moment->setSlug(self::PREFIX . 'moment');
        $moment->setKind(GuideStep::KIND_MOMENT);
        $moment->setPosition(1);
        $moment->setTitle('First defeat');
        $moment->setMessage('A defeat.');
        $moment->setTarget(GuideTarget::MANAGER);
        $moment->setMoment(GuideMoment::FIRST_DEFEAT);
        $moment->setSignal(GuideSignal::WEEK_ADVANCED); // ignored for moments
        $this->em->persist($moment);
        $this->step('second', 20);
        $this->step('first', 10);
        $this->step('off', 5, active: false);
        $this->em->flush();

        $config = $this->config();
        self::assertIsBool($config['guideEnabled'] ?? null);
        $mine = array_values(array_filter($config['guideSteps'], static fn (array $s) => str_starts_with($s['slug'], self::PREFIX)));

        self::assertSame([self::PREFIX . 'first', self::PREFIX . 'second', self::PREFIX . 'moment'], array_column($mine, 'slug'));
        self::assertSame([
            'slug'        => self::PREFIX . 'first',
            'kind'        => 'step',
            'position'    => 10,
            'title'       => 'Meet your squad',
            'message'     => 'These are your players at {club}.',
            'buttonLabel' => null,
            'target'      => 'squad',
            'screenNote'  => null,
            'signal'      => 'screen_opened',
            'unlockWeek'  => 1,
            'moment'      => null,
            'anchor'      => null,
        ], $mine[0]);
        self::assertSame('first_defeat', $mine[2]['moment']);
        self::assertNull($mine[2]['signal']);
        self::assertNull($mine[2]['unlockWeek']);
    }

    public function testSwitchIsServed(): void
    {
        $config = self::getContainer()->get(GameConfigRepository::class)->getConfig(flush: true);
        $was = $config->isGuideEnabled();
        $config->setGuideEnabled(true);
        $this->em->flush();
        try {
            self::assertTrue($this->config()['guideEnabled']);
        } finally {
            $config->setGuideEnabled($was);
            $this->em->flush();
        }
    }

    public function testServesTourStopsAndTutorialPartsWithTheirAnchor(): void
    {
        $tour = new GuideStep();
        $tour->setSlug(self::PREFIX . 'tour');
        $tour->setKind(GuideStep::KIND_TOUR);
        $tour->setPosition(10);
        $tour->setTitle('Inbox');
        $tour->setMessage('Everything lands in your Inbox.');
        $tour->setTarget(GuideTarget::INBOX);
        $tour->setAnchor(GuideAnchor::INBOX);
        $tour->setSignal(GuideSignal::SCREEN_OPENED); // ignored for tour stops
        $this->em->persist($tour);
        $this->em->flush();

        $mine = array_values(array_filter($this->config()['guideSteps'], static fn (array $s) => str_starts_with($s['slug'], self::PREFIX)));
        self::assertCount(1, $mine);
        self::assertSame('tour', $mine[0]['kind']);
        self::assertSame('inbox', $mine[0]['anchor']);
        self::assertNull($mine[0]['signal']);
        self::assertNull($mine[0]['unlockWeek']);
    }

    public function testTourAndTutorialNeedAMatchingAnchor(): void
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        $line = new GuideStep();
        $line->setSlug(self::PREFIX . 'cup');
        $line->setKind(GuideStep::KIND_TUTORIAL);
        $line->setTitle('Ladder');
        $line->setMessage('Win and get paid.');
        $line->setTarget(GuideTarget::TOURNAMENTS);
        self::assertCount(1, $validator->validate($line), 'no anchor');
        $line->setAnchor(GuideAnchor::STAFF);
        self::assertCount(1, $validator->validate($line), 'tour anchor on a tutorial part');
        $line->setAnchor(GuideAnchor::CUP_LADDER);
        self::assertCount(0, $validator->validate($line));
    }
}
