<?php

namespace App\Mcp\Tools;

use App\Enums\DocumentType;
use App\Http\Controllers\DocumentController;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Reservation;
use App\Services\Documents\ConversionCalendar;
use App\Services\Documents\ConversionService;
use App\Services\Documents\CreditNoteService;
use App\Services\Documents\DocumentIssuer;
use App\Services\Documents\DocumentPdf;
use App\Services\Documents\DocumentVerifier;
use App\Services\Documents\ProFormaService;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Pro formas, tax invoices and credit notes. An issued tax invoice or credit note can be read and
 * downloaded, never edited, deleted or re-rendered: there is no tool for that.
 */
final class InvoicingTools
{
    private const KINDS = [
        'invoices' => [DocumentType::TaxInvoiceGuest, DocumentType::TaxInvoiceFee],
        'credit_notes' => [DocumentType::CreditNoteGuest, DocumentType::CreditNoteFee],
        'pro_formas' => [DocumentType::ProFormaGuest, DocumentType::ProFormaFee],
    ];

    /** @return list<Tool> */
    public static function tools(): array
    {
        return [
            Tool::make('list_documents', 'The register of tax invoices, credit notes or pro formas, newest first.')
                ->covers('DocumentController@index', 'DocumentController@export')
                ->args(['kind' => S::enum(array_keys(self::KINDS), 'Default invoices'), 'side' => S::enum(['guest', 'fee']), 'landlord_id' => S::int(),
                    'month' => S::month('Issue month'), 'q' => S::string('Serial, register no., Hostaway id or confirmation code', 60), 'limit' => S::int('Up to 1000, default 200')])
                ->handle(function (array $a) {
                    $kind = $a['kind'] ?? 'invoices';
                    $q = trim($a['q'] ?? '');
                    $guest = [DocumentType::ProFormaGuest, DocumentType::TaxInvoiceGuest, DocumentType::CreditNoteGuest];
                    $fee = [DocumentType::ProFormaFee, DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee];
                    $rows = Document::query()->whereIn('type', self::KINDS[$kind])
                        ->when($kind === 'pro_formas', fn ($w) => $w->where('status', '!=', Document::SUPERSEDED))
                        ->when(($a['side'] ?? null) === 'guest', fn ($w) => $w->whereIn('type', $guest))
                        ->when(($a['side'] ?? null) === 'fee', fn ($w) => $w->whereIn('type', $fee))
                        ->when($a['landlord_id'] ?? null, fn ($w, $id) => $w->where('landlord_id', $id))
                        ->when($a['month'] ?? null, fn ($w, $m) => $w->whereDate('issue_date', '>=', $m.'-01')->whereDate('issue_date', '<=', date('Y-m-t', strtotime($m.'-01'))))
                        ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('serial', 'like', "%{$q}%")->orWhere('master_serial', 'like', "%{$q}%")
                            ->orWhereHas('reservation', fn ($r) => $r->where('hostaway_reservation_id', (int) $q)->orWhere('channel_confirmation_code', $q))))
                        ->orderByDesc('issue_date')->orderByDesc('id')->limit(min(1000, (int) ($a['limit'] ?? 200)))
                        ->get(['id', 'type', 'serial', 'master_serial', 'version', 'status', 'issue_date', 'date_of_supply', 'landlord_id', 'property_id', 'reservation_id', 'net', 'vat', 'gross', 'currency', 'credits_document_id', 'reason', 'chain_hash']);

                    return Result::ok($rows, $rows->count()." {$kind}.");
                }),

            Tool::make('get_document', 'One document as issued: register data (serial, hashes, chain position) and its frozen content, ready to map to UBL / PINT-AE.')
                ->covers('DocumentController@show', 'DocumentController@json')
                ->args(['document_id!' => S::int()])
                ->handle(function (array $a) {
                    $document = Document::with(['landlord', 'reservation', 'creditedDocument'])->findOrFail($a['document_id']);

                    return Result::ok(DocumentController::structured($document), "{$document->type->label()} {$document->serial}.");
                }),

            Tool::make('get_document_pdf', 'The PDF of a document. A tax invoice or credit note is the stored file, byte for byte as issued, checked against its recorded hash; it is never rendered again.')
                ->covers('DocumentController@pdf')
                ->args(['document_id!' => S::int()])
                ->handle(function (array $a) {
                    $document = Document::findOrFail($a['document_id']);
                    if ($document->isTaxDocument()) {
                        $bytes = Storage::disk('documents')->get($document->pdf_path);
                        if ($bytes === null || hash('sha256', $bytes) !== $document->pdf_hash) {
                            throw new ToolError('The stored PDF does not match its recorded hash. Do not use it; run documents:verify.');
                        }
                    } else {
                        $bytes = app(DocumentPdf::class)->render($document->data());
                    }
                    AuditLog::record('document.downloaded', $document, meta: ['serial' => $document->serial]);
                    $name = $document->serial.($document->type->isProForma() ? '-v'.$document->version : '').'.pdf';

                    return Result::ok(app(Uploads::class)->deliver($bytes, $name, 'application/pdf'), $name);
                }),

