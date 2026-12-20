# Decisions

Decisions made while building, where the brief left room. Anything that changes tax treatment,
numbering or the fee calculation is **not** decided here: it is asked first.

## Standing constraints

- **Deploy target:** Laravel Forge, `ss-2-mira-test` only. Nothing else on Forge is to be used or touched.
- **Repo:** `gala-accounting` (GitHub, private).
- **Terminology:** "management fee", never "commission".
- **Design:** `docs/DESIGN_SPEC.md` (match SwiftStay). Full restyle after Phase 4.

## Approval of 2026-12-15 (Mazen)

Mazen approved Phase 7b and the Follow-up 6 bank module ("Okay, approve everything"), and then chose
**"Approve all open items"** when asked whether that covered the open ⚠ tax and money decisions. So, as of
2026-12-15, every item that was marked ⚠ or listed under "Open items that need sign-off" is **confirmed by
Mazen as currently built**:

- Phase 4 items 5–14 (serial order when blocked, issue date, full-invoice credit notes, other fee bases,
  inclusive rounding, tax codes, cancellations with revenue, non-AED blocking, "Amount paid via", no zero
  fee document).
- Phase 5 items 1 (cleaning fee kept by Gala without VAT) and 3–7; `guest_vat_rule` as built.
- Phase 7b items 6, 13 and 15 (excess VAT carried forward unless refund ticked, registration-watch supplies,
  FAF tax codes and empty customer country).
- Follow-up 6 items 8–14, 19, 22 and 24 (variances in Gala's books, advances and refunds via 1100,
  write-off without VAT relief, client-account bank charges as Gala's expense, government fees from either
  account, unsplit client money opening balance, "no movement" confirmation, ageing 35 days Expedia /
  10 days others, statements to the Anthropic API when AI is on).
- Follow-up 4 date of supply rule as built, and the OTA receivable ageing thresholds above.

Where nothing is built to approve, the approval covers the **current handling**, and these stay data to
enter before backfill, not code decisions:

- **OTA host commission VAT**: per-channel setting, still "Not decided yet" on every channel. Until a
  channel is set, the VAT return keeps warning; nothing is reverse-charged by assumption.
- **Each property's fee percent, basis and VAT mode**: entered per fee agreement. ShimyOps revenue shares
  imported as fees stay flagged for confirmation one by one.
- **Stays of 30+ nights**: still held at conversion (`long_stay_invoicing`), as built.
- **Hostaway finance field mapping**: confirmed on the first live sync.
- **Section 11 compliance switches**: stay at their current values.

The tax agent may still review any of these; a change after review is a new decision and gets its own entry.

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
4. **2FA enforcement:** *(superseded 2026-12-16, see "2FA made optional" below)* every role that can write (`super_admin`, `accountant`, `operations`) is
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

## Phase 4: invoice engine

Tested against simulated bookings only. No live Hostaway data has been through it yet.

### Confirmed by Mazen on 2026-12-11 (tax, numbering, fee)

1. **Guest VAT, VAT-registered landlords** (setting `guest_vat_rule`, tax agent to confirm). If Hostaway
   sends a VAT line, the other lines are net and that line is the VAT; it must be 5% of the taxable
   lines (within one fil per line) or the booking is blocked with a high-severity discrepancy. If there
   is no VAT line, accommodation, cleaning and other fees are treated as including 5% VAT. Tourism Dirham
   and municipality fees never carry VAT.
2. **Fee base excludes guest VAT** (setting `fee_base_guest_vat`, default `exclude`). Default basis:
   accommodation + other revenue fees + discounts − OTA host commission − OTA payment processing.
   Cleaning fee, Tourism Dirham, government fees and guest VAT are not in the base. Worked example:
   2,360 − 354 − 300 − 60 = 1,646; 20% = 329.20; VAT 16.46; total 345.66.
3. **Long stays (30+ nights) are held.** They get a pro forma but conversion is blocked with a clear
   reason until the monthly invoicing rules are agreed. Setting `long_stay_invoicing = single` converts
   them as one invoice.
4. **Gala master register** `GG-{year}-000001` restarts each calendar year of issue. Fee credit notes have
   their own yearly master series `GG-CN-{year}-000001`.

### Decided here — please confirm the ones marked ⚠ (they touch numbering, tax or the fee)

5. ⚠ **"Conversion date" in the serial order rule means the date the invoice is actually issued.** Each
   run converts in order of due date, then check-in, then Hostaway reservation ID. A blocked booking is
   skipped and does not hold up the ones behind it; when it is unblocked later it takes the next number
   on that later day. Numbers and issue dates therefore always rise together, but a booking that was
   blocked can carry a later number than a booking with a later check-in. The alternative (hold every
   later invoice of that landlord until the blocked one clears) would stop invoicing on one bad booking.
6. ⚠ **Issue date = the day of the conversion run** (Dubai). Date of supply is stored and printed
   separately. Backfill mode (`documents:convert --backdate --as-of=…`, Phase 9) dates each invoice at
   its conversion date instead, never earlier than the last document already issued.
7. ⚠ **Credit notes credit the whole invoice**, dated today, with the reason printed. If the booking
   still has revenue, a new pro forma version is drafted from current data and converts in the next
   run as a new invoice. There are no partial credit notes. Both the guest invoice and the fee invoice
   are credited together.
8. ⚠ **Other fee bases** are calculated literally and need confirming before any agreement uses them:
   `gross_guest_paid` = all guest lines (ex guest VAT); `accommodation_only` = accommodation less
   discounts; `net_payout` = expected payout (less guest VAT).
9. ⚠ **Inclusive fee agreements:** gross = base × %, net = gross ÷ 1.05, VAT = gross − net.
   All rounding is half-up to the fil, done once per figure in integer fils.
10. ⚠ **Tax codes:** fee invoice lines `SR-DXB`. Guest lines for a registered landlord `SR-DXB`, with
    Tourism Dirham and municipality fees `OS` (outside scope). Guest lines for an unregistered landlord
    carry no tax code. `OS` is my label; the FAF code table in Phase 7 decides the final codes.
11. ⚠ **A cancellation that keeps revenue** (total guest paid above zero) is invoiced for what remains.
    A cancellation with zero revenue voids the pro formas; no tax serial is used.
12. ⚠ **Non-AED bookings are blocked** (no exchange-rate rule exists yet). The `payment_received` date of
    supply rule is also blocked: payment dates only arrive in Phase 6.
13. ⚠ **Guest invoice shows "Amount paid via {channel}" and balance 0.00** for OTA bookings. Direct
    bookings show no payment line until bank matching exists (Phase 6).
14. ⚠ **No fee document when the fee works out to zero.**

### Decided here (no tax effect)

15. **One table for all documents.** Pro formas, tax invoices and credit notes are rows of `documents`
    with frozen content (`payload`), lines, and a type. Tax invoices and credit notes are immutable in
    the model and by database triggers (SQLite, MySQL, PostgreSQL); lines are immutable for every type.
    A pro forma row may only change status.
16. **Serials:** one counter row per series in `serial_counters`. Every issuing transaction first takes
    a global issuing lock row, then increments the series counter in the same transaction, so a rollback
    returns the number. Unique index on (series, number, version) as a backstop. Proven with 50 separate
    operating-system processes converting at once.
17. **Pro forma numbers** (`PF-{LL}-000001`, `PF-GG-{LL}-000001`) are not tax serials. A regenerated pro
    forma keeps its number and gets the next version; the old version is marked superseded and stays.
    A pro forma is dated at booking time, or at the date of supply if the booking was first seen later.
18. **Hash chain per series:** content hash = SHA-256 of the frozen document; chain hash = SHA-256 of the
    previous chain hash + content hash. The PDF footer prints the chain hash, the position in the
    series and the start of the previous hash. A PDF cannot contain its own hash, so the PDF's SHA-256 is
    kept in the register (document page, JSON export) and checked every time the file is served.
    `php artisan documents:verify` checks sequences, counters, chains, stored content and PDF files.
19. **PDFs are rendered once, at issue, and stored** on the private `documents` disk. A tax invoice or
    credit note is always served from that file, never rendered again. Pro formas are rendered on request.
20. **Privacy:** documents are built by `DocumentDataFactory`, a whitelist that picks each value by name.
    The PDF renderer, the JSON export and the CSV exports only ever see that array. Landlord phone, email
    and ID number and guest phone, email and address are never read. A test checks every document type.
21. **Who can do what:** everyone signed in can read documents. Operations can re-check a pro forma.
    Only accountants and super admins can run a conversion by hand or issue credit notes (`issue-documents`).
22. **Nightly jobs (Dubai time):** 02:00 Hostaway sync, 02:30 pro formas, 03:00 conversion. A sync also
    updates the affected pro forma straight away; if that fails the sync still stands and 02:30 catches up.
23. **Change after conversion:** nothing is changed automatically. A high-severity discrepancy
    `changed_after_conversion` is raised; a person credits and re-issues from the reservation page.
