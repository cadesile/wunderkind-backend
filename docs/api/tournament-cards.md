# Tournament cards (first version, 2026-12-15)

Owner-account cards played into cup entries. Cards come out of packs (Low / Mid / High),
bought in the game hub with owner money or earned in game. Design doc: Claude Doc
"Tournament bonus cards brainstorm".

## Endpoints (JWT, online only)

| Method | Path | Body | Reply |
|---|---|---|---|
| GET | `/api/tournament-cards/config` | | `{weekKey, packs:[{band,name,colour,art,cardsPerPack,onSale,pricePence}], cards:[def], rules}` — cache at boot |
| GET | `/api/tournament-cards/collection` | | `{cards:[ownerCard], packs:[pack (unopened)], balancePence}` |
| POST | `/api/tournament-cards/packs` | `{band, requestId}` | 202 `{pack, pricePence, balancePence}`; 402 `insufficient_credit`; 409 `not_on_sale` |
| GET | `/api/tournament-cards/packs/{id}` | | `{pack}` (`cards` once opened) — poll until `status` is `sealed` |
| POST | `/api/tournament-cards/packs/{id}/open` | | `{cards:[ownerCard]}`; 409 `not_ready` while queued |

`def` = `{slug, effectType, band, duration, name, description, art}`; `ownerCard` =
`{id, status: ready|entered|spent, def, entrantId}`; `pack` = `{id, band, status: queued|sealed|opened|failed, source, label, createdAt}`.

`requestId` is the client's idempotency key: a retried purchase with the same id returns the
same pack and charges once. The price is rolled per ISO week inside the band's admin range.

Packs are rolled on the `cardpack` Messenger transport (always-on worker); a purchase replies
before the roll and the app polls the pack.

## Registration

Since 2026-12-25 a card is played in **one round**. `POST /api/competitions/{id}/register` takes,
beside the snapshot:

- `cards: [ownerCardId]`
- `cardRounds: {ownerCardId: roundIndex}`, 1-based. Older apps leave it out: their cards are spread
  one round at a time from round 1, Fee Back first.

A round holds at most the cup's `cardsPerRound`, one per effect; the same effect may be played again
in another round. Fee Back can only be played in round 1. Each card must be the owner's and `ready`.
They become `entered` in the registration transaction; errors (422): `cards_not_allowed`,
`too_many_cards`, `duplicate_card_effect`, `card_wrong_round`, `card_unavailable`. Withdrawal or a
cancelled cup returns entered cards to `ready`.

`cardsPerRound` is copied onto a cup when it opens: the template's own value, else Game Config
`tournamentCardsPerRound` (default 1). 0 = a no-cards cup. An edit never changes a cup already open.

Competitions and their `viewer` block carry `cardsPerRound` and `cardLimit` (every slot in the cup,
`cardsPerRound` x rounds). `viewer.cards` is the viewer's own entry only; each has a `roundIndex`.
No other club can see an entry's cards before the tie.

Cups that were already running on 2026-12-25 have `cardsPerRound: null` and finish under the old
rules (`owner_tournament_card.round_index` null = next tie, 0 = every tie).

## After a tie

`GET /api/matches/{id}` → `tournamentCards`: `null` before the result, else
`[{side, card: def, verdict, cancelled, effectKey}]` for both sides. Verdicts: `decisive`,
`helped`, `no_difference`, `cancelled`, `not_needed` (from a seeded replay without the side's
cards). A card is spent after its tie; cards for rounds the entry never
plays (knocked out, walkover) go back to `ready`. Prize Boost and Fee
Back pay as `TOURNAMENT_CARD_BONUS` inbox offers (`ledger_delta`).

## Earned packs

`POST /api/league/conclude-season` takes `mandateOutcome: none|missed|hit|beaten`. The first
conclude of a season grants the Pack Rewards rows (season finished; mandate hit; mandate
beaten also earns hit), once per club + season.

## Admin export / import (2026-12-15)

System → Import / Export → TOURNAMENT CARDS. One JSON file `{version: 1, kind: "tournament_cards",
cards[], packBands[], packRewards[]}`. Matched on card `slug`, pack `band` and reward `trigger`;
upserts, never deletes (owner cards reference definitions). Dry run is ticked by default;
"Switch off cards missing from the file" deactivates instead of deleting.
