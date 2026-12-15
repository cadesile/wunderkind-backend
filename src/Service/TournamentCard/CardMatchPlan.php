<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

/**
 * The cards in one tie after counters have resolved: what each card ended up doing before a
 * ball was kicked, and the thresholds the engine reads.
 */
final class CardMatchPlan
{
    /**
     * @param array<string, list<PlayedCard>> $played    side => every card it brought
     * @param array<string, string>           $cancelled owner card id => id of the counter that cancelled it
     * @param array<string, list<string>>     $counterHits counter's owner card id => ids it cancelled
     */
    public function __construct(
        public readonly array $played,
        public readonly array $cancelled,
        public readonly array $counterHits,
        public readonly CardModifiers $modifiers,
    ) {}

    public static function empty(): self
    {
        return new self(['home' => [], 'away' => []], [], [], CardModifiers::none());
    }

    public function hasCards(string $side): bool
    {
        return ($this->played[$side] ?? []) !== [];
    }

    public function isCancelled(PlayedCard $card): bool
    {
        return isset($this->cancelled[$card->ownerCardId]);
    }

    /** @return list<PlayedCard> the side's cards that were not cancelled */
    public function active(string $side): array
    {
        return array_values(array_filter($this->played[$side] ?? [], fn (PlayedCard $c) => !$this->isCancelled($c)));
    }
}
