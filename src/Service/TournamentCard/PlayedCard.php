<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardDuration;
use App\Enum\TournamentCard\CardEffectType;

/** One card a side takes into a tie: the owner card id and the frozen card it is. */
final class PlayedCard
{
    public function __construct(
        public readonly string $ownerCardId,
        public readonly CardEffectType $effect,
        public readonly CardBand $band,
        public readonly CardDuration $duration,
        /** @var array<string, mixed> TournamentCardDefinition::toArray() */
        public readonly array $snapshot,
    ) {}

    /** @param array<string, mixed> $snapshot */
    public static function fromSnapshot(string $ownerCardId, array $snapshot): ?self
    {
        $effect   = CardEffectType::tryFrom((string) ($snapshot['effectType'] ?? ''));
        $band     = CardBand::tryFrom((string) ($snapshot['band'] ?? ''));
        $duration = CardDuration::tryFrom((string) ($snapshot['duration'] ?? '')) ?? CardDuration::MATCH;
        if ($effect === null || $band === null) {
            return null;
        }

        return new self($ownerCardId, $effect, $band, $duration, $snapshot);
    }
}
