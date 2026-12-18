# Match report v2 (cup ties and friendlies)

Added 2026-12-18 for the tournament results overhaul (Courtney). Everything here is
**additive** on `GET /api/matches/{matchId}`: older app builds ignore it, and results generated
before v2 send `report: null` and card `moment: null`.

## `report`

```json
{
  "version": 2,
  "extraTime": true,
  "events": [
    { "type": "goal", "side": "home", "period": "first_half", "minute": 23, "addedTime": 0,
      "player": "J. Smith", "position": "ATT", "assist": "K. Lee",
      "score": { "home": 1, "away": 0 }, "moment": "opener" },
    { "type": "yellow_card", "side": "away", "period": "second_half", "minute": 90, "addedTime": 2,
      "player": "P. Nowak", "position": "DEF" },
    { "type": "goal", "side": "away", "period": "extra_time", "minute": 104, "addedTime": 0,
      "player": "A. Diaz", "position": "MID", "assist": null,
      "score": { "home": 1, "away": 1 }, "moment": "equaliser" }
  ],
  "stats": {
    "home": { "possession": 54, "shots": 13, "shotsOnTarget": 5, "corners": 5, "fouls": 11, "yellowCards": 1, "redCards": 0 },
    "away": { "possession": 46, "shots": 10, "shotsOnTarget": 4, "corners": 3, "fouls": 13, "yellowCards": 2, "redCards": 0 }
  },
  "shootout": {
    "firstSide": "home", "home": 4, "away": 3, "winner": "home",
    "kicks": [
      { "round": 1, "side": "home", "taker": "J. Smith", "position": "ATT", "scored": true, "outcome": "scored" },
      { "round": 1, "side": "away", "taker": "A. Diaz", "position": "MID", "scored": false, "outcome": "saved" }
    ]
  },
  "starPlayer": { "side": "home", "name": "J. Smith", "position": "ATT", "rating": 8.4, "goals": 1, "assists": 0 }
}
```

- **Names, never player ids**, same rule as the public lineups.
- **Periods**: `first_half` (1-45), `second_half` (46 on; stoppage time is `minute: 90` +
  `addedTime`), `extra_time` (91-120, then `120` + `addedTime`). Show stoppage time as
  `90+2'`, extra time as `104'`.
- **`moment`** on goals: `opener`, `equaliser`, `go_ahead`, `late_winner` (deciding goal at
  85'+ or in extra time), `comeback` (winner by a side that was behind), or `null`. The
  deciding goal also carries `decisive: true`.
- **`stats`** always agree with the score: every goal is a shot on target, bookings are
  counted from the events, possession sums to 100. They come from their own random stream and
  never affect the result.
- **`shootout`** is `null` unless the tie went to penalties. Five kicks each, alternating,
  home first, ending early once decided, then sudden death. `outcome` is `scored`, `saved`
  or `missed`. `score.penalties` on the match equals the kicks counted here.

## `narrativePayload` additions

Every item now carries `period` (`first_half`, `second_half`, `extra_time`, `penalties`),
and items are ordered by period, then minute, so extra time always follows regulation
stoppage time. New items:

- Extra time: `Extra time is under way.` at 91', `Half-time in extra time.` at 105'.
- Shoot-out: one item per kick, `eventType: "PENALTY_KICK"`, `isKeyEvent: false`, side
  `HOME`/`AWAY`, `scored`, `penaltyScore` (running), text ending with the running score.
  Older builds show these as ordinary commentary lines.
- Big moments: a `FILLER` line right after the goal, with `moment` set.
- Season tally: `That's {scorer}'s 7th goal of the season.` when the club's registration
  snapshot sends `players[].seasonGoals` (optional, flavour only: the engine never reads it).

Lines come from editable MATCH_NARRATIVE templates (node types `ET_KICKOFF`,
`ET_HALF_TIME`, `SHOOTOUT_START`, `SHOOTOUT_SCORED`, `SHOOTOUT_SAVED`, `SHOOTOUT_MISSED`,
`MOMENT_OPENER`, `MOMENT_EQUALISER`, `MOMENT_GO_AHEAD`, `MOMENT_LATE_WINNER`,
`MOMENT_COMEBACK`, `GOAL_TALLY`), seeded by `app:seed-match-narrative` on deploy, with
built-in English fallbacks.

## `tournamentCards[].moment`

When the card shows in the match UI (Courtney: cards never change the commentary, they appear
on screen at the moment they take effect):

```json
{ "period": "second_half", "minute": 65, "kind": "boost" }
```

| Card | Moment |
| --- | --- |
| Counter cards (`kind: counter`), any cancelled card (`kind: cancelled`) | `kickoff`, 0 |
| Tactical Edge, Togetherness, Giant Killer, Clean Hands | `kickoff`, 0 |
| Team Talk | `second_half`, 46 |
| Fresh Legs | `second_half`, 65 |
| Star Turn | the side's first goal (`kind: goal`, raw minute incl. added time), else 70 |
| Spot Kick Ace | `penalties`, 0, only if there was a shoot-out; else `null` |
| Prize Boost, Fee Back | `full_time`, 0, only when it paid out; else `null` |

A card with `moment: null` still shows in the report with its verdict.

## Engine changes

- The penalty shoot-out is taken kick by kick (`PenaltyShootout`), replacing the coin flip
  and made-up score. Takers: outfield players not sent off, best first (ability weighted by
  the `pressure` trait). Each kick 75% ± taker vs keeper, clamped 55-92%. The Spot Kick Ace
  edge is split across both sides' kicks; the no-cards verdict replay uses the same draws.
- Shoot-outs now happen after bookings are rolled, so a sent-off player cannot take one.
- Storage: `competition_result.report`, `friendly_challenge.report`,
  `competition_result_card.moment` (migration `Version20261218200000`).
