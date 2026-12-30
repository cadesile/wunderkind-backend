# API Spec — Register a guest, or change an account's email

One flow for two jobs, both on the signed-in account:

- **A guest registers.** The device-bound guest login is replaced by the player's own email and password.
- **A registered player changes their email.** They send their current password, which stays the same.

The account row is kept: same user id, clubs, owner money, plots, cards and messages.

All three routes need the account's bearer token. None ever answers 403 (the app signs out on 403).

| Route | Body | 200 |
|---|---|---|
| `POST /api/account/email` | `{ email, password }` | `{ message: "verification_sent", expiresIn: 900 }` |
| `POST /api/account/email/resend` | none | `{ message: "code_resent", expiresIn: 900 }` |
| `POST /api/account/email/verify` | `{ code }` | `{ token, refresh_token, email }` |

`password` is the **new** password for a guest and the **current** one for a registered player.

Errors are `{ "error": "<slug>" }`:

| Slug | Status | Meaning |
|---|---|---|
| `invalid_email`, `same_email` | 422 | |
| `password_too_short` | 422 | Guest only. Minimum is 8. |
| `wrong_password` | 422 | Registered only. |
| `email_taken` | 409 | A confirmed account has this address. Can also come from `verify`. |
| `rate_limited` | 429 | Same address within 60 seconds, or over 6 codes in an hour. |
| `nothing_pending` | 422 | `resend` before asking for a change. |
| `invalid_code`, `expired` | 422 | |
| `max_attempts` | 429 | Three wrong codes. Ask for a new one. |

## Notes

- Nothing on the account changes until the code is confirmed, so the current login keeps working and
  a mistyped address locks nobody out. The address and hashed password wait on `email_verification`.
- **Use the returned tokens straight away.** The access token names the email, so the old one answers
  401 from then on. The old refresh token still works and renews into the same account.
- Sending the used code again answers 200 with new tokens, so a lost answer is safe to retry.
- An unconfirmed sign-up holding the same address, with no clubs, is removed when the code is confirmed.
- After an email change the old address is sent a notice. A guest's old address is synthetic, so none is sent.
- After a guest registers, forget the stored guest credentials: that address no longer has an account.
