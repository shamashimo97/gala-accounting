<?php

namespace App\Services\Documents;

use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Proves the tax document register is intact: every series runs 1..n with no gap or duplicate, the
 * counter agrees, every hash chain link holds, every stored document still hashes to what was recorded,
 * and every PDF on disk is the PDF that was issued.
 */
class DocumentVerifier
{
    public function __construct(private DocumentIssuer $issuer) {}

    /** @return array{series: int, documents: int, problems: list<string>} */
    public function verify(): array
    {
        $problems = [];
        $count = 0;
        $counters = DB::table('serial_counters')->pluck('last_number', 'series');
        $series = Document::tax()->select('series')->distinct()->orderBy('series')->pluck('series');

        foreach ($series as $name) {
            $expected = 1;
            $prev = Document::GENESIS_HASH;

            foreach (Document::tax()->where('series', $name)->orderBy('number')->orderBy('id')->cursor() as $document) {
                $count++;

                if ($document->number !== $expected) {
                    $problems[] = "{$name}: expected number {$expected}, found {$document->number} ({$document->serial})";
                }
                $expected = $document->number + 1;

                $payload = $document->data();
                unset($payload['verification']);

                if (hash('sha256', $this->issuer->canonical($payload)) !== $document->content_hash) {
                    $problems[] = "{$document->serial}: stored content no longer matches its hash";
                }
                if ($document->prev_hash !== $prev || hash('sha256', $prev.$document->content_hash) !== $document->chain_hash) {
                    $problems[] = "{$document->serial}: hash chain is broken";
                }
                $prev = $document->chain_hash;

                if (! Storage::disk('documents')->exists($document->pdf_path)) {
                    $problems[] = "{$document->serial}: PDF file is missing";
                } elseif (hash('sha256', Storage::disk('documents')->get($document->pdf_path)) !== $document->pdf_hash) {
                    $problems[] = "{$document->serial}: PDF file has changed since it was issued";
                }
            }

            if ((int) ($counters[$name] ?? 0) !== $expected - 1) {
                $problems[] = "{$name}: counter says ".($counters[$name] ?? 0).', last document is '.($expected - 1);
            }
        }

        // Master register numbers (Gala fee invoices and fee credit notes) are gapless per year too.
        $masters = Document::tax()->whereNotNull('master_serial')->orderBy('master_serial')->pluck('master_serial')
            ->groupBy(fn (string $serial) => substr($serial, 0, strrpos($serial, '-')));

        foreach ($masters as $prefix => $serials) {
            $numbers = $serials->map(fn (string $serial) => (int) substr($serial, strrpos($serial, '-') + 1))->sort()->values()->all();

            if ($numbers !== range(1, count($numbers))) {
                $problems[] = "{$prefix}: master register has a gap or duplicate";
            }
        }

        return ['series' => $series->count(), 'documents' => $count, 'problems' => $problems];
    }
}
