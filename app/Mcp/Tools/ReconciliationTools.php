<?php

namespace App\Mcp\Tools;

use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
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
use App\Support\Money;
use Illuminate\Support\Facades\Storage;

/** The eight nightly checks, channel payout files, the older bank-file import, and the audit pack. */
final class ReconciliationTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $options = ['columns' => S::object([], 'Our field => the file\'s column header, when the file\'s headers are not recognised', open: true), 'date_format' => S::enum(['mdy'], 'Only for US-style month/day dates')];

        return [
            Tool::make('reconciliation_status', 'The last reconciliation run, open discrepancies per check, how many block conversion and period locks, and recent statement imports.')
                ->covers('ReconciliationController@index')
                ->handle(fn () => Result::ok([
                    'last_run' => ReconciliationRun::whereNotNull('finished_at')->latest('id')->first(),
                    'checks' => ReconciliationRunner::CHECKS,
                    'open_by_check' => Discrepancy::active()->selectRaw('check_code, COUNT(*) AS n')->groupBy('check_code')->pluck('n', 'check_code'),
                    'blocking' => Discrepancy::active()->where('severity', Discrepancy::HIGH)->count(),
                    'imports' => StatementImport::with('channel:id,name')->latest('id')->limit(25)->get(['id', 'kind', 'channel_id', 'bank_account_id', 'original_name', 'rows', 'status', 'created_at']),
                ], 'Reconciliation status.')),

            Tool::make('compare_channel_payouts', 'Each reservation from the books\' start side by side: what Hostaway says the channel owes, the channel\'s VAT on its own fees (Booking.com takes 5% VAT on the channel\'s own commission and payment fee out of the payout), what the channel\'s statement paid, the difference and the result (ties, channel_vat, short, over, not_paid, not_due).')
                ->covers('ReconciliationController@payouts')
                ->args(['channel_id' => S::int(), 'status' => S::enum(array_keys(PayoutComparison::LABELS))])
                ->handle(function (array $a) {
                    $rows = app(PayoutComparison::class)->rows(['channel_id' => $a['channel_id'] ?? null, 'status' => $a['status'] ?? null])->map(fn (array $r) => [
                        'reservation' => $r['reservation']->hostaway_reservation_id, 'code' => $r['code'], 'channel' => $r['channel'], 'guest' => $r['reservation']->guest_name,
                        'check_in' => $r['reservation']->check_in->format('Y-m-d'), 'check_out' => $r['reservation']->check_out->format('Y-m-d'), 'due' => $r['due'],
                        'expected' => Money::decimal($r['expected']), 'channel_vat' => Money::decimal($r['channel_vat']),
                        'received' => $r['received'] === null ? null : Money::decimal($r['received']), 'difference' => $r['difference'] === null ? null : Money::decimal($r['difference']),
                        'paid_on' => $r['paid_on'], 'payouts' => $r['payouts'], 'status' => $r['status'],
                    ]);

                    return Result::ok(['rows' => $rows, 'counts' => $rows->countBy('status')], "{$rows->count()} reservations compared.");
                }),

            Tool::make('run_reconciliation', 'Run the eight reconciliation checks now (they also run nightly at 04:00 Dubai). Raises and clears discrepancies.')
                ->scope('write:finance')->can('run-reconciliation')->ownTransactions()->covers('ReconciliationController@run')
                ->handle(function (array $a, Call $call) {
                    $run = app(ReconciliationRunner::class)->run($call->user);

                    return Result::ok($run, "All checks ran: {$run->raised} raised, {$run->cleared} cleared, {$run->active_after} open.");
                }),

            Tool::make('import_channel_payout_file', 'Import a channel\'s payout file (Airbnb CSV, Booking.com statement, Expedia remittance, Blueground, Travel Station, Stripe export) from an upload and match its lines to reservations. Nothing is posted until record_channel_payouts.')
                ->scope('write:finance')->can('import-statements')->covers('ReconciliationController@importChannel')
                ->args(['upload_id!' => S::string(), 'channel_id!' => S::int()] + $options)
                ->handle(function (array $a) {
                    $import = app(StatementImporter::class)->importChannelPayouts(Channel::findOrFail($a['channel_id']), app(Uploads::class)->find($a['upload_id'])->asUploadedFile(),
                        ['columns' => array_filter($a['columns'] ?? []), 'date_format' => $a['date_format'] ?? null]);
                    $matched = $import->payoutLines()->whereNotNull('reservation_id')->count();

                    return Result::ok($import, "{$import->rows} lines imported, {$matched} matched to a reservation.");
                }),

            Tool::make('import_bank_statement', 'The older bank-file import (CSV or MT940) for lines with no bank account; prefer upload_bank_statement, which puts the lines into a bank account\'s cycles.')
                ->scope('write:finance')->can('import-statements')->covers('ReconciliationController@importBank')
                ->args(['upload_id!' => S::string()] + $options)
                ->handle(function (array $a) {
                    $import = app(StatementImporter::class)->importBank(app(Uploads::class)->find($a['upload_id'])->asUploadedFile(),
                        ['columns' => array_filter($a['columns'] ?? []), 'date_format' => $a['date_format'] ?? null]);
                    $matched = $import->bankLines()->whereNotNull('match_type')->count();

                    return Result::ok($import, "{$import->rows} bank movements imported, {$matched} matched.");
                }),

            Tool::make('get_statement_import', 'One imported channel payout or bank file with its lines and what each matched.')
                ->covers('ReconciliationController@showImport')
                ->args(['import_id!' => S::int()])
                ->handle(function (array $a) {
                    $import = StatementImport::with('channel:id,name')->findOrFail($a['import_id']);

                    return Result::ok([
                        'import' => $import,
                        'payout_lines' => $import->kind === StatementImport::CHANNEL_PAYOUT ? $import->payoutLines()->with('reservation:id,hostaway_reservation_id')->get() : [],
                        'bank_lines' => $import->kind === StatementImport::BANK ? $import->bankLines()->get() : [],
                    ], "{$import->original_name}.");
                }),

            Tool::make('record_channel_payouts', 'Post the matched lines of a channel payout import to the ledger (S4). Lines already recorded or unmatched are skipped and listed.')
                ->scope('write:finance')->can('record-payouts')->confirm()->covers('ReconciliationController@record')
                ->args(['import_id!' => S::int()])
                ->handle(function (array $a) {
                    $import = StatementImport::findOrFail($a['import_id']);
                    if ($import->kind !== StatementImport::CHANNEL_PAYOUT) {
                        throw new ToolError('This import is not a channel payout file.');
                    }
                    $result = app(StatementImporter::class)->recordInLedger($import);

                    return Result::ok($result, "{$result['recorded']} payout(s) recorded".($result['skipped'] ? ', '.count($result['skipped']).' skipped.' : '.'));
                }),

            Tool::make('generate_audit_pack', 'The one-click audit pack for a date range (optionally one landlord): registers, PDFs, ledgers, statements, VAT returns, bank reconciliation reports. Returns a download link valid 30 minutes.')
                ->scope('read')->can('export-audit-pack')->covers('ReconciliationController@auditPack')
                ->args(['from!' => S::date(), 'to!' => S::date(), 'landlord_id' => S::int()])
                ->handle(function (array $a) {
                    if ($a['to'] < $a['from']) {
                        throw new ToolError('to must be on or after from.');
                    }
                    $landlord = isset($a['landlord_id']) ? Landlord::findOrFail($a['landlord_id']) : null;
                    $pack = app(AuditPackBuilder::class)->build($a['from'], $a['to'], $landlord);
                    $path = Storage::disk('local')->path($pack['path']);
                    AuditLog::record('audit_pack.exported', meta: ['from' => $a['from'], 'to' => $a['to'], 'landlord_id' => $landlord?->id,
                        'files' => $pack['files'], 'missing' => count($pack['missing']), 'sha256' => hash_file('sha256', $path)]);
                    $link = app(Uploads::class)->offer($path, $pack['name'], move: true);

                    return Result::ok($link + ['files' => $pack['files'], 'missing' => $pack['missing']], "Audit pack {$pack['name']} ready ({$pack['files']} files).");
                }),
        ];
    }
}
