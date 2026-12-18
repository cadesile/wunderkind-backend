<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Entity\Club;
use App\Entity\TournamentCard\CardPack;
use App\Entity\TournamentCard\CardPackBand;
use App\Entity\TournamentCard\OwnerTournamentCard;
use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Entity\User;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardPackStatus;
use App\Enum\TournamentCard\PackRewardTrigger;
use App\Enum\UserLedgerEntryType;
use App\Message\TournamentCard\RollCardPackMessage;
use App\Repository\TournamentCard\CardPackBandRepository;
use App\Repository\TournamentCard\CardPackRepository;
use App\Repository\TournamentCard\OwnerTournamentCardRepository;
use App\Repository\TournamentCard\PackRewardRepository;
use App\Repository\TournamentCard\TournamentCardDefinitionRepository;
use App\Repository\UserLedgerRepository;
use App\Service\UserLedgerService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Packs: buying one in the hub, granting one for an in-game moment, rolling its cards on the
 * card-pack queue, and opening it.
 *
 * Buying charges the owner account (UserLedger, like a plot) and creates the pack QUEUED in
 * one go; the worker rolls the cards. The request never waits on the roll, so a burst of
 * purchases is a queue backlog, not a slow API.
 */
final class CardPackService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CardPackBandRepository $bandRepository,
        private readonly CardPackRepository $packRepository,
        private readonly OwnerTournamentCardRepository $cardRepository,
        private readonly TournamentCardDefinitionRepository $definitionRepository,
        private readonly PackRewardRepository $rewardRepository,
        private readonly UserLedgerRepository $ledgerRepository,
        private readonly UserLedgerService $ledgerService,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Buy one pack of a band at this week's price. Idempotent on the client's request id: the
     * same id returns the pack it already bought and charges nothing.
     *
     * @throws \DomainException not_on_sale | insufficient_credit | bad_request
     */
    public function purchase(User $owner, CardBand $band, string $requestId, ?\DateTimeImmutable $now = null): CardPack
    {
        $now ??= new \DateTimeImmutable();
        $requestId = trim($requestId);
        if ($requestId === '' || strlen($requestId) > 80) {
            throw new \DomainException('bad_request');
        }

        $sourceRef = (string) $owner->getId() . ':' . $requestId;
        $existing  = $this->packRepository->findOneBy(['sourceKind' => CardPack::SOURCE_PURCHASE, 'sourceRef' => $sourceRef]);
        if ($existing !== null) {
            return $existing;
        }

        $config = $this->bandRepository->findOneBy(['band' => $band]);
        if (!$config instanceof CardPackBand || !$config->isOnSale()) {
            throw new \DomainException('not_on_sale');
        }

        $price = CardPackPricing::priceFor($config, $now);

        $pack = $this->em->wrapInTransaction(function () use ($owner, $band, $sourceRef, $price, $config): CardPack {
            // The same per-user lock UserLedgerService::append() takes, held across the balance
            // check too, so two taps cannot both pass the check and then both charge.
            $this->em->getConnection()->executeStatement(
                "SELECT pg_advisory_xact_lock(hashtext('user_ledger:' || :userId))",
                ['userId' => (string) $owner->getId()],
            );

            $balance = $this->ledgerRepository->getCurrentBalance($owner);
            if ($balance < $price) {
                throw new \DomainException('insufficient_credit');
            }

            $pack = new CardPack($owner, $band, CardPack::SOURCE_PURCHASE, $sourceRef, $price, (string) $config);
            $this->em->persist($pack);
            $this->em->flush();

            if ($price > 0) {
                $this->ledgerService->append(
                    $owner,
                    null,
                    UserLedgerEntryType::CARD_PACK_PURCHASE,
                    -$price,
                    'card_pack',
                    (string) $pack->getId(),
                    sprintf('Card pack: %s', (string) $config),
                );
            }

            return $pack;
        });

        $this->dispatchRoll($pack);

        return $pack;
    }

    /**
     * Grant the packs an in-game trigger earns, once. Idempotent on (club, season, trigger):
     * a resent conclude-season finds the packs it already granted.
     *
     * @param list<PackRewardTrigger> $triggers
     * @return list<CardPack> packs created by THIS call (empty on a replay)
     */
    public function grantSeasonRewards(User $owner, Club $club, int $season, array $triggers): array
    {
        $created = [];
        foreach ($triggers as $trigger) {
            $reward = $this->rewardRepository->findOneBy(['trigger' => $trigger]);
            if ($reward === null || !$reward->isActive() || $reward->getPackCount() <= 0) {
                continue;
            }

            for ($i = 0; $i < $reward->getPackCount(); $i++) {
                $sourceRef = sprintf('%s:%d:%s:%d', (string) $club->getId(), $season, $trigger->value, $i);
                if ($this->packRepository->findOneBy(['sourceKind' => CardPack::SOURCE_REWARD, 'sourceRef' => $sourceRef]) !== null) {
                    continue;
                }
                $label = sprintf('%s · Season %d', $trigger->label(), $season);
                $pack  = new CardPack($owner, $reward->getBand(), CardPack::SOURCE_REWARD, $sourceRef, 0, $label);
                $this->em->persist($pack);
                $created[] = $pack;
            }
        }

        if ($created !== []) {
            $this->em->flush();
            foreach ($created as $pack) {
                $this->dispatchRoll($pack);
            }
        }

        return $created;
    }

    /** Admin grant: one pack, rolled on the queue like any other. */
    public function grantByAdmin(User $owner, CardBand $band, string $reason): CardPack
    {
        $pack = new CardPack($owner, $band, CardPack::SOURCE_ADMIN, (string) $owner->getId() . ':' . bin2hex(random_bytes(8)), 0, $reason !== '' ? $reason : null);
        $this->em->persist($pack);
        $this->em->flush();
        $this->dispatchRoll($pack);

        return $pack;
    }

    /**
     * The worker's job: roll a QUEUED pack's cards and seal it. Safe to run twice: a pack that
     * is no longer QUEUED is left alone. Seeded from the pack id, so a retried roll after a
     * crash rolls the same cards.
     */
    public function roll(CardPack $pack): bool
    {
        if ($pack->getStatus() !== CardPackStatus::QUEUED) {
            return false;
        }

        $config = $this->bandRepository->findOneBy(['band' => $pack->getBand()]);
        $count  = $config?->getCardsPerPack() ?? 5;
        $odds   = $config?->odds() ?? ['low' => 1, 'mid' => 0, 'high' => 0];

        /** @var array<string, list<TournamentCardDefinition>> $byBand */
        $byBand = ['low' => [], 'mid' => [], 'high' => []];
        foreach ($this->definitionRepository->findBy(['active' => true], ['slug' => 'ASC']) as $def) {
            if ($def->getWeight() > 0) {
                $byBand[$def->getBand()->value][] = $def;
            }
        }
        if ($byBand['low'] === [] && $byBand['mid'] === [] && $byBand['high'] === []) {
            $this->logger->error('[cards] no active card definitions to roll', ['pack' => (string) $pack->getId()]);
            $pack->markFailed();
            $this->em->flush();

            return false;
        }

        $seed  = crc32((string) $pack->getId());
        $rolls = self::rollDefinitions($byBand, $odds, $count, $seed);

        $this->em->wrapInTransaction(function () use ($pack, $rolls): void {
            foreach ($rolls as $def) {
                $this->em->persist(new OwnerTournamentCard($pack->getOwner(), $def, $pack));
            }
            $pack->markSealed();
            $this->em->flush();
        });

        return true;
    }

    /**
     * Pure roll: for each card, pick a band by the pack's odds (falling back to the nearest band
     * that has cards), then a definition by weight. A tiny LCG from the seed, no global RNG.
     *
     * @param array<string, list<TournamentCardDefinition>> $byBand
     * @param array{low:int, mid:int, high:int} $odds
     * @return list<TournamentCardDefinition>
     */
    public static function rollDefinitions(array $byBand, array $odds, int $count, int $seed): array
    {
        $state = $seed & 0xFFFFFFFF;
        $next  = static function () use (&$state): float {
            $state = (($state * 1664525) + 1013904223) & 0xFFFFFFFF;

            return $state / 4294967296;
        };

        $bands = ['low', 'mid', 'high'];
        $out   = [];
        for ($i = 0; $i < $count; $i++) {
            $total = max(0, $odds['low']) + max(0, $odds['mid']) + max(0, $odds['high']);
            $band  = 'low';
            if ($total > 0) {
                $r = $next() * $total;
                foreach ($bands as $b) {
                    $r -= max(0, $odds[$b]);
                    if ($r < 0) {
                        $band = $b;
                        break;
                    }
                }
            } else {
                $next();
            }

            if ($byBand[$band] === []) {
                // Nearest band with cards: down first (a pack never gives better than it rolled), then up.
                $order = match ($band) {
                    'high' => ['mid', 'low'],
                    'mid'  => ['low', 'high'],
                    default => ['mid', 'high'],
                };
                foreach ($order as $b) {
                    if ($byBand[$b] !== []) {
                        $band = $b;
                        break;
                    }
                }
            }

            $pool   = $byBand[$band];
            $weight = array_sum(array_map(static fn (TournamentCardDefinition $d) => $d->getWeight(), $pool));
            $r      = $next() * $weight;
            $pick   = $pool[count($pool) - 1];
            foreach ($pool as $def) {
                $r -= $def->getWeight();
                if ($r < 0) {
                    $pick = $def;
                    break;
                }
            }
            $out[] = $pick;
        }

        return $out;
    }

    /**
     * Show a sealed pack's cards and mark it opened. Opening twice returns the same cards.
     *
     * @return list<OwnerTournamentCard>
     * @throws \DomainException not_found | not_ready
     */
    public function open(User $owner, string $packId): array
    {
        $pack = $this->packRepository->find($packId);
        if (!$pack instanceof CardPack || (string) $pack->getOwner()->getId() !== (string) $owner->getId()) {
            throw new \DomainException('not_found');
        }
        if ($pack->getStatus() === CardPackStatus::QUEUED || $pack->getStatus() === CardPackStatus::FAILED) {
            throw new \DomainException('not_ready');
        }
        if ($pack->getStatus() === CardPackStatus::SEALED) {
            $pack->markOpened();
            $this->em->flush();
        }

        return $this->cardRepository->findBy(['pack' => $pack], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    /** Client shape for a pack. Cards ride along only once it is opened. */
    public function packToArray(CardPack $pack, bool $withCards = false): array
    {
        $out = [
            'id'        => (string) $pack->getId(),
            'band'      => $pack->getBand()->value,
            'status'    => $pack->getStatus()->value,
            'source'    => $pack->getSourceKind(),
            'label'     => $pack->getLabel(),
            'createdAt' => $pack->getCreatedAt()->format(\DATE_ATOM),
        ];
        if ($withCards && $pack->getStatus() === CardPackStatus::OPENED) {
            $out['cards'] = array_map(
                static fn (OwnerTournamentCard $c) => $c->toArray(),
                $this->cardRepository->findBy(['pack' => $pack], ['createdAt' => 'ASC', 'id' => 'ASC']),
            );
        }

        return $out;
    }

    private function dispatchRoll(CardPack $pack): void
    {
        if ($pack->getStatus() === CardPackStatus::QUEUED) {
            $this->messageBus->dispatch(new RollCardPackMessage((string) $pack->getId()));
        }
    }
}
