# Retired endpoints

## 2026-12-04 — youth and staff packs (Courtney)

Players, staff and scouts now come only from generated, claimed packs (world pack sets, youth
and staff packs via `POST /api/packs/{youth|staff}/claim`, free agents). These shared-pool
endpoints had no caller in the master or development app and were removed:

| Endpoint | Was |
| --- | --- |
| `GET /api/scout/search` | shared-pool player browse |
| `GET /api/scout/foreign-clubs` | foreign club list (foreign pool removed before go-live) |
| `GET /api/players/foreign` | foreign player draw |
| `POST /api/pool/ensure` | top up the shared pool for a nationality |
| `POST /api/market/assign` | remove a hired entity from the shared pool |
| `POST /api/market/consume` | bulk remove from the shared pool |
| `GET /api/market/legacy` | pre-2026 market shape |

Still live, to retire once no supported app build calls them (raise `min_client_api_version`):

- `GET /api/market/data` — replaced by staff packs from app 1.3.0.
- `GET /api/players/youth` — replaced by youth packs from app 1.3.0; now draws the requested
  nationality only.

Kept: `GET /api/market/sponsors?ids=` (boot backfill for old deals) and
`GET /api/players/free-agents` (season top-up, generated per country).

The services behind the shared pool (`MarketPoolService`, `PlayerBrowseSerializer`, pool warm
commands, PoolConfig youth percentages) are left for a separate audit.
