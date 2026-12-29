# Gumbox backend API status

This backend implements a working subset of `Gumbox_Solution_Design.pdf` against the supplied MySQL schema. It is **not yet a complete or production-ready implementation** of that design. There are 105 registered `/api/v1` routes; a route existing does not mean its entire workflow is complete.

## Implemented

- Laravel 12 `/api/v1`, Sanctum login/logout, customer and vendor owner registration, profile read/edit, password change, customer addresses, active-user checks, staff roles and city scopes.
- Public pilot cities, areas, categories and services; admin category, service, area, service-price, plan-price and payment-policy writes with audit rows and city checks.
- All 41 physical design tables on MySQL. The 29 remaining domain tables are copied from the supplied SQL into `database/schema/gumbox_domain_tables.sql` and installed by migration `2026_12_23_000003`. This migration is MySQL-only.
- Pilot plan prices and zero-commission PLATFORM policies through `php artisan db:seed --class=PricingSeeder --force` (safe to repeat).
- Vendor business creation, application edits, coverage, private document upload/download, submission, manual staging review, working hours and online state, jobs and earnings reads, and rate requests.
- Customer availability, two-minute encrypted quotes, confirmed bookings with a resource lock and overlap check, optional idempotency key, list/detail, reschedule before checkout, cancellation before capture, vendor status transitions, one extra charge, customer decision, and rating.
- Customer Plus and vendor plan orders, mock staging checkout/capture/failure/cancellation with retry, single receipt per intent, subscription term activation/renewal, acknowledged immediate vendor tier changes on capture, and in-app notification reads.
- Staging finance routes for captured-payment refund requests, separate approver action, mock refund success, city-scoped payout batches with one line per booking, separate approval, and mock transfer confirmation. Paid booking cancellation creates a refund request before any payout is reserved.
- API request IDs and JSON error envelopes. The `X-Request-Id` response header is returned for API calls.
- Password forgot/reset with one-hour broker tokens, session revocation and invitation-only activation; admin customer/staff invitations, scoped edits, staff scope changes and audit reads.
- Public service detail and notification PATCH contract; city-scoped admin booking list and create-for-customer flow.
- City-scoped admin overview metrics and a cursor-paginated vendor directory.
- Admin web read contracts for staff, customer addresses, booking details, subscription orders, vendor evidence, rate requests, plan prices, payment policies, all city-scoped booking/extra/subscription payment intents with captured attempt references, and refunds. Operations staff can activate or deactivate approved vendors with an audit reason. These support the core PHP admin portal in `gumbox-fe`.
- Signed Razorpay/Cashfree webhook intake: raw-body signature check, encrypted durable inbox row and duplicate suppression. `gumbox:process-gateway-events` processes due events, checks merchant context, provider order, payment reference, amount and currency, then captures eligible intents once. Mismatches go to review; missing attempts retry with backoff. The command is scheduled each minute but requires a running Laravel scheduler.
- Vendor availability PATCH accepts future blackouts and rejects intervals that overlap active assigned bookings.

## Still required by the design

- Real payment order/checkout adapters, provider status requery and reconciliation, real checkout URLs, and provider refunds. Gateway events can only match provider attempts after those adapters create and persist provider order references. Mock checkout is for staging only and is disabled by default through `GUMBOX_MOCK_PAYMENTS=false`.
- Provider-backed refunds and payouts, partial refunds, clawbacks after payout reservation, provider status checks, finance reconciliation, and complete ledger reporting. The staging mock finance routes are not production financial controls.
- Complete vendor KYC workflow: automated malware/document checks, verified payout account changes, corrections carrying evidence forward, team management, technician assignment and capacity beyond the pilot resource. Blackout editing exists, but working-hour changes still need full future-job impact handling.
- Subscription refunds, policy handling for captured payments after an order changes, and complete month-end anchored renewal rules. Current same-plan renewal uses calendar-month clamp from the prior end; acknowledged immediate tier changes truncate the active prior term and supersede its future terms.
- Full booking admin operations beyond list/create, unmatched assignment, alternative vendor matching, provider-aware payment gating, cancellation policy, outbox workers and notification retry.
- Full API contract coverage, consistent cursor pagination, comprehensive idempotency across commands, negative security tests, and MySQL **8.4** verification. Local MySQL is 8.0.31.

## Run and verify

Set the MySQL connection in `.env`, then run `php artisan migrate --force`, `php artisan db:seed --class=PricingSeeder --force`, and `php artisan serve`. The new invitation-state migration adds `users.password_setup_pending`. The initial pilot catalogue seeder is for an empty database only. The local `.env` enables mock payment and manual document review for development; keep both off outside an isolated staging environment.

Password reset and admin invitations send a token through the configured Laravel mailer (`MAIL_MAILER=log` is suitable only for local development). Configure provider webhook secrets as JSON maps of trusted merchant contexts, for example `GUMBOX_RAZORPAY_WEBHOOK_SECRETS={"platform":"replace-with-at-least-24-random-characters"}` and the corresponding `GUMBOX_CASHFREE_WEBHOOK_SECRETS`. The path context must match a configured key. Receiving a verified event only queues it in `gateway_events`; it does not capture or refund a payment.

`php artisan test` runs the existing SQLite suite. The domain suite requires an **isolated disposable MySQL database** because it runs migrations and rollbacks. On PowerShell, set `DB_CONNECTION=mysql` and `DB_DATABASE` to that dedicated database, then run `php artisan test --filter=MySqlDomainFlowTest`. Never point this suite at the live `gumbox` database. Run `php artisan schedule:work` locally or configure the Laravel scheduler in staging so queued gateway events are processed every minute.
