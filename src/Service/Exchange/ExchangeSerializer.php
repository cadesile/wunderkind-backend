<?php

declare(strict_types=1);

namespace App\Service\Exchange;

use App\Entity\Exchange\ExchangeBid;
use App\Entity\Exchange\ExchangeListing;
use App\Entity\User;
use App\Repository\Exchange\ExchangeBidRepository;

/**
 * Listings as the app reads them. Every amount is England pence; the device scales it.
 *
 * `viewer` tells the device where it stands: SELLER, WINNING, OUTBID, WON, LOST or NONE. The
 * snapshot is included so the viewer's own device can judge the player's ability (stars are
 * relative to the viewer's scouting, never computed here).
 */
class ExchangeSerializer
{
    public function __construct(private readonly ExchangeBidRepository $bids) {}

    /**
     * @param list<ExchangeListing> $listings
     * @return list<array<string, mixed>>
     */
    public function many(array $listings, ?User $viewer, float $stepPercent, bool $withSnapshot = true): array
    {
        $ids = array_map(static fn (ExchangeListing $l) => (string) $l->getId(), $listings);
        $mine = $viewer === null ? [] : $this->bids->findMyBestBids($viewer, $ids);
        $tops = [];
        foreach ($listings as $l) {
            if ($l->getBidCount() > 0) {
                $tops[(string) $l->getId()] = $this->bids->findTopBid($l);
            }
        }
        return array_map(fn (ExchangeListing $l) => $this->one($l, $viewer, $stepPercent, $withSnapshot, $mine[(string) $l->getId()] ?? null, $tops[(string) $l->getId()] ?? null), $listings);
    }

    /** @return array<string, mixed> */
    public function detail(ExchangeListing $l, ?User $viewer, float $stepPercent): array
    {
        $mine = $viewer === null ? [] : $this->bids->findMyBestBids($viewer, [(string) $l->getId()]);
        $history = $this->bids->findForListing($l, 50);
        $out = $this->one($l, $viewer, $stepPercent, true, $mine[(string) $l->getId()] ?? null, $history[0] ?? null);
        $out['bids'] = array_map(static fn (ExchangeBid $b) => [
            'amountPence' => $b->getAmountPence(),
            'clubId'      => $b->getBidderClubId(),
            'clubName'    => $b->getBidderClubName(),
            'country'     => $b->getBidderClubCountry(),
            'ownerName'   => $b->getBidderOwnerName(),
            'mine'        => $viewer !== null && $b->getBidder()->getId()->equals($viewer->getId()),
            'placedAt'    => $b->getPlacedAt()->format(\DateTimeInterface::ATOM),
        ], $history);
        return $out;
    }

    /** @return array<string, mixed> */
    public function one(ExchangeListing $l, ?User $viewer, float $stepPercent, bool $withSnapshot, ?int $myBest, ?ExchangeBid $top): array
    {
        $isSeller = $viewer !== null && $l->getSeller()->getId()->equals($viewer->getId());
        $isWinner = $viewer !== null && $l->getWinner()?->getId()->equals($viewer->getId());
        $topIsMe  = $viewer !== null && $top !== null && $top->getBidder()->getId()->equals($viewer->getId());

        $viewerState = 'NONE';
        if ($isSeller) {
            $viewerState = 'SELLER';
        } elseif ($l->isLive()) {
            $viewerState = $myBest === null ? 'NONE' : ($topIsMe ? 'WINNING' : 'OUTBID');
        } elseif ($isWinner) {
            $viewerState = 'WON';
        } elseif ($myBest !== null) {
            $viewerState = 'LOST';
        }

        $out = [
            'id'                   => (string) $l->getId(),
            'exchangePlayerId'     => (string) $l->getExchangePlayer()->getId(),
            'status'               => $l->getStatus()->value,
            'method'               => $l->getMethod(),
            'playerName'           => $l->getPlayerName(),
            'position'             => $l->getPosition(),
            'nationality'          => $l->getNationality(),
            'ageAtListing'         => $l->getAgeAtListing(),
            'contractWeeksAtListing' => $l->getContractWeeksAtListing(),
            'startingBidPence'     => $l->getStartingBidPence(),
            'buyNowPence'          => $l->getBuyNowPence(),
            'buyNowAvailable'      => $l->isBuyNowAvailable(),
            'currentBidPence'      => $l->getCurrentBidPence(),
            'minimumBidPence'      => $l->isLive() ? $l->minimumNextBid($stepPercent) : null,
            'bidCount'             => $l->getBidCount(),
            'durationHours'        => $l->getDurationHours(),
            'startsAt'             => $l->getStartsAt()->format(\DateTimeInterface::ATOM),
            'endsAt'               => $l->getEndsAt()->format(\DateTimeInterface::ATOM),
            'endedAt'              => $l->getEndedAt()?->format(\DateTimeInterface::ATOM),
            'finalFeePence'        => $l->getFinalFeePence(),
            'seller'               => [
                'clubId'    => $l->getSellerClubId(),
                'clubName'  => $l->getSellerClubName(),
                'country'   => $l->getSellerClubCountry(),
                'ownerName' => $l->getSellerOwnerName(),
                'playerLocalId' => $isSeller ? $l->getSellerPlayerLocalId() : null,
            ],
            'topBid'               => $top === null ? null : [
                'amountPence' => $top->getAmountPence(),
                'clubName'    => $top->getBidderClubName(),
                'ownerName'   => $top->getBidderOwnerName(),
                'clubId'      => $top->getBidderClubId(),
            ],
            'winner'               => $l->getWinnerClubId() === null ? null : [
                'clubId'    => $l->getWinnerClubId(),
                'clubName'  => $l->getWinnerClubName(),
                'country'   => $l->getWinnerClubCountry(),
                'ownerName' => $l->getWinnerOwnerName(),
            ],
            'viewer'               => $viewerState,
            'myBestBidPence'       => $myBest,
            'myTopBidClubId'       => $topIsMe ? $top->getBidderClubId() : null,
            'sellerCollected'      => $l->getSellerCollectedAt() !== null,
            'buyerCollected'       => $l->getBuyerCollectedAt() !== null,
            'withdrawReason'       => $l->getWithdrawReason(),
        ];
        if ($withSnapshot) {
            $out['snapshot'] = $l->getSnapshot();
        }
        return $out;
    }
}
