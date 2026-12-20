<?php

declare(strict_types=1);

namespace App\Service\Exchange;

use App\Entity\Club;
use App\Entity\Exchange\ExchangeBid;
use App\Entity\Exchange\ExchangeListing;
use App\Entity\Exchange\ExchangePlayer;
use App\Entity\User;
use App\Enum\Exchange\ExchangeListingStatus;
use App\Repository\Exchange\ExchangeBidRepository;
use App\Repository\Exchange\ExchangeListingRepository;
use App\Repository\Exchange\ExchangePlayerRepository;
use App\Repository\GameConfigRepository;
use App\Service\Notification\PushNotificationService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The Transfer Exchange's rules (Courtney, 2026-12-20): owner-to-owner auctions of players.
 *
 * THE SERVER IS THE AUCTIONEER, NOT THE BANK. It keeps the clock, the bids and who won; it never
 * touches a balance. Each device pays or is paid when it collects (finance rule: all money is
 * calculated on the device). Every amount here is England pence.
 *
 * RACES. Bids and buy now lock the listing row (SELECT … FOR UPDATE) inside a transaction, so two
 * owners bidding in the same instant are ordered and the second is checked against the first.
 * Closing takes the same lock, so a bid can never land on a listing the cron is closing.
 *
 * LATE BIDS. A bid in the last `exchangeLateBidWindowSeconds` (120) puts the clock back to that
 * window, so nobody wins by sniping in the final second.
 */
class ExchangeService
{
    /** Snapshots bigger than this are refused: a player row is a few KB. */
    public const MAX_SNAPSHOT_BYTES = 262144;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ExchangeListingRepository $listings,
        private readonly ExchangeBidRepository $bids,
        private readonly ExchangePlayerRepository $players,
        private readonly GameConfigRepository $configRepository,
        private readonly PushNotificationService $push,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return array<string, mixed> */
    public function tuning(): array
    {
        return $this->configRepository->getConfig()->getResolvedClientTuning();
    }

    public function isWebsiteOpen(): bool
    {
        $min = (int) ($this->tuning()['exchangeWebsiteMinSales'] ?? 50);
        return $this->listings->countSold() >= max(0, $min);
    }

