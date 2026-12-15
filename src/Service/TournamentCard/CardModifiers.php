<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

/**
 * What the cards in play change in one tie, as thresholds the engine reads. NONE changes
 * nothing, and the engine treats a null as NONE, so a tie with no cards resolves exactly as it
 * did before cards existed.
 */
final class CardModifiers
{
    public function __construct(
        /** Summed plain lifts: own dominance × (1 + lift). */
        public readonly float $homeLift = 0.0,
        public readonly float $awayLift = 0.0,
        /** Giant Killer lift, applied only when the side's raw dominance is the lower. */
        public readonly float $homeUnderdogLift = 0.0,
        public readonly float $awayUnderdogLift = 0.0,
        /** Booking chance multiplier, ≤ 1. */
        public readonly float $homeBookingFactor = 1.0,
        public readonly float $awayBookingFactor = 1.0,
        /** Added to the home side's 0.5 shoot-out chance (negative favours away). */
        public readonly float $shootoutHomeEdge = 0.0,
    ) {}

    public static function none(): self
    {
        return new self();
    }

    public function isNone(): bool
    {
        return $this->homeLift === 0.0 && $this->awayLift === 0.0
            && $this->homeUnderdogLift === 0.0 && $this->awayUnderdogLift === 0.0
            && $this->homeBookingFactor === 1.0 && $this->awayBookingFactor === 1.0
            && $this->shootoutHomeEdge === 0.0;
    }

    public function toAudit(): array
    {
        return [
            'homeLift'          => $this->homeLift,
            'awayLift'          => $this->awayLift,
            'homeUnderdogLift'  => $this->homeUnderdogLift,
            'awayUnderdogLift'  => $this->awayUnderdogLift,
            'homeBookingFactor' => $this->homeBookingFactor,
            'awayBookingFactor' => $this->awayBookingFactor,
            'shootoutHomeEdge'  => $this->shootoutHomeEdge,
        ];
    }
}