24. **Period locks:** an invoice or credit note cannot be dated inside a locked period (Gala's or the
    landlord's). In normal runs the date is today, which is never locked; the check matters for backfill.
25. **Discounts** appear in the Discount column of the accommodation line, not as a separate line.
26. **PDF library:** dompdf 3 with its bundled DejaVu fonts (accents and Cyrillic render; Arabic letters
    are not shaped correctly, so an Arabic guest name will not print properly yet). The PDF uses a text
    wordmark; the logo, QR code and full brand layout come with the restyle (Follow-ups 1 and 3).
27. **Sample PDFs** at `/styleguide/invoices` run made-up data through the real calculation and template.
28. **Structured export:** `/documents/{id}/json` returns the register entry plus the frozen document,
    with tax codes per line, ready to map to PINT-AE.
29. **Not built yet, by plan:** journal entries for these documents (Phase 5), emailing documents,
    partial credit notes, monthly invoices for long stays, QR code, MCP tools (Phase 8).

## Phase 5: ledger

Built to Follow-up 4 (journal at every stage) as narrowed by Follow-up 5 (no landlord expenses, no stage S5).

### Confirmed by Mazen on 2026-12-11 (tax)

1. **Cleaning fee.** It is the landlord's revenue at the date of supply; Gala Guests then recovers it from
   client money at conversion (stage S3c), with no VAT and no invoice line, exactly as in the worked example.
   For a VAT-registered landlord the recovery is the cleaning fee net of guest VAT. Setting
   `cleaning_fee_treatment` (`gala_recovers` | `landlord_keeps`). **Still to confirm with the tax agent:**
   Gala keeping the cleaning fee with no VAT charged on it may be challenged.
2. **Guest VAT of a registered landlord.** Revenue is recorded at the date of supply, but the VAT sits in
   `2610 VAT Accrued, Not Yet Invoiced` until the tax invoice is issued, then moves to `2600 Output VAT` on
   the tax invoice date (stage S3a). The ledger therefore ties to the VAT return by invoice date (Follow-up 5).

### Decided here — items 3 to 7 approved by Mazen on 2026-12-12 ("Approve Phase 5")

3. ⚠ **VAT on the management fee in the landlord's books.** A registered landlord posts it to
   `1600 Input VAT on Management Fee` (recoverable); an unregistered one to `5610 VAT on Management Fee` (a cost).
4. ⚠ **Date of the S2 entry.** Dated at the date of supply. If that month is already locked (or the entry is a
   re-post after a change), it is dated on the day it is posted, and the date of supply is kept on the entry.
5. ⚠ **Blocked bookings post nothing.** A booking whose pro forma is blocked gets no S2 at check-in; S2 is
   posted when it is unblocked (dated at the date of supply if that period is still open).
6. ⚠ **OTA charges at S2.** Host commission, payment processing and resolutions from Hostaway are each the
   landlord's expense at the date of supply, and reduce what the channel owes Gala. No VAT is posted on them
   (the reverse-charge question in Follow-up 5 §3 is still open with the tax agent).
7. ⚠ **Channel payout differences** (S4) go to `6900 OTA Variance` in Gala's books; client money is unchanged.
8. **A credit note reverses everything** posted for the reservation (S2, S3a–d) on the credit note date,
   because Phase 4 credit notes credit the whole invoice. The re-issued pro forma then posts S2 afresh.

### Decided here (no tax effect)

9. **Two books, one chart table.** `accounts.book` is `gala` or `landlord`. "Client Money – Landlord X" and
   "OTA Receivable – Airbnb" are one account each with a landlord or channel on the journal line, so new
   landlords and channels need no new accounts.
10. **Mirror rule is structural.** `JournalPairService` is the only writer. `postGala()` refuses Client Money,
    `postLandlord()` refuses Due from Gala Guests, `postPair()` requires both to move by the same amount in
    one transaction and re-checks the landlord's mirror before committing. A reversal of one side always
    reverses the other.
11. **Immutability** is enforced three times: no update/delete path in the service, model guards, and database
    triggers on `journal_entries` and `journal_lines` (SQLite, MySQL, PostgreSQL).
12. **Journal numbers** are gapless per book and kind: `GG-JE-000001`, `LL0001-JE-000001`, `GG-MEMO-…`,
    `LL0001-MEMO-…`. They use their own counter table so the document serial audit is not affected.
13. **Journals are written in the same transaction as the documents.** A failed posting issues no invoice and
    uses no serial. Posting is state-based (`ReservationLedger::sync`), so a missed night is caught up by the
    next run and running twice writes nothing. `ledger:post` catches up anything missing.
14. **A failed mirror check freezes that landlord**: nothing more is posted for them and their conversions are
    blocked (`ledger_mirror`). `ledger:verify` runs nightly at 03:30 Dubai. The Phase 7 reconciliation will
    raise it as a critical discrepancy and extend the block to statements and payouts.
15. **S4, S6 and S8** (channel payout in, govt fees out, landlord payout) are posting services with tests but
    no screens yet: their screens and bank matching are Phase 6. A payout above the client money held needs
    an override reason. **S7** (statement memo) and **S12** (VAT return paid) arrive with statements (Phase 6)
    and the VAT module.
16. **Manual journals (S13)**: accountant or super admin only (`post-journals`), reason mandatory, not
    future-dated, open period only, and both books at once whenever client money is touched.
17. **Opening balances / equity** accounts (`3000`, `3500`) exist for manual entries; nothing posts to them
    automatically.
## Phase 6: company expenses, statements, payouts

Scope follows `docs/specs/05-vat-fta-company-expenses.md`: expenses are Gala Guests' own costs only. There
are no landlord or property expenses, and owner statements carry no expense columns.

### Confirmed by Mazen on 2026-12-12 (tax and money)

1. **Payable amount holds back expected deductions.** While a stay has reached its date of supply but is
   still on a pro forma, the landlord's payable balance is what Gala holds less the expected management fee
   (gross), the cleaning fee (when Gala recovers it) and the government fees of that stay. Once the tax
   invoices are issued those amounts have really left client money and nothing is held back.
2. **A registered landlord's guest VAT is shown separately and paid out.** It is part of the landlord's
   balance and theirs to declare. The statement shows it in its own column.
3. **A company expense is recorded on the supplier's invoice date.** If that month is already locked it is
   posted on the day it is entered, and the invoice date stays on the journal.

### Decided here (no tax effect)

4. **Draft, then posted.** A draft posts nothing and can be edited or discarded. A posted expense cannot be
   edited or deleted, only reversed (opposite entries, dated today, reason required).
5. **[RULE] No posting without the supplier's invoice attached**, plus its number and date.
6. **[RULE] Recoverable input VAT needs a valid tax invoice**: the supplier must have a TRN on file. VAT that
   is not 5% of the net (5 fils tolerance per line) is refused at entry.
7. **[RULE] Duplicate guard**: the same invoice number (ignoring case, spaces and punctuation) from the same
   supplier, or from any supplier record with the same TRN, is refused unless the earlier one was reversed.
8. **VAT treatments and tax codes**: standard recoverable `P-SR` (Dr expense, Dr 1300), standard not
   recoverable `P-SR-NR` (VAT added to the cost), zero-rated `P-ZR`, exempt `P-EX`, out of scope `P-OS`,
   reverse charge on imported services `P-RC` and goods `P-IMG` (Dr 1310, Cr 2210 `RC-OUT`; the supplier is
   owed the net only). Reverse charge requires a supplier outside the UAE. These codes are provisional
   until the FAF mapping is signed off (open item).
9. **Foreign currency**: the AED rate is typed in by the person booking it (UAE Central Bank rate for the
   invoice date). No rate feed.
10. **Reading uploaded invoices automatically (OCR) is not built.** It needs an AI service key that is not
    set up. The form is manual; the attachment is still mandatory.
11. **Recurring bills** create a draft when due (`expenses:recurring`, daily 06:00 Dubai). The draft still
    needs the real invoice before it can be posted.
12. **Statements are built from the landlord's ledger**, never from documents, so they cannot disagree with
    it. Building one fails loudly if opening + owner share + adjustments − payouts ≠ closing.
13. **Statement life cycle**: draft (live) → final (figures frozen, hashed, PDF stored, S7 memo in both
    books; only after the month has ended) → locked (locks that landlord-month). A final statement can be
    reopened with a reason; a locked one cannot. A final statement whose month has since changed cannot be
    locked until it is reopened and finalised again.
14. **[RULE] Payouts**: proof of transfer is mandatory; the amount cannot exceed the payable balance unless
    a super admin overrides it with a reason (kept on the payout); refused while the landlord's mirror
    check fails, while no bank details are on file, or while a bank-detail change is waiting.
    The system only records payouts. The transfer itself is always made by a person in the bank.
15. **Bank-detail changes need a second person.** Changing a landlord's payout bank details parks the new
    values; someone other than whoever entered them (accountant or super admin) approves or rejects.
16. **A channel payout (S4) is recorded once per reservation**; government fees paid over (S6) cannot exceed
    what is held in 2100.
17. **Not in this phase**: VAT return (VAT201) summaries, the FTA audit file and the filing workflow from
    spec 05. They are planned with Phase 7 (reconciliation and audit pack).
## Phase 7a: reconciliation, statement imports, audit pack, Gala's VAT return figures

Phase 7 is split in two at Mazen's choice (2026-12-13). **7a** (this section): the eight checks, channel
payout and bank statement imports, discrepancy blocking, the audit pack, and Gala Guests' VAT201 figures
with their tie-out. **7b** (next): filing workflow (draft → reviewed → ready to file → filed → paid, with
the lock on filing), VAT adjustments, landlord VAT summaries and packs, the FTA audit file, the
registration threshold monitor and deadline reminders.

### Confirmed by Mazen on 2026-12-13 (tax)

1. **OTA host commissions are on no VAT return until the tax agent decides.** Each channel has a setting
   (Channels page) that starts at "Not decided yet". While it is undecided, the VAT return shows a warning
   with the amount of that channel's commissions in the quarter. Nothing is reverse-charged by assumption.

### Decided here (no tax, numbering or fee effect)

2. **The eight checks** run nightly at 04:00 Dubai (`reconcile:run`, after conversion at 03:00 and the
   ledger check at 03:30) and on demand from the Reconciliation page. A check that throws is reported as
   "could not run" and does not stop the others.
3. **A discrepancy is refreshed, not duplicated**, when the same problem is found again. When the problem
   is gone, the next run closes it with the note "Cleared automatically". One that a person **accepted**
   is not raised again. One that a person marked **resolved** while the problem is still there is raised
   again as a new discrepancy.
4. **Locking is blocked by open high-severity discrepancies** of that month, and by those with no month
   (for example a broken hash chain). A landlord's month is blocked only by that landlord's discrepancies
   and by those that belong to no landlord. Conversion is blocked per reservation, as before.
5. **Severities.** High: serial gaps, duplicates, out-of-order dates, changed PDFs, broken hash chain,
   missing tax invoices, ledger, VAT and statement tie-outs, and a landlord payout that never appears on
   the bank statement. Medium: channel payout missing, partial, overpaid, duplicated or unmatched, and
   bank movements nothing explains. Low: a channel payout that arrived late.
6. **When a channel payout is due** is a per-channel setting, provisional until the "OTA ageing
   thresholds" item is signed off: Airbnb 5 days after check-in, Direct on check-in, everything else
   35 days after check-out. A payout within AED 1.00 of the expected amount counts as paid in full
   (setting "Channel payout tolerance").
7. **Statement files.** Channel payout statements are read as CSV; bank statements as CSV or MT940. The
   columns are found from their headings, and can be named by hand when a file uses unusual ones.
   Channel-specific presets will be added once real Airbnb, Booking.com and Expedia files are available.
   Only AED files are accepted. The same file cannot be imported twice; a bank statement that overlaps an
   earlier one adds only the new movements. Files are kept as imported.
8. **Importing never posts to the ledger by itself.** A person presses "Record payouts in the ledger" on
   the imported statement; that posts one channel receipt (S4) per matched reservation. A booking that
   appears twice with the same amount is left for a person.
9. **Bank matching.** Money in is matched to a channel payout batch, a single payout line or a recorded
   channel receipt (same amount, within 7 days). Money out is matched to a landlord payout, government
   fees paid over, or a paid company expense (same amount, within 5 days; a matching reference wins).
   Matching is re-tried on every run.
10. **VAT return figures.** Outputs are Gala Guests' management fee invoices less fee credit notes, by
    date of issue, placed by emirate of the property (Dubai → Box 1b). Guest invoices are the landlords'
    supplies and are never on Gala's return. Inputs come from company expenses by the date they were
    posted. Quarters follow the setting "VAT quarters" (default Jan–Mar); the due date is the 28th day
    after the quarter ends. The adjustment column is zero until 7b. The tax-code-to-box table is
    provisional until the FAF tax codes are signed off.
11. **Audit pack.** A pack for one landlord has that landlord's documents, registers, journals, trial
    balance, statements and payout proofs. Gala Guests' VAT figures and company expenses are only in the
    all-landlords pack. The pack is built on request, sent, and deleted from the server; the download is
    written to the audit log with the pack's SHA-256. A file that should be there but is missing is named
    in the README inside the pack.
12. **Roles.** Super admin and accountant can run the checks, import statements and download the audit
    pack. Everyone can read the reconciliation page and the VAT return.
## Phase 7b: VAT filing, adjustments, landlord VAT, FTA audit file, registration watch, reminders

Built from `docs/specs/05-vat-fta-company-expenses.md` §2 and §5–§8. Nothing here changes how an invoice is
taxed, numbered or how the fee is calculated, so nothing was asked. Items marked ⚠ are for the tax agent.

1. **Nothing is sent to the FTA.** The system prepares the figures, a filing sheet with a copy button per box,
   `vat201.json` and a PDF. A person submits on EmaraTax and pays. The system only records that it was done.
2. **Status flow** `draft → reviewed → ready to file → filed → paid`, each with user and time. "Ready" needs:
   reviewed, period ended, a 15-digit TRN, and every tie-out check passing. "Filed" needs the FTA reference and
   the acknowledgment PDF. "Paid" needs a payment reference and the amount must equal Box 14 as filed.
3. **Figures are re-checked at filing.** A hash of the figures is stored at "ready". If anything changed since,
   filing is refused and the return goes back to draft. After filing, the screen warns if the live figures no
   longer equal what was filed.
4. **Filing locks the quarter**: the three months are period-locked for Gala Guests (for a landlord return, for
   that landlord only). A filed return is never reopened or adjusted, in the UI or anywhere else.
5. **Closing entry** (§8) is dated on the filing date, stage `VATC`: Dr Output VAT 2200 and 2210, Cr Input VAT
   1300 and 1310, net to VAT Control 2300. It is dated on the filing date because the quarter's months may
   already be locked. `VATC` entries are left out of the tie-out, so both quarters still tie afterwards.
6. ⚠ **Excess recoverable tax** stays in 2300 and is carried forward, unless "refund requested" is ticked when
   recording the filing, in which case it moves to 1320 VAT Refundable.
7. **Payment entry**: Dr 2300, Cr Bank 1000, stage S12, dated on the payment date.
8. **Adjustments** are for Gala Guests' return only, on boxes that carry VAT (1a–1g, 3, 6, 7, 9, 10). Each needs
   a reason, a correction route (`not_a_correction`, `next_return_adjustment`, `voluntary_disclosure`), a note,
   a supporting file and the account for the other side. It posts a `VATA` journal dated today that belongs to
   its return whatever its date. Adding or removing one sends the return back to draft; removing reverses the
   journal and needs a reason. A prior-period correction must name the period.
9. **A supplier invoice dated in a filed quarter** that arrives later is posted on the day it is entered (the
   Phase 6 rule for locked months), so it falls in the next return. What was filed does not move.
10. **Landlord returns** use the landlord's own period type (quarterly or monthly) and stagger. Outputs are the
    guest tax invoices in the landlord's name, inputs are Gala Guests' fee invoices (Box 9). The page says that
    the landlord's other supplies and purchases are not known here.
11. **Gala Guests does not file for landlords** unless `gala_files_return` is on for that landlord. Then the same
    workflow applies, but no journal is posted (the landlord pays the FTA from his own bank) and only that
    landlord's months are locked.
12. **Landlord VAT pack**: ZIP with the summary (PDF and CSV), the line listing, a copy of every guest invoice
    and fee invoice, and a README. Emailed to the landlord's address on file, or to an address typed for that
    send. Every send is in the audit log. The ZIP is deleted after sending.
13. ⚠ **Registration watch** for landlords who are not VAT-registered: taxable supplies are accommodation,
    cleaning, other guest fees and discounts on guest invoices, less credit notes; Tourism Dirham and other
    government fees are left out. Measured two ways, the last 12 months and the next 30 days (bookings due for
    invoicing), against AED 375,000 and AED 187,500 (both editable in Settings). Alerts at 80% and 100% of each.
    It only alerts: registering is the landlord's decision.
14. **Deadline reminders** on the dashboard and the VAT page at 30, 14, 7, 3 and 1 days before the due date, on
    the due date, and every day once overdue. A filed return with tax still unpaid keeps reminding until the
    payment is recorded. The daily digest (Phase 9) will read the same list.
15. ⚠ **FTA audit file (FAF)**: one CSV, seven tables, commas inside text replaced by semicolons, one file per
    taxable person. Tax codes used: SR, ZR, EX, OA, RC, IM. Customer country is left empty for landlords
    because master data holds no address. Customer and supplier names and TRNs only: no phone, email or guest
    contact details. The file is validated before download; a file with a problem is not handed out.
16. **Reverse charge on OTA commissions is not automated.** While the per-channel setting is undecided the
    return shows a warning; if a channel is set to reverse charge, the warning says to enter it as an adjustment.
17. **Audit pack** now also carries each filed return in the range: `vat201.json`, the PDF and the
    acknowledgment.
18. **Bug fixed (found by a 7b test)**: on SQLite, date ranges left out anything dated on the last day of the
    range, because dates are stored with a time. Affected the VAT figures, the audit pack, landlord statement
    lines and two list filters. MySQL (production) was not affected. Ranges now include the whole last day,
    and a test covers an invoice issued on 31 December.
## Follow-up 6: bank statements, expected payouts, reconciliation

Spec: `docs/specs/06-bank-statements-expected-payouts-reconciliation.md`. Built on the existing ledger,
payouts, expenses and VAT services; nothing was rebuilt. The older "Reconciliation → Bank statement"
import still works for lines that have no bank account; the nightly check reads both.

### Confirmed by Mazen on 2026-12-13

1. **Separate bank accounts**: one client money account (GL 1000) and one operating account (GL 1010);
   more accounts get 1020 and up.
2. **AI features are built and switched off.** They run only when the setting `bank_ai_enabled` is on
   **and** `ANTHROPIC_API_KEY` is in `.env`. AI never confirms a match: its confidence is capped at 94,
   below the auto-suggest threshold.
3. **Bank module first, MCP later.** Every action lives in a service (`App\Services\Bank\*`), so the Phase 8
   MCP tools of spec 06 §9 are thin wrappers. No MCP tool exists yet. Unlock will not be exposed.

### Decided here — ⚠ items touch tax or money and need your confirmation

4. **Nothing posts until a person confirms.** Confidence ≥ 95 (setting) marks a line "suggested"; below that
   the suggestion is stored and the line stays unmatched. Bulk confirm only takes suggested lines.
5. **Payments a person already recorded** (landlord payout, supplier payment, FTA payment) become link-only
   expectations: confirming ties the bank line to the existing journal and posts nothing. Unmatching leaves
   the recording in place.
6. **Expectations nobody recorded post on confirm, dated the bank value date.**
7. **Channel payouts**: the matched part is the ledger's expected net. Every difference is its own variance
   with its own journal and a required note: bank charges → 6080, FX difference → 6810, short payment,
   over-payment, OTA adjustment and chargeback → 6900 (per channel).
8. ⚠ **Variances stay in Gala's books.** A short payment or OTA adjustment is not passed on to the
   landlord's revenue or statement. If an OTA resolution should reduce what the landlord receives, that is
   a different treatment and needs your decision.
9. ⚠ **Money received before the date of supply** posts as an advance: Dr bank / Cr 1100 OTA Receivable.
   No VAT and no revenue until the invoice converts.
10. ⚠ **Refunds to a channel or guest** post to 1100 OTA Receivable until the credit note is issued.
11. ⚠ **Write-off of a channel payout**: Dr 6900 / Cr 1100. VAT already declared is not touched (no bad
    debt relief is claimed).
12. ⚠ **Bank charges on the client money account** are posted as Gala's expense (6080), which leaves the
    client account short by that amount until Gala tops it up from operating. The segregation check shows it.
13. ⚠ **Government fees (Tourism Dirham etc.)** may be paid from either account (`account_type = any`).
14. ⚠ **Opening balance**: Dr bank / Cr 3900 Opening Balances. A client money opening balance is not split
    per landlord; if money is already held for landlords on day one it needs an opening journal per landlord.
15. **Segregation**: the client money account refuses company expenses and "other" explanations. A transfer
    to operating is allocated first-in-first-out to the management fees earned, and is refused if it would
    leave less in the account than is held for landlords.
16. **Transfers between own accounts** are one journal linked to both bank lines. If the other statement is
    not uploaded yet, an expectation waits for it.
17. **Suspense (1900)** is allowed only while the cycle is open and blocks the lock.
18. **Unmatch** needs a reason and an open cycle. It reverses the journals at their original date (never
    deletes), keeps the old match rows as history and reopens the expectation.
19. **A cycle with no movement** is closed by a person confirming that the closing balance equals the
    balance brought forward (⚠ confirm you are happy with this instead of an empty upload).
20. **Lock rules**: every line matched or explained, no suspense, statement balances continuous and equal to
    the ledger. A month cannot be locked until all three cycles of every account are locked. Unlock is Owner
    only, with a reason, and is written to the audit log.
21. **Foreign currency accounts**: lines are stored in AED at the rate entered for the upload, with the
    original amount beside them. One rate per upload.
22. **Missing money**: overdue after 35 days for Expedia, 10 days for the others (settings). ⚠ These are the
    same ageing thresholds still open with the tax agent / accountant.
23. **Original statement files** are stored unchanged with their SHA-256; the same file cannot be committed
    twice, and overlapping statements import only lines not already there.
24. ⚠ **When AI is switched on**, statement PDFs and line descriptions are sent to the Anthropic API. Server-side
    refusal fallbacks are not configured; a refusal simply leaves the line for a person.
25. **Reminders**: one email to Accountants and the Owner on the day a cycle ends, one more when it becomes
    overdue (3 days, setting). The Today tile and the nightly reconciliation show the same cycles.
26. **Demo data**: `php artisan db:seed --class=BankDemoSeeder`. Refuses production and any database that
    already has reservations or bank accounts.
27. **Bug fixed along the way**: the landlord test factory could produce a company name with a comma, which
    made two VAT audit-file tests fail at random.

## Phase 8: MCP server

**Approved by Mazen on 2026-12-15** ("APPROVE EVERYTHING"), including item 12 (AI document reading, off by
default). Mazen also gave standing approval for Phases 9 and 10: build them without stopping in between, and
decide and record anything else here.

Built on branch `phase-8-mcp-server`. Endpoint `POST /mcp` (Streamable HTTP, JSON responses, stateless).
150 tools in 11 groups (79 that write, 37 of them two-step), 1 resource plus 5 resource templates, 6 prompts.

Decided (recorded here, no approval needed):

1. Hand-rolled JSON-RPC 2.0 server, no package. The `laravel/mcp` package was not added: a thin, fully tested
   layer over the existing services is easier to audit. Protocol versions 2024-11-05 to 2025-11-25 are accepted.
   No server-sent events (`GET /mcp` answers 405); batches are accepted.
2. Bearer tokens (Settings → API tokens, Owner only). Only the SHA-256 is stored; the token is shown once.
   Scopes `read`, `write:masterdata`, `write:documents`, `write:finance`, `admin` (admin implies all, any scope
   implies read). Optional IP allowlist and expiry. **A token acts as its user**: every call needs the token's
   scope and the user's role, and the user must be active with 2FA set up. 120 calls a minute per token.
   Requests with a browser `Origin` other than the app's own are refused.
3. Every screen route that changes something has a tool, or is listed in `Registry::FORBIDDEN` with the reason.
   A test fails if a new screen action is added without either. Never through the MCP: unlocking a period or a
   bank cycle, approving a landlord's bank-detail change, confirming a fee agreement, managing users,
   invitations and API tokens. Any screen route called with a bearer token answers 403.
4. Two-step confirmation for every financial or tax-relevant write: the first call returns a preview and a
   `confirm_token` (15 minutes, single use, tied to the tool, the exact arguments and the token). The preview
   runs the real code inside a rolled-back transaction with mail and file writes redirected, so it shows
   exactly what would happen and changes nothing. Serials and refs in a preview are provisional.
5. Every write accepts an `idempotency_key`; a repeat returns the first answer and does nothing.
6. Every call is logged in `mcp_activity` (System → MCP activity): token, user, tool, outcome, summary,
   duration. Passwords, tokens, ID numbers and file contents are never stored there; IBANs are masked.
   Changes made through the MCP are in the audit log with source `mcp` and the token's name.
7. Fee agreements created or imported through the MCP are saved unconfirmed, exactly as a CSV import, and a
   person confirms them in the app. The fee calculation is untouched.
8. Answers never include ID document numbers, raw Hostaway payloads, password or token hashes; landlord and
   bank IBANs show only the last 4 characters.
9. Files: up to 15 MB as base64 in one call, up to 20 MB through a signed upload URL (15 minutes). The same
   file (SHA-256) is stored once. Large outputs (audit pack, PDFs, reports) come back as signed download links
   valid 30 minutes.
10. Small refactors so the MCP and the screens share one code path: company profile, channel settings,
    expense draft discard and recurring rules, bank rule toggle and `Settings::saveMany` moved into services.
    The Anthropic API call used by the bank module moved into a shared `StructuredAi` helper.
11. Wording: tool descriptions say "management fee" for Gala's charge. "Commission" appears only for the
    booking channel's own charge to Gala, and a test enforces this.

⚠ Needs Mazen's confirmation (new data flow, off by default):

12. `document_ai_enabled` (Settings, default **off**): when on, `extract_document` sends supplier invoices,
    receipts and title deeds to the Anthropic API to read their fields. When off, fields are read from the
    PDF's own text with simple patterns and every field comes back with a low confidence for checking.
    Nothing extracted is saved until a person or the AI client confirms it with a separate call.

Not built in Phase 8 (no screen or service exists yet; each needs its own decision):

- ShimyOps bridge (needs ShimyOps API access and a decision on which side owns landlord data).
- `merge_landlords`, `offboard_landlord`, emailing a statement or document to the owner, a standalone
  `reverse_journal`, `void_proforma`, `override_breakdown_line`, a generic `report(type)` and `export_csv`.

## Phase 9: backfill from 2026-10-01

Built under Mazen's standing approval of 2026-12-15. System → Backfill (Owner), `php artisan gala:backfill`
and the MCP tools `backfill_readiness`, `backfill_dry_run`, `backfill_commit`, `get_backfill_run`.

1. **Day-by-day replay.** The backfill runs, for every day from 2026-10-01 to today, exactly what the nightly
   jobs run (pro formas, conversion, ledger catch-up) with that day as the business date. No separate
   "backfill posting" code exists, so the historical books are produced by the same rules as live ones: S0 at
   the booking date, S1 when the pro forma is made, S2 at the date of supply, S3 at the conversion date
   (Follow-up 4 §6). Tax invoices are therefore dated on their conversion day, in serial order.
2. **Business date vs. real time.** Only the business date (`Dubai::now()`/`today()`) is replayed. Record
   timestamps (`created_at`, `issued_at`) keep the real clock, so an auditor can see that a backfilled invoice
   dated 19 Oct 2026 was written on the day the backfill ran. The invoice PDF and register show the issue
   date only, as for any invoice.
3. **Only bookings known by each day.** On day D, pro formas are made only for bookings with a booking date
   on or before D. The data used is Hostaway's current data for each booking (the history in between is not
   available); a booking cancelled before conversion therefore never gets an invoice, as if the
   cancellation had arrived in time.
