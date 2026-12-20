<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\PropertyStatement;
use App\Services\Statements\PropertyStatementService;
use App\Support\Dubai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class PropertyStatementController extends Controller
{
    public function __construct(private PropertyStatementService $statements) {}

    /** Every property for one month, with the state of its statement. */
    public function index(Request $request): View
    {
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('period')) ? $request->query('period') : Dubai::today()->subMonthNoOverflow()->format('Y-m');
        $existing = PropertyStatement::where('period', $period)->get()->keyBy('property_id');
        $landlord = $request->integer('landlord') ?: null;

        $rows = $this->statements->propertiesFor($period)
            ->when($landlord, fn ($c) => $c->where('landlord_id', $landlord))
            ->map(function (Property $property) use ($period, $existing) {
                $statement = $existing->get($property->id);
                $data = $statement?->data() ?? $this->statements->build($property, $period, false);

                return ['property' => $property, 'statement' => $statement, 'totals' => $data['totals'], 'kpis' => $data['kpis'], 'future' => $data['future_totals'],
                    'expenses_total' => $data['expenses_total'] ?? '0.00', 'net_to_owner' => $data['net_to_owner'] ?? $data['totals']['owner_share']];
            });

        return view('property-statements.index', ['rows' => $rows, 'period' => $period, 'ended' => $this->statements->ended($period)]);
    }

    public function show(Property $property, string $period): View
    {
        $statement = $this->statements->open($property, $period);

        return view('property-statements.show', [
            'property' => $property,
            'statement' => $statement,
            's' => $statement->data() ?? $this->statements->build($property, $period),
            'ended' => $this->statements->ended($period),
        ]);
    }

    /** Re-pull Hostaway for the property-month and compare with the books (and finalise if clean and ended). */
    public function generate(Request $request, Property $property, string $period): RedirectResponse
    {
        $statement = $this->statements->generate($property, $period, 'user', $request->user());

        return redirect()->route('property-statements.show', [$property, $period])->with('status', match (true) {
            $statement->status === PropertyStatement::FINAL => "{$statement->number} reconciled with Hostaway and finalised.",
            filled($statement->reconciliation['pull_error'] ?? null) => "Hostaway could not be re-pulled: {$statement->reconciliation['pull_error']}",
            default => "{$statement->number} reconciled with Hostaway: {$statement->differences} difference(s).",
        });
    }

    /** Generate every property's statement for the month. */
    public function generateAll(Request $request): RedirectResponse
    {
        $period = (string) $request->input('period');
        $done = 0;
        foreach ($this->statements->propertiesFor($period) as $property) {
            $this->statements->generate($property, $period, 'user', $request->user());
            $done++;
        }

        return redirect()->route('property-statements.index', ['period' => $period])->with('status', "{$done} property statements reconciled with Hostaway.");
    }

    public function finalise(Request $request, PropertyStatement $statement): RedirectResponse
    {
        $this->statements->finalise($statement, $request->user());

        return back()->with('status', "{$statement->number} is final. Its figures are frozen and the PDF is ready.");
    }

    public function reopen(Request $request, PropertyStatement $statement): RedirectResponse
    {
        $this->statements->reopen($statement, $request->input('reason'));

        return back()->with('status', "{$statement->number} reopened as a draft.");
    }

    public function pdf(PropertyStatement $statement): Response
    {
        abort_unless($statement->pdf_path && Storage::disk('documents')->exists($statement->pdf_path), 404);

        return response(Storage::disk('documents')->get($statement->pdf_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$statement->number.'.pdf"',
        ]);
    }
}
