<?php

namespace App\Services\Vat;

use App\Mail\LandlordVatPackMail;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Landlord;
use App\Services\Documents\DocumentPdf;
use App\Support\Dubai;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/**
 * The hand-off to a VAT-registered landlord or their accountant: the figures for the landlord's own
 * return, the lines behind them, and a copy of every invoice. The landlord files; Gala Guests does not,
 * unless appointed as tax agent.
 */
class LandlordVatPack
{
    public function __construct(private VatReturnBuilder $builder, private DocumentPdf $pdf) {}

    /** @return array{path: string, name: string, files: list<string>, missing: list<string>, return: array} path is on the local disk */
    public function build(Landlord $landlord, string $period): array
    {
        if (! $landlord->vat_registered) {
            throw ValidationException::withMessages(['landlord' => 'A VAT pack is for a VAT-registered landlord. This landlord is not registered.']);
        }

        $return = $this->builder->buildForLandlord($landlord, $period);
        $name = "vat-pack_{$landlord->code}_{$period}.zip";
        Storage::disk('local')->makeDirectory('vat-packs');
        $path = 'vat-packs/'.uniqid().'_'.$name;

        $zip = new ZipArchive;
        if ($zip->open(Storage::disk('local')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The VAT pack file could not be created.');
        }

        $files = [];
        $missing = [];
        $add = function (string $file, string $content) use ($zip, &$files) {
            $zip->addFromString($file, $content);
            $files[] = $file;
        };

        $add("vat-summary-{$period}.pdf", $this->pdf->renderHtml(view('vat.pdf', ['r' => $this->builder->payload($return)])->render()));
        $add("vat-summary-{$period}.csv", $this->builder->csv($return));
        $add("vat-lines-{$period}.csv", $this->builder->linesCsv($return));

        $documents = Document::tax()->where('landlord_id', $landlord->id)->whereBetween('issue_date', [$return['from'], $return['to'].' 23:59:59'])->orderBy('series')->orderBy('number')->get();
        foreach ($documents as $document) {
            $folder = str_contains($document->type->value, 'fee') ? 'management-fee-invoices' : 'guest-invoices';

            if ($document->pdf_path && Storage::disk('documents')->exists($document->pdf_path)) {
                $add("{$folder}/{$document->serial}.pdf", Storage::disk('documents')->get($document->pdf_path));
            } else {
                $missing[] = $document->serial;
            }
        }

        $add('README.txt', implode("\r\n", [
            "VAT pack for {$landlord->legal_name} (TRN {$landlord->trn})",
            "Period: {$return['label']} · return and payment due by {$return['due']}",
            'Prepared by Gala Guests Vacation Homes on '.Dubai::now()->format('Y-m-d H:i').' Dubai time.',
            '',
            'Outputs are the guest tax invoices issued in your name by Gala Guests as your disclosed agent, less credit notes.',
            'Inputs are the VAT on Gala Guests\' management fee invoices to you.',
            'OTA host commissions are not included. Ask your tax adviser whether they belong on your return.',
            'Any other supplies or purchases of yours are not known to Gala Guests and are not included.',
            '',
            'Gala Guests does not file this return. Filing and payment are yours.',
            $missing === [] ? '' : 'Invoice copies that could not be found: '.implode(', ', $missing),
        ]));

        $zip->close();

        return ['path' => $path, 'name' => $name, 'files' => $files, 'missing' => $missing, 'return' => $return];
    }

    /**
     * Email the pack to the landlord's email on file, or to another address the person names
     * (for example the landlord's accountant).
     */
    public function send(Landlord $landlord, string $period, ?string $to = null): string
    {
        $to = filled($to) ? trim($to) : $landlord->email;
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['to' => 'This landlord has no email address on file. Add one, or name the address to send to.']);
        }

        $pack = $this->build($landlord, $period);

        try {
            Mail::to($to)->send(new LandlordVatPackMail($landlord, $pack['return'], Storage::disk('local')->get($pack['path']), $pack['name']));
        } finally {
            Storage::disk('local')->delete($pack['path']);
        }

        // The address is the landlord's own or one a person typed; the log keeps where it went, not the pack.
        AuditLog::record('landlord_vat_pack.sent', $landlord, meta: ['period' => $period, 'to_address_on_file' => $to === $landlord->email, 'files' => count($pack['files'])]);

        return $to;
    }
}
