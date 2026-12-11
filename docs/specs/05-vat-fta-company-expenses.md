# Follow-up 5: VAT summaries, FTA-ready VAT201 + Audit File, company expenses only

Received 2026-12-11. Queued after Follow-up 4. **It narrows the scope** of the earlier prompts and adds
the VAT/FTA layer. **Where it conflicts with an earlier prompt, this one wins.**

## 1. Scope correction (overrides earlier prompts)

This software is **Gala Guests' accounting system**. It covers:
1. Gala Guests as a company: its own invoicing (management fees), its own **company-level expenses**, its
   ledger, and its VAT return.
2. **Disclosed-agent invoicing** for landlords (guest invoices issued in the landlord's name), plus the
   landlord ledgers and client-money mirror needed for that.
3. **VAT summaries** for Gala Guests, and for landlords who are VAT-registered.

**Removed from scope:**
- **No landlord or property-level expenses.** Delete the property expense booking from the main prompt §6
  and stage S5 in Follow-up 4, and remove any property expense category from landlord ledgers.
- Owner statements show reservations, OTA charges, govt fees, management fee and net owner share only.
  Payout = owner share.
- The property-expenses MCP tools in Follow-up 2 (`book_expense` against a property, `split_expense`
  across properties, disbursements) are replaced by company-expense tools (§3).

If an expense is ever paid for a landlord, it is handled outside this system. The Follow-up 4 worked
example drops the DEWA line: Client Money and Due from Gala Guests both step
2,006.00 → 1,660.34 → 1,360.34 → 1,300.34 → payout 1,300.34 → 0.00. Update that test fixture.

## 2. VAT periods

- **Gala Guests:** quarterly. Q1 Jan–Mar, Q2 Apr–Jun, Q3 Jul–Sep, Q4 Oct–Dec.
- Return **and payment** due by the **28th day after the quarter ends**: 28 Apr, 28 Jul, 28 Oct, 28 Jan.
  Store this in settings (`vat_period = quarterly`, `stagger = jan_mar`) so it can change if the FTA
  reassigns the stagger.
- **VAT-registered landlords:** each landlord has their own TRN, period type (quarterly or monthly) and
  stagger, which may differ from Gala's. Store these per landlord.
- **[RULE]** A transaction falls into the VAT period of its **tax point**. For tax invoices that means
  the invoice/conversion date under the current setting, which follows `date_of_supply_rule`. Example: a
  check-in on 20 Mar converts on 3 Apr, so it falls in Q2 unless the rule says otherwise. The VAT summary
  shows every item whose stay is in one quarter but whose tax point is in another, so this is visible.

## 3. Gala Guests company expenses (new module)

- **Fields:** supplier (from the Suppliers master: name, country/emirate, TRN, address), supplier invoice
  no. and date, our internal ID, line items (description, net AED, VAT rate, VAT AED, **VAT treatment**),
  currency + FX rate if not AED, category, cost centre (optional: Operations / Marketing / Software /
  Office / Staff / Cleaning / Maintenance-own-assets), payment status, payment account, and attachment
  (**mandatory**).
- **VAT treatment per line:** `standard_recoverable`, `standard_non_recoverable` (blocked input tax, e.g.
  entertainment, certain employee costs, motor vehicles available for private use; keep the list
  editable), `zero_rated`, `exempt`, `out_of_scope`, `reverse_charge_import_services`, `import_goods`.
- **Reverse charge:** for services bought from abroad (e.g. foreign software subscriptions), auto-post
  output VAT and input VAT at 5% (self-accounting) and route the line to Boxes 3 and 10.
- **⚙ Flag for the tax agent:** OTA host commissions (Airbnb, Booking.com, Expedia) are often billed from
  foreign entities. Decide whether the commission is a service to Gala (reverse charge on Gala's return)
  or to the landlord (on the landlord's side). Make this a per-channel setting and do not hard-code it.
- **Flow:** upload, then OCR/LLM extraction, then preview with a suggested VAT treatment, then confirm,
  then post. Postings: Dr Expense (net), Dr Input VAT (recoverable part), Cr Bank/Payable. A
  non-recoverable VAT part goes to the expense account.
- **Duplicate guard:** same supplier TRN + invoice no. is blocked. An input VAT claim without a valid tax
  invoice (supplier TRN present, VAT shown) is flagged as not recoverable.
- **Recurring expenses:** rules for repeating bills (rent, internet, software) create a draft each
  period, and the draft still needs the actual invoice attached before posting.
- **MCP:** `book_company_expense`, `book_company_expense_from_upload`, `bulk_book_company_expenses`,
  `list_company_expenses`, `upsert_supplier`, `recurring_expense_rule`, all with dry-run → confirm.

## 4. Tax codes (single source of truth)

Every invoice line, credit note line, expense line and VAT journal carries a `tax_code`. That code maps
to both a **VAT201 box** and an **FAF tax code**, so the return and the audit file always agree.

| Internal code | Meaning | VAT201 box | FAF code* |
|---|---|---|---|
| SR-DXB | Standard-rated supply, Dubai | 1b (+ adj. col.) | SR |
| SR-{emirate} | Standard-rated supply, other emirate | 1a/1c–1g | SR |
| ZR | Zero-rated supply | 4 | ZR |
| EX | Exempt supply | 5 | EX |
| OS | Out of scope | not reported | OA |
| RC-OUT | Reverse charge (notional output) | 3 | RC |
| P-SR | Standard-rated purchase, recoverable | 9 | SR |
| P-SR-NR | Standard-rated purchase, non-recoverable | 9 amount only, 0 recoverable | SR |
| P-RC | Reverse-charge purchase (input) | 10 | RC |
| P-IMG | Imported goods | 6 / 10 | IM |
| P-ZR / P-EX / P-OS | Purchases zero / exempt / out of scope | not in box 9 | ZR / EX / OA |

*Verify the FAF codes against the FTA's current FAF user guide before go-live, and keep them in an
editable table.

- Gala's management-fee invoices = **SR-DXB** (Gala's establishment is in Dubai).
- Landlord guest invoices = SR-DXB if the landlord is VAT-registered (the property is in Dubai),
  otherwise no VAT code (not on any return).
- Credit notes reduce the box of the original line **in the period the credit note is issued**.

## 5. VAT summary A: Gala Guests (VAT201-shaped)

Build `/vat/gala/{year}-Q{n}` with exactly the VAT201 layout.

**VAT on sales and all other outputs.** Columns: Amount (AED) | VAT amount (AED) | Adjustment (AED)
- 1a–1g Standard-rated supplies per emirate (Abu Dhabi, Dubai, Sharjah, Ajman, Umm Al Quwain, Ras Al Khaimah, Fujairah)
- 2 Tax refunds provided to tourists (not applicable, 0)
- 3 Supplies subject to reverse charge
- 4 Zero-rated supplies
- 5 Exempt supplies
- 6 Goods imported into the UAE
- 7 Adjustments to goods imported
- 8 Totals

**VAT on expenses and all other inputs.** Columns: Amount (AED) | Recoverable VAT (AED) | Adjustment (AED)
- 9 Standard-rated expenses
- 10 Supplies subject to reverse charge
- 11 Totals

**Net VAT due**
- 12 Total value of due tax for the period
- 13 Total value of recoverable tax for the period
- 14 Payable tax (or excess recoverable) for the period
- 15 Refund request? (Y/N)
- Additional reporting: Profit Margin Scheme used? (N)

**Behaviour**
- Every box is **clickable down to the transactions** (invoice/expense lines with their tax code), then
  to the source document, then to the journal.
- **Adjustment column:** bad-debt relief, input tax apportionment wash-ups, corrections of prior-period
  errors. Each adjustment is a manual entry with a mandatory note and an attachment.
- **Tie-out checks (block "Ready to file" if any fail):**
  - Box 1 VAT = Output VAT ledger movement for the quarter.
  - Box 9 recoverable = Input VAT ledger movement.
  - Box 14 = the VAT control account balance change.
  - Every tax invoice in the quarter's serial range is included exactly once.
  - No posted line lacks a tax code.
- **Status flow:** `draft → reviewed → ready_to_file → filed → paid`, each step recorded with user and
  timestamp. `filed` requires the FTA submission reference number and the acknowledgment PDF upload.
  `paid` requires the payment reference.
- Filing **locks the quarter** (period lock). Later errors are corrected through the next return's
  adjustment column, or through a voluntary disclosure when the FTA's rules require one. Keep a
  `correction_route` field on each correction.
- **Deadline reminders:** on the Today page and in the daily digest at 30, 14, 7, 3 and 1 days before the 28th.

## 6. VAT summary B: VAT-registered landlords

Build `/vat/landlords/{landlord}/{period}`, using each landlord's own period and stagger:
- **Outputs:** guest tax invoices issued in the landlord's name (Box 1b Dubai; credit notes netted), from
  the disclosed-agent stream.
- **Inputs:** Gala's management-fee VAT charged to the landlord (Box 9), plus OTA commission VAT /
  reverse charge if the per-channel setting assigns it to the landlord.
- The same VAT201 layout and drill-downs as Gala's, a **"Landlord VAT pack"** export (PDF summary, CSV
  line listing, copies of the invoices), and an emailed hand-off to the landlord or their accountant.
- **Gala does not file returns for landlords** unless it is appointed as their tax agent. Add a
  per-landlord flag `gala_files_return` (default off) that unlocks the same filing workflow as §7.
- **Threshold monitor for non-registered landlords:** rolling 12-month and forward-looking 30-day taxable
  supplies (from guest invoices) against the mandatory registration threshold (AED 375,000) and the
  voluntary threshold (AED 187,500). Keep both editable in settings. Alert Gala at 80% and 100%.
  Registering is the landlord's decision and action.

## 7. FTA filing design (auto-file ready)

The goal is to file without relying on an accountant, while a human stays in control of submission and payment.

1. **Return payload:** generate a `vat201.json` matching the box structure in §5 (box ID, amount, VAT,
   adjustment), plus a printable PDF laid out like the FTA form, and keep both with the return record.
2. **FTA Audit File (FAF):** one CSV with the seven FTA tables, generated for any date range, to be
   handed over when the FTA requests it.
   - **Company Information:** TaxablePersonNameEn, TaxablePersonNameAr, TRN, TaxAgencyName, TAN,
     TaxAgentName, TAAN, PeriodStart, PeriodEnd, FAFCreationDate, ProductVersion, FAFVersion
   - **Purchase Listing:** SupplierName, SupplierCountry (emirate if UAE), SupplierTRN, InvoiceDate,
     InvoiceNo, PermitNo, TransactionID, LineNo, ProductDescription, PurchaseValueAED, VATValueAED,
     TaxCode, FCYCode, PurchaseFCY, VATFCY
   - **Purchase Listing Total:** PurchaseTotalAED, VATTotalAED, TransactionCountTotal
   - **Supply Listing:** CustomerName, CustomerCountry (emirate if UAE), CustomerTRN, InvoiceDate,
     InvoiceNo, TransactionID, LineNo, ProductDescription, SupplyValueAED, VATValueAED, TaxCode, Country,
     FCYCode, SupplyFCY, VATFCY
   - **Supply Listing Total:** SupplyTotalAED, VATTotalAED, TransactionCountTotal
   - **General Ledger:** TransactionDate, AccountID, AccountName, TransactionDescription, Name,
     TransactionID, SourceDocumentID, SourceType, Debit, Credit, Balance
   - **GL Total:** TotalDebit, TotalCredit, TransactionCountTotal, GLTCurrency (AED)

   Implementation rules:
   - Follow RFC 4180. Replace commas inside text fields with semicolons.
   - Generate **one FAF per taxable person**: Gala Guests (its own supplies, purchases and GL), and
     separately for any VAT-registered landlord (their supplies issued by Gala as agent, plus their
     sub-ledger) when requested.
   - **Validator:** totals equal the sums of lines, the GL balances, every TaxCode is valid, every UAE
     counterparty with a TRN has a 15-digit TRN, and no landlord phone/email or guest contact details
     appear anywhere (customer name only).
3. **EmaraTax submission assistant:** EmaraTax has no public filing API. Build a guided "File on
   EmaraTax" screen showing each VAT201 box value with a copy button in the order the portal asks for them.
   - The MCP exposes `vat_return_payload(entity, period)`, so Claude (through Claude in Chrome) can fill
     the EmaraTax VAT201 form field by field and **stop before Submit**, for Mazen to review and submit.
     Payment is always done by a human.
   - After submission, upload the acknowledgment through
     `record_vat_filing(period, fta_reference, ack upload_id)`.
4. **E-invoicing readiness:** keep every tax invoice and credit note exportable as structured
   UBL/PINT-AE data (main prompt §4.2), so that once Gala's e-invoicing phase applies, invoices go out
   through an Accredited Service Provider and the VAT summary reconciles against the ASP-reported data.

## 8. Ledger additions (Gala chart of accounts)

- Output VAT – Standard rated
- Output VAT – Reverse charge
- Input VAT – Recoverable
- Input VAT – Reverse charge
- VAT Control / Payable to FTA
- VAT Refundable
- Company expense accounts by category
- Suppliers Payable

On filing, an entry closes the quarter's Output VAT and Input VAT into VAT Control. On payment:
Dr VAT Control, Cr Bank.

## 9. MCP additions

`vat_summary(entity: gala | landlord_id, period)`, `vat_box_drilldown(entity, period, box)`,
`vat_tie_out(entity, period)`, `vat_return_payload(entity, period)`, `mark_vat_reviewed`,
`mark_vat_ready(confirm_token)`, `record_vat_filing(period, fta_reference, upload_id)`,
`record_vat_payment(period, bank_ref, upload_id)`, `generate_faf(entity, from, to)`,
`validate_faf(upload_id or generated id)`, `landlord_vat_pack(landlord, period)`,
`vat_threshold_monitor()`, `vat_deadlines()`.

**Not exposed:** unlocking a filed quarter, or editing a filed return.

## 10. Acceptance

- **Fixture quarter:**
  - 40 fee invoices, including 2 credit notes;
  - 15 company expenses: standard recoverable, non-recoverable, reverse-charge foreign software, and one zero-rated;
  - 1 conversion that crosses the quarter boundary;
  - 1 VAT-registered landlord.
- **Expected results:**
  - VAT201 boxes 1b, 3, 9, 10 and 12–14 match hand-calculated values to the fil;
  - the tie-out passes;
  - the FAF validates and its supply/purchase totals equal Boxes 1b and 9;
  - the landlord's pack shows his outputs and the fee VAT as his input.
- Filing a quarter locks it.
- The deadline reminders fire on the right dates.
