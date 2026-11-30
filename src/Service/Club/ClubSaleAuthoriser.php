<?php

declare(strict_types=1);

namespace App\Service\Club;

use App\Entity\Admin;
use App\Entity\Club;
use App\Entity\Club\ClubSale;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the `club_sale` work order for one operator-authorised buyout. Persists, never flushes:
 * callers flush once (one row or a whole batch) and only then dispatch SellClubMessage, so the
 * figure is durable before any message names it.
 *
 * The working is recomputed here from the model, never taken from a form, so a crafted POST can
 * change what is PAID but not the stored audit that explains it.
 *
 * Shared by the per-row Sell, the user page's Sell all, and the Users list "Sell clubs + notify"
 * batch action.
 */
final class ClubSaleAuthoriser
{
    public function __construct(
        private readonly ClubSaleValuationService $valuation,
        private readonly EntityManagerInterface   $em,
    ) {}

    public function authorise(Club $club, int $agreedPence, ?string $ledgerNote, ?Admin $admin): ClubSale
    {
        if ($agreedPence < 0) {
            throw new \InvalidArgumentException('A buyout can only credit an account.');
        }

        $breakdown = $this->valuation->breakdown($club);

        $sale = new ClubSale(
            $club->getUser(),
            (string) $club->getId(),
            $club->getName(),
            (int) $breakdown['estimatePence'],
            $agreedPence,
            $breakdown,
            $ledgerNote,
            $admin !== null ? (string) $admin->getId() : null,
            $admin?->getEmail(),
        );

        $this->em->persist($sale);

        return $sale;
    }
}
