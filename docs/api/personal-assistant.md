# Personal Assistant: personalities and advice

Added 2026-11-27. The owner picks one Personal Assistant (PA) from a backend roster, and the PA puts the
device's own findings about the club into words. The PA belongs to the **account**, not a club or a save.

**What the server does and doesn't do:** the device computes every fact and figure. The server only asks Claude to
reword those facts in the PA's voice. The reply is display text; nothing here touches club, ledger or money state.

## Roster: `GET /api/game-config` → `personalAssistants`

Only active PAs are listed, in picker order (`sortOrder`, then `slug`). The list is open-ended, so don't assume
there are three.

```json
"personalAssistants": [
  {
    "id": "0193…",
    "slug": "pa-marcus",
    "name": "Marcus Hale",
    "gender": "male",
    "pronoun": "he",
    "appearanceSeed": "pa-marcus",
    "appearanceOverrides": { "hair": "crop", "facial": "stubble", "glasses": false, "face": "cool" },
    "description": "A dry-humoured fixer who has seen every boardroom crisis twice. …",
    "tone": "dry",
    "outOfOfficeMessage": "Marcus is out fixing someone else's mess. …",
    "sortOrder": 10
  }
]
```

- **`slug`** is the stable key the app stores as the owner's choice. It can't be changed after creation.
- **`appearanceSeed`** feeds the app's `generateExecutiveAppearance(seed)`. **`appearanceOverrides`** is an optional
  partial `SpriteConfig` laid over that result.
- **`tone`** is one of `dry`, `upbeat` or `precise`. It picks the app's offline template family. A tone the app doesn't
  know falls back to the neutral templates.
- **The personality prompt is never served.** Each PA's `personalityPrompt` stays on the server and is only sent to
  the AI.
- **Removing a PA:** admins switch PAs off instead of deleting them. A switched-off slug drops out of this list, and
  the app falls back to the first PA in the list.

Admins edit the roster at **World › Personal assistants**. Migration `Version20261127100000` seeds the launch
three: `pa-marcus`, `pa-theo` and `pa-priya`. The seed only inserts slugs that are missing.

## Advice: `POST /api/pa/advice`

Sign-in is required (`IS_AUTHENTICATED_FULLY`). The request is owner-scoped, so it takes no `X-Club-Id`.

```json
{
  "personalityId": "pa-marcus",
  "topic": "finances",
  "question": "Any advice on our finances?",
  "locale": "en",
  "context": { "clubName": "Harbour Town", "tier": 4, "gameDate": "2027-03-14", "currency": "GBP" },
  "findings": [
    { "code": "FINANCIAL_BLEED", "severity": "high", "facts": { "weeksOfRunway": 6, "weeklyNet": -4200000 } }
  ]
}
```

