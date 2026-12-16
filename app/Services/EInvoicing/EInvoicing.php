<?php

namespace App\Services\EInvoicing;

use App\Enums\DocumentType;
use App\Models\Company;
use App\Models\Document;
use App\Models\EInvoiceSubmission;
use App\Models\User;
use App\Services\EInvoicing\Connectors\NoAspConnector;
use App\Services\EInvoicing\Connectors\OutboxConnector;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/** Scope, readiness checks, XML export and hand-over to the ASP for issued tax invoices and credit notes. */
class EInvoicing
{
    public const CONNECTORS = ['none' => NoAspConnector::class, 'outbox' => OutboxConnector::class];

    public function __construct(private PintAeBuilder $builder) {}

    public function connector(): AspConnector
    {
        $class = self::CONNECTORS[config('gala.einvoicing.connector', 'none')] ?? config('gala.einvoicing.connector');

        return app(is_string($class) && class_exists($class) ? $class : NoAspConnector::class);
    }

    /**
     * b2b: Gala's management fee to a landlord with a TRN, in scope from Gala's go-live date.
     * b2c: a guest invoice issued as disclosed agent, or a fee to a landlord without a TRN (Owner's decision,
     * 16 Dec 2026): out of scope while B2C is excluded.
     */
    public function scope(Document $document): string
    {
        if (! in_array($document->type, [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee], true)) {
            return 'b2c';
        }

        return filled($document->data()['recipient']['trn'] ?? null) ? 'b2b' : 'b2c';
    }

    /** @return list<string> what Gala must fix in the company profile before any e-invoice can be valid */
    public function companyProblems(): array
    {
        $c = Company::current();
        $problems = [];
        if (! PintAe::validTrn($c->trn)) {
            $problems[] = 'Company TRN is missing or not a valid 15-digit TRN starting with 1 (it is also Gala\'s Peppol ID).';
        }
        if (blank($c->trade_licence_no)) {
            $problems[] = 'Trade licence number is missing (seller legal registration, BTAE-15).';
        }
        if (blank($c->address_street) || blank($c->address_city) || blank($c->emirate)) {
            $problems[] = 'Structured address (street, city, emirate) is missing in the company profile.';
        }

        return $problems;
    }

    /** @return list<string> problems specific to one document; empty means it exports as a valid PINT AE file as far as we can check */
    public function documentProblems(Document $document): array
    {
        $d = $document->data();
        $problems = [];
        $buyer = $document->type->isGuestSide() ? $d['supplier'] : $d['recipient'];
        if (filled($buyer['trn']) && ! PintAe::validTrn($buyer['trn'])) {
            $problems[] = "Landlord TRN {$buyer['trn']} is not a valid TRN.";
        }
        $lines = $this->builder->lines($d);
        if (array_sum(array_column($lines, 'net')) !== Money::fils($d['totals']['net'])) {
            $problems[] = 'Line amounts do not add up to the net total.';
        }
        if (array_sum(array_column($lines, 'vat')) !== Money::fils($d['totals']['vat'])) {
            $problems[] = 'Line VAT does not add up to the VAT total.';
        }
        if ($document->type->isCreditNote() && blank($d['credit']['credits_serial'] ?? null)) {
            $problems[] = 'Credit note does not reference the invoice it credits.';
        }

        return $problems;
    }

    public function xml(Document $document): string
    {
        return $this->builder->build($document);
    }

    public function submit(Document $document, ?User $by = null): EInvoiceSubmission
    {
        $connector = $this->connector();
        if (! $connector->canSend()) {
            throw ValidationException::withMessages(['einvoicing' => 'No Accredited Service Provider is set up yet. Download the XML instead.']);
        }
        if ($problems = $this->companyProblems()) {
            throw ValidationException::withMessages(['einvoicing' => implode(' ', $problems)]);
        }
        if ($this->scope($document) !== 'b2b') {
            throw ValidationException::withMessages(['einvoicing' => "{$document->serial} is B2C (guest, or a landlord without a TRN) and is not e-invoiced."]);
        }
        if (EInvoiceSubmission::where('document_id', $document->id)->whereIn('status', ['queued', 'sent', 'accepted'])->exists()) {
            throw ValidationException::withMessages(['einvoicing' => "{$document->serial} has already been handed to the ASP."]);
        }

        $xml = $this->xml($document);
        $uuid = PintAeBuilder::uuid($document);
        $result = $connector->send($uuid, $document->serial, $xml);

        return EInvoiceSubmission::create([
            'document_id' => $document->id, 'uuid' => $uuid, 'connector' => $connector->name(), 'status' => $result['status'],
            'xml_hash' => hash('sha256', $xml), 'xml_path' => $result['path'] ?? null, 'asp_reference' => $result['reference'] ?? null,
            'message' => $result['message'] ?? null, 'response' => $result['response'] ?? null, 'submitted_by' => $by?->id,
        ]);
    }
}
