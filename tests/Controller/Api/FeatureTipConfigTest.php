<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\FeatureTip;
use App\Enum\FeatureTipTarget;
use App\Enum\FeatureTipTrigger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The `featureTips` game-config key (Courtney, 2026-12-03): active, not-yet-ended tips, highest
 * priority first, in the exact shape the app reads.
 */
class FeatureTipConfigTest extends WebTestCase
{
    private const PREFIX = 'test-tip-';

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
        $this->em->getConnection()->executeStatement('DELETE FROM feature_tip WHERE slug LIKE :p', ['p' => self::PREFIX . '%']);
    }

    private function tip(string $slug, int $priority, bool $active = true, ?string $endsAt = null): FeatureTip
    {
        $tip = new FeatureTip();
        $tip->setSlug(self::PREFIX . $slug);
        $tip->setMessage('Have you tried {club} tournaments?');
        $tip->setTarget(FeatureTipTarget::TOURNAMENTS);
        $tip->setTrigger(FeatureTipTrigger::BALANCE_FALLING);
        $tip->setPriority($priority);
        $tip->setIsActive($active);
        $tip->setEndsAt($endsAt === null ? null : new \DateTimeImmutable($endsAt));
        $this->em->persist($tip);

        return $tip;
    }

    /** @return list<array<string, mixed>> */
    private function served(): array
    {
        $this->client->request('GET', '/api/game-config');
        self::assertResponseIsSuccessful();
        $tips = json_decode((string) $this->client->getResponse()->getContent(), true)['featureTips'] ?? null;
        self::assertIsArray($tips);

        return array_values(array_filter($tips, static fn (array $t) => str_starts_with($t['slug'], self::PREFIX)));
    }

    public function testServesActiveUnendedTipsHighestPriorityFirst(): void
    {
        $this->tip('low', 10);
        $high = $this->tip('high', 90);
        $high->setCountriesText('en, es ,EN');
        $high->setMinTier(2);
        $high->setMaxTier(5);
        $high->setMinWeek(3);
        $high->setShowLink(true);
        $this->tip('off', 99, active: false);
        $this->tip('ended', 99, endsAt: '-1 day');
        $this->tip('future-end', 20, endsAt: '+1 day');
        $this->em->flush();

        $tips = $this->served();

        self::assertSame(
            [self::PREFIX . 'high', self::PREFIX . 'future-end', self::PREFIX . 'low'],
            array_column($tips, 'slug'),
        );
        self::assertSame([
            'id'           => (string) $high->getId(),
            'slug'         => self::PREFIX . 'high',
            'message'      => 'Have you tried {club} tournaments?',
            'target'       => 'tournaments',
            'trigger'      => 'balance_falling',
            'screen'       => null,
            'priority'     => 90,
            'minWeek'      => 3,
            'countries'    => ['EN', 'ES'],
            'minTier'      => 2,
            'maxTier'      => 5,
            'onlyIfUnused' => true,
            'showLink'     => true,
            'startsAt'     => null,
            'endsAt'       => null,
        ], $tips[0]);
    }

    public function testEmptyCountriesMeansEveryCountry(): void
    {
        $tip = $this->tip('all', 50);
        $tip->setCountriesText(' , ');
        $this->em->flush();

        self::assertNull($this->served()[0]['countries']);
    }
}
