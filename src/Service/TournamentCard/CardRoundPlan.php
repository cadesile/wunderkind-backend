<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Enum\TournamentCard\CardEffectType;

/**
 * Which round each card of an entry is played in. Pure.
 *
 * A round holds at most $perRound cards, never two of the same effect; the same effect may be
 * played again in another round. Fee Back only pays on going out in the first round, so it can
 * only be played there.
 */
final class CardRoundPlan
{
    /**
     * @param array<string, string> $effects card id => effect type
     * @param array<mixed>          $chosen  card id => 1-based round; empty = spread them in order
     * @return array<string, int> card id => round
     * @throws \DomainException too_many_cards | duplicate_card_effect | card_wrong_round
     */
    public static function assign(array $effects, array $chosen, int $perRound, int $rounds): array
    {
        return $chosen === []
            ? self::spread($effects, $perRound, $rounds)
            : self::check($effects, $chosen, $perRound, $rounds);
    }

    private static function check(array $effects, array $chosen, int $perRound, int $rounds): array
    {
        $plan = $used = [];
        foreach ($effects as $id => $effect) {
            $round = $chosen[$id] ?? null;
            if (!is_int($round) || $round < 1 || $round > $rounds || ($round > 1 && $effect === CardEffectType::FEE_BACK->value)) {
                throw new \DomainException('card_wrong_round');
            }
            if (in_array($effect, $used[$round] ?? [], true)) {
                throw new \DomainException('duplicate_card_effect');
            }
            if (count($used[$round] ?? []) >= $perRound) {
                throw new \DomainException('too_many_cards');
            }
            $used[$round][] = $effect;
            $plan[$id]      = $round;
        }

        return $plan;
    }

    private static function spread(array $effects, int $perRound, int $rounds): array
    {
        // Fee Back first, so it gets the only round it can be played in. Stable otherwise.
        uasort($effects, static fn (string $a, string $b) => ($b === CardEffectType::FEE_BACK->value) <=> ($a === CardEffectType::FEE_BACK->value));

        $plan = $used = [];
        foreach ($effects as $id => $effect) {
            $last = $effect === CardEffectType::FEE_BACK->value ? 1 : $rounds;
            for ($round = 1; $round <= $last; $round++) {
                if (count($used[$round] ?? []) < $perRound && !in_array($effect, $used[$round] ?? [], true)) {
                    $used[$round][] = $effect;
                    $plan[$id]      = $round;
                    continue 2;
                }
            }
            throw new \DomainException('too_many_cards');
        }

        return $plan;
    }
}
