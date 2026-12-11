# Follow-up 2: MCP full control (Claude can run the entire system)

Received 2026-12-11. Queued after the main build prompt; **extends Section 10** (Phase 8).
Goal: anything a human can do in the UI, Claude can do through the MCP, including uploading supplier
invoices, OTA statements, bank statements, expenses, title deeds and every other document. The only
exceptions are the tamper-proofing guardrails in section 6.

> **Overridden in part by Follow-up 5** (`05-vat-fta-company-expenses.md`): the property-expense tools
> below (`book_expense` against a property, `split_expense`, disbursements) are replaced by the
> company-expense tools in Follow-up 5 §3, and Follow-up 5 §9 adds the VAT/FAF tools. Unlocking a filed
> quarter and editing a filed return join the forbidden list. The text below is kept as received.

## 1. Principle

Build the MCP as a thin layer over the same service classes the UI uses (no duplicated logic). Every UI
action gets an equivalent MCP tool with the same validation, the same ledger side effects and the same
audit trail (`source = mcp`, plus the token name). Write a **parity test** that fails if a controller
action has no MCP equivalent, unless it is on the forbidden list in section 6.

> Consequence for every phase before Phase 8: business logic lives in service classes, never in controllers.

## 2. Transport, auth, safety rails

- Streamable HTTP MCP endpoint at `/mcp`. Bearer tokens created in Settings → API tokens, each with scopes
  (`read`, `write:masterdata`, `write:documents`, `write:finance`, `admin`) and an optional IP allowlist.
- **Idempotency:** every write accepts an `idempotency_key`, so a retried call never double-posts an
  expense or a payout.
- **Two-step commit for anything financial:** the first call (`dry_run: true`, the default) returns a full
  preview and a `confirm_token` valid for 15 minutes. A second call with `confirm_token` commits. Covers
  conversions, statements, payouts, expenses over a threshold, imports and journal adjustments.
- Every tool returns structured JSON plus a one-line human summary, amounts in AED to 2 decimals, dates as
  ISO in Dubai time.
- Rate limiting, full request/response logging (secrets redacted), and an `mcp_activity` page in the UI.

## 3. File uploads (the core of "do everything")

1. `get_upload_url(filename, mime, size, purpose)` returns a short-lived signed PUT URL plus an
   `upload_id`. Purposes: `supplier_invoice`, `expense_receipt`, `ota_statement`, `bank_statement`,
   `title_deed`, `management_agreement`, `dtcm_permit`, `landlord_id`, `trade_licence`, `payout_proof`,
   `owner_correspondence`, `other`.
2. `upload_file_base64(filename, mime, content_base64, purpose)`: fallback for files up to 15 MB.
3. `attach_upload(upload_id, target_type, target_id)` links an upload to a landlord, property,
   reservation, expense, payout, statement or discrepancy.
4. Extraction: `extract_document(upload_id)` runs OCR/LLM extraction and returns proposed fields with
   confidence scores (supplier, TRN, invoice no., date, net, VAT, gross, property hint; or for a title
   deed: deed no., owner names, plot, unit, area). Nothing is saved until
   `apply_extraction(upload_id, fields, confirm_token)` is called.
5. Duplicate detection on every upload (file hash plus supplier + invoice no. + amount). The tool returns
   the existing record instead of creating a second one.
6. Accept PDF, JPG/PNG/HEIC, XLSX/CSV, and email `.eml` (attachments split out automatically).

## 4. Full tool catalogue

**Master data:** `list/get/upsert_landlord`, `merge_landlords`, `offboard_landlord`,
`list/get/upsert_property`, `set_property_status`, `set_invoice_address`, `list/upsert_fee_agreement`
(effective-dated), `list_channels`, `upsert_channel_mapping`, `list_unmapped_listings`, `map_listing`,
`unmap_listing`, `masterdata_completeness_report`, `bulk_import_masterdata(csv upload_id)`,
`list/upsert_supplier`.

**ShimyOps bridge** (ShimyOps already holds landlords, units, fee/revenue-share terms, title deeds and
POAs): `shimyops_preview_import` and `shimyops_import(confirm_token)`. Pull landlords, properties,
management arrangements and documents from ShimyOps through its API or MCP, show a diff against our
data, import on confirm. Never overwrite a locked or already-invoiced value without raising a discrepancy.

**Hostaway:** `hostaway_test_connection`, `hostaway_list_listings`,
`sync_hostaway(scope: all | listing | reservation | date_range)`, `get_reservation_snapshot_history`,
`rederive_breakdown`, `hostaway_sync_log`.

**Reservations:** `list_reservations` (filters: landlord, property, channel, status, date ranges, document
status), `get_reservation` (breakdown, snapshots, documents, ledger postings), `override_breakdown_line`
(needs a reason; creates a discrepancy record), `mark_reservation_internal_only`.

**Invoicing:** `list_documents`, `get_document`, `get_document_pdf`, `generate_proforma`,
`regenerate_proforma`, `void_proforma`, `conversion_preview(date)`, `run_conversion(confirm_token)`,
`issue_credit_note(invoice_id, reason, lines, confirm_token)`, `reissue_invoice_after_credit`,
`email_document(document_id, to)` (only to the landlord's email on file, unless the request names a
different address), `serial_registers(series)`, `conversion_calendar(range)`.

