<?php

namespace App\Services\Digest;

use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\McpActivity;
use App\Models\Statement;
use App\Models\SyncRun;
use App\Services\Bank\BankCycles;
use App\Services\Bank\BankReports;
use App\Services\Bank\ExpectedMovements;
use App\Services\Ledger\LedgerReports;
use App\Services\Vat\VatMonitor;
use App\Support\Dubai;
use App\Support\Money;
use Throwable;

/**
 * Phase 10: the morning email to the Owner and the accountants. What happened overnight and what needs a
 * person today, from the same sources as the Today page. Counts and references only: no guest data, no
 * bank account numbers, no amounts per landlord.
 */
class DailyDigest
{
    public function __construct(
        private VatMonitor $vat,
        private BankCycles $cycles,
        private LedgerReports $ledger,
    ) {}

    /** @return array{date: string, attention: int, sections: list<array{title: string, items: list<string>, url: ?string}>} */
    public function build(): array
    {
        $today = Dubai::today();
        $since = $today->subDay()->setTime(7, 0)->utc();
        $sections = [];

        // Overnight jobs.
        $runs = AuditLog::where('event', 'documents.conversion_run')->where('created_at', '>=', $since)->get();
        $converted = $runs->sum(fn ($r) => (int) ($r->meta['converted'] ?? 0));
        $sync = SyncRun::where('scope', 'window')->latest('id')->first();
        $overnight = [
            $converted.' booking(s) converted to tax invoices since yesterday morning.',
            $sync ? 'Last Hostaway sync: '.$sync->status.', '.Dubai::format($sync->started_at).'.' : 'Hostaway has never been synced.',
        ];
        if ($sync && $sync->status !== 'completed') {
            $overnight[] = 'The last Hostaway sync did not complete: '.mb_substr((string) $sync->error, 0, 200);
        }
        $sections[] = ['title' => 'Overnight', 'items' => $overnight, 'url' => route('conversions.index')];

        // Blocked conversions and data gaps.
        $due = Document::currentProForma()->where('type', DocumentType::ProFormaGuest)->whereDate('conversion_due_date', '<=', $today->toDateString())->count();
        $gaps = array_filter([
            $due ? "{$due} booking(s) are due for conversion but still on a pro forma (blocked)." : null,
            ($n = HostawayListing::unmapped()->count()) ? "{$n} Hostaway listing(s) are not mapped to a property." : null,
            ($n = FeeAgreement::whereNull('confirmed_at')->count()) ? "{$n} fee agreement(s) wait for confirmation." : null,
        ]);
        if ($gaps) {
            $sections[] = ['title' => 'Blocked', 'items' => array_values($gaps), 'url' => route('conversions.index')];
        }

        // Discrepancies.
        $open = Discrepancy::active()->get(['severity', 'type']);
        if ($open->isNotEmpty()) {
            $items = $open->groupBy('severity')->map(fn ($g, $sev) => $g->count().' '.$sev)->values()->implode(', ');
            $sections[] = ['title' => 'Discrepancies', 'items' => ["{$open->count()} open ({$items})."], 'url' => route('discrepancies.index')];
        }

        // Ledger integrity.
        $frozen = Landlord::orderBy('code')->get()->reject(fn (Landlord $l) => $this->ledger->mirror($l)['ok'])->pluck('code');
        if ($frozen->isNotEmpty()) {
            $sections[] = ['title' => 'Ledger', 'items' => ['Client money does not mirror the landlord ledger for: '.$frozen->implode(', ').'. Their postings are frozen.'], 'url' => route('ledger.index')];
        }

        // Bank.
        $bank = [];
        $dueCycles = $this->cycles->due();
        if ($dueCycles->isNotEmpty()) {
            $overdue = $dueCycles->where('overdue', true)->count();
            $bank[] = $dueCycles->count().' bank statement(s) to upload'.($overdue ? ", {$overdue} overdue" : '').'.';
        }
        try {
            app(ExpectedMovements::class)->sync();
            $missing = app(BankReports::class)->missingMoney();
            if ($missing->isNotEmpty()) {
                $bank[] = $missing->count().' expected receipt(s) are late, '.Money::format($missing->sum(fn ($m) => Money::fils($m->outstanding))).' in total.';
            }
        } catch (Throwable $e) {
            report($e);
        }
        if ($bank) {
            $sections[] = ['title' => 'Bank', 'items' => $bank, 'url' => route('bank.index')];
        }

        // VAT deadlines (30, 14, 7, 3 and 1 days before the 28th, then daily) and registration watch.
        $vat = array_map(fn ($r) => $r['entity_name'].': '.$r['message'], $this->vat->reminders());
        foreach ($this->vat->thresholdAlerts() as $alert) {
            $vat[] = $alert['code'].' ('.$alert['name'].') is near the VAT registration threshold.';
        }
        if ($vat) {
            $sections[] = ['title' => 'VAT', 'items' => $vat, 'url' => route('vat.index')];
        }

        // Owner statements for last month that are not final yet (from the 3rd of the month).
        if ((int) $today->format('j') >= 3) {
            $period = $today->subMonthNoOverflow()->format('Y-m');
            $final = Statement::where('period', $period)->whereIn('status', [Statement::FINAL, Statement::LOCKED])->count();
            $landlords = Landlord::where('status', 'active')->count();
            if ($final < $landlords) {
                $sections[] = ['title' => 'Statements', 'items' => [($landlords - $final)." owner statement(s) for {$period} are not final yet."], 'url' => route('statements.index', ['period' => $period])];
            }
        }

        // MCP.
        $calls = McpActivity::where('created_at', '>=', $since)->get(['outcome']);
        if ($calls->isNotEmpty()) {
            $problems = $calls->whereIn('outcome', ['error', 'denied'])->count();
            $sections[] = ['title' => 'AI assistant (MCP)', 'items' => [$calls->count().' call(s) since yesterday morning'.($problems ? ", {$problems} refused or failed" : '').'.'], 'url' => route('mcp-activity.index')];
        }

        $attention = collect($sections)->reject(fn ($s) => $s['title'] === 'Overnight' || $s['title'] === 'AI assistant (MCP)')->count();

        return ['date' => $today->toDateString(), 'attention' => $attention, 'sections' => $sections];
    }
}
