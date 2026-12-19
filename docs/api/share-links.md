# Share links and share rewards: `GET`/`POST /api/share-links`

Added 2026-12-19 (phase 2 of owner profiles and club sharing). Owners share their club page or
their owner profile from the app and are paid into the **owner ledger** (not a club balance):

| Reward | Ledger type | When | Admin value (Game Config, Owner rewards) |
|---|---|---|---|
| Flat share reward | `share_reward` | a share, at most once per cooldown | `shareRewardPounds` (£10,000), `shareRewardCooldownHours` (24) |
| Visit reward | `share_visit_reward` | each new visitor who opens the link | `shareVisitRewardPounds` (£1,000), `shareVisitRewardsPerLink` (25), `shareVisitRewardsPerDay` (50, per owner per UTC day) |

0 turns a reward off. Both are positive rows written by the server, read by the app through
`GET /api/account/ledger` like any other owner money. **The app credits nothing itself.** An
older app shows the new types with their server `label` ("Share reward", "Share visit reward").

## `POST /api/share-links`

Signed in (JWT). Body:

```json
{ "kind": "club", "clubId": "<club uuid>", "moment": "promotion" }
{ "kind": "owner" }
```

- `kind`: `club` (needs `clubId` of a current club the account owns) or `owner` (the account's
  own profile page).
- `moment` (optional, reporting only): `manual` (default), `promotion`, `title`, `cup_win`,
  `cup_round`, `stadium_built`, `facility_built`, `season_end`, `big_win`, `signing`,
  `plot_bought`, `rich_list`, `card_pack`. Anything else is stored as `manual`.

`201`:

```json
{
  "share": {
    "code": "Ab3dEf7h", "kind": "club", "moment": "promotion",
    "clubId": "…", "clubName": "Folkestone Orient",
    "url": "https://www.buildmyclub.co.uk/clubs/1CGw58p8qzM99SP5hfNXU4/folkestone-orient?s=Ab3dEf7h",
    "text": "Check out Folkestone Orient, my club on Build My Club.",
    "createdAt": "2026-12-19T00:20:00+00:00",
    "rewardPence": 1000000, "visits": 0, "paidVisits": 0, "visitRewardPence": 0
  },
  "paidPence": 1000000,
  "rewards": { "sharePence": 1000000, "cooldownHours": 24, "nextShareRewardAt": "2026-12-20T00:20:00+00:00",
               "visitPence": 100000, "visitRewardsPerLink": 25, "visitRewardsPerDay": 50 }
}
```

Put `text` and `url` in the phone's share sheet. `paidPence` is 0 inside the cooldown; the link
still works and still earns visit rewards. Every call makes a new link with its own code.

Errors: `400 invalid_json`, `422 invalid_kind`, `404 club_not_found` (not yours, liquidated,
spoof or unknown), `401` signed out.

## `GET /api/share-links`

`{ rewards, totals: {links, visits, earnedPence}, recent: [share, …] }`, the 10 newest shares.
Use `rewards.nextShareRewardAt` (null = the next share pays) to word the SHARE button.

## Visits: `POST /share/visit` (website, public)

The shared page carries `?s={code}`. Its script (public/directory.js) waits until the page has
been visible for 2 seconds, then posts `code`. Always `204`. Counted only once per link per
visitor (HMAC of IP + browser string; neither is stored). Link-preview fetchers run no script;
bot, crawler and headless browser strings are refused too. The `?s=` survives the slug redirect
and is removed from the address bar once read.
