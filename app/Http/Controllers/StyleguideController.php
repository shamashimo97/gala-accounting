<?php

namespace App\Http\Controllers;

use App\Services\Documents\DocumentPdf;
use App\Services\Documents\SampleDocuments;
use Illuminate\Http\Response;
use Illuminate\View\View;

class StyleguideController extends Controller
{
    public function invoices(): View
    {
        return view('styleguide.invoices', ['samples' => SampleDocuments::SAMPLES]);
    }

    public function sample(string $sample, SampleDocuments $samples, DocumentPdf $pdf): Response
    {
        return response($pdf->render($samples->make($sample)), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="sample-'.$sample.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
