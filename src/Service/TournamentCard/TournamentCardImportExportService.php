<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Entity\TournamentCard\CardPackBand;
use App\Entity\TournamentCard\PackReward;
use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardDuration;
use App\Enum\TournamentCard\CardEffectType;
use App\Enum\TournamentCard\PackRewardTrigger;
use App\Repository\TournamentCard\CardPackBandRepository;
use App\Repository\TournamentCard\PackRewardRepository;
use App\Repository\TournamentCard\TournamentCardDefinitionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Export and import the tournament card catalogue (Courtney, 2026-12-15): card definitions,
 * pack bands (price range, colour, art, odds) and pack rewards, as one JSON file, so the set
 * can move between dev and prod.
 *
 * Matched on natural keys, never ids: cards by `slug`, pack bands by `band`, rewards by
 * `trigger`. Import upserts and NEVER deletes: owner cards reference definitions (RESTRICT), so
 * a card missing from the file is left alone, or switched off with `deactivateMissing`. Owner
 * collections, packs and per-result card records are game history and are never in the file.
 */
final class TournamentCardImportExportService
{
    public const VERSION = 1;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TournamentCardDefinitionRepository $definitions,
        private readonly CardPackBandRepository $bands,
        private readonly PackRewardRepository $rewards,
    ) {}

    /** @return array<string, mixed> */
    public function export(): array
    {
        $cards = $this->definitions->findBy([], ['slug' => 'ASC']);
        $bands = $this->bands->findAll();
        usort($bands, static fn (CardPackBand $a, CardPackBand $b) => $a->getBand()->rank() <=> $b->getBand()->rank());
        $rewards = $this->rewards->findAll();
        usort($rewards, static fn (PackReward $a, PackReward $b) => strcmp($a->getTrigger()->value, $b->getTrigger()->value));

        return [
            'version'    => self::VERSION,
            'kind'       => 'tournament_cards',
            'exportedAt' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'cards'      => array_map(static fn (TournamentCardDefinition $d) => [
                'slug'        => $d->getSlug(),
                'effectType'  => $d->getEffectType()->value,
                'band'        => $d->getBand()->value,
                'duration'    => $d->getDuration()->value,
                'name'        => $d->getName(),
                'description' => $d->getDescription(),
                'art'         => $d->getArt(),
                'weight'      => $d->getWeight(),
                'active'      => $d->isActive(),
            ], $cards),
            'packBands' => array_map(static fn (CardPackBand $b) => [
                'band'          => $b->getBand()->value,
                'name'          => $b->getName(),
                'priceMinPence' => $b->getPriceMinPence(),
                'priceMaxPence' => $b->getPriceMaxPence(),
                'colour'        => $b->getColour(),
                'art'           => $b->getArt(),
                'cardsPerPack'  => $b->getCardsPerPack(),
                'oddsLow'       => $b->getOddsLow(),
                'oddsMid'       => $b->getOddsMid(),
                'oddsHigh'      => $b->getOddsHigh(),
                'onSale'        => $b->isOnSale(),
            ], $bands),
            'packRewards' => array_map(static fn (PackReward $r) => [
                'trigger'   => $r->getTrigger()->value,
                'band'      => $r->getBand()->value,
                'packCount' => $r->getPackCount(),
                'active'    => $r->isActive(),
            ], $rewards),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{created: int, updated: int, unchanged: int, deactivated: int, skipped: int, errors: list<string>}
     */
    public function import(array $data, bool $dryRun, bool $deactivateMissing = false): array
    {
        $r = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0, 'skipped' => 0, 'errors' => []];

        if (($data['kind'] ?? 'tournament_cards') !== 'tournament_cards') {
            $r['errors'][] = 'This is not a tournament cards export (kind is "' . (string) $data['kind'] . '").';

            return $r;
        }
        if ((int) ($data['version'] ?? self::VERSION) > self::VERSION) {
            $r['errors'][] = 'The file is from a newer version (' . (int) $data['version'] . ') than this server understands.';

            return $r;
        }

        $seenSlugs = [];
        foreach (\is_array($data['cards'] ?? null) ? $data['cards'] : [] as $i => $row) {
            $this->importCard($row, $i, $r, $seenSlugs);
        }
        foreach (\is_array($data['packBands'] ?? null) ? $data['packBands'] : [] as $i => $row) {
            $this->importBand($row, $i, $r);
        }
        foreach (\is_array($data['packRewards'] ?? null) ? $data['packRewards'] : [] as $i => $row) {
            $this->importReward($row, $i, $r);
        }

        if ($deactivateMissing && $seenSlugs !== []) {
            foreach ($this->definitions->findBy(['active' => true]) as $def) {
                if (!isset($seenSlugs[$def->getSlug()])) {
                    $def->setActive(false);
                    $r['deactivated']++;
                }
            }
        }

        if ($dryRun) {
            // Nothing was persisted for new rows and changes to managed ones are thrown away.
            $this->em->clear();
        } else {
            $this->em->flush();
        }

        return $r;
    }

    /** @param array<string, true> $seenSlugs */
    private function importCard(mixed $row, int|string $i, array &$r, array &$seenSlugs): void
    {
        $slug = \is_array($row) ? trim((string) ($row['slug'] ?? '')) : '';
        $effect = \is_array($row) ? CardEffectType::tryFrom((string) ($row['effectType'] ?? '')) : null;
        $band = \is_array($row) ? CardBand::tryFrom((string) ($row['band'] ?? '')) : null;
        $duration = \is_array($row) ? CardDuration::tryFrom((string) ($row['duration'] ?? CardDuration::MATCH->value)) : null;
        if ($slug === '' || $effect === null || $band === null || $duration === null) {
            $r['skipped']++;
            $r['errors'][] = \sprintf('Card %s: needs slug, a known effectType, band (low/mid/high) and duration (match/cup).', \is_array($row) && isset($row['slug']) ? '"' . $row['slug'] . '"' : '#' . $i);

            return;
        }
        $seenSlugs[$slug] = true;

        $def = $this->definitions->findOneBy(['slug' => $slug]);
        $isNew = $def === null;
        $before = $isNew ? null : $this->cardState($def);
        $def ??= new TournamentCardDefinition($slug, $effect, $band);
        // Every card plays in one round (2026-12-25), so an older file's 'cup' is read as 'match'.
        $def->setEffectType($effect)->setBand($band)->setDuration(CardDuration::MATCH)
            ->setName(isset($row['name']) ? (string) $row['name'] : null)
            ->setDescription(isset($row['description']) ? (string) $row['description'] : null)
            ->setArt(\is_array($row['art'] ?? null) ? $row['art'] : null)
            ->setWeight((int) ($row['weight'] ?? 10))
            ->setActive((bool) ($row['active'] ?? true));

        if ($isNew) {
            $this->em->persist($def);
            $r['created']++;
        } elseif ($before !== $this->cardState($def)) {
            $r['updated']++;
        } else {
            $r['unchanged']++;
        }
    }

    private function importBand(mixed $row, int|string $i, array &$r): void
    {
        $band = \is_array($row) ? CardBand::tryFrom((string) ($row['band'] ?? '')) : null;
        if ($band === null) {
            $r['skipped']++;
            $r['errors'][] = \sprintf('Pack band #%s: band must be low, mid or high.', $i);

            return;
        }
        $min = (int) ($row['priceMinPence'] ?? 0);
        $max = (int) ($row['priceMaxPence'] ?? 0);
        if ($min <= 0 || $max < $min) {
            $r['skipped']++;
            $r['errors'][] = \sprintf('Pack band %s: priceMinPence must be above 0 and no more than priceMaxPence.', $band->value);

            return;
        }

        $entity = $this->bands->findOneBy(['band' => $band]);
        $isNew = $entity === null;
        $before = $isNew ? null : $this->bandState($entity);
        $entity ??= new CardPackBand($band);
        $entity->setName(isset($row['name']) ? (string) $row['name'] : null)
            ->setPriceMinPence($min)->setPriceMaxPence($max)
            ->setColour(isset($row['colour']) ? (string) $row['colour'] : null)
            ->setArt(\is_array($row['art'] ?? null) ? $row['art'] : null)
            ->setCardsPerPack((int) ($row['cardsPerPack'] ?? 5))
            ->setOddsLow((int) ($row['oddsLow'] ?? 0))
            ->setOddsMid((int) ($row['oddsMid'] ?? 0))
            ->setOddsHigh((int) ($row['oddsHigh'] ?? 0))
            ->setOnSale((bool) ($row['onSale'] ?? true));

        if ($isNew) {
            $this->em->persist($entity);
            $r['created']++;
        } elseif ($before !== $this->bandState($entity)) {
            $r['updated']++;
        } else {
            $r['unchanged']++;
        }
    }

    private function importReward(mixed $row, int|string $i, array &$r): void
    {
        $trigger = \is_array($row) ? PackRewardTrigger::tryFrom((string) ($row['trigger'] ?? '')) : null;
        $band = \is_array($row) ? CardBand::tryFrom((string) ($row['band'] ?? '')) : null;
        if ($trigger === null || $band === null) {
            $r['skipped']++;
            $r['errors'][] = \sprintf('Pack reward #%s: needs a known trigger and band.', $i);

            return;
        }

        $entity = $this->rewards->findOneBy(['trigger' => $trigger]);
        $isNew = $entity === null;
        $before = $isNew ? null : [$entity->getBand(), $entity->getPackCount(), $entity->isActive()];
        $entity ??= new PackReward($trigger, $band);
        $entity->setBand($band)->setPackCount((int) ($row['packCount'] ?? 1))->setActive((bool) ($row['active'] ?? true));

        if ($isNew) {
            $this->em->persist($entity);
            $r['created']++;
        } elseif ($before !== [$entity->getBand(), $entity->getPackCount(), $entity->isActive()]) {
            $r['updated']++;
        } else {
            $r['unchanged']++;
        }
    }

    private function cardState(TournamentCardDefinition $d): string
    {
        return (string) json_encode([$d->getEffectType()->value, $d->getBand()->value, $d->getDuration()->value, $d->getName(), $d->getDescription(), $d->getArt(), $d->getWeight(), $d->isActive()]);
    }

    private function bandState(CardPackBand $b): string
    {
        return (string) json_encode([$b->getName(), $b->getPriceMinPence(), $b->getPriceMaxPence(), $b->getColour(), $b->getArt(), $b->getCardsPerPack(), $b->getOddsLow(), $b->getOddsMid(), $b->getOddsHigh(), $b->isOnSale()]);
    }
}