            Tool::make('serial_audit', 'Check every serial series for gaps and duplicates, every hash chain, and every stored PDF against its hash (same as documents:verify).')
                ->handle(function () {
                    $result = app(DocumentVerifier::class)->verify();

                    return Result::ok($result, $result['problems'] === [] ? "All {$result['documents']} documents verify." : count($result['problems']).' problem(s) found.');
                }),

            Tool::make('verify_document_hash', 'Check one issued document: its content hash, its place in the chain and its stored PDF.')
                ->args(['document_id!' => S::int()])
                ->handle(function (array $a) {
                    $d = Document::findOrFail($a['document_id']);
                    if (! $d->isTaxDocument()) {
                        throw new ToolError('Only tax invoices and credit notes are hashed.');
                    }
                    $bytes = Storage::disk('documents')->get($d->pdf_path);
                    $payload = $d->data();
                    unset($payload['verification']);
                    $content = hash('sha256', app(DocumentIssuer::class)->canonical($payload));
                    $checks = [
                        'content_hash' => $content === $d->content_hash,
                        'chain_hash' => hash('sha256', $d->prev_hash.$d->content_hash) === $d->chain_hash,
                        'pdf_hash' => $bytes !== null && hash('sha256', $bytes) === $d->pdf_hash,
                    ];

                    return Result::ok(['serial' => $d->serial, 'checks' => $checks], in_array(false, $checks, true) ? "{$d->serial} does NOT verify." : "{$d->serial} verifies.");
                }),

            Tool::make('serial_registers', 'The serial series in use and the last number issued in each.')
                ->handle(fn () => Result::ok(DB::table('serial_counters')->where('series', '!=', '_issuing_lock')->orderBy('series')->get(['series', 'last_number', 'updated_at']), 'Serial registers.')),

            Tool::make('refresh_proforma', 'Bring a reservation\'s pro forma in line with its latest data (generates, re-versions or voids it). Pro formas are not tax documents.')
                ->scope('write:documents')->can('write')->covers('DocumentController@refreshProForma')
                ->args(['reservation_id!' => S::int()])
                ->handle(function (array $a) {
                    $outcome = app(ProFormaService::class)->sync(Reservation::findOrFail($a['reservation_id']));

                    return Result::ok(['outcome' => $outcome], 'Pro forma check: '.str_replace('_', ' ', $outcome).'.');
                }),

            Tool::make('conversion_calendar', 'Conversions by day for a date range: ready, converted (with serials), blocked (with reasons), voided.')
                ->covers('ConversionController@index', 'ConversionController@export')
                ->args(['from' => S::date('Default: start of this month'), 'to' => S::date('Default: end of this month'), 'landlord_id' => S::int(), 'property_id' => S::int(), 'channel_id' => S::int()])
                ->handle(function (array $a) {
                    $tz = config('gala.timezone');
                    $from = isset($a['from']) ? CarbonImmutable::parse($a['from'], $tz) : Dubai::today()->startOfMonth();
                    $to = isset($a['to']) ? CarbonImmutable::parse($a['to'], $tz) : Dubai::today()->endOfMonth();
                    $entries = app(ConversionCalendar::class)->entries($from, $to, array_intersect_key($a, array_flip(['landlord_id', 'property_id', 'channel_id'])))
                        ->map(fn ($e) => ['date' => $e['date'], 'kind' => $e['kind'], 'reservation_id' => $e['reservation']->id, 'hostaway_reservation_id' => $e['reservation']->hostaway_reservation_id,
                            'property' => $e['property'], 'landlord' => $e['landlord'], 'channel' => $e['channel'], 'serials' => $e['serials'], 'gross' => $e['gross'], 'reasons' => $e['reasons']])->values();

                    return Result::ok($entries, $entries->count().' entries, '.$entries->where('kind', 'blocked')->count().' blocked.');
                }),

            Tool::make('run_conversion', 'Convert every pro forma that is due into tax invoices (guest invoice in the landlord\'s name and Gala\'s management fee invoice), as the 03:00 job does. The preview lists what would convert and what is blocked, and issues nothing.')
                ->scope('write:finance')->can('issue-documents')->confirm()->ownTransactions()->covers('ConversionController@run')
                ->preview(function () {
                    $report = app(ConversionService::class)->run(dryRun: true, source: 'mcp');

                    return Result::ok($report, count($report['converted']).' would convert, '.count($report['blocked']).' blocked.');
                })
                ->handle(function () {
                    $report = app(ConversionService::class)->run(source: 'mcp');

                    return Result::ok($report, count($report['converted']).' converted, '.count($report['blocked']).' blocked.');
                }),

            Tool::make('issue_credit_note', 'Credit a reservation\'s guest invoice and fee invoice in full, dated today, with the reason printed. If the booking still has revenue a new pro forma is drafted. The original invoices are never changed.')
                ->scope('write:finance')->can('issue-documents')->confirm()->covers('DocumentController@credit')
                ->args(['reservation_id!' => S::int(), 'reason!' => S::string('Printed on the credit note', 255)])
                ->handle(function (array $a) {
                    $notes = app(CreditNoteService::class)->creditAndReissue(Reservation::findOrFail($a['reservation_id']), $a['reason']);

                    return Result::ok($notes, 'Issued '.implode(' and ', array_map(fn (Document $d) => $d->serial, $notes)).'.');
                }),
        ];
    }
}