**Expenses & suppliers:** `book_expense` (with `upload_id`), `book_expense_from_upload` (extract, then
preview, then confirm, in one flow), `bulk_book_expenses` (several uploads in one confirm),
`update_expense` (only before its period locks), `split_expense` (across properties),
`mark_expense_paid`, `list_expenses`, `recurring_expense_rule` (e.g. monthly internet, DEWA estimates
flagged for true-up).

**Channel payouts & bank:** `import_channel_payout_file(upload_id, channel)` for Airbnb CSV, Booking.com
payout statement, Expedia remittance, Blueground and Travel Station statements, and Stripe export;
`import_bank_statement(upload_id)` (CSV/MT940/PDF); `auto_match`; `manual_match(lines…)`; `unmatch`;
`list_unmatched`.

**Statements & payouts:** `generate_owner_statement(landlord, month)`, `recalculate_statement`,
`finalise_statement`, `issue_statement_to_owner` (PDF + email),
`record_payout(amount, bank_ref, upload_id proof)`, `list_payouts`, `landlord_balance`.

**Ledgers:** `list_journals`, `get_journal`, `post_manual_journal` (balanced lines and a mandatory memo;
posted only with `confirm_token` and only in open periods), `reverse_journal`,
`trial_balance(entity, date)`, `ledger_balance(account, entity, range)`, `lock_period(entity, month)`.

**Reconciliation & audit:** `run_reconciliation(scope)`, `list_discrepancies`, `assign_discrepancy`,
`resolve_discrepancy(note)`, `accept_discrepancy(note)`, `serial_audit`, `verify_document_hash`,
`vat_summary(period)` (box-level figures for the VAT return), `generate_audit_pack(range, landlord?)`
(returns a download URL), `backfill_dry_run`, `backfill_commit(confirm_token)`.

**Reporting & search:** `global_search(query)`, `report(type, params)` (revenue by channel, fees by
landlord, occupancy-linked revenue, OTA cost analysis, expense by category, aged landlord balances),
`export_csv(any list tool + filters)`.

**System:** `whoami`, `get_settings`, `update_settings` (admin scope; the compliance switches change only
with `confirm_token` and are logged prominently), `scheduler_status`, `run_job(name)`,
`list_mcp_activity`.

## 5. MCP resources & prompts

- Resources: `gg://landlords/{id}`, `gg://properties/{id}`, `gg://documents/{id}.pdf`,
  `gg://statements/{landlord}/{yyyy-mm}`, `gg://registers/{series}.csv`, `gg://settings/compliance`.
- Prompts (ready-made workflows):
  - `daily_close`: sync, then pro formas, then conversion preview, then reconciliation, then a summary of blockers.
  - `month_end_close(month)`: statements, a tie-out check, issue to owners, payouts due, then a period lock proposal.
  - `onboard_landlord`: pull the title deed from Drive or ShimyOps, extract it, upsert the landlord and
    property, set the fee agreement, map the listing, then run the completeness check.
  - `process_inbox_invoices`: take a batch of supplier invoice uploads, extract them, match each to a
    property, preview, then confirm.
  - `vat_quarter_pack(quarter)`.

## 6. Guardrails (the only things Claude cannot do through the MCP)

These protect FTA audit integrity. They are not a limit on convenience.

- Delete or edit an issued tax invoice or credit note, or regenerate its PDF.
- Change, reset or reorder any serial counter.
- Unlock a locked period, or delete any posted journal (reversal only).
- Delete audit logs, snapshots or uploaded source documents (they can be archived, never destroyed).
- Change bank payout details of a landlord without a second human approval in the UI.

## 7. Seed facts from ShimyOps (as of 11 Dec 2026, to verify on import)

- Hostaway has 63 listings, and ShimyOps currently has 0 of them linked to properties. **Listing mapping
  is the first data job:** map by unit number (e.g. Hostaway "Urban Oasis 1007B" #419948 → ShimyOps
  property "Urban Oasis 1007B").
- Hostaway listing "Lovely 2BR Holiday Home" (#122458) is an internal log only. It must be flagged
  `internal_only` and never invoiced.
- ShimyOps holds 18 landlords. Most short-term units are under Haya P M G Leasing & Management of Self
  Owned Property L.L.C. Farzana Muhammad Fazil owns Urban Oasis 1007B and Marina Wharf II 201.
- ShimyOps stores short-term terms as "Revenue Share" (the owner's percentage: 95% on most HAYA units,
  80% on Urban Oasis 1007B), and long-term/commercial terms as "Management Fee 5%". The importer must
  convert a revenue share into our `fee_percent` (fee = 100% − owner share) and **flag every one for
  human confirmation**, because the 95% shares do not match the standard 18–20% management fee. Each
  property's correct fee, basis and VAT mode must be confirmed before backfill.

## 8. Acceptance

- The parity test passes: every UI action has an MCP tool or is on the forbidden list.
- End-to-end through a real MCP client: upload a supplier invoice PDF, extract it, book it to a property,
  and see it on that landlord's statement and in the ledger. Import an Airbnb payout CSV and auto-match
  it. Run a conversion with dry run then confirm. Issue a statement. Record a payout with proof.
  Generate an audit pack.
- Every forbidden operation is absent from the tool list. Calling the HTTP routes behind them directly
  with an MCP token returns 403.
