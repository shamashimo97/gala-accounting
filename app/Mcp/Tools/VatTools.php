<?php

namespace App\Mcp\Tools;

use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\AuditLog;
use App\Models\Landlord;
use App\Models\VatAdjustment;
use App\Models\VatReturn;
use App\Services\Vat\FafGenerator;
use App\Services\Vat\FafValidator;
use App\Services\Vat\LandlordVatPack;
use App\Services\Vat\VatFilingService;
use App\Services\Vat\VatMonitor;
use App\Services\Vat\VatReturnBuilder;
use Illuminate\Support\Facades\Storage;

/**
 * Follow-up 5 §9: VAT returns. Nothing is ever sent to the FTA: a person files on EmaraTax and the
 * filing is recorded here. A filed return cannot be reopened or edited, here or anywhere.
 */
final class VatTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $entity = S::string('"gala" or a landlord id', 12);
        $period = S::string('Quarter as YYYY-Qn (e.g. 2026-Q4), or YYYY-MM for a landlord filing monthly', 7);

        return [
            Tool::make('vat_deadlines', 'Upcoming and overdue VAT returns and payments, with reminders, and the filed returns.')
                ->covers('VatController@index')
                ->handle(fn () => Result::ok([
                    'deadlines' => app(VatMonitor::class)->deadlines(),
                    'reminders' => app(VatMonitor::class)->reminders(),
                    'filed' => VatReturn::with('landlord:id,code')->whereIn('status', [VatReturn::FILED, VatReturn::PAID])->orderByDesc('to_date')->limit(20)->get(),
                ], 'VAT deadlines.')),

            Tool::make('vat_threshold_monitor', 'Landlords who are not VAT-registered, measured against the registration thresholds (last 12 months and next 30 days).')
                ->handle(fn () => Result::ok(['thresholds' => app(VatMonitor::class)->thresholds(), 'alerts' => app(VatMonitor::class)->thresholdAlerts()], 'Registration watch.')),

            Tool::make('vat_summary', 'A VAT201-shaped return for Gala Guests or a VAT-registered landlord: every box, totals, adjustments, warnings, and the ledger tie-out.')
                ->covers('VatController@gala', 'VatController@landlord', 'VatController@export', 'VatController@landlordExport')
                ->args(['entity!' => $entity, 'period!' => $period])
                ->handle(function (array $a) {
                    $return = self::build($a['entity'], $a['period']);
                    unset($return['items'], $return['not_reported']);

                    return Result::ok($return, "{$return['label']}: Box 14 ".($return['totals']['14']['vat'] ?? '?').'; tie-out '.($return['ok'] ? 'passes' : 'FAILS').'.');
                }),

            Tool::make('vat_box_drilldown', 'The documents and lines behind one box of a return ("not-reported" for lines on no box).')
                ->covers('VatController@box', 'VatController@landlordBox')
                ->args(['entity!' => $entity, 'period!' => $period, 'box!' => S::string('e.g. 1a, 9, 10, not-reported', 14)])
                ->handle(function (array $a) {
                    $return = self::build($a['entity'], $a['period']);
                    $items = $a['box'] === 'not-reported' ? $return['not_reported'] : ($return['items'][$a['box']] ?? throw new ToolError("No box {$a['box']}."));

                    return Result::ok($items, count($items)." item(s) in box {$a['box']}.");
                }),

            Tool::make('vat_tie_out', 'Only the tie-out checks of a return (each box against the ledger, serial ranges, tax codes).')
                ->args(['entity!' => $entity, 'period!' => $period])
                ->handle(function (array $a) {
                    $return = self::build($a['entity'], $a['period']);

                    return Result::ok(['ok' => $return['ok'], 'checks' => $return['tie_out']], $return['ok'] ? 'Every check passes.' : 'Some checks fail.');
                }),

            Tool::make('vat_return_payload', 'The filing record of a return (status, who reviewed, figures hash) and the figures in the EmaraTax order, ready to type in. Also the stored vat201.json once filed.')
                ->can('manage-vat')->covers('VatController@assistant', 'VatController@landlordAssistant')
                ->args(['entity!' => $entity, 'period!' => $period])
                ->handle(function (array $a) {
                    $record = self::record($a['entity'], $a['period']);

                    return Result::ok(['return' => $record->load('adjustments'), 'figures' => app(VatFilingService::class)->figures($record)], "Return {$record->period}: {$record->status}.");
                }),

            Tool::make('mark_vat_reviewed', 'Mark a draft return as reviewed.')
                ->scope('write:finance')->can('manage-vat')->covers('VatController@advance')
                ->args(['entity!' => $entity, 'period!' => $period])
                ->handle(fn (array $a, Call $call) => Result::ok(app(VatFilingService::class)->markReviewed(self::record($a['entity'], $a['period']), $call->user), 'Marked as reviewed.')),

            Tool::make('mark_vat_ready', 'Mark a reviewed return ready to file: the period has ended, the TRN is valid and every tie-out check passes. The figures are fingerprinted; any later change sends it back to draft.')
                ->scope('write:finance')->can('manage-vat')->confirm()
                ->args(['entity!' => $entity, 'period!' => $period])
                ->handle(fn (array $a, Call $call) => Result::ok(app(VatFilingService::class)->markReady(self::record($a['entity'], $a['period']), $call->user), 'Ready to file. File it on EmaraTax, then record the filing.')),

            Tool::make('reopen_vat_return', 'Send a reviewed or ready return back to draft. A filed return can never be reopened.')
                ->scope('write:finance')->can('manage-vat')
                ->args(['entity!' => $entity, 'period!' => $period])
                ->handle(fn (array $a) => Result::ok(app(VatFilingService::class)->reopen(self::record($a['entity'], $a['period'])), 'Back in draft.')),

            Tool::make('record_vat_filing', 'Record that a person filed the return on EmaraTax: the FTA reference and the acknowledgment PDF (upload_id). Locks the quarter and posts the closing entry.')
                ->scope('write:finance')->can('manage-vat')->confirm()
                ->args(['entity!' => $entity, 'period!' => $period, 'fta_reference!' => S::string('', 60), 'filed_on!' => S::date(), 'upload_id!' => S::string('The acknowledgment'), 'refund_requested' => S::bool()])
                ->handle(function (array $a, Call $call) {
                    $record = self::record($a['entity'], $a['period']);
                    $file = app(Uploads::class)->find($a['upload_id'])->asUploadedFile();
                    $filed = app(VatFilingService::class)->recordFiling($record, ['fta_reference' => $a['fta_reference'], 'filed_on' => $a['filed_on'], 'refund_requested' => $a['refund_requested'] ?? false], $file, $call->user);

                    return Result::ok($filed, "Recorded as filed. The months of {$filed->period} are now locked.");
                }),

            Tool::make('record_vat_payment', 'Record the payment of a filed return: reference, date, amount (must equal Box 14 as filed), proof (upload_id).')
                ->scope('write:finance')->can('manage-vat')->confirm()
                ->args(['entity!' => $entity, 'period!' => $period, 'payment_reference!' => S::string('', 60), 'paid_on!' => S::date(), 'amount!' => S::money(), 'upload_id' => S::string('Proof of payment')])
                ->handle(function (array $a, Call $call) {
                    $record = self::record($a['entity'], $a['period']);
                    $proof = isset($a['upload_id']) ? app(Uploads::class)->find($a['upload_id'])->asUploadedFile() : null;

                    return Result::ok(app(VatFilingService::class)->recordPayment($record, ['payment_reference' => $a['payment_reference'], 'paid_on' => $a['paid_on'], 'amount' => $a['amount']], $proof, $call->user), 'Payment recorded.');
                }),

            Tool::make('add_vat_adjustment', 'Add an adjustment to Gala Guests\' return on a box that carries VAT, with a reason, correction route, note, supporting file and the other side\'s account. Posts a VATA journal and sends the return back to draft.')
                ->scope('write:finance')->can('manage-vat')->confirm()->covers('VatController@storeAdjustment')
                ->args(['period!' => $period, 'box!' => S::string('1a–1g, 3, 6, 7, 9 or 10', 4), 'vat!' => S::money('Signed VAT amount'),
                    'reason_type!' => S::enum(array_keys(VatAdjustment::REASONS)), 'correction_route!' => S::enum(array_keys(VatAdjustment::ROUTES)),
                    'relates_to_period' => S::string('For a prior-period correction', 7), 'note!' => S::string('', 1000), 'contra_account!' => S::string('Account code for the other side', 10),
                    'upload_id!' => S::string('Supporting document')])
                ->handle(function (array $a, Call $call) {
                    $record = self::record('gala', $a['period']);
                    $file = app(Uploads::class)->find($a['upload_id'])->asUploadedFile();
                    $input = array_intersect_key($a, array_flip(['box', 'vat', 'reason_type', 'correction_route', 'relates_to_period', 'note', 'contra_account']));

                    return Result::ok(app(VatFilingService::class)->addAdjustment($record, $input, $file, $call->user), 'Adjustment added and posted. The return is back in draft.');
                }),

            Tool::make('remove_vat_adjustment', 'Remove an adjustment from a return that is not filed: its journal is reversed (never deleted).')
                ->scope('write:finance')->can('manage-vat')->confirm()->covers('VatController@destroyAdjustment')
                ->args(['adjustment_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(function (array $a, Call $call) {
                    app(VatFilingService::class)->removeAdjustment(VatAdjustment::findOrFail($a['adjustment_id']), $a['reason'], $call->user);

                    return Result::ok(['removed' => $a['adjustment_id']], 'Adjustment removed and its journal reversed.');
                }),

            Tool::make('get_vat_return_file', 'What was filed, exactly as filed: the vat201.json, the PDF, or the FTA acknowledgment.')
                ->covers('VatController@download')
                ->args(['return_id!' => S::int(), 'kind!' => S::enum(['json', 'pdf', 'acknowledgment'])])
                ->handle(function (array $a) {
                    $return = VatReturn::findOrFail($a['return_id']);
                    if (! $return->isFiled()) {
                        throw new ToolError('Only a filed return has these files.');
                    }
                    if ($a['kind'] === 'acknowledgment') {
                        $att = $return->attachments()->where('type', 'vat_acknowledgment')->latest('id')->firstOrFail();

                        return Result::ok(app(Uploads::class)->deliver(Storage::disk($att->disk)->get($att->path), $att->original_name, (string) $att->mime), $att->original_name);
                    }
                    $path = $a['kind'] === 'json' ? $return->payload_path : $return->pdf_path;
                    if (! $path || ! Storage::disk('local')->exists($path)) {
                        throw new ToolError('The stored file is missing.');
                    }
                    $name = 'vat201-'.($return->landlord?->code ?? 'gala')."-{$return->period}.{$a['kind']}";

                    return Result::ok(app(Uploads::class)->deliver(Storage::disk('local')->get($path), $name, $a['kind'] === 'json' ? 'application/json' : 'application/pdf'), $name);
                }),

            Tool::make('generate_faf', 'The FTA Audit File (CSV, seven tables) for Gala Guests or one landlord over a date range. It is validated first; a file with a problem is not handed out, the problems are listed.')
                ->can('manage-vat')->covers('VatController@faf')
                ->args(['from!' => S::date(), 'to!' => S::date(), 'landlord_id' => S::int()])
                ->handle(function (array $a) {
                    $landlord = isset($a['landlord_id']) ? Landlord::findOrFail($a['landlord_id']) : null;
                    $file = app(FafGenerator::class)->generate($a['from'], $a['to'], $landlord);
                    $check = app(FafValidator::class)->validate($file['content']);
                    if (! $check['ok']) {
                        return Result::ok(['valid' => false, 'problems' => array_slice($check['problems'], 0, 50)], 'The FAF did not validate; it was not handed out.');
                    }
                    AuditLog::record('faf.generated', $landlord, meta: ['from' => $a['from'], 'to' => $a['to'], 'entity' => $landlord?->code ?? 'gala', 'sha256' => hash('sha256', $file['content']), 'lines' => $check['tables']]);

                    return Result::ok(['valid' => true, 'tables' => $check['tables']] + app(Uploads::class)->deliver($file['content'], $file['name'], 'text/csv'), "{$file['name']} generated and valid.");
                }),

            Tool::make('validate_faf', 'Validate an FTA Audit File that was uploaded (upload_id).')
                ->args(['upload_id!' => S::string()])
                ->handle(function (array $a) {
                    $check = app(FafValidator::class)->validate((string) file_get_contents(app(Uploads::class)->find($a['upload_id'])->absolutePath()));

                    return Result::ok($check, $check['ok'] ? 'The file is valid.' : count($check['problems']).' problem(s).');
                }),

            Tool::make('landlord_vat_pack', 'A VAT-registered landlord\'s pack for a period (summary, line listing, every guest and fee invoice, README). Download it, or send it to the landlord\'s email on file (or the address in "to").')
                ->scope('write:documents')->can('manage-vat')->confirm(fn (array $a) => (bool) ($a['send'] ?? false))
                ->covers('VatController@landlordPack', 'VatController@sendLandlordPack')
                ->args(['landlord_id!' => S::int(), 'period!' => $period, 'send' => S::bool('Email it (two-step)'), 'to' => S::string('Only if the request names a different address', 255)])
                ->handle(function (array $a) {
                    $landlord = Landlord::findOrFail($a['landlord_id']);
                    $packs = app(LandlordVatPack::class);
                    if ($a['send'] ?? false) {
                        $to = $packs->send($landlord, $a['period'], $a['to'] ?? null);

                        return Result::ok(['sent_to' => $to], "The VAT pack for {$a['period']} was sent to {$to}.");
                    }
                    $pack = $packs->build($landlord, $a['period']);
                    AuditLog::record('landlord_vat_pack.downloaded', $landlord, meta: ['period' => $a['period'], 'files' => count($pack['files'])]);

                    return Result::ok(app(Uploads::class)->offer(Storage::disk('local')->path($pack['path']), $pack['name'], move: true), "{$pack['name']} ready.");
                }),
        ];
    }

    private static function landlord(string $entity): ?Landlord
    {
        if ($entity === 'gala') {
            return null;
        }
        if (! ctype_digit($entity)) {
            throw new ToolError('entity is "gala" or a landlord id.');
        }

        return Landlord::findOrFail((int) $entity);
    }

    private static function build(string $entity, string $period): array
    {
        $landlord = self::landlord($entity);

        return $landlord ? app(VatReturnBuilder::class)->buildForLandlord($landlord, $period) : app(VatReturnBuilder::class)->build($period);
    }

    private static function record(string $entity, string $period): VatReturn
    {
        return app(VatFilingService::class)->record($period, self::landlord($entity));
    }
}
