# Display currencies

Added 2026-11-28. **Display only**: every financial value in the API, the database and the app
stays in GBP pence. A currency only tells the app how to *show* a GBP figure.

## `GET /api/game-config` → `currencies`, `countryCurrencies`

```json
"currencies": [
  { "code": "GBP", "name": "Pound sterling", "symbol": "£", "symbolPosition": "prefix",
    "perGbp": 1, "decimalSeparator": ".", "groupSeparator": ",", "decimals": 2,
    "thousandSuffix": "k", "millionSuffix": "m" },
  { "code": "EUR", "name": "Euro", "symbol": "€", "symbolPosition": "prefix",
    "perGbp": 1.15, "decimalSeparator": ".", "groupSeparator": ",", "decimals": 2,
    "thousandSuffix": "k", "millionSuffix": "m" }
],
"countryCurrencies": { "EN": "GBP", "IT": "EUR", "ES": "EUR", "SC": "GBP" }
```

| Field | Meaning |
| --- | --- |
| `currencies[]` | Enabled rows of the `currency` table, picker order. GBP is always present with `perGbp` 1. |
| `perGbp` | Units of the currency per £1. Display value = `pence / 100 × perGbp`. Fixed game rates, edited by an admin, not live. |
| `symbolPosition` | `prefix` (€1,200) or `suffix` (1,200 kr). |
| `decimals` | Places for the decimal style; 0 for JPY, KRW and similar. |
| `countryCurrencies` | Country code → currency code, from `country_profile.currency_code`, only where that currency is enabled. A missing country shows GBP. Always an object (`{}` when empty). |

The app bundles both keys into its offline defaults at build, so conversion works offline.
A save shows its club country's currency unless the player picks one in Settings.

## Admin

- **Locations & land > Currencies**: add, edit or disable currencies and their rates. GBP is pinned (rate 1, enabled, not deletable). A currency used by a country cannot be deleted.
- **Locations & land > Dashboard > CURRENCY card**: pick a country's currency; each option shows its symbol and `£1 = …` rate. Also editable on the country's edit form.

## Server-written text

`COMPETITION_ROUND_WON` inbox offers now also carry `offerData.amountPence` and `offerData.roundName`, so the app can rebuild the sentence in the player's currency instead of showing the £ in `subject`/`body`.
