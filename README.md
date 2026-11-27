# Prompt Studio

A Laravel, Vue, and Inertia image studio for the PromptEdit take-home. Authentication comes from the official Laravel Vue starter kit and Fortify. The Pixelforge integration follows the [assessment](https://pixelforge.promptedit.dev/assessment) and [API reference](https://pixelforge.promptedit.dev/docs).

## Run locally

Requires PHP 8.3+ with PDO SQLite, Composer, and Node 22.12+ with npm.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci
npm run build
```

Run these commands in separate terminals.

```bash
php artisan serve
php artisan schedule:work
```

Open [the local studio](http://localhost:8000) and create an app account. The public pricing endpoint supports quotes without credentials. To generate, create a development key in Pixelforge and set `PIXELFORGE_API_KEY` in `.env`. Restart the two processes after changing environment variables. For frontend development, `composer run dev` starts Laravel, the scheduler, and Vite together.

Run credential-free verification with `php artisan test`. The integration tests fake provider HTTP responses. Run `composer ci:check` after building to also check formatting, lint, and PHP and Vue types.

## Webhooks and fallback

1. For live webhook testing, make the local Laravel server reachable through an HTTPS tunnel. Enter `https://<tunnel-host>/webhooks/pixelforge` as the development key’s webhook URL in the Pixelforge dashboard.
2. Copy that key’s signing secret into `PIXELFORGE_WEBHOOK_SECRET` and restart Laravel. Use **Send test event** in Pixelforge and check for HTTP 204. The dashboard also shows delivery attempts and supports resending events.
3. The webhook checks the raw body with HMAC-SHA256, a constant-time comparison, and a five-minute timestamp window. The event primary key and the generation update share one database transaction. Terminal states are immutable.
4. A generation and its estimate are saved before any provider create call. The user's submission UUID deduplicates form replays. A separate server UUID is both the upstream `Idempotency-Key` and `metadata.local_id`, so an early webhook can find its row. Retries reuse the stored payload.
5. The scheduler checks for due work every five seconds. After acceptance, the first fallback GET waits 45 seconds in production or 15 seconds elsewhere. Override this with `PIXELFORGE_WEBHOOK_GRACE_SECONDS`. A signed webhook that advances a queued generation to processing gives it one more grace period, preserving any longer retry deadline. A terminal update clears the deadline. Subsequent pending results poll at 15-second intervals. Retryable errors use exponential backoff and honor longer `Retry-After` delays. A provider account rate limit pauses outbound generation calls. Creates are capped at four attempts and GETs at twelve. If confirmation is still ambiguous, the row stays pending with an explanation and a later signed webhook can settle it. The browser refreshes pending history from the local database.

## Pricing

The app caches `GET /v1/pricing` for five minutes. The estimate uses the prompt’s Unicode character count divided by the published characters per token and rounded up, the per-reference image tokens, the size and quality output count, and the midpoint of the quality’s reasoning range rounded up to a whole token. Text and reasoning usage vary, so the estimate is a point estimate.

For a success, the app multiplies each of the four actual usage counts by the corresponding rate attached to that generation, divides the sum by one million, and multiplies by 1.25 for the user charge. Brick Math and exact decimal strings preserve fractions of a cent, including fractions of a nanodollar. The form rounds the estimate for display. Each completed print has an itemized receipt with exact amounts and the difference from its estimate. The estimate is retained separately. A confirmed failure or rejection records zero.

## Smoke-test with Pixelforge

| Prompt                                            | Expected outcome                                                                                         |
| ------------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| `Paper lantern over a lake [succeed]`             | Succeeds and shows an image and final charge. Try two sizes or add a reference URL to compare estimates. |
| `A botanical sketch [succeed] [slow] [duplicate]` | Takes up to about 90 seconds to process. Duplicate webhook deliveries settle the generation only once.   |
| `Ink landscape [fail]`                            | Goes from pending to failed and records a $0.00 final charge.                                            |
| `Rejected prompt [blocked]`                       | Shows a prompt rejection and a $0.00 final charge.                                                       |
| `Overload check [overloaded]`                     | Shows automatic retry feedback before stopping with a $0.00 final charge.                                |

To check polling, leave the webhook URL unset on the development key and try a success prompt with the scheduler running. To check isolation, sign in as a second app user. Pixelforge image URLs expire 24 hours after completion. History retains the charge and displays an expiry message.

## Deployment and submission checklist

- [ ] After approval, publish the source and lockfiles to a public GitHub repo. Keep `.env`, the database, and credentials out of Git.
- [ ] Deploy behind HTTPS with persistent storage or a shared database, `APP_ENV=production`, `APP_DEBUG=false`, a generated `APP_KEY`, and the public `APP_URL`. Build with `npm ci && npm run build`, install dependencies with `composer install --no-dev --optimize-autoloader`, and run `php artisan migrate --force`. Serve Laravel’s `public/` directory.
- [ ] Run `php artisan schedule:run` every minute via the host scheduler. Keep the database-backed cache or configure a shared cache so scheduler locks and rate-limit cooldowns work across instances.
- [ ] Create a **separate deployment Pixelforge key**, add its key and secret as server environment variables, and set its webhook URL to the demo’s `/webhooks/pixelforge`. Confirm a dashboard ping and run the smoke tests against that key.
- [ ] Register a dedicated reviewer account in the deployed app. While signed into that account, leave a few real Pixelforge generations with different settings so the reviewer can compare the stored charges. Generate close to submission so the signed images are still fresh. Share that app account’s sign-in credentials privately through the application form or its accepted private channel. The reviewer can start a fresh generation from the same account after image URLs expire.
- [ ] Submit the public repo URL, live demo URL, and your Pixelforge account email through the PromptEdit application form.

The admin spend report and credit balances are stretch goals.
