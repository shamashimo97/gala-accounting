<?php

namespace App\Http\Controllers;

use App\Models\Landlord;
use App\Models\Statement;
use App\Services\Statements\StatementService;
use App\Support\Dubai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class StatementController extends Controller
{
    public function __construct(private StatementService $statements) {}

    /** Every landlord for one month, with the state of their statement. */
    public function index(Request $request): View
    {
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('period')) ? $request->query('period') : Dubai::today()->subMonthNoOverflow()->format('Y-m');
        $existing = Statement::where('period', $period)->get()->keyBy('landlord_id');

        $rows = Landlord::orderBy('code')->get()->map(function (Landlord $landlord) use ($period, $existing) {
            $data = $this->statements->build($landlord, $period);

            return ['landlord' => $landlord, 'statement' => $existing->get($landlord->id), 'opening' => $data['opening'], 'owner_share' => $data['totals']['owner_share'],
                'paid_out' => $data['paid_out'], 'closing' => $data['closing'], 'active' => $data['properties'] !== [] || $data['payouts'] !== [] || $data['adjustments'] !== [] || (float) $data['closing'] !== 0.0];
        });

        return view('statements.index', ['rows' => $rows, 'period' => $period, 'ended' => $period < Dubai::today()->format('Y-m')]);
    }

    public function show(Landlord $landlord, string $period): View
    {
        $statement = $this->statements->open($landlord, $period);
        $frozen = $statement->data();

        return view('statements.show', [
            'landlord' => $landlord,
            'statement' => $statement,
            's' => $frozen ?? $this->statements->build($landlord, $period),
            'position' => $frozen['position_at_finalisation'] ?? $this->statements->position($landlord),
            'matches' => $this->statements->matchesLedger($statement),
            'ended' => $period < Dubai::today()->format('Y-m'),
        ]);
    }

    public function finalise(Request $request, Statement $statement): RedirectResponse
    {
        $this->statements->finalise($statement, $request->user());

        return back()->with('status', "{$statement->number} is final. Its figures are frozen and the PDF is ready.");
    }

    public function reopen(Request $request, Statement $statement): RedirectResponse
    {
        $this->statements->reopen($statement, $request->input('reason'));

        return back()->with('status', "{$statement->number} reopened as a draft.");
    }

    public function lock(Request $request, Statement $statement): RedirectResponse
    {
        $this->statements->lock($statement, $request->user());

        return back()->with('status', "{$statement->number} locked. Nothing more can be posted to {$statement->landlord->code} in {$statement->period}.");
    }

    public function pdf(Statement $statement): Response
    {
        abort_unless($statement->pdf_path && Storage::disk('documents')->exists($statement->pdf_path), 404);

        return response(Storage::disk('documents')->get($statement->pdf_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$statement->number.'.pdf"',
        ]);
    }
}