    /**
     * List a player. The device has already checked the contract and signing rules against its
     * own calendar; the server re-checks what the snapshot tells it and owns the listing limits.
     *
     * @param array<string, mixed> $body
     */
    public function createListing(User $seller, Club $club, array $body, ?\DateTimeImmutable $now = null): ExchangeListing
    {
        $now ??= new \DateTimeImmutable();
        $t = $this->tuning();
        if (!($t['exchangeEnabled'] ?? true)) {
            throw new ExchangeException('exchange_closed', 'The Transfer Exchange is closed right now.', 403);
        }

        $key = $this->key($body['idempotencyKey'] ?? null);
        if ($key !== null) {
            $existing = $this->listings->findBySellerKey($seller, $key);
            if ($existing !== null) {
                return $existing;
            }
        }

        $snapshot = $body['player'] ?? null;
        if (!is_array($snapshot) || $snapshot === []) {
            throw new ExchangeException('invalid_player', 'The player could not be read.', 400);
        }
        if (strlen((string) json_encode($snapshot)) > self::MAX_SNAPSHOT_BYTES) {
            throw new ExchangeException('invalid_player', 'The player record is too large.', 413);
        }

        $localId = $snapshot['id'] ?? null;
        if (!is_string($localId) && !is_int($localId)) {
            throw new ExchangeException('invalid_player', 'The player has no id.', 400);
        }
        $localId = (string) $localId;
        $name = trim((string) ($snapshot['name'] ?? trim(($snapshot['firstName'] ?? '') . ' ' . ($snapshot['lastName'] ?? ''))));
        if ($name === '') {
            throw new ExchangeException('invalid_player', 'The player has no name.', 400);
        }
        $position = strtoupper((string) ($snapshot['position'] ?? ''));
        if (!in_array($position, ['GK', 'DEF', 'MID', 'ATT'], true)) {
            throw new ExchangeException('invalid_player', 'The player has no position.', 400);
        }
        $nationality = isset($snapshot['nationality']) && is_string($snapshot['nationality']) ? $snapshot['nationality'] : null;
        $age = $this->int($body['age'] ?? $snapshot['age'] ?? null);
        if ($age === null || $age < 14 || $age > 50) {
            throw new ExchangeException('invalid_player', 'The player\'s age is missing.', 400);
        }

        $contractWeeks = $this->int($body['contractWeeksLeft'] ?? null);
        $minContract = (int) ($t['exchangeMinContractWeeksToList'] ?? 52);
        if ($contractWeeks === null || $contractWeeks < $minContract) {
            throw new ExchangeException('contract_too_short', sprintf('A player needs at least %d weeks left on his contract to be listed.', $minContract), 422, ['minWeeks' => $minContract]);
        }
        $sinceSigning = $this->int($body['weeksSinceSigning'] ?? null);
        $minSince = (int) ($t['exchangeMinWeeksSinceSigning'] ?? 8);
        if ($sinceSigning !== null && $sinceSigning < $minSince) {
            throw new ExchangeException('signed_too_recently', sprintf('A player signed in the last %d weeks cannot be listed.', $minSince), 422, ['minWeeks' => $minSince]);
        }

        $starting = $this->int($body['startingBidPence'] ?? null);
        if ($starting === null || $starting < 100) {
            throw new ExchangeException('invalid_price', 'Set a starting bid of at least £1.');
        }
        $buyNow = $this->int($body['buyNowPence'] ?? null);
        if ($buyNow !== null && $buyNow < $starting) {
            throw new ExchangeException('invalid_price', 'The buy now price cannot be below the starting bid.');
        }
        $duration = $this->int($body['durationHours'] ?? null);
        $allowed = array_map('intval', is_array($t['exchangeDurationsHours'] ?? null) ? $t['exchangeDurationsHours'] : [12, 24, 48, 72]);
        if ($duration === null || !in_array($duration, $allowed, true)) {
            throw new ExchangeException('invalid_duration', 'Pick one of the auction lengths offered.');
        }

        $clubId = (string) $club->getId();
        if ($this->listings->findLiveForSellerPlayer($clubId, $localId) !== null) {
            throw new ExchangeException('already_listed', 'This player is already on the Exchange.', 409);
        }
        $max = (int) ($t['exchangeMaxLiveListings'] ?? 3);
        if ($this->listings->countLiveForClub($clubId) >= $max) {
            throw new ExchangeException('too_many_listings', sprintf('A club can have %d players on the Exchange at once.', $max), 409, ['max' => $max]);
        }

        // The same footballer keeps one Exchange identity for life.
        $player = null;
        $exchangePlayerId = $snapshot['exchangePlayerId'] ?? $body['exchangePlayerId'] ?? null;
        if (is_string($exchangePlayerId) && Uuid::isValid($exchangePlayerId)) {
            $player = $this->players->find($exchangePlayerId);
            if ($player !== null && $this->listings->findLiveForPlayer($player) !== null) {
                throw new ExchangeException('already_listed', 'This player is already on the Exchange.', 409);
            }
        }
        if ($player === null) {
            $player = new ExchangePlayer($name, $position, $nationality);
            $this->em->persist($player);
        }
        $player->recordListed($name, $position, $nationality);

        $snapshot['exchangePlayerId'] = (string) $player->getId();
        $listing = new ExchangeListing(
            $player,
            $seller,
            $key,
            $clubId,
            $club->getName(),
            $club->getCountry(),
            $seller->getName(),
            $localId,
            $snapshot,
            $age,
            $contractWeeks,
            $starting,
            $buyNow,
            $duration,
            $now,
        );
        $this->em->persist($listing);
        $this->em->flush();

        return $listing;
    }

