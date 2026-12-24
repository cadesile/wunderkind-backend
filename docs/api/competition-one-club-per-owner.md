# One club per owner in a cup

**Rule (2026-12-24):** an owner may have only one of their clubs in a competition at a time.
"Competition" is one instance (`instanceId`). A different cup, or the next running of the same
cup, is a separate entry. Withdrawing frees the owner's place. Entries made before the rule stand.

## `POST /api/competitions/{id}/register`

`409` when another of the owner's clubs is already in. Nothing is charged.

```json
{ "error": "owner_already_entered", "message": "Owners are only allowed to enter one of their clubs into a cup at a time." }
```

## `viewer.ownerEntry`

On every `viewer` block (hub, lists, detail) while the cup is `registering`: the owner's club
that holds the place, which may be the viewing club itself. Null when none does, and in any
other status.

```json
"viewer": { "relation": "none", "ownerEntry": { "clubId": "…", "clubName": "Iztapalapa Coras" } }
```

It is deliberately not an `eligibility` reason: the app keeps REGISTER tappable and explains
the rule in an overlay.

## `GET /api/club/hub` → `open`

Always includes every registering cup any of the owner's clubs is in.