4. **S0 for bookings made before 2026-10-01** is dated at the real booking date, even though that is before
   the books start. It is a memorandum entry with no balance effect.
5. **Dry run first.** A dry run replays everything inside a rolled-back transaction (documents to a temporary
   folder, no mail) and keeps only its report: documents and journals per type and stage, tax documents per
   month, bookings still blocked at the end and why, and the mirror check for every landlord on every day.
   A commit needs a passing dry run of the same range from the last two hours.
6. **Commit one day at a time.** Each day is its own transaction. If a day's mirror check fails, that day is
   rolled back and the commit stops; the days before it stay. The next run resumes from the day after the
   last committed day.
7. **Refused** when tax documents were already issued after the day it would start (live invoicing already
   began, so the serial order would break), when a month in the range is locked, when a landlord's mirror
   already fails, or when no reservations from the start date have been synced. Unmapped listings, unconfirmed
   fee agreements, undecided OTA commission VAT and bank accounts without a 1 Oct opening balance are warnings:
   the bookings concerned stay blocked, exactly as they would live.
8. **Bank side** stays the Follow-up 6 flow: enter each account's opening balance at 2026-10-01, then upload
   October to December statements cycle by cycle; matching runs against the expected payouts the backfill
   created. Statements and payouts are recorded by people as usual.
