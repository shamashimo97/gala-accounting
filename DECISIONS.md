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
    effective-dated. Not built yet: see Phase 3, decision 11.
11. **Period locks:** a lock is a month (`YYYY-MM`, Dubai) plus an entity: Gala Guests' own ledger, or
    one landlord sub-ledger. The two are independent. Only a month that has already ended can be
    locked. Unlocking keeps the row (with who, when and why) so the history is never lost.
    Phase 1 provides the lock service (`PeriodLocks::assertOpen`) and screen; the ledger, documents
    and statements call it as they are built (Phases 4–6).
12. **Local development database:** SQLite (no MySQL on the dev machine). Production on Forge: MySQL 8
    and Redis. Tests run on in-memory SQLite.

## Phase 2: master data

1. **One set of service classes** (`App\Services\MasterData\*`) holds every rule. The screens and the
   CSV import call them, and the MCP server (Phase 8) will call the same ones.
2. **Landlord codes** are `LL0001`, `LL0002`, … in creation order, assigned by the system. An import
   row may carry an explicit code. A code never changes (refused by the service and by the model).
   These codes become the invoice serial prefix in Phase 4; the numbering scheme itself is untouched.
3. **Landlord VAT status** has three states: registered, not registered, not confirmed. "Not
   confirmed" blocks invoicing. A registered landlord must have a 15-digit TRN.
4. **Landlord ID numbers** are stored encrypted, never shown back on screen, and written to the audit
   log as `[redacted]`.
5. **A property belongs to one landlord for good.** A change of owner is a new property record, so
   past invoices keep the supplier they were issued under.
6. **Invoice address:** `{Building} {Unit}, {Community}, Dubai, UAE`, skipping blanks, unless an
   override is typed in. No building and no override = no address = blocks invoicing.
7. **Management fee agreements are effective-dated and never deleted.** Adding a new one end-dates the
   open-ended one the day before. Overlaps are refused. The agreement used is the one in force on the
   reservation's check-in date (the brief's rule; tested day by day across a change of terms).
8. **Unconfirmed agreements cannot be invoiced.** Agreements typed in by an accountant or super admin
   are confirmed on entry. Agreements from the CSV import (and later from MCP or ShimyOps) stay
   "needs confirmation" until an accountant or super admin confirms each one.
9. **Fee basis** per agreement: the four bases from the brief; defaults to the `fee_basis_default`
   setting at the moment the agreement is created. Nothing calculates a fee yet (Phase 4).
10. **Who can change what:** operations, accountant and super admin edit landlords, properties, listing
    mapping, documents and run imports. Only accountant and super admin add or confirm fee agreements
    and edit channel mappings. Only super admin edits the company profile. Read-only sees everything.
11. **Listings:** a property may have several Hostaway listings. A listing is unmapped, mapped, or
    internal-only (with a reason; never mapped, never invoiced, not counted as unmapped).
12. **Channels:** Airbnb, Booking.com, Expedia, Travel Station, Blueground, Direct, Other. Hostaway's
    channel ID is matched first, then the channel name (case-insensitive); no match = Other. The seeded
    Hostaway channel IDs are from memory of Hostaway's documentation and must be verified against live
    data in Phase 3.
13. **Documents:** private disk, 15 MB, PDF/JPG/PNG/HEIC/XLSX/CSV/EML. Same file on the same record is
    stored once (SHA-256). Archived, never deleted.
14. **Completeness report** separates items that block invoicing (listing, invoice address, title deed
    no., DTCM permit no., landlord VAT status and TRN, confirmed fee agreement in force today) from
    items that are only missing (documents, bank details, contact, ID document).
15. **CSV import:** one row per property, landlord columns repeated. Landlord matched by code, else by
    exact legal name; property by title deed no., else building + unit. Blank cells never overwrite.
    Preview saves nothing; commit is all rows or none; re-running the same file changes nothing.
16. **Bank detail changes** are audited but do not yet need a second approval. Follow-up 2 requires a
    second human approval in the UI; that arrives with payouts (Phase 6), before any payout can be made.

## Phase 3: Hostaway sync

Built against Hostaway's public API documentation and a simulated API. **No live Hostaway call has
been made yet** (no credentials in `.env`), so everything marked "verify live" below is unconfirmed.

1. **Read-only.** The client only ever sends GET requests (plus the token request). Nothing writes to
   Hostaway.
2. **Token:** OAuth2 client credentials, cached encrypted, renewed at least every 30 days and
   immediately when Hostaway answers 403. A 429 waits until the time in `X-RateLimit-Retry-After`.
3. **Finance data comes from the `financeField` array** on the reservation (`includeResources=1`).
   Hostaway's documentation shows no separate finance endpoint. Verify live that this account's plan
   returns it; a booking with a total but no finance fields is flagged, not guessed.
