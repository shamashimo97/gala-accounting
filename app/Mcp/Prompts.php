<?php

namespace App\Mcp;

/** Ready-made workflows (MCP prompts), each a short script of tool calls with the stops that matter. */
final class Prompts
{
    private const PROMPTS = [
        'daily_close' => [
            'title' => 'Daily close',
            'description' => 'Sync, pro formas, conversion preview, reconciliation, then a summary of blockers.',
            'arguments' => [],
            'text' => "Run Gala Guests' daily close.\n1. sync_hostaway with scope date_range.\n2. run_job documents:proformas.\n3. run_conversion (preview only): list what would convert and every blocked booking with its reason.\n4. run_reconciliation, then list_discrepancies.\n5. list_unmatched_lines and list_bank_cycles for this month.\nEnd with a short summary: blockers first (what, why, who must act), then counts. Do not commit the conversion unless I say so.",
        ],
        'month_end_close' => [
            'title' => 'Month-end close',
            'description' => 'Statements, tie-out, issue to owners, payouts due, then a period lock proposal.',
            'arguments' => [['name' => 'month', 'description' => 'YYYY-MM', 'required' => true]],
            'text' => "Close {month} for Gala Guests.\n1. list_bank_cycles for {month}: every cycle must be locked (reconcile_cycle on any that is not, and tell me what blocks it).\n2. run_reconciliation; list blocking discrepancies.\n3. list_statements for {month}; for each landlord with activity, get_statement and check matches_ledger.\n4. Propose finalise_statement for each ready statement (previews only), and list payouts due from landlord_balance.\n5. trial_balance for Gala Guests at the month end.\n6. Propose lock_period for {month} (preview only).\nStop before any commit and give me the list to approve.",
        ],
        'onboard_landlord' => [
            'title' => 'Onboard a landlord',
            'description' => 'Title deed in, landlord and property set up, fee agreement, listing mapped, completeness checked.',
            'arguments' => [['name' => 'landlord_name', 'description' => 'Name as on the title deed', 'required' => true], ['name' => 'unit', 'description' => 'Building and unit', 'required' => false]],
            'text' => "Onboard {landlord_name} ({unit}).\n1. Upload the title deed (purpose title_deed) and run extract_document; show me the fields.\n2. upsert_landlord and upsert_property with the checked fields; attach_upload the deed to the property.\n3. upsert_fee_agreement with the management fee I give you (it stays unconfirmed until I confirm it in the app).\n4. list_listings unmapped_only and map_listing the right Hostaway listing.\n5. get_property and report anything still missing.",
        ],
        'process_inbox_invoices' => [
            'title' => 'Book supplier invoices',
            'description' => 'A batch of supplier invoice uploads: extract, check, preview, confirm.',
            'arguments' => [],
            'text' => "Book the supplier invoices I give you as Gala Guests company expenses.\nFor each file: upload_file_base64 (purpose supplier_invoice), extract_document, then propose the supplier, invoice number, date, lines with expense account and VAT treatment. Flag any input VAT without a valid supplier TRN as not recoverable. When I agree, bulk_book_company_expenses as drafts, then post_company_expense after my confirmation. Every write gets an idempotency_key.",
        ],
        'vat_quarter_pack' => [
            'title' => 'VAT quarter pack',
            'description' => 'Gala Guests\' VAT return for a quarter: figures, tie-out, readiness, FAF.',
            'arguments' => [['name' => 'quarter', 'description' => 'YYYY-Qn', 'required' => true]],
            'text' => "Prepare Gala Guests' VAT return for {quarter}.\n1. vat_summary entity gala: give me every box and the warnings.\n2. vat_tie_out: any failing check, with the documents behind it (vat_box_drilldown).\n3. generate_faf for the quarter's dates.\n4. If everything ties, propose mark_vat_reviewed and mark_vat_ready (preview).\nNothing goes to the FTA from here: I file on EmaraTax and then you record_vat_filing with the acknowledgment.",
        ],
        'bank_cycle_close' => [
            'title' => 'Close a bank cycle',
            'description' => 'Upload a statement, confirm matches, explain the rest, reconcile to zero, lock.',
            'arguments' => [['name' => 'account', 'description' => 'Bank account name or id', 'required' => true]],
            'text' => "Close the current bank cycle of {account}.\n1. upload_bank_statement with the file I give you; show the preview and problems; confirm_bank_statement when I agree.\n2. list_unmatched_lines queue review: propose confirm_suggested_matches.\n3. For each unmatched line: suggest_matches, then propose confirm_match with parts, variances (with a note each) or an explanation. Never put anything in suspense without telling me.\n4. reconcile_cycle; when every check passes, propose lock_cycle.",
        ],
    ];

    public function list(): array
    {
        return array_values(array_map(fn ($p, $name) => ['name' => $name, 'title' => $p['title'], 'description' => $p['description'], 'arguments' => $p['arguments']],
            self::PROMPTS, array_keys(self::PROMPTS)));
    }

    public function get(string $name, array $arguments): array
    {
        $prompt = self::PROMPTS[$name] ?? throw new JsonRpcError(-32602, "Unknown prompt: {$name}");
        $text = $prompt['text'];
        foreach ($prompt['arguments'] as $arg) {
            $value = (string) ($arguments[$arg['name']] ?? '');
            if ($arg['required'] && $value === '') {
                throw new JsonRpcError(-32602, "Missing argument: {$arg['name']}");
            }
            $text = str_replace('{'.$arg['name'].'}', $value ?: '—', $text);
        }

        return ['description' => $prompt['description'], 'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]]];
    }
}
