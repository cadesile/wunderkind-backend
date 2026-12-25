<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Entity\TournamentCard\CardPack;
use App\Entity\TournamentCard\PackReward;
use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardEffectType;
use App\Enum\TournamentCard\CardFamily;
use App\Enum\TournamentCard\CardPackStatus;
use App\Enum\TournamentCard\CardVerdict;
use App\Repository\TournamentCard\CardPackBandRepository;
use App\Repository\TournamentCard\CompetitionResultCardRepository;
use App\Repository\TournamentCard\TournamentCardDefinitionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The landing page's Tournament Cards section (#cards): the live card catalogue, the three
 * pack bands, how packs are earned, and a few honest counts.
 *
 * Everything is read from the same tables the app's boot config reads (cards, pack bands,
 * pack rewards), so the page changes when the admin changes the catalogue. Nothing here is
 * about any one owner: counts are totals only, and no card that is still private (unplayed,
 * or waiting on a result) is ever read.
 *
 * Bands are words only (Low / Mid / High), never numbers — the same rule as the app.
 *
 * Cached for 10 minutes, like the plot map and the Rich List.
 */
final class CardShowcaseService
{
    private const CACHE_KEY = 'landing_card_showcase_v1';
    private const CACHE_TTL = 600;

    /** The fanned hand at the top of the section, in fan order (left to right). */
    private const HAND = [
        CardEffectType::TEAM_TALK,
        CardEffectType::GIANT_KILLER,
        CardEffectType::STAR_TURN,
        CardEffectType::SPOT_KICK_ACE,
        CardEffectType::CALM_HEADS,
    ];

    /** The counter-card example: Calm Heads meeting the Team Talk it targets first. */
    private const COUNTER_PAIR = [CardEffectType::TEAM_TALK, CardEffectType::CALM_HEADS];

    /**
     * English blurbs, the same lines the app ships under tcard.effect.<value>.blurb. A
     * definition's own description wins when the admin has written one.
     */
    private const BLURBS = [
        'fresh_legs'       => 'Your players start fresher.',
        'team_talk'        => 'The squad is fired up.',
        'togetherness'     => 'The team plays as one.',
        'tactical_edge'    => "You've studied their game plan.",
        'giant_killer'     => 'Stronger against bigger clubs.',
        'clean_hands'      => 'Fewer bookings.',
        'spot_kick_ace'    => 'Wins shoot-outs more often.',
        'star_turn'        => 'One player raises their game.',
        'prize_boost'      => 'A bigger prize if you win this round.',
        'fee_back'         => 'Your entry fee back if you go out in the first round.',
        'scout_report'     => "We know what they're planning.",
        'calm_heads'       => "Their pep talk won't work.",
        'tactical_reset'   => 'Their homework is wasted.',
        'clean_sheet_pact' => "Their Low cards won't work.",
    ];

    private const BAND_ORDER = ['low' => 0, 'mid' => 1, 'high' => 2];

    public function __construct(
        private readonly TournamentCardDefinitionRepository $definitionRepository,
        private readonly CardPackBandRepository $bandRepository,
        private readonly CompetitionResultCardRepository $resultCardRepository,
        private readonly EntityManagerInterface $em,
        private readonly CacheInterface $cache,
    ) {}

