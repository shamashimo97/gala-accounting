<?php

namespace App\Services\Documents;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * Renders a document to PDF.
 *
 * [RULE] Privacy: the renderer receives only the frozen whitelisted array built by DocumentDataFactory.
 * It has no access to the landlord, guest or reservation models.
 */
class DocumentPdf
{
    /** @param  array<string, mixed>  $data */
    public function html(array $data): string
    {
        return view('documents.pdf', ['d' => $data])->render();
    }

    /** @param  array<string, mixed>  $data */
    public function render(array $data): string
    {
        return $this->renderHtml($this->html($data));
    }

    /** Any trusted HTML (statements use this too). */
    public function renderHtml(string $html): string
    {
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontCache($cache);
        $options->setTempDir($cache);
        $options->setChroot(resource_path('views'));

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        $dompdf->getCanvas()->page_text(500, 812, 'Page {PAGE_NUM} of {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.42, 0.46, 0.51]);

        return $dompdf->output();
    }
}
