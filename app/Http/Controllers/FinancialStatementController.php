<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Landlord;
use App\Services\Ledger\FinancialStatementExport;
use App\Services\Ledger\FinancialStatements;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** Profit and loss, balance sheet, cash flow and trial balance, for Gala Guests or one landlord's book. */
class FinancialStatementController extends Controller
{
    public function __construct(private FinancialStatements $fs, private FinancialStatementExport $export) {}

    public function index(Request $request): View|Response
    {
        [$landlord, $period] = $this->scope($request);
        $pack = $this->export->pack($landlord ? Account::LANDLORD : Account::GALA, $landlord, $period);

        return match ($request->query('format')) {
            'pdf' => response($this->export->pdf($pack), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$this->export->filename($pack, 'pdf').'"',
            ]),
            'xlsx' => response($this->export->xlsx($pack), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$this->export->filename($pack, 'xlsx').'"',
            ]),
            default => view('financials.index', [
                'p' => $pack,
                'landlords' => Landlord::orderBy('code')->get(['id', 'code', 'legal_name']),
                'filters' => $request->only(['landlord_id', 'preset', 'from', 'to', 'compare']),
            ]),
        };
    }

    /** @return array{0: ?Landlord, 1: array} */
    private function scope(Request $request): array
    {
        $landlord = $request->filled('landlord_id') ? Landlord::findOrFail($request->integer('landlord_id')) : null;
        $compare = array_key_exists((string) $request->query('compare'), FinancialStatements::COMPARE) ? $request->query('compare') : 'previous';
        $preset = $request->filled('from') || $request->filled('to') ? 'custom' : $request->query('preset');

        return [$landlord, $this->fs->period($preset, $request->query('from'), $request->query('to'), $compare)];
    }
}
