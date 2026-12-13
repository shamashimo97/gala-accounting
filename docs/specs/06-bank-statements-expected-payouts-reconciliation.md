# Gala Guests Accounting — Follow-up 6: Bank Statement Uploads, Expected Payouts & Reconciliation

Received 2026-12-13. Extends the reconciliation built in Phase 7a. Extend, do not rebuild.

## Goal

Add a **Bank** module where we upload bank statements **3 times a month** and the system:
1. Parses every bank line.
2. Auto-matches each line to an **expected** movement (OTA payout, direct guest payment, owner payout, supplier expense, DTCM, VAT, etc.).
3. Posts the bank-date journal stage (S4 for receipts, payout stage for owner transfers) only on a confirmed match.
4. Flags anything unexpected, missing, late, short-paid or over-paid.
5. Produces an audit-ready reconciliation per cycle, per month and per VAT quarter that ties bank balance = ledger balance to the fils.

## 1. Statement cycles

- Three cycles per month per bank account: **C1 = 1st–10th, C2 = 11th–20th, C3 = 21st–month end**. Make the boundaries a setting ⚙.
- Cycle status: `Awaiting upload → Uploaded → Parsed → Matching → Review → Reconciled → Locked`.
- Today page tile: "Bank cycles due" with overdue cycles (no upload within 3 days of cycle end ⚙) shown red.
- Calendar shows upload deadlines; send an in-app + email reminder on the cycle end date.
- A cycle can only be **Locked** when: opening balance = prior cycle closing balance, closing balance = statement closing balance, every line is matched/explained, and the mirror check passes for every landlord touched. Locked cycles are read-only; unlock = Owner role + reason, logged.
- Month lock (existing period locks) requires all three cycles Locked for every account.

## 2. Bank accounts

- `bank_accounts`: name, bank, IBAN (masked in UI, last 4 shown), currency (AED default, support multi-currency with rate at bank date), type: `operating` | `client_money` | `card` | `other`, opening balance as at 2026-10-01, GL account link.
- Client Money account lines can only match landlord-money movements (guest receipts, owner payouts); operating lines can only match Gala movements (fees, company expenses, VAT, salaries). Cross-account transfers are matched as a pair.

## 3. Upload & parsing

- Accept **PDF, CSV, XLSX, MT940/CAMT.053**. Drag-and-drop and via MCP.
- Per-bank parser profiles (column mapping, date format, debit/credit sign, description fields) saved and reusable; first upload from a new bank opens a mapping wizard. PDFs: text extraction first, AI extraction fallback, always show a side-by-side preview before committing.
- Validation before commit: statement opening balance equals last locked closing balance; sum of lines reconciles opening → closing; date range fits the cycle; duplicate detection (hash of date + amount + reference + running balance) so re-uploading an overlapping statement never creates duplicates.
- Store the original file immutably (hash + uploader + timestamp) and link it to every line for the FTA audit trail.

## 4. Expected movements register

Build `expected_movements` — everything we expect to hit the bank, generated automatically:

| Source | Expected entry | Expected date |
|---|---|---|
| Airbnb | Payout per reservation (or batched payout) net of host fee | ~1 day after check-in ⚙ |
| Booking.com | Payout per reservation / monthly batch (Payments by Booking) or commission invoice if hotel-collect | per channel setting ⚙ |
| Expedia | Bank transfer net of commission | ~30 days after checkout ⚙ |
| Direct / Stripe / card | Guest payment net of processor fees | per processor ⚙ |
| Owner payouts | Net payout per approved statement | statement payout date |
| Gala fee | Internal transfer client money → operating (if used) | after statement |
| Company expenses | Approved supplier bills | due date |
| DTCM / Tourism Dirham | Monthly remittance | per setting |
| VAT | FTA payment per return | 28th after quarter end |

- Each row: source, channel, reservation(s)/statement/bill IDs, landlord, gross, deductions (OTA commission, processor fee, withholding), **expected net**, currency, expected date, tolerance window, status: `Expected → Due → Overdue → Matched → Partially matched → Written off`.
- Pull expected net from Hostaway financial fields + channel payout reports. Allow uploading OTA payout reports (Airbnb CSV, Booking.com payout statement, Expedia remittance) to replace estimates with exact batch compositions.

## 5. Matching engine

