# Gumbox backend API status

This backend implements a working subset of `Gumbox_Solution_Design.pdf` against the supplied MySQL schema. It is **not yet a complete or production-ready implementation** of that design.

## Implemented

- Laravel 12 `/api/v1`, Sanctum login/logout, customer and vendor owner registration, profile read/edit, password change, customer addresses, active-user checks, staff roles and city scopes.
- Public pilot cities, areas, categories and services; admin category, service, area, service-price, plan-price and payment-policy writes with audit rows and city checks.
- All 41 physical design tables on MySQL. The 29 remaining domain tables are copied from the supplied SQL into `database/schema/gumbox_domain_tables.sql` and installed by migration `2026_12_23_000003`. This migration is MySQL-only.
- Pilot plan prices and zero-commission PLATFORM policies through `php artisan db:seed --class=PricingSeeder --force` (safe to repeat).
- Vendor business creation, application edits, coverage, private document upload/download, submission, manual staging review, working hours and online state, jobs and earnings reads, and rate requests.
- Customer availability, two-minute encrypted quotes, confirmed bookings with a resource lock and overlap check, optional idempotency key, list/detail, reschedule before checkout, cancellation before capture, vendor status transitions, one extra charge, customer decision, and rating.
- Customer Plus and vendor plan orders, mock staging checkout/capture, single receipt per intent, subscription term activation/renewal, and in-app notification reads.
- Staging finance routes for captured-payment refund requests, separate approver action, mock refund success, city-scoped payout batches with one line per booking, separate approval, and mock transfer confirmation. Paid booking cancellation creates a refund request before any payout is reserved.
- API request IDs and JSON error envelopes. The `X-Request-Id` response header is returned for API calls.

## Still required by the design

- Real payment adapters, signed webhook verification, durable gateway inbox processing, retries, reconciliation, real checkout URLs, provider refunds, and failure/cancel attempt handling. Mock capture is for staging only and is disabled by default through `GUMBOX_MOCK_PAYMENTS=false`.
- Provider-backed refunds and payouts, partial refunds, clawbacks after payout reservation, provider status checks, finance reconciliation, and complete ledger reporting. The staging mock finance routes are not production financial controls.
- Complete vendor KYC workflow: automated malware/document checks, verified payout account changes, corrections carrying evidence forward, team management, blackouts, technician assignment and capacity beyond the pilot resource.
- Complete subscription change/supersession/refund and month-end anchored renewal rules. Current renewal uses calendar-month clamp from the prior end.
- Full booking admin operations, unmatched assignment, alternative vendor matching, provider-aware payment gating, cancellation policy, outbox workers and notification retry.
- Full API contract coverage, consistent cursor pagination, comprehensive idempotency across commands, negative security tests, and MySQL **8.4** verification. Local MySQL is 8.0.31.

## Run and verify

Set the MySQL connection in `.env`, then run `php artisan migrate --force`, `php artisan db:seed --class=PricingSeeder --force`, and `php artisan serve`. The initial pilot catalogue seeder is for an empty database only. The local `.env` enables mock payment and manual document review for development; keep both off outside an isolated staging environment.

`php artisan test` runs the existing SQLite suite. The domain suite requires an **isolated disposable MySQL database** because it runs migrations and rollbacks. On PowerShell, set `DB_CONNECTION=mysql` and `DB_DATABASE` to that dedicated database, then run `php artisan test --filter=MySqlDomainFlowTest`. Never point this suite at the live `gumbox` database.