    /**
     * @return array{
     *     cards: list<array<string, mixed>>, hand: list<array<string, mixed>>, counter: ?array{boost: array, counter: array},
     *     families: array<string, int>, packs: list<array<string, mixed>>, rewards: list<array{trigger: string, band: string, count: int}>,
     *     stats: array{packsOpened24h: int, cardsRevealed7d: int, decisive7d: int}
     * }|null  null when the catalogue has no active card (the section then renders nothing)
     */
    public function getShowcase(): ?array
    {
        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): ?array {
            $item->expiresAfter(self::CACHE_TTL);

            return $this->build(new \DateTimeImmutable());
        });
    }

    private function build(\DateTimeImmutable $now): ?array
    {
        $definitions = $this->definitionRepository->findBy(['active' => true], ['slug' => 'ASC']);
        if ($definitions === []) {
            return null;
        }

        // One card per effect: the catalogue holds a Low, Mid and High of most effects, and
        // the page shows what each card DOES, so the Mid copy stands in for the effect where
        // there is one.
        $byEffect = [];
        foreach ($definitions as $d) {
            $key = $d->getEffectType()->value;
            $current = $byEffect[$key] ?? null;
            if ($current === null || ($d->getBand() === CardBand::MID && $current->getBand() !== CardBand::MID)) {
                $byEffect[$key] = $d;
            }
        }

        $cards = [];
        foreach (CardEffectType::cases() as $effect) {
            if (isset($byEffect[$effect->value])) {
                $cards[$effect->value] = $this->card($byEffect[$effect->value]);
            }
        }

        $families = ['boost' => 0, 'counter' => 0, 'money' => 0];
        foreach ($cards as $c) {
            $families[$c['family']] = ($families[$c['family']] ?? 0) + 1;
        }

        // The fan shows a Low, Mid and High so the three band words are all on screen.
        $handBands = ['low', 'mid', 'high', 'mid', 'low'];
        $hand = [];
        foreach (self::HAND as $i => $effect) {
            if (isset($cards[$effect->value])) {
                $hand[] = ['band' => $handBands[$i] ?? 'mid'] + $cards[$effect->value];
            }
        }
        if (count($hand) < 3) {
            $hand = array_slice(array_values($cards), 0, 5);
        }

        [$boostEffect, $counterEffect] = self::COUNTER_PAIR;
        $counter = isset($cards[$boostEffect->value], $cards[$counterEffect->value])
            ? ['boost' => $cards[$boostEffect->value], 'counter' => $cards[$counterEffect->value]]
            : null;

        $packs = [];
        foreach ($this->bandRepository->findAll() as $band) {
            $packs[] = [
                'band'         => $band->getBand()->value,
                'label'        => $band->getBand()->label(),
                'name'         => $band->getName() ?: $band->getBand()->label() . ' pack',
                'colour'       => $band->getColour(),
                'art'          => $band->getArt(),
                'cardsPerPack' => $band->getCardsPerPack(),
                'onSale'       => $band->isOnSale(),
            ];
        }
        usort($packs, static fn (array $a, array $b) => (self::BAND_ORDER[$a['band']] ?? 9) <=> (self::BAND_ORDER[$b['band']] ?? 9));

        $rewards = [];
        foreach ($this->em->getRepository(PackReward::class)->findBy(['active' => true]) as $r) {
            $rewards[] = ['trigger' => $r->getTrigger()->value, 'band' => $r->getBand()->label(), 'count' => $r->getPackCount()];
        }
        $triggerOrder = ['season_finished' => 0, 'mandate_hit' => 1, 'mandate_beaten' => 2];
        usort($rewards, static fn (array $a, array $b) => ($triggerOrder[$a['trigger']] ?? 9) <=> ($triggerOrder[$b['trigger']] ?? 9));

        $weekAgo = $now->modify('-7 days');

        return [
            'cards'    => array_values($cards),
            'hand'     => $hand,
            'counter'  => $counter,
            'families' => $families,
            'packs'    => $packs,
            'rewards'  => $rewards,
            'stats'    => [
                'packsOpened24h'  => $this->countPacksOpenedSince($now->modify('-24 hours')),
                'cardsRevealed7d' => $this->resultCardRepository->countRevealedSince($weekAgo),
                'decisive7d'      => count($this->resultCardRepository->findRevealedSince($weekAgo, [CardVerdict::DECISIVE], 1000)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function card(TournamentCardDefinition $d): array
    {
        $effect = $d->getEffectType();

        return [
            'effect' => $effect->value,
            'family' => match ($effect->family()) {
                CardFamily::COUNTER => 'counter',
                CardFamily::MONEY   => 'money',
                default             => 'boost',
            },
            'band'   => $d->getBand()->value,
            'name'   => $d->getName() ?: $effect->label(),
            'blurb'  => $d->getDescription() ?: (self::BLURBS[$effect->value] ?? ''),
            'art'    => $d->getArt(),
        ];
    }

    private function countPacksOpenedSince(\DateTimeImmutable $since): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(CardPack::class, 'p')
            ->where('p.status = :opened')
            ->andWhere('p.openedAt >= :since')
            ->setParameter('opened', CardPackStatus::OPENED)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
