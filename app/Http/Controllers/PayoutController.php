<?php

namespace App\Http\Controllers;

use App\Models\Landlord;
use App\Models\Payout;
use App\Models\Reservation;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\MoneyMovements;
use App\Services\Statements\PayoutService;
use App\Services\Statements\StatementService;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Money through Gala's bank: payouts to landlords, channel payouts received, government fees remitted. */
class PayoutController extends Controller
{
    public function index(StatementService $statements, LedgerReports $reports): View
    {
        return view('payouts.index', [
            'payouts' => Payout::with(['landlord', 'recordedBy', 'attachments'])->orderByDesc('id')->paginate(50),
            'landlords' => Landlord::orderBy('code')->get()->map(fn (Landlord $l) => ['landlord' => $l] + $statements->position($l))
                ->filter(fn ($row) => (float) $row['held'] !== 0.0)->values(),
            'govtFeesPayable' => Money::decimal(-$reports->balance('gala', '2100')),
            'today' => Dubai::today()->toDateString(),
        ]);
    }

    public function create(Landlord $landlord, StatementService $statements): View
    {
        return view('payouts.create', ['landlord' => $landlord, 'position' => $statements->position($landlord), 'today' => Dubai::today()->toDateString()]);
    }

    public function store(Request $request, Landlord $landlord, PayoutService $payouts): RedirectResponse
    {
        $payout = $payouts->record($landlord, $request->only(['amount', 'paid_on', 'bank_reference', 'override_reason']), $request->file('proof'));

        return redirect()->route('payouts.index')->with('status', "{$payout->ref}: payout of ".Money::format($payout->amount)." to {$landlord->code} recorded.");
    }

    public function reverse(Request $request, Payout $payout, PayoutService $payouts): RedirectResponse
    {
        $payouts->reverse($payout, $request->input('reason'));

        return back()->with('status', "{$payout->ref} reversed. The money is back in {$payout->landlord->code}'s balance.");
    }

    /** S4: a channel's payout for one reservation arrived in the bank. */
    public function channelReceipt(Request $request, Reservation $reservation, MoneyMovements $money): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'bank_reference' => ['required', 'string', 'max:100'],
        ]);

        $entry = $money->channelPayoutReceived($reservation, Money::fils($data['amount']), $data['date'], $data['bank_reference']);

        return back()->with('status', "Channel payout recorded as {$entry->ref}.");
    }

    /** S6: Tourism Dirham and other government fees paid over to the authority. */
    public function remitGovtFees(Request $request, MoneyMovements $money): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'bank_reference' => ['required', 'string', 'max:100'],
        ]);

        $entry = $money->govtFeesRemitted(Money::fils($data['amount']), $data['date'], $data['bank_reference']);

        return back()->with('status', "Government fee payment recorded as {$entry->ref}.");
    }
}
