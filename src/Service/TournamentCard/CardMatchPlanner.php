<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardEffectType;
use App\Enum\TournamentCard\CardFamily;

/**
 * Resolves the cards both sides bring into one tie. Pure and deterministic.
 *
 * 1. Counters resolve first, and a counter can never itself be cancelled. Both sides' counters
 *    act on the cards as brought, so the order the sides are named in never matters.
 * 2. A counter cancels ONE opposing non-counter card of its own band or lower: the cards it
 *    prefers first (Calm Heads → team talk, Tactical Reset → tactical edge), then the strongest
 *    it can reach. Ties break on the owner card id, so the choice is stable.
 *    Clean Sheet Pact instead cancels EVERY opposing Low card, whatever its own band.
 * 3. What is left becomes thresholds (CardModifiers). Money cards change no threshold; they
 *    are settled when prizes are paid.
 */
final class CardMatchPlanner
{
    /**
     * @param list<PlayedCard> $home
     * @param list<PlayedCard> $away
     */
    public function plan(array $home, array $away): CardMatchPlan
    {
        $played = ['home' => array_values($home), 'away' => array_values($away)];

        $cancelled   = [];
        $counterHits = [];
        foreach (['home' => 'away', 'away' => 'home'] as $side => $other) {
            foreach ($played[$side] as $counter) {
                if ($counter->effect->family() !== CardFamily::COUNTER) {
                    continue;
                }
                $targets = $this->targetsFor($counter, $played[$other], $cancelled);
                foreach ($targets as $target) {
                    $cancelled[$target->ownerCardId]       = $counter->ownerCardId;
                    $counterHits[$counter->ownerCardId][] = $target->ownerCardId;
                }
            }
        }

        $plan = new CardMatchPlan($played, $cancelled, $counterHits, CardModifiers::none());

        return new CardMatchPlan($played, $cancelled, $counterHits, $this->modifiersFor($plan));
    }

    /**
     * @param list<PlayedCard>      $opposing
     * @param array<string, string> $alreadyCancelled
     * @return list<PlayedCard>
     */
    private function targetsFor(PlayedCard $counter, array $opposing, array $alreadyCancelled): array
    {
        $open = array_values(array_filter(
            $opposing,
            static fn (PlayedCard $c) => $c->effect->family() !== CardFamily::COUNTER && !isset($alreadyCancelled[$c->ownerCardId]),
        ));

        if ($counter->effect === CardEffectType::CLEAN_SHEET_PACT) {
            return array_values(array_filter($open, static fn (PlayedCard $c) => $c->band === CardBand::LOW));
        }

        $reach = array_values(array_filter($open, static fn (PlayedCard $c) => $c->band->rank() <= $counter->band->rank()));
        if ($reach === []) {
            return [];
        }

        $prefers = TournamentCardRules::counterPrefers($counter->effect);
        usort($reach, static function (PlayedCard $a, PlayedCard $b) use ($prefers): int {
            $pa = in_array($a->effect, $prefers, true) ? 0 : 1;
            $pb = in_array($b->effect, $prefers, true) ? 0 : 1;

            return [$pa, -$a->band->rank(), $a->ownerCardId] <=> [$pb, -$b->band->rank(), $b->ownerCardId];
        });

        return [$reach[0]];
    }

    private function modifiersFor(CardMatchPlan $plan): CardModifiers
    {
        $lift = $under = ['home' => 0.0, 'away' => 0.0];
        $booking = ['home' => 1.0, 'away' => 1.0];
        $edge = ['home' => 0.0, 'away' => 0.0];

        foreach (['home', 'away'] as $side) {
            foreach ($plan->active($side) as $card) {
                if (in_array($card->effect, TournamentCardRules::PLAIN_LIFTS, true)) {
                    $lift[$side] += TournamentCardRules::value(TournamentCardRules::LIFT, $card->band);
                } elseif ($card->effect === CardEffectType::GIANT_KILLER) {
                    $under[$side] += TournamentCardRules::value(TournamentCardRules::UNDERDOG_LIFT, $card->band);
                } elseif ($card->effect === CardEffectType::CLEAN_HANDS) {
                    $booking[$side] *= 1 - TournamentCardRules::value(TournamentCardRules::BOOKING_CUT, $card->band);
                } elseif ($card->effect === CardEffectType::SPOT_KICK_ACE) {
                    $edge[$side] += TournamentCardRules::value(TournamentCardRules::SHOOTOUT_EDGE, $card->band);
                }
            }
        }

        return new CardModifiers(
            $lift['home'],
            $lift['away'],
            $under['home'],
            $under['away'],
            $booking['home'],
            $booking['away'],
            max(-0.45, min(0.45, $edge['home'] - $edge['away'])),
        );
    }
}