9. **Hostaway first.** Before the backfill, run `php artisan hostaway:sync --from=2026-10-01` (or
   `sync_hostaway` over the MCP) once the Hostaway keys are in `.env`.

## Phase 10: scheduler, daily digest, deploy

Built under Mazen's standing approval of 2026-12-15.

1. **Nightly schedule (Dubai time):** 02:00 Hostaway sync, 02:30 pro formas, 03:00 conversion, 03:30 ledger
   check, 03:45 document check (serials, hash chain, stored PDFs; new in this phase), 04:00 reconciliation,
   06:00 recurring bills, 07:00 daily digest, 08:00 bank statement reminders. Every job runs on one server and
   never overlaps itself. A test pins the order.
2. **Daily digest at 07:00** to every active Owner and accountant (not Operations or Read-only): conversions
   since yesterday morning and the last Hostaway sync, blocked bookings and data gaps, open discrepancies by
   severity, mirror failures, bank statements due and late receipts, VAT deadlines (30, 14, 7, 3, 1 days
   before the 28th, then daily) and registration watch, last month's statements not yet final (from the 3rd),
   and MCP use. Counts and links only: no guest names, no account numbers, no per-landlord amounts, because
   email is less protected than the app. The subject says how many areas need attention. Also available as
   the MCP tool `daily_digest`, and `digest:send` can be run by hand or with `run_job`.
3. **Deploy:** `docs/DEPLOY.md` holds the Forge deploy script (with `queue:restart`), the scheduler and queue
   worker set-up, the `.env` keys and the go-live order (master data, Hostaway sync, bank opening balances,
   backfill, statements). The unused `MCP_TOKEN` key was removed from `.env.example`: tokens live in the
   database, hashed.
4. **Not done from here:** pressing Deploy in Forge, entering credentials in Forge's `.env`, and pointing the
   Forge site at the new branch. This environment has no Forge access.

## 2FA made optional (2026-12-16)

Mazen asked to remove 2FA ("remove the 2FA.", 16 Dec 2026). Login is now email and password only.

1. New switch `gala.require_two_factor`, read from `GALA_REQUIRE_2FA` in `.env`, **default false**. When
   false, no role is redirected to the Security page and MCP tokens no longer need their user to have 2FA.
2. 2FA stays available: anyone can still turn it on for their own account under Security, and a user who
   has it on is still asked for the code at login. Nothing about existing secrets was deleted.
3. To bring back the old rule (every role that can write must confirm 2FA), set `GALA_REQUIRE_2FA=true`
   and run `php artisan config:cache`. The middleware, the Security screen and the tests for the forced
   mode are all kept.

## Go-live terms from the Owner (2026-12-16)

The Owner's answers in the project thread on 16 Dec 2026. They replace the drafts made on import.

1. **Fee rates:** 20% for everyone, except Haya P M G (45 units) at 18% and one individual owner (Vera 502) at
   15%. Haya's 18% runs from 2026-01-01; since the books start on 2026-10-01, every Haya agreement is 18% from
   2026-10-01 and nothing earlier is rebuilt.
2. **Fee base:** revenue after OTA commission, cleaning and government fees (`net_of_ota_and_pass_through`,
   the default).
3. **VAT on the fee:** Haya P M G is VAT-registered (TRN on file in ShimyOps) and reclaims it, so its fee is
   billed **plus 5% VAT** (`vat_mode = exclusive`). Everyone else is charged a fee **inclusive of VAT**
   (`vat_mode = inclusive`): the 20% already contains Gala's 5% output VAT. All 58 agreements were confirmed
   by the Owner's account on 2026-12-16.
4. **Cleaning:** Gala keeps the cleaning fee guests pay (setting `gala_recovers`) and pays Golden Pearl.
5. **Test listing:** "Lovely 2BR Holiday Home" (listing 122458) is internal-only and never invoiced.
6. **Still open:** Golf Gate 1701 (listing 438401) has no owner on file (owners named by the Owner; the deed
   is not in ShimyOps); OTA commission VAT per channel; the company TRN and bank accounts.

## Referral commissions (2026-12-16)