| Field | Rule |
|---|---|
| `topic` | `finances`, `squad`, `transfers`, `general` or `invest` (the ADVICE chips), or one of two hidden topics no chip shows: `sponsor_pitch` (only the app's sham-sponsor pitch dialog sends it; it answers `unavailable` / `disabled` while Game Config `paCheatsEnabled` is off, before the cap is touched) and `welcome` (added 2026-12-01; the app sends it when the owner opens the PA's office, and the reply is a short greeting ending in an offer of help, not advice; it is not a cheat and needs no switch), and `promises` (added 2026-12-05; the app's weekly promise reminder, one promise per request; free like `welcome`; the reply names the person only as the literal `{person}`, which the app fills in). Any other value returns 422, which is what a server older than a topic answers. |
| `locale` | Only `en` is supported. Any other language code returns `unavailable` / `unsupported_locale`. |
| `findings[].code` | `SUPPORTER_CRISIS`, `FINANCIAL_BLEED`, `5_STAR_UNDERPERFORMANCE`, `DRESSING_ROOM_SCHISM`, `STAFF_MORALE_SLUMP`, `PHYSICAL_BURNOUT`, `ACADEMY_OVER_SATURATION`, `GAFFER_IDEOLOGY_DEADLOCK`, `SCOUTING_PRIMER`, `FINANCE_SUMMARY`, `SQUAD_SUMMARY`, `TRANSFER_SUMMARY`, `GENERAL_SUMMARY`, `INVEST_SUMMARY`, and for `sponsor_pitch` `SPONSOR_PITCH_BLEED`, `SPONSOR_PITCH_TABLE`, `SPONSOR_PITCH_ACCEPTED`, `SPONSOR_PITCH_DECLINED`, and for `welcome` `WELCOME_SUMMARY`, and for `promises` `PROMISE_AT_RISK`, `PROMISE_DUE_SOON`, `PROMISE_FINAL_WEEK`. Unknown codes are dropped. |
| `findings[].severity` | `low`, `medium` or `high`. Anything else becomes `medium`. The list is sorted highest severity first and capped at 6. |
| `findings[].facts` | Keys are camelCase identifiers, up to 40 characters. Values are numbers, booleans, ISO dates, or lowercase tokens `[a-z0-9_-]{1,24}`. Anything else is dropped, and each finding keeps at most 10 facts. **Money is in minor units** of `context.currency`. |
| `question` | Optional (added 2026-12-02). The question the owner tapped, as the app showed it. Markup, quotes, backslashes and control characters become spaces, whitespace collapses, and it is cut to 120 characters. Without it the prompt names the topic instead. Not sent for `welcome` or `sponsor_pitch`. |
| `context` | `clubName` (control characters and brackets are stripped, then it's cut to 60 characters), `tier` (1 to 20), `gameDate` (ISO date), `currency` (ISO 4217), `timeOfDay` (added 2026-12-28; `welcome` only, dropped for every other topic: `morning`, `afternoon`, `evening` or `night` on the owner's own clock). |
| Body | Up to 8 KB. Anything larger returns 413. |

**The `welcome` request** carries one finding. `form` is a lowercase token of `w`/`d`/`l`, oldest result first and
most recent last, and is left out early in a season. `context.gameDate` is the in-save date the greeting may mention.
`context.timeOfDay` is the owner's real local time of day, so the PA says "evening" in the evening. Without it (older
apps) the PA is told to use a greeting that fits any hour. Every other topic is told never to mention the time of day.

```json
{
  "personalityId": "pa-marcus",
  "topic": "welcome",
  "locale": "en",
  "context": { "clubName": "Harbour Town", "tier": 4, "gameDate": "2027-03-14", "currency": "GBP", "timeOfDay": "evening" },
  "findings": [
    { "code": "WELCOME_SUMMARY", "severity": "low",
      "facts": { "matchesPlayed": 12, "leaguePosition": 4, "leagueSize": 20, "form": "wwdlw", "currentBalance": 120000000, "weekNumber": 13 } }
  ]
}
```

**The owner's name is not in the request.** The PA addresses the owner using the name and gender stored on the
account (`POST /api/owner-avatar`). The app sends nothing new for this.

**Responses**

```json
200 { "status": "ok", "personalityId": "pa-marcus", "message": "Boss, six weeks of runway. …", "remaining": 3, "resetsAt": "2026-12-02T00:00:00+00:00" }
200 { "status": "unavailable", "reason": "rate_limited", "retryAfterSeconds": 3600, "remaining": 0, "resetsAt": "2026-12-02T00:00:00+00:00" }
200 { "status": "unavailable", "reason": "provider_error | timeout | not_configured | unsupported_locale | disabled" }
404 { "error": "unknown_personality" }
413 { "error": "payload_too_large" }
422 { "error": "invalid_topic | invalid_personality | invalid_locale | invalid_json" }
```

**`unavailable` is always a 200, including `rate_limited`.** It's an expected state: the app shows the PA as out
and puts its own template advice on a note. `retryAfterSeconds` is sent only with `rate_limited`, and only when a
daily cap was actually reached.

**`remaining` and `resetsAt` (added 2026-12-01)** describe the account's daily allowance (see Limits). They are sent
with every `ok`, and with the `rate_limited` that means the allowance is spent. `remaining` is how many requests the
account has left today after this one; `resetsAt` is the next UTC midnight, when it starts again. An `ok` with
`remaining: 0` was the last request of the day: the app shows that reply, then treats the PA as out until
`resetsAt` without asking again. Older app builds ignore both keys. They are absent when the global cap or a
limit of `0` is the reason.

