<?php

namespace App\Http\Controllers;

use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Services\Documents\CreditNoteService;
use App\Services\Documents\DocumentPdf;
use App\Services\Documents\SettlementWaterfall;
use App\Services\Documents\InvoiceReadiness;
use App\Services\Documents\ProFormaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    private const KINDS = [
        'invoices' => [DocumentType::TaxInvoiceGuest, DocumentType::TaxInvoiceFee],
        'credit_notes' => [DocumentType::CreditNoteGuest, DocumentType::CreditNoteFee],
        'pro_formas' => [DocumentType::ProFormaGuest, DocumentType::ProFormaFee],
    ];

    public function index(Request $request): View
    {
        return view('documents.index', [
            'documents' => $this->filtered($request)->with(['landlord', 'property', 'reservation'])->paginate(50)->withQueryString(),
            'landlords' => Landlord::orderBy('code')->get(['id', 'code', 'legal_name']),
            'filters' => $request->only(['kind', 'side', 'landlord_id', 'month', 'q']) + ['kind' => 'invoices'],
            'counts' => [
                'invoices' => Document::whereIn('type', self::KINDS['invoices'])->count(),
                'credit_notes' => Document::whereIn('type', self::KINDS['credit_notes'])->count(),
                'pro_formas' => Document::currentProForma()->count(),
            ],
        ]);
    }

    /** The register as CSV. Only fields that are on the documents themselves: no contact details. */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->filtered($request)->with(['landlord', 'property', 'reservation', 'creditedDocument']);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Type', 'Serial', 'Gala register no.', 'Version', 'Status', 'Issue date', 'Date of supply', 'Landlord code', 'Landlord', 'Property', 'Hostaway reservation ID', 'Net', 'VAT', 'Gross', 'Currency', 'Credits', 'Reason', 'Chain hash']);

            $query->chunk(500, function ($documents) use ($out) {
                foreach ($documents as $d) {
                    fputcsv($out, [
                        $d->type->label(), $d->serial, $d->master_serial, $d->version, $d->status, $d->issue_date->format('Y-m-d'), $d->date_of_supply->format('Y-m-d'),
                        $d->landlord->code, $d->landlord->legal_name, $d->property->official_name, $d->reservation->hostaway_reservation_id,
                        $d->net, $d->vat, $d->gross, $d->currency, $d->creditedDocument?->serial, $d->reason, $d->chain_hash,
                    ]);
                }
            });

            fclose($out);
        }, 'documents-'.now(config('gala.timezone'))->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function show(Document $document, InvoiceReadiness $readiness): View
    {
        $document->load(['lines', 'landlord', 'property', 'reservation', 'proForma', 'creditedDocument', 'creditNotes', 'issuedBy']);

        $data = $document->data();

        return view('documents.show', [
            'document' => $document,
            'data' => $data,
            'waterfall' => $this->waterfall($document, $data),
            'versions' => $document->type->isProForma()
                ? Document::where('series', $document->series)->where('number', $document->number)->orderByDesc('version')->get()
                : collect(),
            'issuedFrom' => Document::where('pro_forma_id', $document->id)->first(),
            'blockers' => $document->type->isProForma() && $document->status === Document::CURRENT ? $readiness->assess($document->reservation)['blockers'] : [],
        ]);
    }

    /** The guest-paid-to-zero waterfall, from this document's fee or the reservation's fee document. */
    private function waterfall(Document $document, array $data): ?array
    {
        $fee = $data['fee'] ?? null;

        if ($fee === null && $document->reservation_id) {
            $sibling = Document::where('reservation_id', $document->reservation_id)
                ->whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::ProFormaFee])
                ->whereIn('status', [Document::ISSUED, Document::CURRENT])
                ->orderByRaw('type = ? desc', [DocumentType::TaxInvoiceFee->value])->orderByDesc('id')->first();
            $fee = $sibling?->data()['fee'] ?? null;
        }

        return $fee ? SettlementWaterfall::fromFee($fee, $data['stay']['channel'] ?? 'Channel') : null;
    }

    /**
     * A tax invoice or credit note is served from the stored file, byte for byte as issued: it is never
     * rendered again. A pro forma is not a tax document and is rendered from its frozen content.
     */
    public function pdf(Document $document, DocumentPdf $pdf): Response
    {
        if ($document->isTaxDocument()) {
            $bytes = Storage::disk('documents')->get($document->pdf_path);

            abort_if($bytes === null || hash('sha256', $bytes) !== $document->pdf_hash, 500, 'The stored PDF does not match its recorded hash. Do not use it; run documents:verify.');
        } else {
            $bytes = $pdf->render($document->data());
        }

        AuditLog::record('document.downloaded', $document, meta: ['serial' => $document->serial]);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$document->serial.($document->type->isProForma() ? '-v'.$document->version : '').'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The structured document, ready to map to UBL / PINT-AE for e-invoicing. */
    public function json(Document $document): JsonResponse
    {
        return response()->json(self::structured($document), 200, ['Cache-Control' => 'private, no-store'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    public static function structured(Document $document): array
    {
        return [
            'register' => [
                'type' => $document->type->value,
                'serial' => $document->serial,
                'master_serial' => $document->master_serial,
                'version' => $document->version,
                'status' => $document->status,
                'issue_date' => $document->issue_date->format('Y-m-d'),
                'date_of_supply' => $document->date_of_supply->format('Y-m-d'),
                'landlord_code' => $document->landlord->code,
                'credits_serial' => $document->creditedDocument?->serial,
                'content_hash' => $document->content_hash,
                'prev_hash' => $document->prev_hash,
                'chain_hash' => $document->chain_hash,
                'chain_position' => $document->chain_position,
                'pdf_sha256' => $document->pdf_hash,
            ],
            'document' => $document->data(),
        ];
    }

    public function refreshProForma(Reservation $reservation, ProFormaService $proFormas): RedirectResponse
    {
        $outcome = $proFormas->sync($reservation);

        return back()->with('status', 'Pro forma check: '.str_replace('_', ' ', $outcome).'.');
    }

    public function credit(Request $request, Reservation $reservation, CreditNoteService $creditNotes): RedirectResponse
    {
        $notes = $creditNotes->creditAndReissue($reservation, $request->input('reason'));

        return back()->with('status', 'Issued '.implode(' and ', array_map(fn (Document $d) => $d->serial, $notes)).'. The original invoices are unchanged.');
    }

    private function filtered(Request $request): Builder
    {
        $kind = $request->query('kind', 'invoices');
        $month = $request->query('month');
        $q = trim((string) $request->query('q'));

        return Document::query()
            ->when(isset(self::KINDS[$kind]), fn ($query) => $query->whereIn('type', self::KINDS[$kind]))
            ->when($kind === 'pro_formas' && ! $request->boolean('all_versions'), fn ($query) => $query->where('status', '!=', Document::SUPERSEDED))
            ->when($request->query('side') === 'guest', fn ($query) => $query->whereIn('type', [DocumentType::ProFormaGuest, DocumentType::TaxInvoiceGuest, DocumentType::CreditNoteGuest]))
            ->when($request->query('side') === 'fee', fn ($query) => $query->whereIn('type', [DocumentType::ProFormaFee, DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee]))
            ->when($request->query('landlord_id'), fn ($query, $id) => $query->where('landlord_id', (int) $id))
            ->when(is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month), fn ($query) => $query->whereDate('issue_date', '>=', $month.'-01')->whereDate('issue_date', '<=', date('Y-m-t', strtotime($month.'-01'))))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('serial', 'like', "%{$q}%")->orWhere('master_serial', 'like', "%{$q}%")
                ->orWhereHas('reservation', fn ($r) => $r->where('hostaway_reservation_id', (int) $q)->orWhere('channel_confirmation_code', $q))))
            ->orderByDesc('issue_date')->orderByDesc('id');
    }
}
