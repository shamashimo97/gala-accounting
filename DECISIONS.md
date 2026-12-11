# Decisions

Decisions made while building, where the brief left room. Anything that changes tax treatment,
numbering or the fee calculation is **not** decided here: it is asked first.

## Standing constraints

- **Deploy target:** Laravel Forge, `ss-2-mira-test` only. Nothing else on Forge is to be used or touched.
- **Repo:** `gala-accounting` (GitHub, private).
- **Terminology:** "management fee", never "commission".
- **Design:** `docs/DESIGN_SPEC.md` (match SwiftStay). Full restyle after Phase 4.

## Phase 1: scaffold

1. **Laravel 13 instead of Laravel 11.** On 2026-12-11 Composer refuses every Laravel 11 release because
   all of them carry unpatched security advisories (11.x is out of security support). An accounting
   system should not start on an unsupported framework, so the app is on the current release
   (Laravel 13, PHP 8.3). Nothing in the brief depends on a Laravel 11-only feature.
2. **UI stack:** server-rendered Blade + Tailwind 4, with Livewire 4 installed for the interactive
   screens that come later (conversion calendar, side panels). Phase 1 screens are plain forms.
3. **Auth:** Laravel Fortify for login, password reset and TOTP two-factor. Registration and passkeys
   are switched off; there is no `/register` route. Accounts are created only by accepting an emailed
   invitation (single-use, 7-day expiry, only a SHA-256 hash of the token is stored) or, for the very
   first super admin, with `php artisan gala:create-admin`.
4. **2FA enforcement:** every role that can write (`super_admin`, `accountant`, `operations`) is
   redirected to the security page until 2FA is confirmed. `read_only` may use 2FA but is not forced to.
5. **Passwords:** minimum 12 characters, mixed case, at least one number.
6. **Role permissions (Phase 1):** manage users and invitations: `super_admin`. Change settings:
   `super_admin`. Lock a period: `super_admin`, `accountant`. Unlock a period: `super_admin` with a
   mandatory reason. View audit log: everyone except `operations`. Later phases add their own gates.
7. **Audit log:** append-only table. Enforced twice: the model refuses update/delete, and database
   triggers (SQLite, MySQL/MariaDB, Postgres) reject `UPDATE`/`DELETE`. Models opt in with the
   `Auditable` trait; hidden attributes (passwords, 2FA secrets, token hashes) are stored as
   `[redacted]`. Sign-in, failed sign-in, sign-out and password reset are logged too.
   On MySQL the migration creates triggers, so the database user needs the `TRIGGER` privilege.
8. **Audit sources:** `ui`, `mcp`, `sync`, `scheduler` as in the brief, plus `console` for artisan
   commands run by hand.
9. **Timezone:** the app and database run in UTC. `config('gala.timezone')` is `Asia/Dubai`; period
   boundaries, dates of supply and everything on screen use Dubai calendar dates (`App\Support\Dubai`).
10. **Settings:** the section 11 switches are defined in `config/gala.php` (type, allowed values,
    default) and overridden in the `settings` table through `App\Services\Settings`. `vat_rate` is
    stored as a decimal string (`"5.00"`), never a float. Pass-through fee rate tables are
    effective-dated master data and arrive in Phase 2.
11. **Period locks:** a lock is a month (`YYYY-MM`, Dubai) plus an entity: Gala Guests' own ledger, or
    one landlord sub-ledger. The two are independent. Only a month that has already ended can be
    locked. Unlocking keeps the row (with who, when and why) so the history is never lost.
    Phase 1 provides the lock service (`PeriodLocks::assertOpen`) and screen; the ledger, documents
    and statements call it as they are built (Phases 4–6).
12. **Local development database:** SQLite (no MySQL on the dev machine). Production on Forge: MySQL 8
    and Redis. Tests run on in-memory SQLite.

## Queued specs (received 2026-12-11)

| Spec | File | Applies to |
|---|---|---|
| Follow-up 1: UI/UX, match SwiftStay | `docs/DESIGN_SPEC.md` | Full restyle after Phase 4; standing spec for new screens |
| Follow-up 2: MCP full control | `docs/specs/02-mcp-full-control.md` | Extends §10 (Phase 8). From Phase 2 on, all business logic goes in service classes so UI and MCP share it |
| Follow-up 3: Gala branding + invoice layout | `docs/specs/03-branding-and-invoice-layout.md` | Overrides Follow-up 1's palette and fonts; invoice layout and privacy rule for Phase 4 |
| Follow-up 4: journal at every stage | `docs/specs/04-journal-at-every-stage.md` | Replaces §3.4 (Phase 5), adds to §7 (Phase 7), governs backfill (Phase 9) |
| Follow-up 5: VAT, FTA VAT201 + audit file, company expenses only | `docs/specs/05-vat-fta-company-expenses.md` | **Wins over every earlier prompt where they conflict.** Narrows Phase 6, adds VAT/FTA work to Phases 5–8 |

Phase 1 screens already use the Gala navy / orange core colours. Fonts, `tokens.css`, logo, pills and the
rest of the design system come with the restyle after Phase 4.

### Scope after Follow-up 5

- **No landlord or property-level expenses anywhere.** Main prompt §6 expense booking, the Expense entity's
  property/landlord link, disbursements, `paid by gala_on_behalf`, Follow-up 4 stage S5 and the property
  expense categories in landlord ledgers are all dropped.
- Expenses are **Gala Guests company expenses only**, with VAT treatment per line and tax codes.
- Owner statement = reservations, OTA charges, govt fees, management fee, net owner share. Payout = owner share.
- Worked-example fixture without DEWA: 2,006.00 → 1,660.34 → 1,360.34 → 1,300.34 → payout 1,300.34 → 0.00.
- Every invoice, credit note, expense and VAT journal line carries a `tax_code` that maps to a VAT201 box
  and an FAF code (editable table).
- Phase 1 period locks stay per month; filing a VAT quarter will lock its three months.

## Open items that need sign-off (do not decide in code)

- OTA host commission VAT: a service to Gala (reverse charge on Gala's return) or to the landlord. Per-channel
  setting, tax agent to decide (Follow-up 5 §3).
- FAF tax codes to be verified against the FTA's current FAF user guide before go-live.

- Every ⚙ item in Follow-up 4: date of supply rule, cleaning fee as landlord revenue with Gala recovery,
  OTA receivable ageing thresholds. Needs Mazen and the tax agent before the backfill.
- Each property's fee percent, fee basis and VAT mode. ShimyOps "Revenue Share 95%" converts to a 5% fee,
  which does not match the standard 18–20%; every imported agreement is flagged for human confirmation.
- The section 11 compliance switches (tax agent).