    /**
     * Place a bid. A bid at or above the buy now price is a buy now at that price.
     */
    public function bid(string $listingId, User $bidder, Club $club, int $amountPence, ?string $idempotencyKey, ?\DateTimeImmutable $now = null): ExchangeListing
    {
        $now ??= new \DateTimeImmutable();
        $t = $this->tuning();
        $key = $this->key($idempotencyKey);
        $outbid = null;

        $listing = $this->inTx(function () use ($listingId, $bidder, $club, $amountPence, $key, $now, $t, &$outbid): ExchangeListing {
            $listing = $this->lockListing($listingId);

            if ($key !== null) {
                $dup = $this->bids->findByKey($listing, $key);
                if ($dup !== null) {
                    return $listing;
                }
            }
            $this->assertCanBuy($listing, $bidder, $now);

            $buyNow = $listing->getBuyNowPence();
            if ($buyNow !== null && $listing->isBuyNowAvailable() && $amountPence >= $buyNow) {
                $outbid = $this->bids->findTopBid($listing);
                $this->sell($listing, ExchangeListing::METHOD_BUY_NOW, $buyNow, $bidder, $club, $key, $now);
                return $listing;
            }

            $min = $listing->minimumNextBid((float) ($t['exchangeBidStepPercent'] ?? 5));
            if ($amountPence < $min) {
                throw new ExchangeException('bid_too_low', 'Someone got there first. The next bid has to be higher.', 409, ['minimumBidPence' => $min, 'listing' => $listing]);
            }
            $top = $this->bids->findTopBid($listing);
            if ($top !== null && $top->getBidder()->getId()->equals($bidder->getId()) && $top->getBidderClubId() === (string) $club->getId()) {
                throw new ExchangeException('already_winning', 'You already hold the top bid.', 409, ['listing' => $listing]);
            }

            $this->em->persist(new ExchangeBid($listing, $bidder, (string) $club->getId(), $club->getName(), $club->getCountry(), $bidder->getName(), $amountPence, $key, $now));
            $listing->recordBid($amountPence, $now, (int) ($t['exchangeLateBidWindowSeconds'] ?? 120));
            $listing->getExchangePlayer()->recordBid();
            $outbid = $top;
            $this->em->flush();
            return $listing;
        });

        if ($outbid instanceof ExchangeBid && !$outbid->getBidder()->getId()->equals($bidder->getId())) {
            $this->notify([(string) $outbid->getBidder()->getId()], 'Outbid', sprintf('%s has a new top bid on the Transfer Exchange.', $listing->getPlayerName()), $listing, 'exchange_outbid');
        }
        if ($listing->getStatus() === ExchangeListingStatus::SOLD) {
            $this->afterSold($listing, (string) $bidder->getId());
        }
        return $listing;
    }

    public function buyNow(string $listingId, User $buyer, Club $club, ?string $idempotencyKey, ?\DateTimeImmutable $now = null): ExchangeListing
    {
        $now ??= new \DateTimeImmutable();
        $key = $this->key($idempotencyKey);

        $listing = $this->inTx(function () use ($listingId, $buyer, $club, $key, $now): ExchangeListing {
            $listing = $this->lockListing($listingId);
            if ($listing->getStatus() === ExchangeListingStatus::SOLD && $listing->getWinner()?->getId()->equals($buyer->getId())) {
                return $listing; // a resend of a buy now that already went through
            }
            $this->assertCanBuy($listing, $buyer, $now);
            if (!$listing->isBuyNowAvailable()) {
                throw new ExchangeException('buy_now_gone', 'Buy now is no longer available on this player.', 409, ['listing' => $listing]);
            }
            $this->sell($listing, ExchangeListing::METHOD_BUY_NOW, (int) $listing->getBuyNowPence(), $buyer, $club, $key, $now);
            return $listing;
        });

        $this->afterSold($listing, (string) $buyer->getId());
        return $listing;
    }