Run automatically after each upload, in this order:
1. **Exact reference** (Airbnb payout ID, Expedia remittance no., Booking payout ref, invoice/statement no. in narrative).
2. **Batch match** — one bank credit to many reservations (OTA batch payouts) using the payout report composition; fall back to subset-sum within the date window.
3. **Amount + date window** (± tolerance days ⚙, ± AED 1 or 0.5% ⚙ for FX/rounding).
4. **Learned rules** — narrative patterns saved when a user confirms a match (e.g. "DEWA" → utilities supplier).
5. **AI suggestion** with confidence score; never auto-confirms below 95% ⚙.

- Confidence ≥ threshold → auto-matched, but still shown in Review until cycle lock.
- Variances are first-class: short payment, over payment, FX difference, bank charges, OTA adjustment/resolution, chargeback. Each variance must be explained with a category + note + optional attachment, and posts its own journal (e.g. bank charges → expense; OTA resolution → adjust landlord revenue with mirror entry).
- Unmatched bank lines → "Unexpected" queue: assign to existing expected item, create a new one (expense, owner contribution, refund, inter-account transfer, suspense), or split across several.
- Overdue expected items with no bank line → "Missing money" queue with ageing (flag Expedia > 35 days, others > 10 days, consistent with Follow-up 4).

## 6. Journals

- A confirmed match posts the bank-date stage with the **bank value date**, not the upload date.
- Every receipt on Client Money posts the Gala/landlord pair (mirror rule from Follow-up 4 stays enforced).
- Unmatching reverses the journal (never delete); fully audited.
- Suspense account allowed only within an open cycle; cycle cannot lock with suspense > 0.

## 7. Screens (Reconciliation group)

```
Reconciliation
  Bank cycles · Upload statement · Match review · Unexpected · Missing money · Expected payouts · Variances · Rules
```

- **Bank cycles:** grid of accounts × cycles for the month with status pills; KPI tiles: Matched %, Unexpected count, Missing money (AED), Variances (AED), Days since last upload.
- **Match review:** two-pane — bank lines left, suggested expected items right, confidence badge, one-click confirm, bulk confirm for ≥ threshold, keyboard shortcuts.
- **Expected payouts:** forecast by channel and week (next 30/60 days), received vs expected chart per month, channel-level DSO.
- **Reservation lifecycle view:** S4 stage shows the bank line, statement file and cycle.
- **Landlord page:** "Money received for this landlord" vs "expected", outstanding OTA receivables.

## 8. Reports

- Bank reconciliation statement per account per cycle/month (opening, receipts, payments, closing, statement vs ledger, unreconciled items = 0) — PDF + XLSX.
- Expected vs received per channel per month; ageing of OTA receivables.
- Income audit: every reservation in the period → expected net → received amount → bank line → variance → journal refs. Totals tie to output VAT on fee invoices and to the VAT summary.
- Include all of the above in the existing FTA audit pack export.

## 9. MCP tools (add to existing server)

- `upload_bank_statement(account, file, cycle?)` → preview, then `confirm_bank_statement(upload_id)`
- `list_bank_cycles(month?, account?)`, `get_cycle_status(cycle_id)`
- `list_unmatched_lines(cycle_id?)`, `list_expected_movements(status?, channel?, landlord?, range?)`
- `suggest_matches(line_id)`, `confirm_match(line_id, expected_ids[], variance?)`, `unmatch(line_id, reason)`
- `create_expected_from_line(line_id, type, …)`, `save_match_rule(pattern, target)`
- `reconcile_cycle(cycle_id)` (dry-run report), `lock_cycle(cycle_id)` — preview + confirm required; MCP can never unlock.
- `missing_money_report(as_of)`, `bank_reconciliation_report(account, period)`

## 10. Backfill

- Load opening balances at 2026-10-01 per account.
- Upload Oct, Nov, Dec statements cycle by cycle; matching runs against the backfilled expected register. Dry-run report per cycle must show 100% matched/explained and the mirror check passing before any cycle is locked.

## 11. Tests & done criteria

- Feature tests: duplicate upload, overlapping statements, OTA batch payout to many reservations, short-paid Expedia, FX variance, bank charges, unmatch/rematch reversal, cycle cannot lock with suspense or unexplained lines, client-money/operating segregation.
- Seed demo data covering all three channels and one full month of 3 cycles.
- Done = all three cycles for a month can be uploaded, matched, reconciled to zero difference, locked, and exported in the audit pack, with every bank line traceable to a reservation/statement/bill and its journals.

Work autonomously, commit in logical steps with clear messages, and finish with a short summary of migrations, routes, MCP tools added and any assumptions I need to confirm.
