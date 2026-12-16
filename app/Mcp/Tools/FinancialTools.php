<?php

namespace App\Mcp\Tools;

use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Models\Account;
use App\Models\Document;
use App\Models\Landlord;
use App\Services\EInvoicing\EInvoicing;
use App\Services\EInvoicing\PintAe;
use App\Services\EInvoicing\PintAeBuilder;
use App\Services\Ledger\CompanyInsights;
use App\Services\Ledger\FinancialStatementExport;
use App\Services\Ledger\FinancialStatements;
use App\Support\Money;
use Illuminate\Support\Collection;

/** Financial statements, company insights and e-invoicing, for the MCP client. */
final class FinancialTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $period = [
            'preset' => S::enum(['ytd', 'this_month', 'last_month', 'this_quarter', 'last_quarter', 'last_year'], 'Default ytd'),
            'from' => S::date('Custom period start (overrides preset)'), 'to' => S::date('Custom period end'),
            'compare' => S::enum(array_keys(FinancialStatements::COMPARE), 'Default previous'),
        ];
        $resolve = function (array $a, string $default = 'previous') {
            $preset = isset($a['from']) || isset($a['to']) ? 'custom' : ($a['preset'] ?? null);

            return app(FinancialStatements::class)->period($preset, $a['from'] ?? null, $a['to'] ?? null, $a['compare'] ?? $default);
        };

        return [
            Tool::make('financial_statements', 'Profit and loss, balance sheet, cash flow (Gala only) and trial balance for Gala Guests or one landlord\'s books, with a comparative period. Amounts in AED.')
                ->can('view-financials')->covers('FinancialStatementController@index')
                ->args(['landlord_id' => S::int('A landlord\'s own books; leave out for Gala Guests')] + $period)
                ->handle(function (array $a) use ($resolve) {
                    $landlord = isset($a['landlord_id']) ? Landlord::findOrFail($a['landlord_id']) : null;
                    $pack = app(FinancialStatementExport::class)->pack($landlord ? Account::LANDLORD : Account::GALA, $landlord, $resolve($a));

                    return Result::ok(self::decimals(array_diff_key($pack, ['company' => 1, 'landlord' => 1])),
                        $pack['entity'].', '.$pack['period']['label'].': net '.Money::decimal($pack['pl']['totals']['net_profit'][0]).' AED.');
                }),

            Tool::make('company_insights', 'The owner\'s dashboard: revenue, management fees, expenses, profit and margin with comparative; cash and position; 12-month trend; expenses by category; profitability by owner and by unit.')
                ->can('view-insights')->covers('InsightsController@index')
                ->args($period)
                ->handle(fn (array $a) => Result::ok(self::decimals(app(CompanyInsights::class)->build($resolve($a, 'last_year'))), 'Company insights.')),

            Tool::make('einvoicing_status', 'UAE e-invoicing readiness: the mandate timeline, company problems, the ASP connection, and each recent fee invoice or credit note with its checks and exchange status.')
                ->can('view-financials')->covers('EInvoicingController@index')
                ->args(['limit' => S::int('Up to 200, default 50')])
                ->handle(function (array $a) {
                    $e = app(EInvoicing::class);
                    $docs = Document::query()->tax()->whereIn('type', ['tax_invoice_fee', 'credit_note_fee'])->orderByDesc('id')->limit(min(200, (int) ($a['limit'] ?? 50)))->get();

                    return Result::ok([
                        'timeline' => PintAe::timeline(), 'company_problems' => $e->companyProblems(),
                        'connector' => $e->connector()->name(), 'can_send' => $e->connector()->canSend(),
                        'documents' => $docs->map(fn (Document $d) => ['document_id' => $d->id, 'serial' => $d->serial, 'uuid' => PintAeBuilder::uuid($d), 'problems' => $e->documentProblems($d)]),
                    ], count($e->companyProblems()).' company problem(s).');
                }),

            Tool::make('einvoice_xml', 'The PINT AE UBL XML of one issued tax invoice or credit note.')
                ->can('view-financials')->covers('EInvoicingController@xml')
                ->args(['document_id!' => S::int()])
                ->handle(function (array $a) {
                    $document = Document::findOrFail($a['document_id']);

                    return Result::ok(['serial' => $document->serial, 'xml' => app(EInvoicing::class)->xml($document)], $document->serial.'.');
                }),

            Tool::make('submit_einvoice', 'Hand one issued fee invoice or credit note to the Accredited Service Provider (only when an ASP connector is set up).')
                ->scope('write')->can('issue-documents')->confirm()->covers('EInvoicingController@submit')
                ->args(['document_id!' => S::int()])
                ->handle(function (array $a) {
                    $submission = app(EInvoicing::class)->submit(Document::findOrFail($a['document_id']), auth()->user());

                    return Result::ok($submission, $submission->message ?? $submission->status);
                }),
        ];
    }

    /** Fils to decimal strings, recursively, for every key that holds money. */
    private static function decimals(mixed $value, ?string $key = null): mixed
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::decimals($v, is_string($k) ? $k : $key);
            }

            return $out;
        }
        $money = ['amount', 'compare', 'revenue', 'expenses', 'profit', 'fee', 'cleaning', 'gala_income', 'net_to_owner', 'channel_costs', 'expense_total',
            'debit', 'credit', 'opening_debit', 'opening_credit', 'closing_debit', 'closing_credit', 'suspense', 'bank', 'liability', 'own_cash', 'client_bank',
            'client_liability', 'ota_receivable', 'suppliers_payable', 'govt_fees_payable', 'vat_payable', 'net_profit', 'gross_profit', 'management_fees',
            'cleaning_recovery', 'direct', 'operating', 'operating_profit', 'other', 'assets', 'liabilities', 'equity', 'liabilities_and_equity', 'opening', 'closing', 'net', 'total'];

        return is_int($value) && $key !== null && in_array($key, $money, true) ? Money::decimal($value) : $value;
    }
}
