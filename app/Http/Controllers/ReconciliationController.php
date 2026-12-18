<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\Discrepancy;
use App\Models\Landlord;
use App\Models\ReconciliationRun;
use App\Models\StatementImport;
use App\Services\Reconciliation\AuditPackBuilder;
use App\Services\Reconciliation\PayoutComparison;
use App\Services\Reconciliation\ReconciliationRunner;
use App\Services\Reconciliation\StatementImporter;
use App\Support\Dubai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReconciliationController extends Controller
{
    public function index(): View
    {
        return view('reconciliation.index', [
            'run' => ReconciliationRun::whereNotNull('finished_at')->with('triggeredBy')->latest('id')->first(),
            'checks' => ReconciliationRunner::CHECKS,
            'open' => Discrepancy::active()->selectRaw('check_code, COUNT(*) AS n')->groupBy('check_code')->pluck('n', 'check_code'),
            'blocking' => Discrepancy::active()->where('severity', Discrepancy::HIGH)->count(),
            'imports' => StatementImport::with(['channel', 'importedBy'])->withCount(['payoutLines', 'bankLines'])->latest('id')->limit(25)->get(),
            'channels' => Channel::orderBy('sort')->get(),
        ]);
    }

    /** Every reservation's payout side by side: Hostaway's figure, the channel's figure, and the difference explained. */
    public function payouts(Request $request, PayoutComparison $comparison): View
    {
        $filters = $request->validate([
            'channel_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(array_keys(PayoutComparison::LABELS))],
        ]);
        $all = $comparison->rows(['channel_id' => $filters['channel_id'] ?? null]);

        return view('reconciliation.payouts', [
            'rows' => isset($filters['status']) ? $all->where('status', $filters['status'])->values() : $all,
            'counts' => $all->countBy('status'),
            'totals' => ['expected' => $all->sum('expected'), 'received' => $all->sum(fn ($r) => $r['received'] ?? 0), 'channel_vat' => $all->where('status', PayoutComparison::CHANNEL_VAT)->sum('channel_vat')],
            'filters' => $filters,
            'channels' => Channel::orderBy('sort')->get(),
        ]);
    }

    public function run(Request $request, ReconciliationRunner $runner): RedirectResponse
    {
        $run = $runner->run($request->user());

        return back()->with('status', "All checks ran: {$run->raised} raised, {$run->cleared} cleared, {$run->active_after} open in total.");
    }

    public function importChannel(Request $request, StatementImporter $importer): RedirectResponse
    {
        $data = $request->validate([
            'channel_id' => ['required', 'integer', Rule::exists('channels', 'id')],
            'file' => ['required', 'file', 'max:10240', 'extensions:csv,txt'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['nullable', 'string', 'max:80'],
            'date_format' => ['nullable', Rule::in(['mdy'])],
        ]);

        $import = $importer->importChannelPayouts(Channel::findOrFail($data['channel_id']), $request->file('file'),
            ['columns' => array_filter($data['columns'] ?? []), 'date_format' => $data['date_format'] ?? null]);

        $matched = $import->payoutLines()->whereNotNull('reservation_id')->count();

        return redirect()->route('reconciliation.imports.show', $import)->with('status', "{$import->rows} lines imported, {$matched} matched to a reservation.");
    }

    public function importBank(Request $request, StatementImporter $importer): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,sta,mt940,940'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['nullable', 'string', 'max:80'],
            'date_format' => ['nullable', Rule::in(['mdy'])],
        ]);

        $import = $importer->importBank($request->file('file'), ['columns' => array_filter($data['columns'] ?? []), 'date_format' => $data['date_format'] ?? null]);
        $matched = $import->bankLines()->whereNotNull('match_type')->count();

        return redirect()->route('reconciliation.imports.show', $import)->with('status', "{$import->rows} bank movements imported, {$matched} matched.");
    }

    public function showImport(StatementImport $import): View
    {
        return view('reconciliation.import', [
            'import' => $import->load(['channel', 'importedBy']),
            'payoutLines' => $import->kind === StatementImport::CHANNEL_PAYOUT ? $import->payoutLines()->with(['reservation', 'journalEntry'])->get() : collect(),
            'bankLines' => $import->kind === StatementImport::BANK ? $import->bankLines()->get() : collect(),
        ]);
    }

    /** Post the matched payouts of a channel statement to the ledger (S4). */
    public function record(StatementImport $import, StatementImporter $importer): RedirectResponse
    {
        abort_unless($import->kind === StatementImport::CHANNEL_PAYOUT, 404);
        $result = $importer->recordInLedger($import);

        return back()->with('status', "{$result['recorded']} payout(s) recorded in the ledger."
            .($result['skipped'] ? ' Not recorded: '.implode(' ', array_slice($result['skipped'], 0, 5)).(count($result['skipped']) > 5 ? ' …' : '') : ''));
    }

    public function auditPackForm(): View
    {
        $lastMonth = Dubai::today()->subMonthNoOverflow();

        return view('reconciliation.audit-pack', [
            'landlords' => Landlord::orderBy('code')->get(),
            'from' => $lastMonth->startOfMonth()->toDateString(),
            'to' => $lastMonth->endOfMonth()->toDateString(),
        ]);
    }

    public function auditPack(Request $request, AuditPackBuilder $builder): BinaryFileResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'landlord_id' => ['nullable', 'integer', Rule::exists('landlords', 'id')],
        ]);

        $pack = $builder->build($data['from'], $data['to'], isset($data['landlord_id']) ? Landlord::findOrFail($data['landlord_id']) : null);

        AuditLog::record('audit_pack.exported', meta: ['from' => $data['from'], 'to' => $data['to'], 'landlord_id' => $data['landlord_id'] ?? null,
            'files' => $pack['files'], 'missing' => count($pack['missing']), 'sha256' => hash_file('sha256', Storage::disk('local')->path($pack['path']))]);

        return response()->download(Storage::disk('local')->path($pack['path']), $pack['name'], ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