    /**
     * Take a player off. Allowed while nobody has bid, or at any time when the device says the
     * contract block forced it (`reason: contract_block`) — the owner must be able to clear the
     * block, and bidders are told and their held money released.
     */
    public function withdraw(string $listingId, User $seller, ?string $reason, ?\DateTimeImmutable $now = null): ExchangeListing
    {
        $now ??= new \DateTimeImmutable();
        $listing = $this->inTx(function () use ($listingId, $seller, $reason, $now): ExchangeListing {
            $listing = $this->lockListing($listingId);
            if (!$listing->getSeller()->getId()->equals($seller->getId())) {
                throw new ExchangeException('not_yours', 'This is not your listing.', 403);
            }
            if ($listing->getStatus() === ExchangeListingStatus::WITHDRAWN) {
                return $listing;
            }
            if (!$listing->isLive() || $listing->getEndsAt() <= $now) {
                throw new ExchangeException('auction_ended', 'This auction has already ended.', 409, ['listing' => $listing]);
            }
            if ($listing->getBidCount() > 0 && $reason !== 'contract_block') {
                throw new ExchangeException('has_bids', 'A player cannot be withdrawn once someone has bid.', 409, ['listing' => $listing]);
            }
            $listing->markWithdrawn($reason, $now);
            $this->em->flush();
            return $listing;
        });

        $bidders = $this->bids->findBidderIds($listing);
        $this->notify($bidders, 'Auction withdrawn', sprintf('%s was taken off the Transfer Exchange. Your bid is released.', $listing->getPlayerName()), $listing, 'exchange_withdrawn');
        return $listing;
    }

    /**
     * Close every live listing whose clock has run out. Run by the cron every minute, and lazily
     * on reads so a quiet cron never leaves an owner looking at a finished auction.
     */
    public function closeEnded(?\DateTimeImmutable $now = null, int $limit = 200): int
    {
        $now ??= new \DateTimeImmutable();
        $closed = 0;
        foreach ($this->listings->findDueToClose($now, $limit) as $due) {
            $id = (string) $due->getId();
            try {
                $result = $this->inTx(function () use ($id, $now): ?array {
                    $listing = $this->lockListing($id);
                    if (!$listing->isLive() || $listing->getEndsAt() > $now) {
                        return null;
                    }
                    $top = $this->bids->findTopBid($listing);
                    if ($top === null) {
                        $listing->markUnsold($now);
                        $this->em->flush();
                        return [$listing, null];
                    }
                    $listing->markSold(ExchangeListing::METHOD_BID, $top->getAmountPence(), $top->getBidder(), $top->getBidderClubId(), $top->getBidderClubName(), $top->getBidderClubCountry(), $top->getBidderOwnerName(), $now);
                    $listing->getExchangePlayer()->recordSold($top->getAmountPence());
                    $this->em->flush();
                    return [$listing, (string) $top->getBidder()->getId()];
                });
            } catch (\Throwable $e) {
                $this->logger->error('[exchange] closing a listing failed', ['listing' => $id, 'error' => $e->getMessage()]);
                continue;
            }
            if ($result === null) {
                continue;
            }
            [$listing, $winnerId] = $result;
            $closed++;
            if ($winnerId === null) {
                $this->notify([(string) $listing->getSeller()->getId()], 'No sale', sprintf('%s did not sell on the Transfer Exchange. He is back in your squad.', $listing->getPlayerName()), $listing, 'exchange_unsold');
            } else {
                $this->afterSold($listing, $winnerId);
            }
        }
        return $closed;
    }

    /**
     * The device confirms it has applied the result: the buyer has signed the player and paid,
     * or the seller has been paid / taken the player back. Idempotent.
     */
    public function collect(string $listingId, User $user, string $role, ?\DateTimeImmutable $now = null): ExchangeListing
    {
        $now ??= new \DateTimeImmutable();
        $listing = $this->listings->find($listingId) ?? throw new ExchangeException('not_found', 'That listing no longer exists.', 404);
        if ($role === 'buyer') {
            if ($listing->getStatus() !== ExchangeListingStatus::SOLD || !$listing->getWinner()?->getId()->equals($user->getId())) {
                throw new ExchangeException('not_yours', 'You did not win this player.', 403);
            }
            $listing->markBuyerCollected($now);
        } elseif ($role === 'seller') {
            if (!$listing->getSeller()->getId()->equals($user->getId())) {
                throw new ExchangeException('not_yours', 'This is not your listing.', 403);
            }
            if ($listing->isLive()) {
                throw new ExchangeException('auction_live', 'This auction has not ended yet.', 409);
            }
            $listing->markSellerCollected($now);
        } else {
            throw new ExchangeException('invalid_role', 'Collect as buyer or seller.', 400);
        }
        $this->em->flush();
        return $listing;
    }

