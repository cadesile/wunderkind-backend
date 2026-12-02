# Sponsor Logo (API contract)

Sibling of `trophy-config.md` / `sprite-appearance-schema.md`: the backend owns the stored value, the
client owns the drawing, and nothing in between reshapes it. One renderer — `sponsor16.ts` — drawn by
`SponsorLogo` in the app and by `public/assets/sponsor-compositor.js` in the admin and on the landing page.

## 1. Shape — `Sponsor.logo` (nullable json)

```json
{ "mark": "hex", "fill": "inset", "accent": "spark", "colour": "#1f8a4c", "initials": "HF" }
```

| Key | Values |
|---|---|
| `mark` (op1) | `disc` · `block` · `diamond` · `delta` · `hex` · `slant` · `arch` · `burst` |
| `fill` (op2) | `solid` · `ring` · `split` · `bars` · `inset` |
| `accent` (op3) | `none` · `shadow` · `orbit` · `spark` · `underline` |
| `colour` | one of the 12 kit colours (`KitColor`), lower case |
| `initials` | 0–3 chars `[A-Z0-9]`, sanitised on save; default derived from `company` |

`null` = not backfilled yet. The client falls back to `sponsorLogoFromSeed(sponsor.id, sponsor.name)`,
which is bit-identical with `SponsorLogoFactory::generate()` — so the logo doesn't change when the
backfill lands.

The company name is **not** stored in `logo`; it is `Sponsor::$company`, passed to the renderer as the
`name` option and set in pixel type wherever it fits.

## 2. Generation

`Sponsor::generateLogoIfMissing()` (Doctrine `PrePersist`) stores
`SponsorLogoFactory::generate($id, $company)` on every new sponsor. Rows created before the column are
filled by `app:sponsors:backfill-logos` (run on every deploy; only null rows; `--force` regenerates all).
Until then `Sponsor::getLogoConfig()` returns the same generated logo, so the API never sends `null`.
Admin edits (Sponsor form › Logo, the builder widget) go through `SponsorLogoFactory::validate()`.

## 3. Endpoints

| Endpoint | Field |
|---|---|
| `GET /api/market/data` (MarketDataService and MarketController) | `logo` on each sponsor |
| `GET /api/finance/sponsors` | `logo` on each sponsor |

Sponsor offers are generated on the device from the market pool, so they carry the pool sponsor's `logo`.
Phase 2 (planned): sponsors in the world pack, shared by NPC clubs.

## 4. Rendering

```tsx
import SponsorLogo from '@/components/sponsor-sprite/SponsorLogo';

<SponsorLogo width={28} height={28} config={sponsor.logo} />                       // CardHeader lead
<SponsorLogo width={192} height={40} config={sponsor.logo} name={sponsor.name} />  // lockup
<SponsorLogo width={64} height={64} config={sponsor.logo} name={sponsor.name} />   // stacked badge
```

Admin / landing: `window.composeSponsorLogoSvg(config, gridW, gridH, scale, { name, outline })`.

## Sponsor lookup for old deals (2026-12-02)

`GET /api/market/sponsors?ids=<uuid>,<uuid>` (ROLE_CLUB, at most 20 ids) returns
`{ "sponsors": [{ "id", "company", "size", "logo" }] }` for the given sponsors, whether or not
they are still in the market pool. Unknown or malformed ids are left out.

The app saves a sponsor's name and logo on the deal when it is signed and reads them locally from
then on. This endpoint exists only for the one-off boot backfill of deals signed before that
(`src/engine/sponsorDealBackfill.ts` in the app). It is not polled.

## World pack companies (2026-12-02)

`GET /api/initialize/companies` (ROLE_CLUB) returns the world's own sponsors and investors:

```json
{ "country": "EN", "servedFromSet": true,
  "sponsors":  [{ "id", "company", "size", "nationality", "logo" }],
  "investors": [{ "id", "company", "size", "nationality", "expectedReturnPercentage" }] }
```

Each world pack set carries its own list (`world_pack_set.companies_json`, generated per set by
`WorldPackCompanyGenerationService`: 40 sponsors and 15 investors per league tier, clamped to
60–400 and 30–150, size mix 45/35/20 small/medium/large). A set built before this, a swept set,
or no set gets a list generated on the spot. The device calls this once per save (new game, or
once at boot for an older save) and keeps the companies in its own tables; every club signs from
them, and one company may deal with several clubs. Not a pack version bump: stocked v16 sets stay
claimable. The list is swept with the free agents once the world has loaded.

`/api/market/data` still sends sponsors and investors for older app builds; current builds ignore
them.
