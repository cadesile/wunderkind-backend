# Cloud saves

A player pushes a club to the cloud and pulls it onto another phone. Only one phone plays a club
at a time. Pushing is switched on per account (admin: user page > Cloud saves, with an optional end
date); a subscription is meant to set the same switch later.

All endpoints need a signed-in account and work on the account's own clubs. None of the refusals
below is a 403, because the app reads an account-level 403 as a sign-out.

## What is stored

The phone uploads a compact copy of the club's own SQLite file, straight to object storage
(Hetzner, S3) with a link that lasts 30 minutes. The files never pass through this server. The
server keeps the list, the size and MD5 of each copy, and which phone is playing the club. The
newest three copies of each club are kept; players are offered the newest.

Saves belong to a **club**, not to a slot on a phone, so an account may keep more clubs in the
cloud than a phone has slots. The limit is Game Config `cloudSaveLimit` (default 2).

## `GET /api/cloud-saves`

```json
{
  "enabled": true,
  "until": null,
  "available": true,
  "registered": true,
  "limit": 2,
  "saves": [ { "…": "a save, see below" } ]
}
```

- `enabled`: the account may push. `until`: when that ends, or null.
- `available`: false until storage is configured on this environment.
- `registered`: false for a guest account, which must register before it can push.

A save:

```json
{
  "clubId": "…", "clubName": "Keeper FC", "revision": 4,
  "savedAt": "2026-12-30T22:40:00+00:00", "sizeBytes": 40370176, "md5": "…",
  "dbVersion": 61, "appVersion": "1.3.6",
  "meta": { "…": "whatever the phone sent for its save card" },
  "holder": { "deviceId": "…", "deviceName": "Pixel 7", "since": "…" }
}
```

## Pushing

1. `POST /api/cloud-saves/{clubId}/uploads` with `deviceId`, `deviceName`, `baseRevision` (the
   revision this phone last pushed or pulled, 0 for none), `sizeBytes`, `md5`, `dbVersion`,
   `appVersion`, `meta`, and `takeOver` (see below). Answers `{ "uploadId", "uploadUrl" }`.
2. `PUT` the file to `uploadUrl`.
3. `POST /api/cloud-saves/{clubId}/uploads/{uploadId}/complete`. The server checks the stored
   file's size and MD5, makes it the current copy, and records this phone as the one playing the
   club. Answers `{ "save" }`. Safe to repeat.

## Pulling

1. `GET /api/cloud-saves/{clubId}/download` answers `{ "url", "save" }`. An app whose database is
   older than `dbVersion` must not install the file: ask the player to update.
2. Download and check the MD5.
3. `POST /api/cloud-saves/{clubId}/claim` with `deviceId`, `deviceName`, `revision`. This phone now
   plays the club; the other phone stops at its next sync. Then install the file.

Pulling, claiming and deleting do not need the account switch, so nobody loses a club when their
access ends.

## `DELETE /api/cloud-saves/{clubId}`

Removes the cloud copies. The copies on the player's phones stay, and the one-phone rule ends.

## Refusals

`{ "error": "<slug>" }`, with `"save"` added for the first two.

| Status | `error` | Meaning |
|---|---|---|
| 409 | `held_elsewhere` | Another phone is playing the club. Show both and ask; to replace the cloud copy, send again with `takeOver: true`. |
| 409 | `conflict` | The cloud has a newer copy than the one this phone started from. Same choice. |
| 409 | `limit_reached` | The account already has `limit` clubs in the cloud. |
| 409 | `register_first` | Guest account. |
| 409 | `club_closed` | The club was liquidated. |
| 409 | `upload_incomplete` | The stored file is missing or not the one described. Push again. |
| 402 | `cloud_saves_off` | The account does not have cloud saves. |
| 404 | `not_found`, `upload_not_found` | Nothing in the cloud for this club, or an unknown upload. |
| 422 | `too_large` | Over 200 MB. |
| 503 | `unavailable` | Storage is not configured. |

## One phone per club

The app sends `X-Device-Id` on `POST /api/sync` and `POST /api/league/conclude-season`. When the
club's cloud save is held by another phone, both answer **409**
`{ "error": "cloud_save_held_elsewhere" }` and write nothing. Requests without the header (app
builds from before cloud saves) are accepted as before.

## Cleaning up

`app:cloud-saves:sweep` runs daily and deletes stored files no save points to: unfinished uploads,
and the files of deleted clubs and accounts, once they are a day old.
