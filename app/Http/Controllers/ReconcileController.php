<?php

namespace App\Http\Controllers;

use App\Models\CleaningCharge;
use App\Models\DtcmRemittance;
use App\Models\Landlord;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Reconciliation\CleaningReconciliation;
use App\Services\Reconciliation\OwnerPayoutReconciliation;
use App\Services\Reconciliation\TourismDirhamReconciliation;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Control screens: Tourism Dirham against DTCM, owner payouts on the 15th–14th cycle, cleaning per reservation. */
class ReconcileController extends Controller
{
    // ---- Tourism Dirham ---------------------------------------------------------------------------

    public function tourismDirham(Request $request, TourismDirhamReconciliation $td): View
    {
        $td->linkAll(); // payments recorded before their bank line arrived link up as soon as it is there

        $to = $request->query('to', Dubai::today()->format('Y-m'));
        $from = $request->query('from', Dubai::today()->subMonths(5)->format('Y-m'));

        return view('reconcile.tourism-dirham', [
            'report' => $td->report((string) $from, (string) $to, (string) $request->query('basis', 'check_in')),
            'properties' => Property::orderBy('official_name')->get(),
            'ledgerPayments' => $td->ledgerPayments()->reject(fn ($e) => $e['linked'])->values(),
            'open' => $request->query('period'),
            'today' => Dubai::today()->toDateString(),
            'methods' => TourismDirhamReconciliation::METHODS,
            'cards' => \App\Models\BankAccount::where('type', 'card')->orderBy('name')->get(),
        ]);
    }

    public function storeRemittance(Request $request, TourismDirhamReconciliation $td): RedirectResponse
    {
        $r = $td->record($request->only(['kind', 'method', 'bank_account_id', 'period', 'property_id', 'amount', 'paid_on', 'reference', 'notes']), $request->file('proof'));

        if ($r->kind === 'waiver') {
            return back()->with('status', "{$r->ref}: {$r->period} recorded as waived by DTCM, with the notice attached.");
        }
        if ($r->method !== 'bank') {
            return back()->with('status', "{$r->ref}: DTCM payment of ".Money::format($r->amount).' recorded and posted (paid by card, no bank line expected).');
        }

        return back()->with('status', "{$r->ref}: DTCM payment of ".Money::format($r->amount).' recorded'
            .($r->journal_entry_id ? ' and tied to the bank payment in the ledger.' : '. No matching bank payment in the ledger yet: it will tie up when the bank statement is imported.'));
    }

    public function linkRemittance(Request $request, DtcmRemittance $remittance, TourismDirhamReconciliation $td): RedirectResponse
    {
        $entry = $td->link($remittance, (int) $request->input('journal_entry_id'));

        return back()->with('status', "{$remittance->ref} tied to {$entry?->ref}.");
    }

    public function reverseRemittance(Request $request, DtcmRemittance $remittance, TourismDirhamReconciliation $td): RedirectResponse
    {
        $td->reverse($remittance, $request->input('reason'));

        return back()->with('status', "{$remittance->ref} reversed.");
    }

    // ---- Owner payouts ----------------------------------------------------------------------------

    public function ownerPayouts(Request $request, OwnerPayoutReconciliation $payouts): View
    {
        // Default: the last cycle that has reached its payout day.
        [$current] = OwnerPayoutReconciliation::cycleOf(Dubai::today());
        $cycle = (string) $request->query('cycle', $current->subMonthNoOverflow()->format('Y-m'));

        return view('reconcile.owner-payouts', ['summary' => $payouts->summary($cycle), 'cycle' => $cycle]);
    }

    public function ownerPayoutsLandlord(Landlord $landlord, OwnerPayoutReconciliation $payouts): View
    {
        return view('reconcile.owner-payouts-landlord', ['landlord' => $landlord, 'cycles' => array_reverse($payouts->cycles($landlord))]);
    }

    // ---- Cleaning ---------------------------------------------------------------------------------

    public function cleaning(Request $request, CleaningReconciliation $cleaning): View
    {
        $month = (string) $request->query('month', Dubai::today()->subMonthNoOverflow()->format('Y-m'));

        return view('reconcile.cleaning', ['report' => $cleaning->report($month), 'show' => $request->query('show', 'all')]);
    }

    public function importCleaning(Request $request, CleaningReconciliation $cleaning): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file']], ['file.required' => 'Choose the cleaning company\'s job list (CSV or Excel).']);
        $r = $cleaning->import($request->file('file'), $request->user()->id);

        return back()->with('status', "{$r['added']} cleaning charge(s) added: {$r['matched']} matched to a reservation, {$r['unmatched']} not matched yet. {$r['skipped']} row(s) skipped (blank, unreadable or already uploaded).");
    }

    public function storeCleaningCharge(Request $request, Reservation $reservation, CleaningReconciliation $cleaning): RedirectResponse
    {
        $cleaning->add($reservation, $request->only(['amount', 'service_date', 'reference', 'notes']), $request->user()->id);

        return back()->with('status', "Cleaning charge added to reservation {$reservation->hostaway_reservation_id}.");
    }

    public function assignCleaningCharge(Request $request, CleaningCharge $charge, CleaningReconciliation $cleaning): RedirectResponse
    {
        $cleaning->assign($charge, (string) $request->input('reservation'));

        return back()->with('status', 'Charge matched to the reservation.');
    }

    public function cleaningBankWords(Request $request, CleaningReconciliation $cleaning): RedirectResponse
    {
        $supplier = $cleaning->setBankWords((string) $request->input('bank_pattern'));

        return back()->with('status', "Payments to {$supplier->name} are now found on the bank by \"{$supplier->bank_pattern}\".");
    }

    public function voidCleaningCharge(CleaningCharge $charge, CleaningReconciliation $cleaning): RedirectResponse
    {
        $cleaning->void($charge);

        return back()->with('status', 'Charge removed from the reconciliation (kept in the audit log).');
    }
}
