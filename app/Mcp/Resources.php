<?php

namespace App\Mcp;

use App\Models\Document;
use App\Models\Landlord;
use App\Models\Property;
use App\Services\Documents\DocumentPdf;
use App\Services\Settings;
use App\Services\Statements\StatementService;
use Illuminate\Support\Facades\Storage;

/** MCP resources: gg:// addresses for the records Claude reads most. */
final class Resources
{
    private const COMPLIANCE = ['date_of_supply_rule', 'conversion_offset_days', 'serial_scheme_gala', 'long_stay_invoicing', 'long_stay_threshold_nights',
        'guest_vat_rule', 'fee_base_guest_vat', 'cleaning_fee_treatment'];

    public function list(Call $call): array
    {
        return [
            ['uri' => 'gg://settings/compliance', 'name' => 'compliance-settings', 'title' => 'Compliance switches', 'mimeType' => 'application/json',
                'description' => 'The settings that decide how documents are taxed and numbered.'],
        ];
    }

    public function templates(): array
    {
        return [
            ['uriTemplate' => 'gg://landlords/{id}', 'name' => 'landlord', 'title' => 'Landlord', 'mimeType' => 'application/json'],
            ['uriTemplate' => 'gg://properties/{id}', 'name' => 'property', 'title' => 'Property', 'mimeType' => 'application/json'],
            ['uriTemplate' => 'gg://documents/{id}.pdf', 'name' => 'document-pdf', 'title' => 'Invoice, credit note or pro forma PDF', 'mimeType' => 'application/pdf'],
            ['uriTemplate' => 'gg://statements/{landlord_id}/{yyyy-mm}', 'name' => 'owner-statement', 'title' => 'Owner statement for a month', 'mimeType' => 'application/json'],
            ['uriTemplate' => 'gg://registers/{series}.csv', 'name' => 'serial-register', 'title' => 'Serial register of one series', 'mimeType' => 'text/csv'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function read(string $uri, Call $call): array
    {
        $json = fn ($data) => [['uri' => $uri, 'mimeType' => 'application/json', 'text' => json_encode(Present::value($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]];

        return match (true) {
            $uri === 'gg://settings/compliance' => $json(collect(self::COMPLIANCE)->mapWithKeys(fn ($k) => [$k => app(Settings::class)->get($k)])),
            (bool) preg_match('#^gg://landlords/(\d+)$#', $uri, $m) => $json(Landlord::with('properties')->find($m[1]) ?? throw new JsonRpcError(-32002, "Resource not found: {$uri}")),
            (bool) preg_match('#^gg://properties/(\d+)$#', $uri, $m) => $json(Property::with(['landlord', 'feeAgreements', 'listings'])->find($m[1]) ?? throw new JsonRpcError(-32002, "Resource not found: {$uri}")),
            (bool) preg_match('#^gg://documents/(\d+)\.pdf$#', $uri, $m) => $this->pdf($uri, (int) $m[1]),
            (bool) preg_match('#^gg://statements/(\d+)/(\d{4}-\d{2})$#', $uri, $m) => $json(app(StatementService::class)->build(
                Landlord::find($m[1]) ?? throw new JsonRpcError(-32002, "Resource not found: {$uri}"), $m[2])),
            (bool) preg_match('#^gg://registers/([A-Za-z0-9\-]+)\.csv$#', $uri, $m) => [['uri' => $uri, 'mimeType' => 'text/csv', 'text' => $this->register($m[1])]],
            default => throw new JsonRpcError(-32002, "Resource not found: {$uri}"),
        };
    }

    private function pdf(string $uri, int $id): array
    {
        $document = Document::find($id) ?? throw new JsonRpcError(-32002, "Resource not found: {$uri}");
        if ($document->isTaxDocument()) {
            $bytes = Storage::disk('documents')->get($document->pdf_path);
            if ($bytes === null || hash('sha256', $bytes) !== $document->pdf_hash) {
                throw new JsonRpcError(-32603, 'The stored PDF does not match its recorded hash.');
            }
        } else {
            $bytes = app(DocumentPdf::class)->render($document->data());
        }

        return [['uri' => $uri, 'mimeType' => 'application/pdf', 'blob' => base64_encode($bytes)]];
    }

    private function register(string $series): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Number', 'Serial', 'Gala register no.', 'Type', 'Issue date', 'Net', 'VAT', 'Gross', 'Chain hash'], ',', '"', '');
        foreach (Document::tax()->where('series', $series)->orderBy('number')->cursor() as $d) {
            fputcsv($out, [$d->number, $d->serial, $d->master_serial, $d->type->value, $d->issue_date->format('Y-m-d'), $d->net, $d->vat, $d->gross, $d->chain_hash], ',', '"', '');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
