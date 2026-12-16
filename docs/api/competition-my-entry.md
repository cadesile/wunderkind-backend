# GET /api/competitions/{id}/entry (MY ENTRY, 2026-12-16)

The game hub's MY ENTRY screen shows the XI a club sent with its cup entry. This is the
viewer's own entry only.

- Auth: JWT, `ROLE_CLUB`. `X-Club-Id` names the club (it must be one of the user's clubs),
  so the hub can read any of the owner's saves without loading it.
- `404 not_registered` when that club has no entry, or has withdrawn.
- `404 not_found` for an unknown competition id.

```json
{
  "instanceId": "…",
  "entrantId": "…",
  "status": "registered | active | eliminated | winner",
  "formation": "4-4-2",
  "playingStyle": "POSSESSION",
  "registeredAt": "2026-12-16T09:00:00+00:00",
  "players": [{ "id": "p1", "name": "Ada Keeper", "position": "GK" }]
}
```

Display fields only: ratings, staff and engine tuning never leave the server. Cards in the
entry are on the competition's `viewer.cards` (see tournament-cards.md); this endpoint does
not repeat them.
