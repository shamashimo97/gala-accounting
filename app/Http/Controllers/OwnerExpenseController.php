<?php

namespace App\Http\Controllers;

use App\Models\OwnerExpense;
use App\Models\Property;
use App\Services\Hostaway\HostawayClient;
use App\Services\Statements\OwnerExpenseService;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** Owner expenses and extras: pulled from Hostaway or entered here, allocated to property statements only. */
class OwnerExpenseController extends Controller
{
    public function __construct(private OwnerExpenseService $expenses) {}

    public function index(Request $request): View
    {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month')) ? $request->query('month') : Dubai::today()->format('Y-m');
        $from = CarbonImmutable::parse($month.'-01');
        $property = $request->integer('property_id') ? Property::find($request->integer('property_id')) : null;

        $rows = OwnerExpense::with(['property', 'listing.property', 'createdBy'])
            ->whereBetween('expense_date', [$from->toDateString(), $from->endOfMonth()->toDateString()])
            ->when($property, fn ($q) => $q->forProperty($property))
            ->when($request->query('show') === 'unassigned', fn ($q) => $q->whereNull('property_id')
                ->where(fn ($q) => $q->whereNull('hostaway_listing_id')->orWhereDoesntHave('listing', fn ($l) => $l->whereNotNull('property_id'))))
            ->orderBy('expense_date')->orderBy('id')->get();

        return view('owner-expenses.index', [
            'rows' => $rows, 'month' => $month, 'property' => $property,
            'properties' => Property::orderBy('official_name')->get(['id', 'code', 'official_name']),
            'configured' => app(HostawayClient::class)->isConfigured(),
        ]);
    }

    public function pull(Request $request): RedirectResponse
    {
        try {
            $c = $this->expenses->pull();
        } catch (Throwable $e) {
            return back()->with('error', 'Hostaway could not be read: '.mb_substr($e->getMessage(), 0, 200));
        }

        return back()->with('status', "Hostaway Expenses & Extras: {$c['fetched']} read, {$c['created']} new, {$c['updated']} changed.");
    }

    public function store(Request $request): RedirectResponse
    {
        $expense = $this->expenses->create($request->all(), $request->user());

        return redirect()->route('owner-expenses.index', ['month' => $expense->expense_date->format('Y-m'), 'property_id' => $expense->property_id])->with('status', 'Added to the owner statement.');
    }

    public function exclude(Request $request, OwnerExpense $expense): RedirectResponse
    {
        $exclude = $request->boolean('exclude');
        $this->expenses->exclude($expense, $exclude, $request->input('reason'), $request->user());

        return back()->with('status', $exclude ? 'Kept off the owner statement.' : 'Back on the owner statement.');
    }

    public function assign(Request $request, OwnerExpense $expense): RedirectResponse
    {
        $this->expenses->assign($expense, $request->integer('property_id') ? Property::findOrFail($request->integer('property_id')) : null);

        return back()->with('status', 'Property updated.');
    }
}
