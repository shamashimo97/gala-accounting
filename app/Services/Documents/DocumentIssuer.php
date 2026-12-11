<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * Writes a document row with its lines. For tax invoices and credit notes it also extends the series'
 * hash chain and renders and stores the PDF, all inside the caller's transaction.
 *
 * Hash chain, per series: content_hash = SHA-256 of the frozen document; chain_hash = SHA-256 of the
 * previous document's chain_hash followed by this content_hash. Changing or removing any earlier
 * document breaks every later chain_hash. The PDF's own SHA-256 is stored next to it.
 */
class DocumentIssuer
{
    public function __construct(private DocumentPdf $pdf) {}

    /**
     * @param  array<string, mixed>  $payload  from DocumentDataFactory (without type, serial or dates)
     * @param  array<string, mixed>  $attributes  series, number, serial, status, ids, dates…
     */
    public function issue(DocumentType $type, array $payload, array $attributes): Document
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Documents are issued inside a database transaction.');
        }

        $payload = $this->compose($type, $payload, $attributes);

        $contentHash = hash('sha256', $this->canonical($payload));
        $chain = [];

        if (! $type->isProForma()) {
            $previous = Document::where('series', $attributes['series'])->orderByDesc('number')->first();
            $prevHash = $previous?->chain_hash ?? Document::GENESIS_HASH;

            $chain = ['prev_hash' => $prevHash, 'chain_hash' => hash('sha256', $prevHash.$contentHash), 'chain_position' => $attributes['number']];
            $payload['verification'] = ['content_hash' => $contentHash, ...$chain];

            $path = $type->value.'/'.$attributes['serial'].'.pdf';
            $bytes = $this->pdf->render($payload);

            // A file can already be there only after a rolled-back attempt for the same serial: it is replaced.
            Storage::disk('documents')->put($path, $bytes);
            $chain += ['pdf_path' => $path, 'pdf_hash' => hash('sha256', $bytes)];
        }

        $document = Document::create([
            ...$attributes,
            ...$chain,
            'type' => $type,
            'currency' => $payload['currency'],
            'date_of_supply' => $payload['date_of_supply'],
            'net' => $payload['totals']['net'],
            'vat' => $payload['totals']['vat'],
            'gross' => $payload['totals']['gross'],
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'content_hash' => $contentHash,
        ]);

        $document->lines()->createMany(array_map(fn (array $line, int $i) => [
            'sort' => $i,
            'code' => $line['code'],
            'description' => $line['description'],
            'quantity' => $line['quantity'],
            'unit_price' => $line['unit_price'],
            'discount' => $line['discount'],
            'net' => $line['net'],
            'vat_rate' => $line['vat_rate'],
            'vat' => $line['vat'],
            'gross' => $line['gross'],
            'tax_code' => $line['tax_code'],
        ], $payload['lines'], array_keys($payload['lines'])));

        return $document;
    }

    /** The document content with its own identity added: type, title, serial, dates. */
    public function compose(DocumentType $type, array $payload, array $attributes): array
    {
        unset($payload['verification']);

        return [
            ...$payload,
            'type' => $type->value,
            'title' => DocumentDataFactory::title($type, (bool) $payload['vat_registered_supplier']),
            'is_tax_document' => ! $type->isProForma(),
            'serial' => $attributes['serial'],
            'version' => $attributes['version'] ?? 1,
            'master_serial' => $attributes['master_serial'] ?? null,
            'issue_date' => $attributes['issue_date'],
        ];
    }

    /** Key-sorted JSON, so the same content always hashes the same. */
    public function canonical(array $data): string
    {
        $sort = function (array &$value) use (&$sort) {
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $sort($item);
                }
            }
        };
        $sort($data);

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