4. **Classification is a table, not code** (`finance_field_mappings`, on the Hostaway sync screen).
   Only names that are unambiguous in Hostaway's documentation are seeded. Any other field arrives as
   "not classified", flags the reservation, and waits for an accountant or super admin. Saving a
   classification re-derives every reservation that uses the field. Tourism Dirham, municipality fee,
   guest channel fee and discount names are deliberately **not** seeded: which Hostaway field means
   which is a decision for a person looking at real data.
5. **The two integrity checks** (integer fils): guest components must equal Hostaway's `totalPrice`;
   total less OTA deductions must equal the channel's own payout figure when Hostaway carries one
   (a finance field classified as expected payout, else `airbnbExpectedPayoutAmount`). When there is no
   channel figure the expected payout is calculated and labelled "calculated", and the second check
   has nothing to compare against until channel payout files are imported in Phase 7.
6. **Discrepancies** from these checks are all high severity. One per reservation and type; re-detected
   ones are refreshed, not duplicated. When a later snapshot passes the check they close themselves
   with a note. A person needs a note to resolve or accept. An accepted discrepancy does not hide a
   later, different failure. Never deleted.
7. **Snapshots:** the brief says every fetch stores a snapshot. Implemented as: every fetch is hashed
   (SHA-256 over the payload with keys sorted) and compared with the last snapshot; a new append-only
   snapshot row is written **only when the content differs**. An identical fetch moves `last_synced_at`
   and is counted in the sync run. Reason: a daily sync of every reservation for 485 days would store
   thousands of identical copies a day. Fields that change without the booking changing (last message
   time, stars, portal link) are kept in the stored JSON but left out of the hash.
8. **Material change:** dates, nights, listing, channel, status, guest name, currency, totals or any
   finance field. It fires `ReservationMateriallyChanged`; Phase 4 will regenerate the pro forma or
   raise a discrepancy from it.
9. **Sync window:** check-in from today − 120 days to today + 365 days (Dubai), daily at 02:00 Dubai,
   by `arrivalStartDate` / `arrivalEndDate`, paged by `limit` / `offset`. Hostaway marks `offset` as
   deprecated in favour of `afterId`; verify live and switch if needed. The first backfill is
   `php artisan hostaway:sync --from=2026-10-01`.
10. **Webhook:** `POST /webhooks/hostaway`, HTTP basic auth (`HOSTAWAY_WEBHOOK_USER` / `_PASSWORD`),
    refuses everything until both are set. The body is used only to find the reservation ID; the
    reservation is then fetched from the API. Registration is done by hand in Hostaway's dashboard
    (Settings → Integrations), because the documentation does not confirm the API field names. The
    delivery format is also undocumented: verify live.
11. **Pass-through fee rate tables are still not built.** Using a rate table to calculate Tourism
    Dirham or municipality fees that Hostaway does not supply would change the fee base, so it needs
    sign-off first (see open items). The breakdown uses only figures Hostaway sends.
12. **Reservation status:** `new` and `modified` are confirmed; `cancelled`; `ownerStay`; everything
    else (inquiries, declined, expired, unknown) is stored but never checked or invoiced.
13. **Property comes from the listing mapping at read time**, so mapping a listing later fixes its
    reservations. Reservations of internal-only listings are not stored at all. Phase 4 freezes the
    property and landlord on each document.
14. **Raw snapshot JSON** contains guest contact details, so viewing it is limited to accountant and
    super admin. Only the guest's name is copied onto the reservation.
15. **Hostaway channel IDs:** the documentation's channel table is for guest portals and conflicts with
    its own sample data (2001 vs 2018 for Airbnb). Mapping also matches on channel name; verify the
    IDs on the first live sync and correct them on the Channels screen.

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

- Which Hostaway finance fields are Tourism Dirham, municipality fee, discounts and guest channel fees,
  and whether pass-through fees Hostaway does not supply may be calculated from a rate table (Phase 3).

- OTA host commission VAT: a service to Gala (reverse charge on Gala's return) or to the landlord. Per-channel
  setting, tax agent to decide (Follow-up 5 §3).
- FAF tax codes to be verified against the FTA's current FAF user guide before go-live.

- Every ⚙ item in Follow-up 4: date of supply rule, cleaning fee as landlord revenue with Gala recovery,
  OTA receivable ageing thresholds. Needs Mazen and the tax agent before the backfill.
- Each property's fee percent, fee basis and VAT mode. ShimyOps "Revenue Share 95%" converts to a 5% fee,
  which does not match the standard 18–20%; every imported agreement is flagged for human confirmation.
- The section 11 compliance switches (tax agent).