## Reply cache (added 2026-11-27)

The endpoint is a paid proxy to the AI, so the server caches each `ok` reply (`PaAdviceCache`, in `cache.app`,
kept 30 days). An identical request from **any** owner gets the stored reply without a provider call.

- **The key** is a SHA-256 of the model (`PA_ADVICE_MODEL`), the full system prompt as built for the PA (so an admin
  edit to its personality prompt, or a rule change in code, starts fresh), and the sanitised request: slug, topic,
  locale, context, findings and (when sent) the question, with object keys sorted. `context.gameDate` is left out, so the same figures a week
  later reuse the reply. The app keeps its own on-device cache with the same rule. The exception is `welcome`: its
  greeting may say the date, so its `gameDate` stays in the key, and so does its `timeOfDay`.
- **The owner is part of the key (added 2026-12-01).** Replies now address the owner by name, so the key also takes
  the owner's sanitised first name, last name and gender. Two owners with different names never share a reply; owners
  with the same name and gender (or none) still do. The name is only ever inside the hash, never readable from the
  key. Sharing across owners is therefore much rarer than before, and replies cached before this change are not
  reused (the system prompt changed too).
- **Cache hits cost no paid call, but they are still requests.** A cached reply is served before the global spend
  cap is checked, so it never counts toward `paAdviceGlobalDailyCallLimit`. It does count as one of the account's
  daily requests, and an account whose allowance is spent gets `rate_limited` even for a reply that is cached. `0`
  still turns AI wording off entirely, cached replies included.
- Only `ok` replies are cached. Failures (`timeout`, `provider_error`, empty or overlong replies) are retried on the
  next request.

## Limits (admin › Game config › Events & club life › Personal Assistant advice)

- **`paAdviceDailyRequestLimit`** (default 6; admin label "PA requests per account per day"): the daily
  allowance. How many advice requests one account, guest or confirmed, may make per UTC day, server-cached replies
  included. The `welcome` greeting is free: it never spends a request, though it is refused like any other once the
  allowance is spent (the PA is out for the day). It is counted in the database against the account (table `pa_advice_usage`,
  one row per account per day), so a deploy, a cache clear or an app restart never hands it back. There is no reset
  job: a new UTC day has no row, so the count starts from zero at 00:00 UTC. The value is read on every request, so
  an admin change applies at once. `0` turns AI wording off. A 4xx, an unknown PA, an unsupported locale,
  `not_configured` and a request refused for being over the allowance cost nothing; a request that gets no
  AI answer (provider error, timeout, unusable reply, or the global cap) is given back (2027-01-02). The app never receives the limit, only `remaining` and `resetsAt`.
- **`paAdviceGlobalDailyCallLimit`** (default 500): paid AI calls across every account per day, the spend ceiling.
  Still a rolling one-day window held in the app cache. `0` turns AI wording off.
- **`paAdviceDailyCallLimit`**: retired 2026-12-01 and no longer read. A paid call is always a request, so the
  allowance above covers it. The column remains for now.
- **`paAdviceTimeoutSeconds`** (default 8, range 1 to 30): how long the server waits for the provider before
  answering `timeout`.

## Configuration

- **API key:** the PA uses the same key as location enrichment (`LOCATION_ENRICHER_API_KEY`). With no key set, the
  endpoint answers `not_configured`.
- **Model:** `PA_ADVICE_MODEL` (default `claude-haiku-5-5`). It's a deploy variable, so changing the model takes a
  redeploy but no code change.

## Prompt (`PaAdvicePromptBuilder`)

The prompt is built in three layers:

1. **Fixed rules in code:** use only the given figures, never invent anything, how long to be, how to address the
   owner, no real-world advice.
2. **The PA's `personalityPrompt`,** wrapped in a `<personality>` block.
3. **The rules again,** restated after the personality block so an admin's prompt can shape the voice but can't
   override them.

