<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Channel;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\ManualJournals;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LedgerController extends Controller
{
    public function __construct(private LedgerReports $reports) {}

    /** Both books at a glance: Gala's position and every landlord with its mirror check. */
    public function index(): View
    {
        $landlords = Landlord::orderBy('code')->get()->map(fn (Landlord $landlord) => ['landlord' => $landlord] + $this->reports->mirror($landlord));

        return view('ledger.index', [
            'landlords' => $landlords,
            'gala' => $this->reports->trialBalance(Account::GALA),
            'held' => Money::decimal($landlords->sum(fn ($row) => Money::fils($row['client_money']))),
            'problems' => $this->reports->integrityProblems(),
        ]);
    }

    public function journals(Request $request): View
    {
        $filters = $request->only(['book', 'landlord_id', 'stage', 'kind', 'pair_id', 'reversals', 'month', 'q']);

        $entries = JournalEntry::query()->with(['landlord', 'reservation', 'reversal', 'reverses'])->withSum('lines as total', 'debit')
            ->when($filters['book'] ?? null, fn ($q, $book) => $q->where('book', $book))
            ->when($filters['landlord_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w->where('landlord_id', $id)
                ->orWhereHas('lines', fn ($l) => $l->where('landlord_id', $id))))
            ->when($filters['stage'] ?? null, fn ($q, $stage) => $q->where('stage', $stage))
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($filters['pair_id'] ?? null, fn ($q, $pair) => $q->where('pair_id', $pair))
            ->when(($filters['reversals'] ?? '') === 'only', fn ($q) => $q->where(fn ($w) => $w->whereNotNull('reverses_id')->orWhereHas('reversal')))
            ->when(($filters['reversals'] ?? '') === 'hide', fn ($q) => $q->standing())
            ->when(preg_match('/^\d{4}-\d{2}$/', $filters['month'] ?? ''), fn ($q) => $q->whereBetween('entry_date', [$filters['month'].'-01', date('Y-m-t', strtotime($filters['month'].'-01')).' 23:59:59']))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w->where('ref', 'like', "%{$term}%")
                ->orWhereHas('reservation', fn ($r) => $r->where('hostaway_reservation_id', $term))))
            ->orderByDesc('entry_date')->orderByDesc('id');

        return view('ledger.journals', [
            'entries' => $entries->paginate(50)->withQueryString(),
            'filters' => $filters,
            'landlords' => Landlord::orderBy('code')->get(['id', 'code', 'legal_name']),
        ]);
    }

    /** One entry, with the other side of its pair next to it. */
    public function entry(JournalEntry $entry): View
    {
        $sides = ($entry->pair_id ? JournalEntry::where('pair_id', $entry->pair_id)->orderBy('book')->get() : collect([$entry]))
            ->load(['lines.account', 'lines.landlord', 'lines.channel', 'landlord', 'reservation', 'document', 'reverses', 'reversal', 'createdBy']);

        return view('ledger.entry', ['entry' => $entry, 'sides' => $sides]);
    }

    public function trialBalance(Request $request): View|StreamedResponse
    {
        $landlord = $request->filled('landlord_id') ? Landlord::findOrFail($request->integer('landlord_id')) : null;
        $asOf = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('as_of')) ? $request->query('as_of') : null;
        $book = $landlord ? Account::LANDLORD : Account::GALA;
        $tb = $this->reports->trialBalance($book, $landlord?->id, $asOf);

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($tb) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Code', 'Account', 'Type', 'Debit', 'Credit']);
                foreach ($tb['rows']->where('active', true) as $row) {
                    fputcsv($out, [$row['account']->code, $row['account']->name, $row['account']->type, Money::decimal($row['debit']), Money::decimal($row['credit'])]);
                }
                fputcsv($out, ['', 'Total', '', $tb['debit'], $tb['credit']]);
                fclose($out);
            }, 'trial-balance-'.($landlord?->code ?? 'gala-guests').'-'.($asOf ?? now(config('gala.timezone'))->toDateString()).'.csv', ['Content-Type' => 'text/csv']);
        }

        return view('ledger.trial-balance', [
            'tb' => $tb, 'landlord' => $landlord, 'asOf' => $asOf,
            'landlords' => Landlord::orderBy('code')->get(['id', 'code', 'legal_name']),
        ]);
    }

    /** One account's entries with a running balance. */
    public function account(Request $request, Account $account): View
    {
        $landlord = $request->filled('landlord_id') ? Landlord::findOrFail($request->integer('landlord_id')) : null;
        abort_if($account->book === Account::LANDLORD && $landlord === null, 404);

        return view('ledger.account', [
            'account' => $account,
            'landlord' => $landlord,
            'rows' => $this->reports->accountLedger($account, $account->book === Account::LANDLORD ? $landlord->id : null,
                $account->book === Account::GALA && $landlord ? ['landlord_id' => $landlord->id] : []),
        ]);
    }

    /** A landlord's ledger, with a toggle between the landlord's own book and Gala's client money account. */
    public function landlord(Request $request, Landlord $landlord): View
    {
        $view = $request->query('view') === 'gala' ? 'gala' : 'landlord';

        return view('ledger.landlord', [
            'landlord' => $landlord,
            'view' => $view,
            'mirror' => $this->reports->mirror($landlord),
            'tb' => $this->reports->trialBalance(Account::LANDLORD, $landlord->id),
            'rows' => $view === 'gala'
                ? $this->reports->accountLedger(Account::of(Account::GALA, Account::CLIENT_MONEY), null, ['landlord_id' => $landlord->id])
                : $this->reports->accountLedger(Account::of(Account::LANDLORD, Account::DUE_FROM_GALA), $landlord->id),
        ]);
    }

    public function create(): View
    {
        return view('ledger.create', [
            'accounts' => Account::orderBy('code')->get()->groupBy('book'),
            'landlords' => Landlord::orderBy('code')->get(['id', 'code', 'legal_name']),
            'channels' => Channel::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, ManualJournals $manual): RedirectResponse
    {
        $entries = $manual->post($request->only(['scope', 'date', 'memo', 'landlord_id', 'lines', 'landlord_lines']));

        return redirect()->route('ledger.entry', $entries[0])->with('status', 'Posted '.implode(' and ', array_map(fn ($e) => $e->ref, $entries)).'.');
    }
}
