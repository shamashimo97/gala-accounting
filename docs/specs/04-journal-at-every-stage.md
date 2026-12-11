# Follow-up 4: a journal entry at every stage (mirrored landlord ↔ Gala ledgers)

Received 2026-12-11. Queued after the main build prompt. **Replaces and extends §3.4 (Ledgers)** and adds
checks to §7 (Reconciliation). Must be applied before the backfill runs (Phases 5, 7, 9).

> **Overridden in part by Follow-up 5** (`05-vat-fta-company-expenses.md`): there are no landlord or
> property-level expenses. **Stage S5 is deleted**, landlord ledgers carry no property expense accounts,
> and the worked example in section 3 drops the DEWA line. The fixture to build is:
> Client Money / Due from Gala Guests 2,006.00 → 1,660.34 → 1,360.34 → 1,300.34 → payout 1,300.34 → 0.00
> (Gala bank ends at 2,006.00 − 60.00 − 1,300.34 = 645.66; landlord receives 1,300.34).
> The text below is kept as received.

## 1. Principle

Every lifecycle stage of a reservation, expense or payout produces journal entries. Nothing changes state
silently. There are two books:

- **Gala Guests ledger:** the management company's own books. It holds client money as a liability to
  each landlord.
- **Landlord ledger:** one per landlord. It holds the landlord's revenue, costs, and a receivable from
  Gala Guests.

**[RULE] Mirror rule.** Every Gala entry that touches `Client Money – Landlord X` is posted in the same
database transaction as a paired entry in Landlord X's ledger that touches `Due from Gala Guests`, for
the same amount and in the opposite direction. Both entries share a `pair_id`, a `stage` and the source
reference.

Implement this in one `JournalPairService`. There is no way to post one side without the other.

**[RULE] Stages that don't move money** (booking, pro forma, statement) post to a **memorandum ledger**.
Memo entries never touch the trial balance, but they are numbered, dated and auditable, so every stage
leaves a trace. A memo entry is reversed automatically when its stage is superseded (pro forma → tax
invoice, or pro forma → voided).

## 2. Stage map

Configurable treatments are marked ⚙. **⚙ items need sign-off from Mazen and the tax agent before the backfill.**

| # | Stage | Trigger | Gala Guests ledger | Landlord ledger |
|---|---|---|---|---|
| S0 | Booking confirmed | Hostaway sync | Memo: expected booking (gross, channel) | Memo: expected booking |
| S1 | Pro forma issued | Pro forma generated | Memo: PF fee invoice no. + expected fee | Memo: PF guest invoice no. + expected revenue |
| S2 | Date of supply (check-in ⚙) | Scheduler | Dr OTA Receivable – {channel}<br>Cr Client Money – Landlord X | Dr Due from Gala Guests<br>Dr OTA Commission Expense<br>Cr Rental Revenue – {channel}<br>Cr Cleaning Fee Revenue ⚙<br>Cr Tourism Dirham / Govt Fees Payable<br>(Cr Output VAT, if the landlord is VAT-registered) |
| S3a | Guest tax invoice (day 14) | Conversion run | Memo: reverse S1, link tax invoice no. | Memo: reverse S1, link tax invoice no. (the amounts were already recognised at S2) |
| S3b | Management fee tax invoice (day 14) | Conversion run | Dr Client Money – Landlord X<br>Cr Management Fee Income<br>Cr Output VAT | Dr Management Fee Expense<br>Dr VAT on Mgmt Fee (input VAT if registered, otherwise cost)<br>Cr Due from Gala Guests |
| S3c | Cleaning recovery ⚙ | Conversion run | Dr Client Money – Landlord X<br>Cr Cleaning Recovery | Dr Cleaning Expense<br>Cr Due from Gala Guests |
| S3d | Tourism Dirham / govt fees transferred | Conversion run | Dr Client Money – Landlord X<br>Cr DTCM / Govt Fees Payable | Dr Tourism Dirham Payable<br>Cr Due from Gala Guests |
| S4 | OTA payout lands in bank | Bank/payout match | Dr Bank<br>Cr OTA Receivable – {channel}<br>(OTA shortfall/excess → Dr/Cr OTA Variance and a discrepancy) | Memo: funds received by agent (the claim on Gala is unchanged) |
| S5 | Expense booked & paid by Gala on behalf | Expense posted | Dr Client Money – Landlord X<br>Cr Bank (or Cr Supplier Payable if unpaid) | Dr {Expense category} (net)<br>Dr Input VAT (if registered, otherwise in cost)<br>Cr Due from Gala Guests |
| S6 | Govt fees remitted | Payment recorded | Dr DTCM / Govt Fees Payable<br>Cr Bank | Memo only |
| S7 | Owner statement finalised | Statement → final | Memo: statement no., closing balance snapshot, hash | Memo: same |
| S8 | Payout to landlord | Payout recorded | Dr Client Money – Landlord X<br>Cr Bank | Dr Bank / Cash Received<br>Cr Due from Gala Guests |
| S9 | Cancelled **before** date of supply | Sync | Memo: reverse S0/S1, PF voided | Memo: reverse S0/S1 |
| S10 | Cancelled/changed **after** S2 but **before** conversion | Sync | Reverse S2 (dated today), re-post at the corrected amounts | Same, mirrored |
| S11 | Credit note **after** conversion | Credit note issued | Reverse S3b/S3c/S3d in proportion, dated the credit note date | Same, mirrored. Revenue reversal of S2 in proportion |
| S12 | VAT return paid | Payment recorded | Dr Output VAT<br>Cr Input VAT / Bank | — (landlords file their own returns) |
| S13 | Manual adjustment | Accountant | Balanced manual journal, memo required, open period only. If it touches Client Money, the mirror is required | Mirror if paired |