    public function find(string $id): ?ExchangeListing
    {
        return Uuid::isValid($id) ? $this->listings->find($id) : null;
    }

    // ── internals ──────────────────────────────────────────────────────────────────────────────

    /**
     * A transaction that rolls back on a refusal WITHOUT closing the entity manager
     * (wrapInTransaction closes it), so the controller can still answer with the listing.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function inTx(callable $fn): mixed
    {
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $result = $fn();
            $this->em->flush();
            $conn->commit();
            return $result;
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    private function lockListing(string $id): ExchangeListing
    {
        if (!Uuid::isValid($id)) {
            throw new ExchangeException('not_found', 'That listing no longer exists.', 404);
        }
        $listing = $this->em->find(ExchangeListing::class, $id, LockMode::PESSIMISTIC_WRITE);
        if (!$listing instanceof ExchangeListing) {
            throw new ExchangeException('not_found', 'That listing no longer exists.', 404);
        }
        $this->em->refresh($listing, LockMode::PESSIMISTIC_WRITE);
        return $listing;
    }

    private function assertCanBuy(ExchangeListing $listing, User $buyer, \DateTimeImmutable $now): void
    {
        if (!($this->tuning()['exchangeEnabled'] ?? true)) {
            throw new ExchangeException('exchange_closed', 'The Transfer Exchange is closed right now.', 403);
        }
        if (!$listing->isLive() || $listing->getEndsAt() <= $now) {
            throw new ExchangeException('auction_ended', 'This auction has ended.', 409, ['listing' => $listing]);
        }
        if ($listing->getSeller()->getId()->equals($buyer->getId())) {
            throw new ExchangeException('own_listing', 'You cannot bid on your own player.', 403);
        }
    }

    private function sell(ExchangeListing $listing, string $method, int $fee, User $buyer, Club $club, ?string $key, \DateTimeImmutable $now): void
    {
        // The buy now is recorded as the final bid too, so the bid history reads true.
        $this->em->persist(new ExchangeBid($listing, $buyer, (string) $club->getId(), $club->getName(), $club->getCountry(), $buyer->getName(), $fee, $key, $now));
        $listing->recordBid($fee, $now, 0);
        $listing->getExchangePlayer()->recordBid();
        $listing->markSold($method, $fee, $buyer, (string) $club->getId(), $club->getName(), $club->getCountry(), $buyer->getName(), $now);
        $listing->getExchangePlayer()->recordSold($fee);
        $this->em->flush();
    }

    private function afterSold(ExchangeListing $listing, string $winnerId): void
    {
        $this->notify([$winnerId], 'You signed ' . $listing->getPlayerName(), 'Your bid won on the Transfer Exchange. Open EXCHANGE to complete the signing.', $listing, 'exchange_won');
        $this->notify([(string) $listing->getSeller()->getId()], 'Player sold', sprintf('%s sold on the Transfer Exchange to %s.', $listing->getPlayerName(), $listing->getWinnerClubName() ?? 'another club'), $listing, 'exchange_sold');
        $losers = array_values(array_filter($this->bids->findBidderIds($listing), static fn (string $id) => $id !== $winnerId));
        $this->notify($losers, 'Auction lost', sprintf('%s went to another club. Your bid is released.', $listing->getPlayerName()), $listing, 'exchange_lost');
    }

    /** @param list<string> $userIds */
    private function notify(array $userIds, string $title, string $body, ExchangeListing $listing, string $type): void
    {
        if ($userIds === []) {
            return;
        }
        try {
            $this->push->notifyUsers($userIds, $title, $body, ['type' => $type, 'listingId' => (string) $listing->getId()]);
        } catch (\Throwable $e) {
            $this->logger->warning('[exchange] push failed', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    private function key(mixed $raw): ?string
    {
        return is_string($raw) && $raw !== '' ? mb_substr($raw, 0, 64) : null;
    }

    private function int(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && is_finite($v)) {
            return (int) round($v);
        }
        if (is_string($v) && is_numeric($v)) {
            return (int) round((float) $v);
        }
        return null;
    }
}