13. Agents who brought a property earn **5% of the fee base** on it, out of Gala's 20% (Gala keeps 15%).
    Agent A: Vera Residences 1609 and Reva Residences 2504. Agent B: Lakeside Tower D 2105 (names are in
    the app's referral_agents table). Neither is VAT-registered, so no VAT is charged or reclaimed (`out_of_scope`).
    - New tables `referral_agents` and `referral_agreements` (percent, valid from/to, per property) and a Gala
      expense account **6100 Referral Commissions**.
    - `payables:monthly` runs on the **1st at 06:15** for the month before. Commission is counted on the
      management fee tax invoices **issued** in that month, less fee credit notes, so it always follows what was
      actually invoiced.
    - Each agent gets one **draft** company expense, invoice number `COMM-YYYY-MM`, dated the last day of the
      month, with the commission statement PDF attached and "Pay by 15 <next month>" in its notes. Drafts are
      reviewed and posted by a person, like any expense. Running a month twice books nothing twice.
    - A VAT-registered agent is skipped with a note: they must send their own tax invoice.

## Golden Pearl self-billing (2026-12-16)

14. Golden Pearl (cleaning) does not issue invoices; Gala issues a **self-billed invoice** on its behalf each
    month. Suppliers flagged `self_billed_cleaning` get one from the same monthly job: number
    `SBI-CLEAN-YYYY-MM`, dated the month's last day, booked to **6050 Cleaning**, out of scope for VAT, PDF
    attached. **Assumed amount:** the cleaning fees guests paid on the confirmed stays that checked out in the
    month, on mapped, invoiced listings. To be confirmed by the Owner; if Golden Pearl is paid a fixed rate per
    clean instead, only `MonthlyPayables::cleaning()` changes.

## Go-live data (2026-12-16)

15. **Hostaway breakdown.** On the live account the reservations list returns an empty `financeField`;
    the single-reservation endpoint returns the full breakdown. The sync now refetches any row that has a
    total but no finance fields, one by one (`HostawayClient::reservationsByArrival`).
16. **Finance field mappings**, checked against live bookings where base + fees + taxes = total paid:
    `tourismFee` (Booking.com) and `cityTax` (Airbnb, direct, partners) are the **Tourism Dirham**
    (per night, e.g. 1 night = 10, 28 nights = 560). `airbnbPassThroughTax` (same amount as `cityTax`, not
    in the total), `totalPaid`, `cancellationHostFee` and `cancellationPayout` are **excluded**
    (information only). Saved as mappings, so an accountant can change them on the Sync screen.
17. **Gala's profile** comes from the FTA VAT certificate: the TRN, effective 01/01/2026, and the registered
    address (Office 116-071, Dubai International Airport). Trade licence 1026372.
18. **Title deed numbers** for 48 units come from the DLD title deeds stored in ShimyOps (the deed number,
    not the "Land Registration No." of the purchase). The 10 units added later have no deed in ShimyOps.
19. **Landlord VAT status:** Haya PMG is VAT-registered (its TRN is on file); the nine individual owners
    are not registered. Their guest invoices therefore carry no VAT.
20. **DTCM permit** is not needed for accounting: a missing permit number no longer blocks a tax invoice.
    It stays on the master-data completeness list.
21. **Long stays:** one invoice for the whole booking when the guest paid the stay upfront, which is how
    Hostaway bookings are paid. Setting `long_stay_invoicing` = `single` on the live site; switch to
    `periodic_monthly` only for a stay paid month by month.
22. **VAT on cleaning:** where the channel charged no VAT on the cleaning fee (Booking.com charges 5% on the
    nightly rate only), cleaning carries no VAT on the guest invoice. Detected when Hostaway's VAT line equals
    the rate on the taxable lines without cleaning (`GuestInvoiceBuilder`).
23. **Title deeds for the 10 later units** (and Golf Gate 1701) come from the DLD title deeds stored in
    SwiftStay: the certificate number printed under the QR code, not the "Land Registration No.". Every
    property now has a deed number.
24. **Test listing:** "Lovely 2BR Holiday Home" (Hostaway 122458, a 365-night placeholder booking, no owner) is
    a test listing, as the Owner said. It is flagged internal-only, and bookings already stored on an
    internal-only listing are now left out of pro formas, conversion and the backfill, not reported as blocked.
25. **Accountant questions** (Owner, 2026-12-16: "flag them as questions ... for the accountant to review"). Open tax
    points are listed under System → Accountant questions, with a link at the bottom of the dashboard. The
    accountant (or an admin) picks an answer and it is applied at once: it sets the matching setting, or the
    OTA commission VAT treatment on every channel. Two new settings start on **hold**, so nothing is invoiced on a guess:
    - `expedia_uplift_treatment`: Expedia's 12% on top of rent, cleaning and Tourism Dirham. "5% VAT + 7%
      municipality" splits it as VAT at the VAT rate on the lines VAT applies to (so it matches the guest invoice)
      and the rest as municipality fee; only an exact 12% gap is split. "Part of the rent" adds it as an other fee.
      Answering re-derives every Expedia booking from its stored Hostaway data.
    - `unregistered_vat_collected`: VAT a channel collected for an owner who is not registered. "Goes to the owner
      as rent" folds it into the accommodation line (the invoice shows no VAT). "Gala declares it" is not built
      yet; those bookings stay on hold until it is.
    The backfill is committed with these bookings left on pro forma; they convert at the next run after the answer.

## VAT201 copy sheet and accountant sign-off (2026-12-16)

Asked by Mazen: a VAT section with exactly the inputs and format of the FTA form, copy-paste ready, with an
accountant confirmation. Extends the Phase 7b VAT return; nothing is duplicated and no tax treatment changed.

1. **D-VAT201-FORM. The copy sheet mirrors the EmaraTax VAT201 form.** Same section names ("VAT on Sales and
   All Other Outputs", "VAT on Expenses and All Other Inputs", "Net VAT Due", "Additional Reporting
   Requirements"), box numbers, labels, order and column headings. A Copy button sits only where the form has
   an input: 1a–1g amount, VAT, adjustment; 2, 3, 6, 7, 10 amount and VAT; 4, 5 amount only; 9 amount,
   recoverable VAT, adjustment. 8, 11, 12, 13, 14 are shown for checking only (the portal calculates them).
   Values are copied as the portal takes them: two decimals, no thousands separator. Checked on 16 Dec 2026
   against published descriptions of the form (NetSuite UAE VAT report box map; sarmat.ae VAT 201 guide).
   tax.gov.ae itself was not reachable from the build environment; re-check against the live portal on first filing.
2. **Adjustments only on 1a–1g and 9.** The form has an Adjustment column on those boxes only. Phase 7b also
   allowed 3, 6, 7 and 10; an adjustment there could not have been typed into EmaraTax. A correction of a
   reverse-charge or import box goes through a source document or a voluntary disclosure.
3. **Accountant review per box.** Every form box with a figure must be ticked by the accountant (Owner or
   Accountant role), with an optional note. The tick stores the box's figures; if they later change (new
   invoice, credit note, expense, adjustment), the box shows "Changed since confirmed" and must be ticked again.
   Each box shows what goes in it (FTA guidance + the tax codes used here) and what it is built from
   (tax invoices, credit notes, expenses, reversals), linking to the line-level drill-down.
4. **"Mark as reviewed" is now the accountant's sign-off**: all boxes confirmed + a declaration ticked +
   optional sign-off note. Mark ready to file also refuses if any box went stale.
5. **Accountant notes**: free notes on the return (whole return or one box), never edited, allowed after filing.
6. **Pro formas never feed the return** (not tax invoices; VAT follows the tax invoice date). The review shows
   the open pro formas for supplies in the period (count, net, VAT) so the accountant knows what is still to come.
7. Box confirmation and notes are app-only (MCP FORBIDDEN): the sign-off is a person's.
8. 2026 rule changes noted in the box guidance: no reverse-charge self-invoice since 1 Jan 2026 (keep the
   supplier invoice); 5-year limit on reclaiming excess recoverable tax; input-tax verification duties from
   1 Oct 2026. Due date stays the 28th day after the period end.
9. If an "Accountant questions" screen exists (route `accountant-questions.index`), the review links to it.

## Monthly owner statements per property (2026-12-16)

Asked by Mazen on 2026-12-16: one statement per property per calendar month, every reservation, a total
summary, backfilled, and used as the point where Hostaway is re-pulled and reconciled; linked to the owner and
showing, pro rata, what existing reservations will still pay in future. Built next to the Phase 6 owner
statement (one per landlord, ledger-based), which is unchanged. Decided under standing approval:

1. **Period** is the calendar month, 1st to the last day ("the 30th" read as month end). The run is on the
   **1st at 05:00 Dubai** for the month just ended (after the 02:00 sync, 03:00 conversion and 04:00 checks),
   so the month is complete. `statements:properties`.
2. **Which reservations**: every stay on the property's listings whose nights touch the month, plus any
   cancelled during it. Cancelled ones are listed (greyed); they count only if a cancellation kept revenue and
   was invoiced (existing rule). Owner stays and bookings without an invoice or pro forma are listed with a note.
3. **Pro rata by night**: nights before / in / after the month (check-out night not counted). Each amount is
   split by those nights so the parts add back to the booking exactly (largest remainder, to the fil).
4. **Still to come**: the nights after month end of stays crossing it, plus confirmed stays booked by month end
   that start later, with their owner share. This is the forward view of what the owner will still be paid.
5. **Figures** come from the reservation's latest Hostaway breakdown (just re-pulled); the management fee is
   the fee tax invoice, else the current fee pro forma. Owner share = rental revenue + guest VAT − OTA charges −
   management fee (incl. VAT). Cleaning (kept by Gala) and government fees (to DTCM) are shown, not paid out.
   Same formula as the landlord ledger, so no tax treatment or fee calculation changed.
6. **Expenses**: see "Owner expenses on property statements" below (added the same day).
7. **Owner link**: each statement shows the owner's account for the month (opening, owner share posted,
   payouts, closing) from the landlord statement, which covers all their properties, and links to it. The
   landlord page lists the property statements; the owner statement links to each property's.
8. **Reconciliation point**: before generating, every reservation on the property's listings touching the
   month is re-pulled from Hostaway (`listingId` + `arrivalEndDate` + `departureStartDate`); any we hold that
   Hostaway did not list is fetched one by one. Changes flow through the normal importer (snapshots, pro forma
   refresh, credit-note handling). Then Hostaway is compared with the books: reservation no longer in Hostaway,
   confirmed past stay with no invoice/pro forma, guest document total ≠ Hostaway total, owner ledger revenue ≠
   Hostaway revenue. Each difference is listed on the statement and raised as a medium discrepancy
   `property_statement_difference` (check "statements"); it closes itself when a later re-pull no longer finds it.
9. **Life cycle**: draft (live) → final (frozen, SHA-256, PDF). The month-end run finalises a statement only
   when Hostaway answered and nothing differs; otherwise it stays a draft for a person. Accountant/Owner can
   re-pull, finalise (after month end) and reopen with a reason. No ledger memo and no period lock: the
   landlord statement remains the lock point.
10. **Numbering**: `PS-P0001-2026-10` (property id, month). Internal reference only, not a tax serial.
11. **Backfill**: `php artisan statements:properties --from=2026-10 --to=2026-11` (December after it closes, or
    automatically on 1 Jan). Add `--no-pull` to skip Hostaway, `--property=ID` for one property.
12. Guest names are left off the statement (owner-facing PDF).

## Owner expenses on property statements (2026-12-16)

Mazen, 2026-12-16: "Most of them are shown in the expenses tab... make a separate tab called expenses... allocate
them only to the statements." Read as: owner expenses (maintenance, DEWA and the like) are kept in Hostaway's
"Expenses & Extras"; bring them in on their own tab and apply them to the owner statements only.

1. **Owner expenses tab** (Money → Owner expenses), separate from Company expenses. Rows come from Hostaway
   `GET /expenses` (Expenses & Extras), pulled with each property statement run for that month and by the
   "Pull from Hostaway" button; ones missing in Hostaway can be entered by hand (expense or extra).