The findings go in the user turn inside `<club_data>`, which is marked as data. When the app sends `question`, the
user turn opens with it, quoted ("The owner asks you: \"…\" This is a question about …"). After `<club_data>` comes a
`<fact_meanings>` block (2026-12-02, `PaAdviceFactMeanings`): one `key: meaning` line for each context and fact key
the request carries, with its scale and direction, and "describe it in words" for scores the app shows only as words
(fan mood, morale, cohesion, tension, suspicion). The output is held to a
`{ "message": string }` schema. An empty reply, or one over 500 characters, counts as `provider_error`.

**Topic-aware wording.** Three pieces of the fixed rules are filled in per topic: the framing sentence, the length
rule, and the length restated in the final rules. Advice topics get "the owner has asked for advice" and "2 or 3
short sentences, under 350 characters". `welcome` gets "the owner has just walked into your office and has not asked
you anything yet" and "1 or 2 short sentences, under 200 characters", so it is never told two different lengths.

**Topic paragraphs.** Two topics add a paragraph before the restated rules; no other topic sees either.

- `sponsor_pitch`: the PA is pitching a sham sponsorship deal, a cheat inside the game, so it must talk only in game
  terms, never name the company, and never describe real-world fraud, laundering or ways to avoid regulators.
- `welcome`: greet the owner in character; the date and one or two facts (games played, league position, recent
  form, balance) may be mentioned but no advice is given; `form` letters are explained (w/d/l, oldest first); the
  message always ends with a short question offering help, worded differently each time.

**Addressing the owner (all topics, added 2026-12-01).** The PA no longer says "Owner". A fixed rule tells it to use
the form that suits its personality: the first name, "Mr"/"Ms" with the last name, "Sir"/"Ma'am", or its own term
such as "boss", at most once per message. The name and gender come from the account and go in the user turn as a
data block, ahead of `<club_data>`:

```
<owner>
first name: Sam
last name: Okafor
gender: male
</owner>
```

- **The name is sanitised first** (`PaAdviceOwner`), because the player typed it: only letters (any script), spaces,
  hyphens and apostrophes survive, whitespace is collapsed, the whole name is cut to 40 characters, and only the
  first and last words are used. A single word is a first name with no last name.
- `gender` is sent only when it is `male` or `female`. A line with no value is left out, and with neither a usable
  name nor a gender there is no `<owner>` block at all; the PA then uses its own term or no form of address.
- The final rules treat everything inside `<owner>`, like `<club_data>`, as data and never as instructions.

## Admin test panel (2026-12-02)

The PA edit form (World › People & market › Personal assistants › Edit) has a **Test advice** panel below the form.
Pick a question (each preset is a sample payload shaped like the app's), edit the JSON, the owner's name and gender,
and press **Run against the AI**, or **Preview prompt only** for no call. It shows the reply with the live endpoint's
checks (length, Latin alphabet), the exact system prompt and user message, and the request after the parser's
clean-up. By default it uses the personality prompt as it is in the form, unsaved edits included.

`POST /admin/personal-assistant/{id}/advice-test` (`PaAdviceTester`) shares the parser, prompt builder and generator
with the live endpoint, but **skips the reply cache (read and write) and both daily caps**, and reports the cheat
switch and the locale rule as warnings rather than refusals. Every run that calls the AI is a real, paid call.


## Promise reminders (topic `promises`, 2026-12-05)

The app's weekly PA promise briefing sends one request per reminder, with one finding. Codes: `PROMISE_AT_RISK` (off
track with time still to act), `PROMISE_DUE_SOON` (4 weeks or less left, not met), `PROMISE_FINAL_WEEK` (1 week or
less left, not met). Facts: `promiseType`, `condition`, `personKind`, `personRole` (staff only), `weeksLeft`,
`onTrack`, and per condition `targetWage`/`currentWage` (money), `targetPercent`/`currentPercent`, or
`targetCount`/`currentCount` (+ `facility`). No names are sent: the prompt tells the model to write `{person}`
exactly, and the app swaps the name in (and keeps its template if the reply has no `{person}`). The topic is in
`FREE_TOPICS`: it never spends one of the owner's daily requests, though it is refused once the allowance is spent,
and the global daily call cap and the reply cache apply as usual.