**[RULE]** No entry is ever edited or deleted. Corrections are reversal plus re-post, dated in an open
period, linked to the original by `reverses_id`.

## 3. Worked example (a test fixture, must pass to the fil)

Urban Oasis 1007B, Airbnb, landlord not VAT-registered, fee 20% + VAT (exclusive), default fee basis,
cleaning retained by Gala ⚙, Gala pays DEWA on the landlord's behalf.

- Guest paid 2,360.00 = accommodation 2,000.00 + cleaning 300.00 + Tourism Dirham 60.00
- Airbnb host commission 354.00, so the payout is 2,006.00
- Fee base = 2,360 − 354 − 300 − 60 = 1,646.00. Fee 329.20 + VAT 16.46 = 345.66
- DEWA bill 450.00 (428.57 + VAT 21.43), paid by Gala

| Stage | Gala: Client Money – LL (Cr bal) | Landlord: Due from Gala (Dr bal) |
|---|---|---|
| S2 supply | 2,006.00 | 2,006.00 |
| S3b fee | 1,660.34 | 1,660.34 |
| S3c cleaning | 1,360.34 | 1,360.34 |
| S3d Tourism Dirham | 1,300.34 | 1,300.34 |
| S5 DEWA | 850.34 | 850.34 |
| S8 payout 850.34 | **0.00** | **0.00** |

End state:
- **Gala bank** +2,006.00 − 450.00 − 60.00 − 850.34 = **645.66**. This equals fee 345.66 + cleaning
  300.00, and Output VAT payable is 16.46.
- **Landlord P&L:** revenue 2,300.00 − OTA 354.00 − fee 345.66 − cleaning 300.00 − DEWA 450.00 =
  **850.34** received.

The test asserts each row, both balances, and the trial balance of both books after every stage.

## 4. Reconciliation additions (add to §7 of the main prompt)

Run these on every post and nightly:

1. **Mirror check:** for every landlord, at every posting timestamp, Gala `Client Money – LL X` credit
   balance == LL X `Due from Gala Guests` debit balance. Any difference is a **critical** discrepancy
   that blocks conversions, statements and payouts for that landlord until resolved.
2. **Pair completeness:** every `pair_id` has exactly two sides with equal and opposite amounts. There
   are no orphan entries.
3. **Stage completeness per reservation:**
   - a converted reservation must have S0 → S1 → S2 → S3a–d;
   - a paid-out month must have S4 for each reservation (or an open OTA-variance discrepancy);
   - a cancelled reservation must have its reversal stage.
   Missing stages are listed per reservation.
4. **Memo hygiene:** no open S1 memo older than its conversion date + 1 day; every voided pro forma has
   an S9 reversal.
5. **Statement tie-out:** the S7 snapshot closing balance == the ledger balance at period end == S8
   payouts + carried-forward balance.
6. **Gala-only checks:** OTA receivable ages (flag Expedia beyond 35 days, others beyond 10 days ⚙);
   DTCM payable cleared monthly; Output VAT ties to fee invoices.

## 5. UI & MCP

- **Reservation lifecycle view:** a horizontal stepper S0 → S8 with each stage showing a status dot, its
  date and its journal numbers. Clicking a stage opens both sides of the pair side by side
  (Gala | Landlord), with running balances.
- **Landlord ledger page:** a toggle between "Landlord books" and "Gala view of this landlord". The
  mirror check badge shows green ✓ or red with the difference.
- **Journals list:** filters for stage, pair_id, landlord, memo vs posted, and reversals.
- **MCP:** `get_reservation_lifecycle(id)`, `list_journals(stage, pair_id, landlord, memo)`,
  `mirror_check(landlord?, as_of?)`, `stage_completeness_report(range)`. Manual journals go through
  `post_manual_journal`, which enforces the mirror when Client Money is touched.

## 6. Backfill

The backfill from 2026-10-01 posts every stage in date order (S0 at booking date, S2 at the date of
supply, S3 at conversion date, S4 at the bank date, and so on), so that the historical books look exactly
as if the system had been live. Before committing, the dry-run report must show the mirror check passing
for every landlord on every day.
