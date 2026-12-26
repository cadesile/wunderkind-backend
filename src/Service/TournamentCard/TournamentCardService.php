<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Entity\Competition\ActiveCompetition;
use App\Entity\Competition\CompetitionEntrant;
use App\Entity\Competition\CompetitionResult;
use App\Entity\Competition\CompetitionRound;
use App\Entity\TournamentCard\CardPack;
use App\Entity\TournamentCard\CardPackBand;
use App\Entity\TournamentCard\CompetitionResultCard;
use App\Entity\TournamentCard\OwnerTournamentCard;
use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Entity\User;
use App\Enum\TournamentCard\CardEffectType;
use App\Enum\TournamentCard\CardFamily;
use App\Enum\TournamentCard\CardPackStatus;
use App\Enum\TournamentCard\CardVerdict;
use App\Enum\TournamentCard\OwnerCardStatus;
use App\Repository\TournamentCard\CardPackBandRepository;
use App\Repository\TournamentCard\CardPackRepository;
use App\Repository\TournamentCard\CompetitionResultCardRepository;
use App\Repository\TournamentCard\OwnerTournamentCardRepository;
use App\Repository\TournamentCard\TournamentCardDefinitionRepository;
use App\Repository\UserLedgerRepository;
use App\Service\Competition\BracketLabeler;
use App\Service\Competition\RewardApplierService;
use App\Service\MatchEngine\MatchEngineResult;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tournament cards outside the pack shop: the boot config, an owner's collection, playing
 * cards into a cup entry, giving them back on withdrawal, and everything a played tie does
 * with them (plan, verdicts, stored report, money cards, spending).
 */