2. **Sign** follows Hostaway: negative = expense deducted from the owner, positive = extra added.
3. **Property**: through the expense's listing mapping; can be set by hand when Hostaway has none or the wrong one.
4. **Statement only**: each property statement lists the month's expenses and extras (by expense date) and shows
   net to owner = owner share + extras − expenses. No journal, no VAT, no invoice; the landlord ledger, the
   owner statement (landlord level) and the payable balance are unchanged. ⚠ So a payout from the payable
   balance does not deduct them: pay the property statement's net to owner, or ask to post them to the
   landlord ledger later (that would change the money rules, so it needs Mazen's yes).
5. Expenses Hostaway marks hidden from owner statements are kept but not allocated. Any expense can be excluded
   with a reason; nothing is deleted. Hostaway field names are read defensively (expenseDate/date,
   concept/description, amount, listingMapId, categoriesNames, reservationId, isHidden); the raw row is stored.

## Financial statements, company insights, e-invoicing readiness (2026-12-16)

Asked by the Owner: P&L and the other statements from the books, all company expenses tracked so the
statements are right, an owner-only insights dashboard, and readiness for UAE e-invoicing through an ASP.

Financial statements (Ledgers → Financial statements, `/financials`; Owner, Accountant, Read-only):
1. Built straight from posted journals (memo entries never count), for Gala Guests' book or any landlord's
   book. Periods: year to date (default), this/last month, this/last quarter, last financial year, or any
   dates. Comparative: previous period (whole months shift by months, other ranges by days), same period last
   year, or none. Financial year starts in January (`GALA_FY_START_MONTH` to change).
2. P&L for Gala: Revenue (4xxx) → Direct costs (6050 Cleaning, 6100 Referral, 6900 OTA Variance) → Gross
   profit → Operating expenses (other 6000–6799) → Operating profit → Other gains and losses (6800+, FX) → Net
   profit and margin. VAT excluded throughout. Guest rent is client money, never Gala revenue.
   Landlord P&L: rental revenue → channel costs (55xx) → management fee and cleaning (56xx–57xx) → net income
   to the owner.
3. Balance sheet: there are no year-end closing entries, so retained earnings are computed (income less
   expenses before the financial year) and the year's profit sits on its own line. It must balance; a red
   banner shows if not. Any Suspense (1900) balance is called out in amber, because uncategorised bank lines
   are not yet in the P&L.
4. Cash flow (Gala only), direct method: every posted entry that touches a bank account is read through its
   other lines. Sections: Gala's own operating flows, client money (2000), financing (equity), opening
   balances taken on (3900). Bank-to-bank transfers net to nil. It must tie: opening cash + net = closing cash.
   Cash includes the client money account; the note under it states the client money liability alongside.
5. Trial balance with opening, period debits/credits and closing columns.
6. Exports: one PDF pack (P&L, balance sheet, cash flow, trial balance; marked "unaudited management
   accounts") and one Excel workbook, one sheet per statement, numbers as numbers. Brackets for negatives.

Company expenses:
7. The expense chart already covered 6000–6090 plus 6100 Referral, 6810 FX, 6900 OTA Variance. Added so every
   company cost has its own line: 4200 Other Income, 6005 Guest Supplies and Amenities, 6015 Laundry and
   Linen, 6025 Telephone and Internet, 6035 Utilities, 6045 Visas and Staff Government Fees, 6055 Licences,
   Permits and DTCM Fees, 6065 Travel and Transport, 6075 Insurance, 6085 Training and Recruitment, 6095 Meals
   and Entertainment, 6200 Depreciation. They appear automatically in the expense form and in bank
   categorisation. Golden Pearl self-billing books to 6050 and referral fees to 6100 (unchanged).

Company insights (`/insights`, super admin only):
8. KPIs with comparative (default: same period last year): revenue, management fees, expenses, net profit,
   margin; position at period end: Gala's own cash, client money in bank vs owed to landlords, due from OTAs,
   owed to suppliers, govt fees to remit, net VAT due, suspense; 12-month revenue/expense/profit trend;
   expenses by category with share; profitability by owner (from each landlord book) and by unit (bookings
   on mapped listings only).

E-invoicing readiness (Control → E-invoicing, `/einvoicing`):
9. The mandate as researched on 2026-12-16 (Ministerial Decisions 243 and 244 of 2025, amended by 66, 168
   and 197 of 2026): B2B and B2G in scope, B2C excluded for now. Revenue under AED 50m (Gala): appoint an ASP
   by 31 Mar 2027, go live by 1 Jul 2027. Format PINT AE (UBL 2.1) over Peppol, five-corner model; no PDF,
   no QR code. Peppol ID = 0235 + 10-digit TIN. Penalties only from the go-live date (AED 5,000/month for
   not implementing; AED 100 per late e-invoice or credit note, capped AED 5,000/month — amounts being
   replaced by Cabinet Decision 173 of 2026, confirm with the FTA).
10. Issued documents stay immutable. A PINT AE XML is generated on demand from the frozen payload; its UUID
    is derived from the document id and content hash, so it never changes. Exchange history lives in
    `einvoice_submissions`.
11. Mapping: fee invoices 380, credit notes 381 with BillingReference to the invoice; ProfileExecutionID
    00000000, guest invoices 00000100 (disclosed agent billing, position 6); DueDate = issue date and payment
    means 97 (clearing between partners: the fee is deducted from rent held). Tax categories: SR → S at the
    line rate, OS or an unregistered supplier → O (outside scope). Line VAT and VAT-inclusive amount in the AE
    ItemPriceExtension. Negative lines carry the sign on the quantity. TaxPointDate only when the date of
    supply is before the issue date. Seller street, city and emirate, licence number and licensing authority
    are new company profile fields.
12. ASP connector interface (`AspConnector`): `none` (default; XML download only) and `outbox` (writes files
    to storage/app/einvoicing/outbox for an ASP that collects files). A real ASP = one new class + the
    `GALA_EINVOICE_CONNECTOR` setting. One live hand-over per document.
13. Decided by the Owner on 2026-12-16: landlords without a TRN are B2C, so their management fee invoices
    are not e-invoiced (no send button; XML still downloadable). Only fee documents to landlords with a TRN
    are B2B. ⚠ Still open: (b) Which ASP. (c) Golden Pearl
    self-billed invoices: Gala must issue them as PINT AE self-billing (389) once Golden Pearl is in scope;
    they are expense records today, not issued documents. (d) Identifiers marked [VERIFY] in
    `app/Services/EInvoicing/PintAe.php` (self-billing IDs, ProfileID) and the full schematron run: the
    official PINT AE resources site (docs.peppol.eu) is not reachable from the build environment, so the XML
    has been checked against the published mandatory-field list, not the schematron. The ASP's validator is
    the final check.

## One bank account, cash and crypto (2026-12-16)

Confirmed by Mazen: account 8981 is Gala Guests' only bank account, and some guests pay in cash or crypto.
This replaces item 1 of the bank module decisions (separate client money and operating accounts) for Gala Guests.

1. **Combined account type.** "Client money and Gala Guests' own (one account)" uses ledger account 1000. It
   settles every expected movement (channel payouts, landlord payouts, supplier bills, VAT, government fees) and
   takes company costs and other explanations. The client money liability (2000) still shows, per landlord, what
   of the balance belongs to landlords; the rest is Gala's own.
2. **No monthly fee transfer is expected** unless there is both a dedicated client money account and an operating
   account: with one account the fees never move.
3. **Cash in hand and Crypto wallet** are account types with no statement. Each movement is recorded by hand
   (date, signed AED amount, description, optional receipt; a written record is kept when there is no receipt) as
   one line, which is then matched or explained like a bank line. Their cycles do not wait for a statement and
   never count as overdue; a counted balance can be entered on a cycle to check it. They take landlords' money
   and Gala's own, like the combined account. Each gets its own ledger account from 1020 up.
4. **A booking paid in cash or crypto** is recorded and matched to its expected payout in one step from Missing
   money ("Paid in cash or crypto"), so it no longer shows as missing. Until then it is flagged as not having
   reached the bank or been recorded as cash or crypto: Hostaway does not tell us how a guest paid.
5. ⚠ **Crypto is recorded at its AED value on the day received.** Gains or losses on holding or converting
   crypto are not tracked here; when crypto is converted, record the AED that arrives and explain the difference.
## Booking agents and guest bank transfers (2026-12-16)

Asked by Mazen: some bookings come through an agent with a referral agreement, and some guests pay by bank transfer.

1. **A booking agent is a channel of its own** (kind "agent"), added on the Channels page with their percentage,
   who is paid, and the referral agreement on file. The agent sells as a disclosed agent, exactly like an OTA:
   the landlord is the supplier and the guest invoice is unchanged.
2. **The guest pays Gala Guests the full amount; Gala then pays the agent.** So nothing is deducted from the
   receipt: the whole amount the guest paid is expected on the bank. At the date of supply Gala's book shows
   Dr OTA Receivable (full amount), Cr Client Money (landlord's share), Cr Booking Agent Commission Payable
   (2450, the agent's cut). Paying the agent clears 2450 (stage AGT); a payment to the agent is expected a week
   after check-in so it can be matched.
3. **The agent's cut is a channel charge, like OTA commission:** on the landlord's books as Booking Agent
   Commission (5530), in the "OTA charges" column of the statements, and taken off before the management fee
   (every fee basis that deducts OTA commission deducts it).
4. ⚠ **The cut is the agent's percentage of everything the guest paid** (rent, cleaning and Tourism Dirham
   included), as in the example given (5% of AED 10,000). Change it if the agreement says otherwise.
5. **Hostaway shows an agent's booking as a direct booking.** It is put under the agent from the reservation page
   ("Booked through an agent?"), or automatically by mapping a Hostaway channel name to the agent. A booking put
   under an agent by hand stays there when Hostaway syncs it again. Not after its tax invoices are issued.
6. ⚠ **VAT on the agent's cut** is on no return until the accountant answers the new Accountant question
   ("agent_commission_vat"), separate from the OTA commission question.
7. **Guests paying by bank transfer** need nothing new: a direct or agent booking's full amount is expected on the
   bank around check-in and is matched like a channel payout (the reference or amount and date).

## Reconciliations: Tourism Dirham, owner payout cycles, cleaning, recurring bills (2026-12-16)

Asked for by Mazen on 2026-12-16. Decided in build under his standing approval; nothing here changes tax
treatment, numbering or the management fee calculation.

1. **Tourism Dirham** (Control → Tourism Dirham). Collected = Tourism Dirham + municipality fee on each confirmed
   stay's latest Hostaway breakdown (mapped, not internal-only listings), by **check-in month** (DTCM registers guests
   at check-in; a switch shows the check-out month instead). Paid = DTCM payments recorded with a required proof,
   for a month and either one property or all properties. Position = collected − paid: surplus = still owed to
   DTCM, deficit = paid more than collected. The position runs from month to month. Payments for all properties
   stay at month level and are not split across properties.
2. Each DTCM payment is **tied to the ledger** by amount within ten days of a payment out of 2100 (an S6 entry or a
   bank line booked to 2100). Bank payments without a proof and proofs without a bank payment are both listed.
   Recording a proof does not post anything: the bank line does that, as before. Payments are reversed, never deleted.
3. **Owner payout cycle** (Control → Owner payout cycles). The cycle runs from the 15th to the 14th, paid on the 15th;
   payouts dated from the 15th to the next 14th belong to it. Owed = carried in + earned; difference = owed − paid,
   which should be zero, and carries into the next cycle. Earned = each stay whose date of supply is in the cycle at
   its full net to the owner from the landlord ledger (deductions counted with the stay, whenever they post), less
   deductions still on a pro forma (as the payout screen holds back), plus other ledger adjustments and **owner
   expenses and extras** dated in the cycle (they are on the statements, so owners are paid net of them).
   Statuses: cycle running, due now, part paid, settled, underpaid, overpaid. Calendar-month statements are unchanged.
4. **Cleaning** (Control → Cleaning check). Per reservation, by check-out month (same basis as the self-billed
   invoice): cleaning fee collected against what the cleaning company charged. Charges come from the company's job
   list (CSV/Excel; columns found by heading: reservation id or confirmation code, date, amount, reference,
   property) or are added on the row. Rows without a reservation match on property + check-out date, else wait in
   "not matched". The same job uploaded twice is added once. The month also shows the self-billed invoice and
   whether it was paid. ⚠ The self-billed invoice is still the collected cleaning fees, as decided; this screen only
   shows where the cleaners' own charges differ.
5. **Recurring bills** (Money → Recurring bills). Each rule has a due day and the words that identify it on the bank
   statement. Per month each rule is paid, in the bank but not booked, booked, due, overdue or upcoming. "Mark paid"
   books the month's expense (`REC-<rule>-<YYYY-MM>`) and records its payment in one step. "Book from bank" books it at
   the bank amount and matches the line. When a statement is uploaded after "Mark paid", the line is suggested
   against the recorded payment (linked, not posted twice). The daily run no longer drafts a month that is booked.
6. ⚠ **A recurring bill may be posted before its invoice is attached**; it shows "invoice missing" until one is.
   Input VAT is still only recovered with the tax invoice attached (a rule with recoverable VAT cannot be posted
   without it).
7. **Detection (tightened 2026-12-16 after a bad first run on live).** Only payees known by name (Hostaway,
   PriceLabs, SwiftStay) are set up automatically. Other payments out that repeat on the same day (within 5 days)
   at a similar amount (within 20%), at most once a month, are only offered on the screen for a person to confirm.
   Lines naming an owner, an owner's bank account holder or a property, lines matching a recorded payout, and generic
   words (PAYMENTS, ACCOUNT, MAINTENANCE, RENT…) are never bills. The revenue manager and accountant are set up by
   name with their bank words: `expenses:recurring-from-bank --narrations` lists the lines around the 15th and 25th;
   `--seed="Name|BANK WORDS|amount|day|account"` sets one up; `--apply` sets up the known ones; `--book --from=2026-10`
   books and matches past months; `--dry-run` shows all of it and keeps nothing.
8. **VAT on recurring bills: out of scope** (Mazen, 2026-12-16: "They have foreign VAT which is not applicable").
   Hostaway, PriceLabs and the UAE payees are booked out of scope by default; the person can still pick another
   treatment per rule. ⚠ Whether UAE reverse charge applies to foreign software is on the Accountant questions page
   ("foreign_saas_reverse_charge") for the accountant to confirm; if so, those bills are rebooked.

### Payees named by Mazen (2026-12-17)

- Brendon Rex Crawford = owner payout (Carson B 2913); Sundeep Mudgal = owner payout (Vera 1609 owner). Not bills.
- Kalyani Karuppaih = the cleaning company. Suppliers now carry bank words (`suppliers.bank_pattern`); the self-billed
  cleaning supplier starts with KALYANI. The cleaning check shows what went to the cleaners from the bank against the
  cleaning fees collected (position to date: owed or overpaid), and the self-billed invoice is found on the bank by
  those words. Payments to a supplier with bank words are never offered as recurring bills.
- SwiftStay is paid to Digital Blue Project Management; months not paid are unpaid (shown overdue), not paid elsewhere.
- Hostaway and PriceLabs are paid by card, so they never appear on 8981: use "Mark paid" (from the card) each month.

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

## Open items that needed sign-off

All confirmed by Mazen on 2026-12-15; see "Approval of 2026-12-15" at the top. Kept below as the record of what was open.

- Phase 4 items 5 to 14 above (marked ⚠): serial order when a booking is blocked, issue date, full-invoice
  credit notes, the other fee bases, inclusive rounding, tax codes, cancellations with revenue.
- Monthly invoicing rules for stays of 30+ nights (held for now).
- Guest VAT rule for registered landlords (`guest_vat_rule`): tax agent to confirm.

- Which Hostaway finance fields are Tourism Dirham, municipality fee, discounts and guest channel fees,
  and whether pass-through fees Hostaway does not supply may be calculated from a rate table (Phase 3).

- OTA host commission VAT: a service to Gala (reverse charge on Gala's return) or to the landlord. Per-channel
  setting, tax agent to decide (Follow-up 5 §3).
- FAF tax codes to be verified against the FTA's current FAF user guide before go-live.

- ⚙ items in Follow-up 4 still open: date of supply rule (tax agent) and OTA receivable ageing thresholds.
  Cleaning fee treatment was confirmed by Mazen on 2026-12-11; the tax agent still has to confirm that Gala
  may keep it without charging VAT.
- Phase 5 items 3–7 above (⚠).
- Each property's fee percent, fee basis and VAT mode. ShimyOps "Revenue Share 95%" converts to a 5% fee,
  which does not match the standard 18–20%; every imported agreement is flagged for human confirmation.
- The section 11 compliance switches (tax agent).
- Follow-up 6 items 8 to 14, 19, 22 and 24 (⚠): variances kept in Gala's books, advances and refunds against
  OTA Receivable, write-off without VAT relief, bank charges on the client account, which account pays
  government fees, the client money opening balance, the "no movement" confirmation, ageing thresholds, and
  sending statements to the Anthropic API when AI is on.
- Phase 7b items 6, 13 and 15 (⚠): excess recoverable tax carried forward or refunded, which guest charges
  count towards a landlord's registration threshold, and the FAF tax codes and customer country.
- Phase 8 item 12 (⚠): reading supplier documents with the Anthropic API when `document_ai_enabled` is on
  (off by default).

## Payments made for owners, split per unit (2026-12-17)

Mazen: "sometimes you do a bulk payment, so it needs to be split per unit accordingly"; "they're split as per the square footage of the apartment ... the actual invoice clarifies how much payment was done for each unit".
1. New bank explanation **Paid for an owner** (`owner_payment`), client money accounts only, money out. Each part names a unit; the unit's owner is charged.
   Gala book: Dr 2000 Client Money (that landlord) / Cr bank. Landlord book: Dr **5800 Property Costs Paid for the Owner** (new) / Cr 1500 Due from Gala. No VAT: a disbursement of the owner's own money, not a Gala supply.
2. One bank line can carry many parts (a building general fund for several units). Amounts come from the building's invoice (attach it). Any unit left without an amount shares the rest of the line by `size_sqft`; rounding goes to the largest unit. A unit without a size refuses the split.
3. It shows on the owner's monthly statement as an adjustment and counts in the owner payout cycle (owed goes down). Not a rule pattern: bank rules can't name a unit.
4. Do not also enter the same cost as a Hostaway owner expense, or it is counted twice in the payout cycle.

## Property IDs and expense-sheet allocation (18 Dec 2026)

Asked by Mazen 18 Dec 2026: give each property an ID and allocate expenses from uploaded sheets / SOAs per property, matching by building name and unit number, with a confirmation instead of auto-applying when not sure (unit numbers repeat across buildings, e.g. Marina View 504 vs Bay Central 504).
- Every property has a permanent ID `PR0001`, `PR0002`… (same style as landlord `LL0001`), numbered in creation order, assigned on create, never changes. Shown on the property list/page, searchable; **Download property IDs** gives a CSV to use as a lookup in sheets.
- Matcher (`PropertyMatcher`): applied without asking only when sure: the property ID, building **and** unit together pointing at one property, or the full official / Hostaway listing name. A unit number alone, a building alone, or a close spelling is **confirm**: candidates are offered and a person picks. A unit number alone is never applied, even when only one property has it.
- Owner expenses → **Upload expense sheet or SOA** (CSV/XLSX): finds the header row (Date + Amount or Debit/Credit), matches each line by its property column, else its description, else the unit named above the table (SOA), or a property chosen on upload. Review screen: sure lines ticked (green), the rest wait for a pick (amber). Credits/payments are shown but not imported. Lines are saved as owner expenses (`source = sheet`, statement only, same as Hostaway expenses); re-uploading the same sheet adds nothing (same property, date, amount, description).
- MCP: `match_property` (no text = list of IDs).

## Accountant's Hostaway payout master (2026-12-18)

Crest Visions shared "Hostaway Payout Master Detailed" (Oct 2026, one real booking per channel), which
rebuilds Hostaway's Owner Payout formula. Compared booking by booking: Airbnb and Direct already matched.
The Owner chose on 18 Dec 2026 to follow Hostaway's **sound parts only**:

1. **Expedia commission** = 23.5% of the base rate (setting `expedia_commission_percent`), added as a derived
   OTA host commission because Hostaway has no field for it. It is Expedia's compensation (16.5%) plus the
   Accelerator fee (7%) on the real booking (104.60 + 44.37 = 148.97 on 633.93); a listing with a different
   Accelerator rate will show as a bank variance. Payout = Expedia's remittance (911.60 − 148.97 = 762.63).
2. **Expedia's 12% on top is tax** (default `expedia_uplift_treatment = vat_and_municipality`), kept out of
   the fee base. A live value already stored as `hold` must be changed on the Accountant questions page.
3. **Booking.com's 5% VAT on its commission and payment fee** is a channel charge the owner bears
   (setting `booking_fee_vat_percent`), taken off before the management fee. Airbnb's host fee already
   includes its VAT.
4. **Not copied from Hostaway:** guest VAT stays out of the fee base (decision of 11 Dec); Haya P M G stays at
   18% + 5% VAT (Hostaway hard-codes 20% with no VAT); Partner-channel bookings are charged on their real
   revenue (Hostaway leaves Partner out of every payout formula, so a 7,023.60 stay showed an owner payout of −216).
5. Stored reservations pick the rules up with `php artisan hostaway:rederive --channel=expedia --channel=booking`
   (no Hostaway call); pro formas follow in the 02:30 job. Issued invoices are not changed by it.
6. Noted, not built: Booking.com city tax can be paid by the guest at the flat (cash), so the bank receipt is
   that much lower than Hostaway's payout; Expedia pays some stays by virtual card charged from check-in, not
   by bank transfer ~30 days after check-out.

## Owner balance carried between statements (2026-12-20)

Mazen, 19 Dec 2026: "the next owner statement needs to maintain a credit or a debit balance … based on the last owner statement. So we actually pay him more or we pay him less … if we do not pay the owner, then … maintain a credit balance based on the rules for each owner." Decided under standing approval; no fee calculation or tax treatment changed (the figures are the statements' own).

1. **Every property statement now ends with the owner balance** (owner level, all the owner's properties): brought forward + adjustments to earlier statements + net to owner this month + payments made for the owner (ledger, e.g. "Paid for an owner") − paid to the owner = **balance carried forward**. Credit = Gala owes the owner; debit = the owner owes Gala and it comes off the next payout. Shown on screen and on the PDF.
2. **Brought forward** = what the earlier statements told the owner (a final statement's frozen figures, including the adjustments it carried; a draft is live) plus ledger movements before the month, less payouts before the month.
3. **Adjustments to earlier statements** are listed per reservation / expense on the property's next statement, with the amount shown before, the amount due now and why: cancelled after the statement, extended or re-priced, booked or invoiced late, expense entered or removed late. Once that statement is final the adjustment is part of what was shown, so it is never deducted or added twice.
4. **Payouts** are owner level (one transfer can cover several properties), so the balance is per owner, not per property. Payouts and other ledger items come live from the ledger (S8 entries, reversals drop out).
5. **Payout rule per owner** (landlord page → Edit → Payout rule): *Paid monthly on the 15th* (default) or *Held by Gala at the owner's instruction*. Held owners show "credit balance held" and nothing to pay. The migration sets landlords whose name contains "Haya" to held (Haya PMG, 18 Dec 2026).
6. **Start**: balances run from `gala.owner_balance_from` (`GALA_OWNER_BALANCE_FROM`, default 2026-10, the accounting period in scope). Nothing before 1 Oct 2026 is carried (no opening balance) unless entered in the ledger.
7. Kept: the existing "Owner account (ledger check, date of supply)" block, so the statement balance (pro rata by night, includes owner expenses) can be compared with the ledger's Due from Gala. They differ by design where a stay crosses a month end, expenses are not in the ledger, or deductions are still on a pro forma.

## UI polish and "What to do now" (20 Dec 2026)

Asked by Mazen (19 Dec): nicer scrollbars, no sidebar shift, a stronger font, everything aligned, and a to-do page
that does not ask for a bank statement every day.

1. **Font:** Manrope (text and figures) with Sora for headings and big numbers, self-hosted through npm
   (`@fontsource-variable/*`), so the build no longer fetches fonts from fonts.bunny.net. Plus Jakarta Sans retired.
2. **Scrollbars:** slim, brand-tinted scrollbars app-wide; the page and the sidebar reserve their scrollbar space
   (`scrollbar-gutter: stable`), so opening a menu group (e.g. Bank) no longer squeezes the menu or shifts the page.
3. **Alignment:** a form row with labelled fields lines its inputs up even when some fields have help text;
   table cells are vertically centred; file inputs look like buttons.
4. **What to do now** shows only work that is due today, each with its cadence (Daily, Every ~10 days, Weekly,
   Month end, 15th monthly, Quarter end). Clear steps fold away under "All clear". A new "Coming up" list gives the
   date of the next bank statement per account, the 15th payout day, month end and the next VAT return.
   A bank statement counts as due only once its cycle (1st–10th, 11th–20th, 21st–end) has fully ended
   (`BankCycles::due()` now uses `to_date < today`). The heads-up email on a cycle's last day is unchanged.
## Allocate to reservation, guest surcharges, payment link (2026-12-20)

Asked by Mazen 19 Dec 2026: every credit is almost always a reservation, so give unexplained credits an
"Allocate to reservation" action, drive open discrepancies to zero, and borrow ClearSplit's way of showing
what to do next (headline count, flagged → resolved, one next action per item, who acts).

1. **Allocate to reservation** (Bank → Match review, money-in lines; also MCP `rank_reservations_for_line` /
   `allocate_to_reservation`; CLI `bank:allocate --rank=LINE | --auto | --plan=FILE [--dry-run]`). Open
   reservations are ranked on the guest's name in the narrative (all of it 45, part of it 18–30), a booking
   code/Hostaway id named (60), the amount (exact 40, within tolerance 35, up to 15% more = surcharge 22,
   up to 12% less on a payment link = processor fee 25) and the date (≤3 days 15, ≤10 days 10, ≤30 days 4).
   **Allocate clear guest payments** (and the matching engine's new step 2b) only acts when the guest is named,
   the score is ≥ 85 and no second reservation scores within 10 points (same guest, monthly stays → a person
   picks). Hostaway stays the source of truth for the amount expected.
2. **Guest surcharge** (decided by the build, pending Mazen's call on treatment): what a guest pays above the
   Hostaway total (Nomod/Tabby ~8–14%, the ~5.26% on some direct transfers, e.g. Matthew Harris 11,000 vs
   10,450 and Dana Lewis 11,100 vs 10,545) is a variance `guest_surcharge` posted to new liability **2470
   Guest Surcharges Held (treatment pending)**. It never touches owner revenue, OTA variance or VAT until Mazen
   decides (recommended: Gala-kept card surcharge = Gala income with 5% output VAT). Reclassify 2470 then.
   **Mazen 20 Dec 2026: keep holding for the accountant.** Asked on Accountant questions (`guest_surcharge_treatment`).
3. **Payment link (Nomod) account** (type `card`) now holds guest money in transit like cash/crypto (mixed):
   each Nomod charge is allocated to its reservation at the gross the guest paid; the Nomod payout on 8981 is a
   transfer from Payment link to 8981. What stays on Payment link after all payouts = Nomod's fees (to be booked
   as bank charges, `processing_fee` variance → 6080, once Nomod's payout report gives them per payout).
4. **Discrepancies → Road to zero**: one card per open kind in working order (count, who acts — You /
   Accountant / System — and the next action), and a **Next step** button per row; a bank credit shows its most
   likely guest and the difference.
## Expense register, input VAT claim period, DTCM monthly upload (2026-12-19)

Asked by Mazen on 2026-12-19: a company expense register showing which VAT period each expense's VAT is claimed in
(including older eligible invoices), whether it was already filed so nothing is claimed twice, register numbers always
in chronological order, FTA-audit ready, usable for corporate tax; and a monthly DTCM upload (Aug–Nov 2026 waived,
December paid by card).

1. ⚠ **Input VAT claim period** (asked on a decision card; built on the recommended option, setting
   `input_vat_claim_rule`, default `fta_window`). The window opens in the period of the later of the invoice date and
   "Invoice received on", and covers that period and the next one (FTA: recover in the period the tax invoice is
   received, or the following period). On posting the VAT goes to the first open period in the window; returns before
   `vat_first_return_in_app` (2026-Q4) count as filed outside the system. Nothing open in the window = "needs a
   voluntary disclosure": kept out of Box 9, VAT stays in 1305. `any_later_open` allows any later open period with a
   warning; `posting_period` is the old behaviour.
2. **Ledger**: claim period = posting period → Dr 1300 as before. Otherwise Dr 1305 Input VAT – Awaiting claim at
   posting, and a `VATR` entry Dr 1300 / Cr 1305 dated the later of the claim period's first day and the posting date.
   Box 9 follows the claim, so it still ties to 1300. Other lines (reverse charge, zero-rated…) stay on the posting date.
   The expense itself stays on its invoice date (P&L, corporate tax).
3. **Changing a claim** (expense page or MCP `set_expense_vat_claim`): withdraw (reverse the VATR on its own date, or
   Dr 1305 / Cr 1300 on the posting date) then claim again. Late period, voluntary disclosure or "claimed outside this
   system" need a note. "Claimed outside" moves the VAT Dr 3900 Opening Balances / Cr 1305 (it was recovered before
   these books). Refused when the month to withdraw from is locked.
4. **[RULE] No double claim**: when a Gala return is filed every claim in it is stamped with the return
   (`vat_claim_return_id`); a claim in a filed return cannot move. A closed period can't be chosen. The duplicate
   invoice guard (same supplier/TRN + invoice no) is unchanged.
5. ⚠ **Register numbers** `PUR-000001…`: issued at posting under the gapless sequence, so numbers run in recording
   order (`registered_at`); reversed expenses keep theirs. The EXP ref stays as the draft id. Existing postings were
   numbered in posting order by the migration. The register page runs a numbering check (gaps, duplicates, order,
   posted without a number). Purchase numbering is internal: supplier invoice numbers are the supplier's.
6. **Six-month payment rule**: a claimed expense still unpaid six months after its invoice date is flagged (the input
   VAT must be repaid unless paid). Flag only; nothing is posted.
7. **Corporate tax**: `ct_treatment` per expense (deductible / client entertainment 50% / not deductible), CT year =
   invoice year. Register column and CSV only; no corporate tax is computed.
8. **Google Drive**: each expense can carry the bill's Drive link (`source_url`). The file itself must still be
   attached. Pulling a Drive folder automatically needs a Google service account on the server (not set up); until
   then bills can be booked from Drive through the MCP tools (`book_company_expense_from_upload` takes
   `received_on`, `source_url`, `ct_treatment`).
9. **DTCM monthly upload**: a month can be recorded as **waived by DTCM** with the notice (amount nil, posts nothing,
   status "Waived by DTCM"; one waiver per month). A payment can be **by card**: company card (a bank account of type
   Card) → Dr 2100 / Cr the card; the owner's personal card → Dr 2100 / Cr 3000 Owner Equity. Card payments post
   immediately and never wait for a bank line; reversing one reverses its entry. ⚠ Money collected from guests in a
   waived month stays in 2100: question `dtcm_waived_collected` is on the Accountant questions page.
10. ⚠ Accountant question `input_vat_late_claim`: voluntary disclosure always, or next-return adjustment when the
    error is AED 10,000 or less.

## Tax invoice: no "Issued by" line, guest-paid-to-zero waterfall (20 Dec 2026)

Asked by Mazen 20 Dec 2026 after Crest Visions reviewed the tax invoice.
1. **"Issued by Gala Guests … as disclosed agent" removed** from the guest invoice (payload `agent_statement` is now
   null and the PDF and document screen no longer print it). Supplier (landlord) name, address and TRN stay as before.
   Tax invoices already issued keep their stored PDF byte for byte (hash chain); only new documents change. Guest pro
   formas get a new version on their next sync because their content changed.
2. **Line items rechecked**: guest invoice lines (accommodation incl. discount column, extra fees, cleaning, Tourism
   Dirham / municipality with no VAT, VAT split) and the management fee line are unchanged; their totals already tie
   to total guest paid and to the fee calculation (tests).
3. **Settlement waterfall** (`SettlementWaterfall::fromFee`), printed on the management fee tax invoice / pro forma
   and shown on the document and reservation screens, as a running balance:
   guest paid (itemised) − channel host fee (% of guest paid) − payment processing − resolution = paid out to Gala
   Guests (checked against the channel's payout figure) − Tourism Dirham & municipality (DTCM) − cleaning (kept by
   Gala) − guest VAT (owner's VAT) − booking agent commission = gross rental revenue to share − management fee −
   owner rental share = **0.00**. Built only from the fee calculation, so nothing is recalculated and the fee rules
   are unchanged; the owner's share is the remainder, the same rule as the owner statement. OTA resolution lines are
   now listed in the fee inputs (only when present) so they show in the waterfall; still not in the fee base.
4. ⚠ The waterfall is on the management fee document (to the owner), not the guest invoice, so the guest-facing
   document does not show the owner/fee split. Change on request.
