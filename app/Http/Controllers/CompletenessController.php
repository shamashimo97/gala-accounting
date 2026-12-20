<?php

namespace App\Http\Controllers;

use App\Services\MasterData\MasterDataCompleteness;
use App\Support\Dubai;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompletenessController extends Controller
{
    public function index(MasterDataCompleteness $completeness): View
    {
        $rows = $completeness->report();
        $landlords = $completeness->landlordReport();
        $units = $completeness->unitReport();

        return view('completeness.index', [
            'rows' => $rows,
            'landlordRows' => $landlords->filter(fn ($row) => $row['issues'] !== [])
                ->sortByDesc(fn ($row) => [$row['blocking'], $row['properties']->count(), count($row['issues'])])->values(),
            'unitRows' => $units->filter(fn ($row) => $row['issues'] !== [])
                ->sortByDesc(fn ($row) => [$row['blocking'], count($row['issues'])])->values(),
            'landlordCount' => $landlords->count(),
            'companyMissing' => $completeness->forCompany(),
            'complete' => $rows->filter(fn ($row) => $row['issues'] === [])->count(),
            'blocked' => $rows->filter(fn ($row) => $row['blocking'] > 0)->count(),
        ]);
    }

    public function export(MasterDataCompleteness $completeness): StreamedResponse
    {
        $rows = $completeness->report();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['landlord_code', 'landlord', 'property', 'status', 'invoice_ready', 'blocking_items', 'other_items'], ',', '"', '');

            $label = fn ($i) => ($i['level'] === 'landlord' ? 'Landlord: ' : '').$i['label'];

            foreach ($rows as $row) {
                $blocking = array_map($label, array_filter($row['issues'], fn ($i) => $i['blocking']));
                $other = array_map($label, array_filter($row['issues'], fn ($i) => ! $i['blocking']));

                fputcsv($out, [
                    $row['property']->landlord->code,
                    $row['property']->landlord->legal_name,
                    $row['property']->official_name,
                    $row['property']->status->value,
                    $blocking === [] ? 'yes' : 'no',
                    implode('; ', $blocking),
                    implode('; ', $other),
                ], ',', '"', '');
            }

            fclose($out);
        }, 'master-data-completeness-'.Dubai::today()->toDateString().'.csv', ['Content-Type' => 'text/csv']);
    }
}
