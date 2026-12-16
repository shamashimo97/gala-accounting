<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\EInvoiceSubmission;
use App\Services\EInvoicing\EInvoicing;
use App\Services\EInvoicing\PintAe;
use App\Services\EInvoicing\PintAeBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** E-invoicing readiness: the mandate, the company's readiness, and each document as PINT AE XML. */
class EInvoicingController extends Controller
{
    public function __construct(private EInvoicing $einvoicing) {}

    public function index(Request $request): View
    {
        $scope = in_array($request->query('scope'), ['b2b', 'b2c', 'all'], true) ? $request->query('scope') : 'b2b';
        $documents = Document::query()->tax()->with('landlord')->orderByDesc('issue_date')->orderByDesc('id')
            ->when($scope === 'b2b', fn ($q) => $q->whereIn('type', ['tax_invoice_fee', 'credit_note_fee']))
            ->when($scope === 'b2c', fn ($q) => $q->whereIn('type', ['tax_invoice_guest', 'credit_note_guest']))
            ->paginate(50)->withQueryString();
        $submissions = EInvoiceSubmission::whereIn('document_id', $documents->pluck('id'))->latest('id')->get()->groupBy('document_id');

        return view('einvoicing.index', [
            'documents' => $documents,
            'rows' => $documents->getCollection()->map(fn (Document $d) => [
                'document' => $d, 'scope' => $this->einvoicing->scope($d), 'problems' => $this->einvoicing->documentProblems($d),
                'uuid' => PintAeBuilder::uuid($d), 'submission' => $submissions[$d->id][0] ?? null,
            ]),
            'company' => $this->einvoicing->companyProblems(),
            'connector' => $this->einvoicing->connector(),
            'timeline' => PintAe::timeline(),
            'scope' => $scope,
        ]);
    }

    public function xml(Document $document): Response
    {
        abort_if($document->type->isProForma(), 404);

        return response($this->einvoicing->xml($document), 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9-]/', '_', $document->serial).'.xml"',
        ]);
    }

    public function submit(Request $request, Document $document): RedirectResponse
    {
        abort_if($document->type->isProForma(), 404);
        $submission = $this->einvoicing->submit($document, $request->user());

        return back()->with('status', "{$document->serial}: {$submission->message}");
    }
}