final class TournamentCardService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TournamentCardDefinitionRepository $definitionRepository,
        private readonly CardPackBandRepository $bandRepository,
        private readonly CardPackRepository $packRepository,
        private readonly OwnerTournamentCardRepository $cardRepository,
        private readonly CompetitionResultCardRepository $resultCardRepository,
        private readonly UserLedgerRepository $ledgerRepository,
        private readonly CardPackService $packService,
        private readonly RewardApplierService $rewardApplier,
        private readonly CardMatchPlanner $planner = new CardMatchPlanner(),
    ) {}

    // ── Boot config + collection ─────────────────────────────────────────────────────────

    /** Everything the app caches at boot: the catalogue and this week's shop. */
    public function config(\DateTimeImmutable $now): array
    {
        $packs = [];
        foreach ($this->bandRepository->findAll() as $band) {
            $packs[] = $this->bandToArray($band, $now);
        }
        usort($packs, static fn (array $a, array $b) => ['low' => 0, 'mid' => 1, 'high' => 2][$a['band']] <=> ['low' => 0, 'mid' => 1, 'high' => 2][$b['band']]);

        return [
            'weekKey' => CardPackPricing::weekKey($now),
            'packs'   => $packs,
            'cards'   => array_map(
                static fn (TournamentCardDefinition $d) => $d->toArray(),
                $this->definitionRepository->findBy(['active' => true], ['slug' => 'ASC']),
            ),
            'rules' => [
                'oneCardPerEffect' => true,
            ],
        ];
    }

    public function bandToArray(CardPackBand $band, \DateTimeImmutable $now): array
    {
        return [
            'band'         => $band->getBand()->value,
            'name'         => $band->getName(),
            'colour'       => $band->getColour(),
            'art'          => $band->getArt(),
            'cardsPerPack' => $band->getCardsPerPack(),
            'onSale'       => $band->isOnSale(),
            'pricePence'   => CardPackPricing::priceFor($band, $now),
        ];
    }

    /** The owner's cards (not yet opened packs' cards stay hidden) and packs, plus their balance. */
    public function collection(User $owner): array
    {
        $cards = [];
        foreach ($this->cardRepository->findBy(['owner' => $owner], ['createdAt' => 'DESC', 'id' => 'ASC']) as $card) {
            $pack = $card->getPack();
            if ($pack !== null && $pack->getStatus() !== CardPackStatus::OPENED) {
                continue;
            }
            $cards[] = $card->toArray();
        }

        $packs = [];
        foreach ($this->packRepository->findBy(['owner' => $owner], ['createdAt' => 'DESC']) as $pack) {
            if ($pack->getStatus() === CardPackStatus::OPENED) {
                continue;
            }
            $packs[] = $this->packService->packToArray($pack);
        }

        return [
            'cards'        => $cards,
            'packs'        => $packs,
            'balancePence' => $this->ledgerRepository->getCurrentBalance($owner),
        ];
    }

    // ── Registration ─────────────────────────────────────────────────────────────────────

    /**
     * Play cards into a new entry, inside register()'s transaction and under its competition
     * lock. Every id must be the owner's and READY. Each card is played in ONE round (Courtney,
     * 2026-12-25): $cardRounds says which; a client that does not send it (older apps) gets its
     * cards spread over the rounds from the first one. The UPDATE's own WHERE is the guard, so
     * a card raced into another cup is caught here.
     *
     * @param list<string>      $cardIds
     * @param array<mixed>      $cardRounds card id => 1-based round index, or empty
     * @throws \DomainException cards_not_allowed | too_many_cards | duplicate_card_effect | card_wrong_round | card_unavailable
     */
    public function enterCards(Connection $connection, User $owner, string $entrantId, array $cardIds, array $cardRounds, int $perRound, int $rounds): void
    {
        $cardIds = array_values(array_unique(array_filter(array_map('strval', $cardIds), static fn (string $id) => $id !== '')));
        if ($cardIds === []) {
            return;
        }
        if ($perRound <= 0) {
            throw new \DomainException('cards_not_allowed');
        }
        if (count($cardIds) > $perRound * $rounds) {
            throw new \DomainException('too_many_cards');
        }
        foreach ($cardIds as $id) {
            if (!\Symfony\Component\Uid\Uuid::isValid($id)) {
                throw new \DomainException('card_unavailable');
            }
        }

        $rows = $connection->fetchAllKeyValue(
            'SELECT c.id, d.effect_type FROM owner_tournament_card c
               JOIN tournament_card_definition d ON d.id = c.definition_id
          LEFT JOIN card_pack p ON p.id = c.pack_id
              WHERE c.id IN (:ids) AND c.owner_id = :owner AND c.status = :ready
                AND (p.id IS NULL OR p.status = :opened)
              FOR UPDATE OF c',
            ['ids' => $cardIds, 'owner' => (string) $owner->getId(), 'ready' => OwnerCardStatus::READY->value, 'opened' => CardPackStatus::OPENED->value],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING],
        );
        $effects = [];
        foreach ($cardIds as $id) {
            $effects[$id] = $rows[strtolower($id)] ?? throw new \DomainException('card_unavailable');
        }

        foreach (CardRoundPlan::assign($effects, $cardRounds, $perRound, $rounds) as $id => $round) {
            $connection->executeStatement(
                'UPDATE owner_tournament_card SET status = :entered, entrant_id = :entrant, round_index = :round, entered_at = NOW()
                  WHERE id = :id AND owner_id = :owner AND status = :ready',
                ['entered' => OwnerCardStatus::ENTERED->value, 'entrant' => $entrantId, 'round' => $round, 'id' => $id, 'owner' => (string) $owner->getId(), 'ready' => OwnerCardStatus::READY->value],
            );
        }
    }

    /** Withdrawal or a cancelled cup: the entry's unplayed cards go back to the collection. */
    public function releaseCards(Connection $connection, string $entrantId): int
    {
        return (int) $connection->executeStatement(
            'UPDATE owner_tournament_card SET status = :ready, entrant_id = NULL, round_index = NULL, entered_at = NULL
              WHERE entrant_id = :entrant AND status = :entered',
            ['ready' => OwnerCardStatus::READY->value, 'entrant' => $entrantId, 'entered' => OwnerCardStatus::ENTERED->value],
        );
    }

    /** A round this entry got through without playing (walkover, bye): its card was never used. */
    public function releaseRound(CompetitionEntrant $entrant, int $roundIndex): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE owner_tournament_card SET status = :ready, entrant_id = NULL, round_index = NULL, entered_at = NULL
              WHERE entrant_id = :entrant AND status = :entered AND round_index = :round',
            ['ready' => OwnerCardStatus::READY->value, 'entrant' => (string) $entrant->getId(), 'entered' => OwnerCardStatus::ENTERED->value, 'round' => $roundIndex],
        );
    }

    /**
     * The entry's run is over. Cards set for $fromRound or later were never played and go back
     * to the collection. Cards entered under the old rules (no round, or 0 = the whole cup) are
     * spent with the run, as they always were.
     */
    public function closeRun(CompetitionEntrant $entrant, int $fromRound): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement(
            'UPDATE owner_tournament_card SET status = :ready, entrant_id = NULL, round_index = NULL, entered_at = NULL
              WHERE entrant_id = :entrant AND status = :entered AND round_index >= :from',
            ['ready' => OwnerCardStatus::READY->value, 'entrant' => (string) $entrant->getId(), 'entered' => OwnerCardStatus::ENTERED->value, 'from' => max(1, $fromRound)],
        );
        $connection->executeStatement(
            'UPDATE owner_tournament_card SET status = :spent, spent_at = NOW()
              WHERE entrant_id = :entrant AND status = :entered AND COALESCE(round_index, 0) = 0',
            ['spent' => OwnerCardStatus::SPENT->value, 'entrant' => (string) $entrant->getId(), 'entered' => OwnerCardStatus::ENTERED->value],
        );
    }

    /**
     * The cards an entry plays in one round: those assigned to it, plus any card entered under
     * the old rules (see OwnerTournamentCard::$roundIndex) that is still live.
     *
     * @return list<OwnerTournamentCard>
     */
    public function enteredCards(CompetitionEntrant $entrant, int $roundIndex): array
    {
        // Refreshed: cards are entered and released with raw SQL, which managed copies don't see.
        return $this->cardRepository->createQueryBuilder('c')
            ->where('c.entrant = :entrant AND c.status = :entered')
            ->andWhere('c.roundIndex IS NULL OR c.roundIndex IN (:rounds)')
            ->setParameter('entrant', $entrant)
            ->setParameter('entered', OwnerCardStatus::ENTERED)
            ->setParameter('rounds', [OwnerTournamentCard::WHOLE_CUP, $roundIndex])
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)
            ->getResult();
    }

    /** Viewer-only block for the owner's own entry: never put in a shared or cached document. */
    public function entryCardsToArray(CompetitionEntrant $entrant): array
    {
        return array_map(
            static fn (OwnerTournamentCard $c) => $c->toArray(),
            $this->cardRepository->findBy(['entrant' => $entrant], ['enteredAt' => 'ASC', 'id' => 'ASC']),
        );
    }

    // ── Playing a tie ────────────────────────────────────────────────────────────────────

    /** @param list<OwnerTournamentCard> $cards @return list<PlayedCard> */
    public static function toPlayed(array $cards): array
    {
        $out = [];
        foreach ($cards as $card) {
            $played = PlayedCard::fromSnapshot((string) $card->getId(), $card->getDefinition()->toArray());
            if ($played !== null) {
                $out[] = $played;
            }
        }

        return $out;
    }

    public function plan(array $homeCards, array $awayCards): CardMatchPlan
    {
        return $this->planner->plan(self::toPlayed($homeCards), self::toPlayed($awayCards));
    }

    /** Re-plan as if one side had brought no cards at all (its counters gone too). */
    public function planWithout(array $homeCards, array $awayCards, string $side): CardMatchPlan
    {
        return $side === 'home'
            ? $this->planner->plan([], self::toPlayed($awayCards))
            : $this->planner->plan(self::toPlayed($homeCards), []);
    }

    /**
     * Store each card's report line, pay money cards, and spend what is used up.
     *
     * @param array<string, list<OwnerTournamentCard>> $cardsBySide
     * @param array<string, MatchEngineResult|null>   $replays side => the tie replayed without that side's cards
     */
    public function recordTie(
        CompetitionResult $result,
        CompetitionRound $round,
        CompetitionEntrant $home,
        CompetitionEntrant $away,
        CompetitionEntrant $winner,
        CardMatchPlan $plan,
        MatchEngineResult $actual,
        array $cardsBySide,
        array $replays,
    ): void {
        $entrants = ['home' => $home, 'away' => $away];
        $activeCompetition = $round->getActiveCompetition();
        $isFinal = $round->getRoundIndex() >= count(BracketLabeler::labelsForCapacity($activeCompetition->getEntrantCapacity()));
        $raw = $actual->computationAudit['tournamentCards'] ?? null;

        foreach (['home', 'away'] as $side) {
            $cards = $cardsBySide[$side] ?? [];
            if ($cards === []) {
                continue;
            }
            $entrant = $entrants[$side];
            $won     = $winner === $entrant;
            $sideVerdict = self::sideVerdict($side, $actual, $replays[$side] ?? null);

            foreach ($cards as $card) {
                $played = PlayedCard::fromSnapshot((string) $card->getId(), $card->getDefinition()->toArray());
                if ($played === null) {
                    continue;
                }
                $audit = [];
                if ($plan->isCancelled($played)) {
                    $verdict = CardVerdict::CANCELLED;
                    $audit['cancelledBy'] = $plan->cancelled[$played->ownerCardId];
                } else {
                    $verdict = match (true) {
                        $played->effect->family() === CardFamily::COUNTER => ($plan->counterHits[$played->ownerCardId] ?? []) === [] ? CardVerdict::NOT_NEEDED : $sideVerdict,
                        $played->effect === CardEffectType::PRIZE_BOOST   => $won ? CardVerdict::HELPED : CardVerdict::NOT_NEEDED,
                        $played->effect === CardEffectType::FEE_BACK      => (!$won && $round->getRoundIndex() === 1) ? CardVerdict::HELPED : CardVerdict::NOT_NEEDED,
                        $played->effect === CardEffectType::SPOT_KICK_ACE => $actual->wentToPenalties ? $sideVerdict : CardVerdict::NOT_NEEDED,
                        $played->effect === CardEffectType::GIANT_KILLER  => self::wasUnderdog($side, $raw) ? $sideVerdict : CardVerdict::NOT_NEEDED,
                        default => $sideVerdict,
                    };
                    if ($played->effect->family() === CardFamily::COUNTER) {
                        $audit['cancelled'] = $plan->counterHits[$played->ownerCardId] ?? [];
                    }
                }

                $this->em->persist(new CompetitionResultCard(
                    $result,
                    $entrant,
                    $side,
                    $card,
                    $card->getDefinition()->toArray(),
                    $verdict,
                    $plan->cancelled[$played->ownerCardId] ?? null,
                    'tcard.report.' . $verdict->value,
                    $audit + ['modifiers' => $plan->modifiers->toAudit()],
                    CardMoment::for($played, $side, $verdict, $actual),
                ));

                // Money cards pay as their own inbox offer, idempotent per entry + round.
                if ($verdict === CardVerdict::HELPED && $played->effect === CardEffectType::PRIZE_BOOST) {
                    $totalRounds = count(BracketLabeler::labelsForCapacity($activeCompetition->getEntrantCapacity()));
                    $prize = RewardApplierService::roundPrizePence($activeCompetition->getTemplate()->getVictorPrize(), $round->getRoundIndex(), $totalRounds);
                    $amount = intdiv((int) round($prize * TournamentCardRules::value(TournamentCardRules::PRIZE_BOOST, $played->band)), 100) * 100;
                    $this->rewardApplier->applyCardBonus($entrant, $activeCompetition, 'card_prize_boost:' . $round->getRoundIndex(), $amount, 'prize_boost');
                } elseif ($verdict === CardVerdict::HELPED && $played->effect === CardEffectType::FEE_BACK) {
                    $fee = $activeCompetition->getTemplate()->getEntryFeePence();
                    $amount = intdiv((int) round($fee * TournamentCardRules::value(TournamentCardRules::FEE_BACK, $played->band)), 100) * 100;
                    $this->rewardApplier->applyCardBonus($entrant, $activeCompetition, 'card_fee_back', $amount, 'fee_back');
                }

                // Spent after its tie; a whole-cup card from the old rules once the run is over.
                $runOver = !$won || $isFinal;
                if ($card->getRoundIndex() !== OwnerTournamentCard::WHOLE_CUP || $runOver) {
                    $card->markSpent();
                }
            }
        }
    }

    /**
     * Decisive: the tie flips without the side's cards. Helped: same winner, better margin.
     * Margin counts a shoot-out as half a goal, so winning a shoot-out you would have lost is
     * decisive and winning it 5-4 instead of losing by a goal is helped.
     */
    public static function sideVerdict(string $side, MatchEngineResult $actual, ?MatchEngineResult $replay): CardVerdict
    {
        if ($replay === null) {
            return CardVerdict::NO_DIFFERENCE;
        }
        $a = self::margin($side, $actual);
        $r = self::margin($side, $replay);
        if ($a > 0 && $r < 0) {
            return CardVerdict::DECISIVE;
        }

        return $a > $r ? CardVerdict::HELPED : CardVerdict::NO_DIFFERENCE;
    }

    private static function margin(string $side, MatchEngineResult $m): float
    {
        $own = $side === 'home' ? $m->homeScore : $m->awayScore;
        $opp = $side === 'home' ? $m->awayScore : $m->homeScore;
        $margin = (float) ($own - $opp);
        if ($margin === 0.0 && $m->wentToPenalties) {
            $ownPens = $side === 'home' ? $m->penaltyHomeScore : $m->penaltyAwayScore;
            $oppPens = $side === 'home' ? $m->penaltyAwayScore : $m->penaltyHomeScore;
            $margin = ($ownPens ?? 0) > ($oppPens ?? 0) ? 0.5 : -0.5;
        }

        return $margin;
    }

    private static function wasUnderdog(string $side, ?array $raw): bool
    {
        if ($raw === null) {
            return false;
        }
        $own = (float) ($raw[$side === 'home' ? 'rawHomeDominance' : 'rawAwayDominance'] ?? 0);
        $opp = (float) ($raw[$side === 'home' ? 'rawAwayDominance' : 'rawHomeDominance'] ?? 0);

        return $own < $opp;
    }

    /** Report rows for one played tie, both sides, for GET /api/matches/{id}. */
    public function resultCardsToArray(CompetitionResult $result): array
    {
        return array_map(
            static fn (CompetitionResultCard $c) => $c->toArray(),
            $this->resultCardRepository->findBy(['result' => $result], ['side' => 'DESC', 'createdAt' => 'ASC']),
        );
    }

    public function activeCompetitionHasCards(ActiveCompetition $competition): bool
    {
        return $competition->getCardSlots() > 0;
    }
}
