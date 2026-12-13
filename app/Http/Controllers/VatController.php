<?php

namespace App\Http\Controllers;

use App\Services\Vat\VatReturnBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class VatController extends Controller
{
    public function __construct(private VatReturnBuilder $vat) {}

    public function index(): RedirectResponse
    {
        return redirect()->route('vat.gala', $this->vat->periodFor());
    }

    public function gala(string $period): View
    {
        $return = $this->vat->build($period);

        return view('vat.gala', [
            'r' => $return,
            'previous' => $this->vat->periodFor(CarbonImmutable::parse($return['from'], 'UTC')->subDay()),
            'next' => $this->vat->periodFor(CarbonImmutable::parse($return['to'], 'UTC')->addDay()),
            'current' => $this->vat->periodFor(),
        ]);
    }

    public function box(string $period, string $box): View
    {
        $return = $this->vat->build($period);
        abort_unless(isset($return['items'][$box]) || $box === 'not-reported', 404);

        return view('vat.box', [
            'r' => $return,
            'box' => $box,
            'label' => $box === 'not-reported' ? 'Not reported on the return' : VatReturnBuilder::BOXES[$box],
            'items' => $box === 'not-reported' ? $return['not_reported'] : $return['items'][$box],
        ]);
    }

    public function export(Request $request, string $period): Response
    {
        $return = $this->vat->build($period);

        if ($request->query('format') === 'json') {
            $payload = array_diff_key($return, array_flip(['items', 'not_reported']));

            return response()->json($payload, 200, ['Content-Disposition' => "attachment; filename=\"vat201-{$period}.json\""], JSON_PRETTY_PRINT);
        }

        return response($this->vat->csv($return), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"vat201-{$period}.csv\""]);
    }
}
