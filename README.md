# Gala Guests Accounting

Internal, login-only accounting system for Gala Guests Vacation Homes (Dubai). Gala Guests acts as a
disclosed agent for landlords: guest invoices are issued in the landlord's name, and Gala Guests
invoices each landlord for its management fee, per booking.

- Build brief phases and status: see below.
- Decisions taken along the way: [DECISIONS.md](DECISIONS.md)
- Design spec (match SwiftStay): [docs/DESIGN_SPEC.md](docs/DESIGN_SPEC.md)
- Queued follow-up specs: [docs/specs/](docs/specs/) (the latest one wins where they conflict)

## Status

| Phase | Scope | Status |
|---|---|---|
| 1 | Scaffold: auth, roles, 2FA, audit log, settings, period locks | Built, 43 tests passing |
| 2 | Master data: landlords, properties, fee agreements, listing and channel mapping, documents, completeness report, CSV import | Built, 69 tests passing in total |
| 3 | Hostaway sync: API client, listings, reservations, snapshots, breakdown checks, discrepancies, webhook, daily schedule | Built against a simulated API, 83 tests passing in total. Not yet run against live Hostaway |
| 4 | Invoice engine: pro formas, conversion to tax invoices with gapless per-landlord serials, Gala master register, credit notes, hash chain, PDFs, conversion calendar | Built, 115 tests passing in total (simulated bookings only). ⚠ items confirmed 2026-12-15 |
| 5 | Ledger: two sets of books (Gala Guests and one per landlord), mirrored client money, journal at every stage, memorandum ledger, reversals, trial balance, manual journals | Built, 138 tests passing in total. Approved |
| 6 | Company expenses with VAT treatments, suppliers, recurring bills; owner statements (draft, final, locked) built from the ledger; payouts with proof, hold-back and override; second approval for bank details | Built, 155 tests passing in total. Approved |
| 7a | Reconciliation: 8 checks nightly and on demand, channel payout and bank statement imports (CSV, MT940), discrepancy blocking of conversion and period locks, one-click audit pack, Gala Guests' VAT201 figures with tie-out | Approved |
| 7b | VAT filing workflow (draft → reviewed → ready → filed → paid, filing locks the quarter), adjustments, landlord VAT returns and packs, FTA audit file with validator, EmaraTax filing sheet, registration watch, deadline reminders | Built, 171 tests passing in total. Approved 2026-12-15 |
| FU6 | Bank module: accounts, three cycles a month, statement upload (CSV, XLSX, PDF, MT940, CAMT.053) with mapping wizard, expected movements register, matching with variances, match review, missing money, reconciliation statement PDF/XLSX, reports in the audit pack, reminders. Demo: `php artisan db:seed --class=BankDemoSeeder` | Built, 198 tests passing in total. Approved 2026-12-15 |
| 8 | MCP server: 150 tools covering every screen action (incl. the bank tools of spec 06 §9), bearer tokens with scopes, two-step confirmation for money and tax actions, idempotency, file uploads and document reading, resources and prompts, MCP activity log | Built, 221 tests passing in total. Approved 2026-12-15 |
| 9 | Backfill from 2026-10-01: day-by-day replay of the nightly jobs with that day as the business date, dry run with mirror check per landlord per day, resumable commit, screen, command `gala:backfill`, MCP tools | Built, 227 tests passing in total |
| 10 | Nightly schedule incl. document check, 07:00 daily digest email (and MCP `daily_digest`), Forge deploy guide `docs/DEPLOY.md` | Built, 231 tests passing in total. Deploy is manual (Forge) |

## Invoice engine commands

```bash
php artisan documents:proformas          # bring pro formas in line with synced bookings (nightly 02:30 Dubai)
php artisan documents:convert --dry-run  # show what would convert or is blocked; issues nothing
php artisan documents:convert            # convert due pro formas to tax invoices (nightly 03:00 Dubai)
php artisan documents:verify             # check serial sequences, hash chains and stored PDFs
php artisan ledger:verify                # every journal balances, both books balance, every mirror holds
php artisan ledger:post                  # post any journals that are missing (safe to run twice)
php artisan reconcile:run                 # run the 8 reconciliation checks (daily 04:00 Dubai)
php artisan expenses:recurring           # draft expenses for recurring bills that fell due (daily 06:00 Dubai)
```

Issued PDFs are stored under `storage/app/private/documents` (override with `DOCUMENTS_ROOT`). Back this
folder up with the database: the register records each file's SHA-256. Sample layouts: `/styleguide/invoices`.

## Connecting an AI assistant (MCP)

1. Sign in as the Owner and open System → API tokens. Create a token: pick the user it acts as, its scopes,
   and optionally an IP allowlist and an expiry date. Copy the token; it is shown once.
2. In the MCP client, add a remote server with URL `https://<your-domain>/mcp` (Streamable HTTP) and the header
   `Authorization: Bearer gga_…`.
3. Every call is listed under System → MCP activity. Revoke a token there at any time.

Money and tax actions are two-step: the first call returns a preview and a `confirm_token`; nothing changes
until the same call is sent again with that token. Send an `idempotency_key` with writes so a retry never acts
twice. Setting `document_ai_enabled` (off by default) lets `extract_document` read documents with the
Anthropic API; it needs `ANTHROPIC_API_KEY` in `.env`.

## Local setup

Requires PHP 8.3, Composer and Node 20+.

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install
npm run build
php artisan gala:create-admin
php artisan serve
```

Sign in with email and password. Two-factor authentication is optional (Security page); set `GALA_REQUIRE_2FA=true` to force it for every role that can write. Invite everyone else from **Users**.
Locally, emails (invitations, password resets) are written to `storage/logs/laravel.log`.

## Tests

```sh
php artisan test
```

## Conventions

- Money: integer fils or `DECIMAL(14,2)`; shown with 2 decimals. Never floats.
- Timestamps are stored in UTC; business dates are Dubai calendar dates.
- Gala's cut is the "management fee", never "commission".
- Secrets live in `.env` only.
