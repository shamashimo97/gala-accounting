<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\BankLineMatch;
use App\Models\BankMatchRule;
use App\Models\BankParserProfile;
use App\Models\Channel;
use App\Models\ExpectedMovement;
use App\Models\Landlord;
use App\Models\Property;
use App\Models\StatementImport;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\BankAi;
use App\Services\Bank\BankCycles;
use App\Services\Bank\BankMatching;
use App\Services\Bank\ReservationAllocator;
use App\Services\Bank\BankReports;
use App\Services\Bank\BankStatements;
use App\Services\Bank\ExpectedMovements;
use App\Services\Bank\HandRecords;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The Bank module's screens. Every action goes through a service in App\Services\Bank, so the MCP server can call the same ones. */
class BankController extends Controller
{
    public function __construct(
        private BankCycles $cycles, private BankStatements $statements, private BankMatching $matching,
        private ExpectedMovements $expected, private BankReports $reports,
    ) {}

    // ---- Bank cycles ----------------------------------------------------------------------------

    public function index(Request $request): View
    {
        $this->cycles->ensureAll();
        $this->expected->sync();

        $period = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('period')) ? $request->query('period') : null;
        $periods = BankCycle::select('period')->distinct()->orderByDesc('period')->pluck('period');
        $period ??= $periods->first(fn ($p) => $p <= Dubai::today()->format('Y-m')) ?? $periods->first();

        return view('bank.index', [
            'kpis' => $this->reports->kpis(),
            'accounts' => BankAccount::where('active', true)->orderBy('id')->get(),
            'cycles' => BankCycle::where('period', $period)->with('account')->orderBy('bank_account_id')->orderBy('number')->get()->groupBy('bank_account_id'),
            'due' => $this->cycles->due(),
            'period' => $period, 'periods' => $periods,
            'counts' => BankLine::whereNotNull('bank_cycle_id')->selectRaw('bank_cycle_id, status, COUNT(*) AS n')->groupBy('bank_cycle_id', 'status')->get()->groupBy('bank_cycle_id'),
        ]);
    }

    public function cycle(BankCycle $cycle): View
    {
        return view('bank.cycle', [
            'cycle' => $cycle->load('account'),
            'report' => $this->cycles->report($cycle),
            'lines' => $cycle->lines()->with(['matches.expected', 'matches.journalEntry', 'import'])->orderBy('booked_on')->orderBy('id')->get(),
            'untied' => $this->cycles->untiedLines($cycle)->pluck('id')->all(),
            'imports' => StatementImport::where('bank_account_id', $cycle->bank_account_id)->where('status', 'committed')
                ->whereDate('from_date', '<=', $cycle->to_date->toDateString())->whereDate('to_date', '>=', $cycle->from_date->toDateString())->with('importedBy')->orderBy('id')->get(),
            'previous' => $this->cycles->previous($cycle),
        ]);
    }

    public function lock(Request $request, BankCycle $cycle): RedirectResponse
    {
        $this->cycles->lock($cycle, $request->user());

        return back()->with('status', "{$cycle->account->name} {$cycle->label()} is locked.");
    }

    public function unlock(Request $request, BankCycle $cycle): RedirectResponse
    {
        $this->cycles->unlock($cycle, $request->user(), $request->input('unlock_reason'));

        return back()->with('status', "{$cycle->account->name} {$cycle->label()} is unlocked. The reason is in the audit log.");
    }

    public function noMovement(Request $request, BankCycle $cycle): RedirectResponse
    {
        $data = $request->validate(['closing' => ['required', 'regex:/^-?\d{1,11}(\.\d{1,2})?$/']]);
        $this->cycles->confirmNoMovement($cycle, $data['closing'], $request->user());

        return back()->with('status', "{$cycle->label()} confirmed with no movement.");
    }

    public function closing(Request $request, BankCycle $cycle): RedirectResponse
    {
        $data = $request->validate(['closing' => ['required', 'regex:/^-?\d{1,11}(\.\d{1,2})?$/']]);
        $this->cycles->setStatementClosing($cycle, $data['closing']);

        return back()->with('status', 'Statement closing balance saved.');
    }

    public function statement(Request $request, BankAccount $account, string $format): Response
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $name = 'bank-reconciliation_'.str($account->name)->slug().'_'.$data['from'].'_to_'.$data['to'];

        return $format === 'pdf'
            ? response($this->reports->reconciliationPdf($account, $data['from'], $data['to']), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$name}.pdf\""])
            : response($this->reports->reconciliationXlsx($account, $data['from'], $data['to']), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
            ]);
    }

    // ---- Accounts -------------------------------------------------------------------------------

    public function accounts(): View
    {
        return view('bank.accounts', [
            'accounts' => BankAccount::with(['ledgerAccount', 'profile'])->orderBy('id')->get(),
            'profiles' => BankParserProfile::orderBy('name')->pluck('name', 'id'),
            'balances' => BankAccount::all()->mapWithKeys(fn (BankAccount $a) => [$a->id => $this->cycles->balanceAt($a, Dubai::today()->toDateString())]),
        ]);
    }

    public function storeAccount(Request $request, BankAccounts $accounts): RedirectResponse
    {
        $account = $accounts->create($request->only(['name', 'bank', 'iban', 'currency', 'type', 'opening_balance', 'opening_rate', 'opening_date', 'bank_parser_profile_id']), $request->user());

        return back()->with('status', "{$account->name} added with ledger account {$account->glCode()}.");
    }

    public function updateAccount(Request $request, BankAccount $account, BankAccounts $accounts): RedirectResponse
    {
        $accounts->update($account, $request->only(['name', 'bank', 'bank_parser_profile_id']) + ['active' => $request->boolean('active')] + array_filter(['iban' => $request->input('iban')]));

        return back()->with('status', "{$account->name} saved.");
    }

    // ---- Upload ---------------------------------------------------------------------------------

    public function upload(BankAi $ai): View
    {
        $this->cycles->ensureAll();

        return view('bank.upload', [
            'accounts' => BankAccount::where('active', true)->orderBy('id')->get(),
            'due' => $this->cycles->due(),
            'previews' => StatementImport::where('kind', StatementImport::BANK)->where('status', 'preview')->with(['bankAccount', 'importedBy'])->latest('id')->get(),
            'recent' => StatementImport::where('kind', StatementImport::BANK)->where('status', 'committed')->whereNotNull('bank_account_id')->with(['bankAccount', 'importedBy'])->latest('id')->limit(20)->get(),
            'ai' => $ai->enabled(),
        ]);
    }

    public function preview(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('active', true)],
            'file' => ['required', 'file', 'max:20480', 'extensions:csv,txt,xlsx,pdf,xml,sta,mt940,940'],
        ]);
        $import = $this->statements->preview(BankAccount::findOrFail($data['bank_account_id']), $request->file('file'));

        return redirect()->route('bank.imports.show', $import);
    }

    public function showImport(StatementImport $import): View
    {
        abort_unless($import->kind === StatementImport::BANK && $import->bank_account_id, 404);

        return view('bank.import', [
            'import' => $import->load(['bankAccount', 'importedBy']),
            'preview' => $import->status === 'preview' ? $import->preview : null,
            'lines' => $import->status === 'committed' ? $import->bankLines()->with('cycle')->orderBy('booked_on')->orderBy('id')->get() : collect(),
            'fields' => ['date' => 'Date', 'value_date' => 'Value date (optional)', 'description' => 'Description', 'reference' => 'Reference (optional)',
                'amount' => 'Amount (one signed column)', 'debit' => 'Money out column', 'credit' => 'Money in column', 'balance' => 'Running balance (optional)'],
        ]);
    }

    public function remap(Request $request, StatementImport $import): RedirectResponse
    {
        $data = $request->validate([
            'columns' => ['nullable', 'array'], 'columns.*' => ['nullable', 'string', 'max:120'],
            'date_format' => ['nullable', 'string', 'max:20'], 'invert_sign' => ['nullable', 'boolean'],
            'opening_balance' => ['nullable', 'regex:/^-?[\d,]{1,14}(\.\d{1,2})?$/'], 'closing_balance' => ['nullable', 'regex:/^-?[\d,]{1,14}(\.\d{1,2})?$/'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0'], 'save_profile' => ['nullable', 'string', 'max:80'],
        ]);
        $this->statements->remap($import, ['invert_sign' => $request->boolean('invert_sign')] + $data);

        return back()->with('status', 'Read again with the new settings.');
    }

    public function confirmImport(Request $request, StatementImport $import): RedirectResponse
    {
        $import = $this->statements->confirm($import, $request->user());
        $suggested = $import->bankLines()->where('status', 'suggested')->count();

        return redirect()->route('bank.review', ['account' => $import->bank_account_id])
            ->with('status', "{$import->rows} bank lines committed from {$import->original_name}. {$suggested} matched automatically and waiting for your confirmation.");
    }

    public function discardImport(StatementImport $import): RedirectResponse
    {
        $this->statements->discard($import);

        return redirect()->route('bank.upload')->with('status', 'The preview was discarded. Nothing was imported.');
    }

    /** The original file, exactly as uploaded. */
    public function file(StatementImport $import): StreamedResponse
    {
        abort_unless($import->kind === StatementImport::BANK && Storage::disk('local')->exists($import->path), 404);

        return Storage::disk('local')->download($import->path, $import->original_name);
    }

    // ---- Match review and the unexpected queue --------------------------------------------------

    public function review(Request $request): View
    {
        $queue = in_array($request->query('queue'), ['review', 'unmatched', 'unexpected', 'matched', 'all'], true) ? $request->query('queue') : 'open';
        $account = BankAccount::find($request->query('account'));
        $cycle = BankCycle::find($request->query('cycle'));

        $lines = BankLine::whereNotNull('bank_account_id')
            ->when($account, fn ($q) => $q->where('bank_account_id', $account->id))
            ->when($cycle, fn ($q) => $q->where('bank_cycle_id', $cycle->id))
            ->when($queue === 'open', fn ($q) => $q->where('status', '!=', 'matched'))
            ->when($queue === 'review', fn ($q) => $q->where('status', 'suggested'))
            ->when($queue === 'unmatched', fn ($q) => $q->where('status', 'unmatched'))
            ->when($queue === 'unexpected', fn ($q) => $q->where('status', 'unmatched')->whereNull('suggestion'))
            ->when($queue === 'matched', fn ($q) => $q->where('status', 'matched'))
            ->with(['account', 'cycle'])->orderBy('booked_on')->orderBy('id')->limit(400)->get();

        $line = $lines->firstWhere('id', (int) $request->query('line')) ?? BankLine::whereNotNull('bank_account_id')->find($request->query('line')) ?? $lines->first();
        $filters = array_filter(['queue' => $request->query('queue'), 'account' => $account?->id, 'cycle' => $cycle?->id]);

        return view('bank.review', [
            'lines' => $lines, 'line' => $line?->load(['account', 'cycle', 'import', 'matches.expected', 'matches.journalEntry', 'matches.createdBy', 'matches.attachments', 'matchHistory.expected']),
            'queue' => $queue, 'account' => $account, 'cycle' => $cycle, 'filters' => $filters,
            'accounts' => BankAccount::where('active', true)->orderBy('id')->get(),
            'kpis' => $this->reports->kpis(),
        ] + ($line && ! $line->isMatched() ? $this->workbench($line, (string) $request->query('q')) : []));
    }

    /** What the right-hand pane needs to match one open line. */
    private function workbench(BankLine $line, string $search): array
    {
        $suggestion = $line->suggestion ?? [];
        $picked = collect($suggestion['parts'] ?? [])->mapWithKeys(fn ($p) => [$p['expected_id'] => abs((int) $p['amount'])]);
        $needle = BankMatchRule::normalise($search);
        $amount = abs(Money::fils($line->amount));

        $candidates = $this->matching->candidates($line)->load(['channel', 'landlord'])
            ->when($needle !== '', fn ($set) => $set->filter(fn ($m) => str_contains(BankMatchRule::normalise($m->reference.' '.$m->description.' '.$m->batch_reference), $needle) || $picked->has($m->id)))
            ->sortBy(fn (ExpectedMovement $m) => [$picked->has($m->id) ? 0 : 1, abs(Money::fils($m->bankAmount()) - Money::fils($m->matched_amount) - $amount), $m->expected_date->toDateString()])
            ->take(80)->values();

        return [
            'likely' => Money::fils($line->amount) > 0 ? app(ReservationAllocator::class)->rank($line, $search, 6) : collect(),
            'suggestion' => $suggestion, 'picked' => $picked, 'candidates' => $candidates, 'search' => $search,
            'locked' => $line->cycle?->isLocked() ?? false,
            'otherAccounts' => BankAccount::where('active', true)->where('id', '!=', $line->bank_account_id)->orderBy('id')->get(),
            'counterparts' => BankLine::where('bank_account_id', '!=', $line->bank_account_id)->whereNotNull('bank_account_id')->where('status', '!=', 'matched')
                ->where('amount', Money::decimal(-Money::fils($line->amount)))->with('account')->orderBy('booked_on')->limit(10)->get(),
            'glAccounts' => Account::where('book', Account::GALA)->whereNull('dimension')->whereNotIn('id', BankAccount::pluck('account_id'))
                ->orderBy('code')->get()->mapWithKeys(fn (Account $a) => [$a->code => $a->code.' '.$a->name]),
            'landlords' => Landlord::orderBy('code')->get()->mapWithKeys(fn (Landlord $l) => [$l->id => $l->code.' '.$l->legal_name]),
            'properties' => Property::with('landlord')->orderBy('official_name')->get()->mapWithKeys(fn (Property $p) => [$p->id => $p->official_name.' · '.$p->landlord?->code.($p->size_sqft ? ' · '.number_format((float) $p->size_sqft).' sq ft' : '')]),
            'channels' => Channel::orderBy('sort')->pluck('name', 'id'),
            'explanations' => collect(BankLineMatch::EXPLANATIONS)->when(! $line->account->holdsClientMoney(), fn ($c) => $c->except(['owner_contribution', 'owner_payment', 'owner_payout']))
                ->when($line->account->holdsClientMoney() && ! $line->account->isMixed(), fn ($c) => $c->except('other'))->all(),
        ];
    }

    public function confirmLine(Request $request, BankLine $line): RedirectResponse
    {
        $data = $request->validate([
            'pick' => ['nullable', 'array'], 'pick.*' => ['integer'],
            'amount' => ['nullable', 'array'], 'amount.*' => ['nullable', 'regex:/^[\d,]{1,14}(\.\d{1,2})?$/'],
            'variances' => ['nullable', 'array', 'max:6'],
            'variances.*.category' => ['nullable', Rule::in(array_keys(BankLineMatch::VARIANCES))],
            'variances.*.amount' => ['nullable', 'regex:/^-?[\d,]{1,14}(\.\d{1,2})?$/'],
            'variances.*.note' => ['nullable', 'string', 'max:255'],
            'variances.*.expected_id' => ['nullable', 'integer'],
            'variances.*.channel_id' => ['nullable', 'integer'],
            'variances.*.attachment' => ['nullable', 'file', 'max:10240', 'extensions:pdf,jpg,jpeg,png,webp,csv,xlsx,txt'],
            'explain.category' => ['nullable', Rule::in(array_keys(BankLineMatch::EXPLANATIONS))],
            'explain.amount' => ['nullable', 'regex:/^-?[\d,]{1,14}(\.\d{1,2})?$/'],
            'explain.gl_account' => ['nullable', 'string', 'max:10'],
            'explain.landlord_id' => ['nullable', 'integer'], 'explain.channel_id' => ['nullable', 'integer'],
            'explain.note' => ['nullable', 'string', 'max:255'], 'explain.save_rule' => ['nullable', 'string', 'max:100'],
            'explain.attachment' => ['nullable', 'file', 'max:10240', 'extensions:pdf,jpg,jpeg,png,webp,csv,xlsx,txt'],
            'explain.split' => ['nullable', 'array', 'max:40'], 'explain.split.*.property_id' => ['nullable', 'integer'],
            'explain.split.*.amount' => ['nullable', 'regex:/^-?[\d,]{1,14}(\.\d{1,2})?$/'], 'explain.split.*.note' => ['nullable', 'string', 'max:255'],
            'transfer_line_id' => ['nullable', 'integer'], 'transfer_account_id' => ['nullable', 'integer'],
        ]);

        $total = Money::fils($line->amount);
        $sign = $total > 0 ? 1 : -1;
        $number = fn ($value) => Money::fils(str_replace(',', '', (string) $value));
        $plan = ['parts' => [], 'variances' => [], 'explanations' => []];

        foreach ($data['pick'] ?? [] as $id) {
            $plan['parts'][] = ['expected_id' => (int) $id, 'amount' => $sign * abs($number($data['amount'][$id] ?? 0))];
        }
        foreach ($data['variances'] ?? [] as $i => $v) {
            if (filled($v['amount'] ?? null) && $number($v['amount']) !== 0) {
                $plan['variances'][] = ['category' => $v['category'] ?? '', 'amount' => $number($v['amount']), 'note' => $v['note'] ?? '', 'expected_id' => $v['expected_id'] ?? null,
                    'channel_id' => $v['channel_id'] ?? null, 'attachment' => $request->file("variances.{$i}.attachment")];
            }
        }

        $explain = $data['explain'] ?? [];
        if (($explain['category'] ?? null) === 'transfer') {
            $plan['transfer_line_id'] = $data['transfer_line_id'] ?? null;
            $plan['transfer_account_id'] = $data['transfer_account_id'] ?? null;
        } elseif (($explain['category'] ?? null) === 'owner_payment') {
            // A bulk payment for several units: one part per unit, each landing on that unit's owner.
            // Amounts come from the building's invoice; left empty, the rest is shared by unit size (sq ft).
            $rows = array_values(array_filter($explain['split'] ?? [], fn ($row) => filled($row['property_id'] ?? null) || filled($row['amount'] ?? null)));
            $rest = abs($total) - array_sum(array_map(fn ($row) => abs($number($row['amount'] ?? 0)), $rows));
            $blank = array_values(array_filter(array_map(fn ($row) => blank($row['amount'] ?? null) ? (int) ($row['property_id'] ?? 0) : null, $rows)));
            $bySize = $blank && $rest > 0 ? BankMatching::splitBySize($rest, $blank) : [];
            foreach ($rows as $row) {
                $value = filled($row['amount'] ?? null) ? abs($number($row['amount'])) : ($bySize[(int) ($row['property_id'] ?? 0)] ?? 0);
                $plan['explanations'][] = ['category' => 'owner_payment', 'property_id' => $row['property_id'] ?? null, 'amount' => $sign * $value,
                    'note' => ($row['note'] ?? null) ?: ($explain['note'] ?? ''), 'attachment' => $request->file('explain.attachment')];
            }
        } elseif (filled($explain['category'] ?? null)) {
            $rest = $total - array_sum(array_column($plan['parts'], 'amount')) - array_sum(array_column($plan['variances'], 'amount'));
            $plan['explanations'][] = ['amount' => filled($explain['amount'] ?? null) ? $number($explain['amount']) : $rest, 'attachment' => $request->file('explain.attachment')] + $explain;
        }

        $this->matching->confirm($line, $plan, $request->user());

        return $this->next($request, $line, 'Matched and posted at the bank date '.$line->booked_on->format('d M Y').'.');
    }

    public function confirmMany(Request $request): RedirectResponse
    {
        $data = $request->validate(['lines' => ['required', 'array', 'min:1'], 'lines.*' => ['integer']]);
        $result = $this->matching->confirmMany(BankLine::whereIn('id', $data['lines'])->where('status', 'suggested')->orderBy('booked_on')->orderBy('id')->get(), $request->user());

        $message = "{$result['confirmed']} ".str('line')->plural($result['confirmed']).' confirmed and posted.';
        $back = back()->with('status', $message);

        return $result['failed'] === [] ? $back : $back->with('warning', count($result['failed']).' could not be confirmed in bulk and need a look: '.collect($result['failed'])->unique()->take(3)->implode(' '));
    }

    public function unmatch(Request $request, BankLine $line): RedirectResponse
    {
        $this->matching->unmatch($line, $request->input('reason'), $request->user());

        return back()->with('status', 'The match was undone and its journal entries reversed. The line is open again.');
    }

    public function suggest(Request $request): RedirectResponse
    {
        $found = BankAccount::where('active', true)->when($request->input('account'), fn ($q, $id) => $q->where('id', $id))->get()
            ->sum(fn (BankAccount $account) => $this->matching->suggestForAccount($account));
        BankAccount::where('active', true)->get()->each(fn (BankAccount $a) => $this->cycles->refreshAccount($a));

        return back()->with('status', "Matching ran again: {$found} open ".str('line')->plural($found).' now have a suggestion.');
    }

    /** "Allocate to reservation": the money is a guest's payment for one (or more) reservations. */
    public function allocate(Request $request, BankLine $line, ReservationAllocator $allocator): RedirectResponse
    {
        $data = $request->validate(['reservations' => ['required', 'array', 'min:1', 'max:40'], 'reservations.*' => ['integer'], 'note' => ['nullable', 'string', 'max:255']]);
        $allocator->allocate($line, $data['reservations'], $request->user(), $data['note'] ?? null);

        return $this->next($request, $line, 'Allocated to the reservation and posted at the bank date '.$line->booked_on->format('d M Y').'.');
    }

    /** Allocate every open credit whose guest and amount clearly point at one reservation. */
    public function allocateConfident(Request $request, ReservationAllocator $allocator): RedirectResponse
    {
        $lines = BankLine::whereNotNull('bank_account_id')->where('status', '!=', 'matched')->where('amount', '>', 0)
            ->when($request->input('account'), fn ($q, $id) => $q->where('bank_account_id', $id))
            ->whereHas('cycle', fn ($q) => $q->where('status', '!=', 'locked'))->orderBy('booked_on')->orderBy('id')->get();
        $result = $allocator->allocateConfident($lines, $request->user());
        $done = count($result['allocated']);
        $back = back()->with('status', "{$done} ".str('credit')->plural($done).' allocated to reservations. '.$result['skipped'].' need a person to choose.');

        return $result['failed'] === [] ? $back : $back->with('warning', count($result['failed']).' could not be allocated: '.collect($result['failed'])->unique()->take(3)->implode(' '));
    }

    public function expectFromLine(Request $request, BankLine $line): RedirectResponse
    {
        $this->matching->createExpectedFromLine($line, $request->only(['description', 'category', 'gl_account', 'landlord_id', 'channel_id']), $request->user());
        $this->matching->suggestForAccount($line->account);

        return back()->with('status', 'Added to the expected movements. It is now offered as a match for this line.');
    }

    /** After confirming, move on to the next open line of the same queue. */
    private function next(Request $request, BankLine $line, string $status): RedirectResponse
    {
        $filters = array_filter($request->only(['queue', 'account', 'cycle']));
        $next = BankLine::whereNotNull('bank_account_id')->where('status', '!=', 'matched')
            ->when($filters['account'] ?? null, fn ($q, $id) => $q->where('bank_account_id', $id))
            ->when($filters['cycle'] ?? null, fn ($q, $id) => $q->where('bank_cycle_id', $id))
            ->where(fn ($q) => $q->whereDate('booked_on', '>', $line->booked_on->toDateString())->orWhere(fn ($w) => $w->whereDate('booked_on', $line->booked_on->toDateString())->where('id', '>', $line->id)))
            ->orderBy('booked_on')->orderBy('id')->first();

        return redirect()->route('bank.review', $filters + array_filter(['line' => $next?->id]))->with('status', $status);
    }

    // ---- Expected payouts, missing money, variances, rules --------------------------------------

    public function expected(Request $request): View
    {
        $this->expected->sync();
        $status = in_array($request->query('status'), ['open', 'matched', 'written_off', 'all'], true) ? $request->query('status') : 'open';
        $source = array_key_exists((string) $request->query('source'), ExpectedMovement::SOURCES) ? $request->query('source') : null;

        return view('bank.expected', [
            'movements' => ExpectedMovement::query()
                ->when($status === 'open', fn ($q) => $q->open())
                ->when(in_array($status, ['matched', 'written_off'], true), fn ($q) => $q->where('status', $status))
                ->when($source, fn ($q) => $q->where('source', $source))
                ->when($request->query('channel'), fn ($q, $id) => $q->where('channel_id', $id))
                ->with(['channel', 'landlord', 'reservation'])->orderBy('expected_date')->orderBy('id')->paginate(100)->withQueryString(),
            'status' => $status, 'source' => $source,
            'forecast' => $this->reports->forecast(), 'daysToPay' => $this->reports->daysToPay(), 'ageing' => $this->reports->otaAgeing(),
            'channels' => Channel::orderBy('sort')->pluck('name', 'id'),
            'landlords' => Landlord::orderBy('code')->get()->mapWithKeys(fn (Landlord $l) => [$l->id => $l->code.' '.$l->legal_name]),
            'glAccounts' => Account::where('book', Account::GALA)->whereNull('dimension')->whereNotIn('id', BankAccount::pluck('account_id'))
                ->orderBy('code')->get()->mapWithKeys(fn (Account $a) => [$a->code => $a->code.' '.$a->name]),
            'kpis' => $this->reports->kpis(),
        ]);
    }

    public function storeExpected(Request $request): RedirectResponse
    {
        $movement = $this->expected->createManual($request->only(['direction', 'account_type', 'description', 'reference', 'amount', 'expected_date', 'category', 'gl_account', 'landlord_id', 'channel_id']), $request->user());

        return back()->with('status', "Added: {$movement->description}.");
    }

    public function missing(): View
    {
        $this->expected->sync();
        $rows = $this->reports->missingMoney();

        return view('bank.missing', [
            'rows' => $rows, 'handAccounts' => BankAccount::where('active', true)->whereIn('type', [BankAccount::CASH, BankAccount::CRYPTO])->orderBy('id')->get(), 'ageing' => $this->reports->otaAgeing(),
            'total' => Money::decimal($rows->sum(fn ($m) => Money::fils($m->outstanding))),
            'late' => ExpectedMovement::open()->where('direction', 'in')->where('status', ExpectedMovement::DUE)->with('channel')->orderBy('expected_date')->get(),
        ]);
    }

    /** Cash or crypto: one movement recorded by hand, then matched like a bank line. */
    public function recordByHand(Request $request, BankAccount $account, HandRecords $records): RedirectResponse
    {
        $line = $records->record($account, $request->only(['date', 'amount', 'description', 'reference']) + ['receipt' => $request->file('receipt')], $request->user());
        $this->matching->suggestForAccount($account);

        return redirect()->route('bank.review', ['account' => $account->id, 'line' => $line->id])->with('status', "Recorded on {$account->name}. Match or explain it below.");
    }

    /** Money that was expected in the bank was paid in cash or crypto: recorded and matched in one step. */
    public function settleByHand(Request $request, ExpectedMovement $movement, HandRecords $records): RedirectResponse
    {
        $request->validate(['bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->whereIn('type', [BankAccount::CASH, BankAccount::CRYPTO])]]);
        $account = BankAccount::findOrFail($request->integer('bank_account_id'));
        $records->settle($movement, $account, $request->only(['date', 'amount', 'note', 'reference']) + ['receipt' => $request->file('receipt')], $request->user());

        return back()->with('status', "Recorded on {$account->name} and matched: {$movement->description}.");
    }

    public function writeOff(Request $request, ExpectedMovement $movement): RedirectResponse
    {
        $this->expected->writeOff($movement, $request->input('reason'), $request->user());

        return back()->with('status', "Written off: {$movement->description}.");
    }

    public function variances(Request $request): View
    {
        [$from, $to] = $this->range($request);
        $rows = $this->reports->variances($from, $to);

        return view('bank.variances', [
            'rows' => $rows, 'from' => $from, 'to' => $to,
            'totals' => $rows->groupBy('category')->map(fn ($set) => ['count' => $set->count(), 'amount' => Money::decimal($set->sum(fn ($v) => Money::fils($v->amount)))]),
        ]);
    }

    public function rules(): View
    {
        return view('bank.rules', [
            'rules' => BankMatchRule::with('createdBy')->orderByDesc('active')->orderByDesc('hits')->orderBy('pattern')->get(),
            'categories' => collect(BankLineMatch::EXPLANATIONS)->except(['transfer', 'owner_contribution', 'owner_payout'])->all(),
            'glAccounts' => Account::where('book', Account::GALA)->whereNull('dimension')->whereNotIn('id', BankAccount::pluck('account_id'))
                ->orderBy('code')->get()->mapWithKeys(fn (Account $a) => [$a->code => $a->code.' '.$a->name]),
        ]);
    }

    public function storeRule(Request $request): RedirectResponse
    {
        $rule = $this->matching->saveRule($request->only(['pattern', 'direction', 'category', 'gl_account', 'note']), $request->user());

        return back()->with('status', "Rule saved: \"{$rule->pattern}\".");
    }

    public function toggleRule(BankMatchRule $rule): RedirectResponse
    {
        $this->matching->toggleRule($rule);

        return back()->with('status', 'Rule '.($rule->active ? 'switched on' : 'switched off').'.');
    }

    // ---- Reports --------------------------------------------------------------------------------

    public function reportsIndex(Request $request): View
    {
        [$from, $to] = $this->range($request);
        $report = array_key_exists((string) $request->query('report'), BankReports::REPORTS) ? $request->query('report') : 'expected-vs-received';

        return view('bank.reports', [
            'from' => $from, 'to' => $to, 'report' => $report, 'reports' => BankReports::REPORTS,
            'rows' => $this->reports->rows($report, $from, $to),
            'accounts' => BankAccount::orderBy('id')->get(),
        ]);
    }

    public function export(Request $request, string $report): Response
    {
        abort_unless(array_key_exists($report, BankReports::REPORTS), 404);
        [$from, $to] = $this->range($request);
        $name = "{$report}_{$from}_to_{$to}";

        return $request->query('format') === 'csv'
            ? response($this->reports->csv($report, $from, $to), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""])
            : response($this->reports->xlsx($report, $from, $to), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
            ]);
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        $valid = fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
        $from = $valid($request->query('from')) ? $request->query('from') : Dubai::today()->startOfMonth()->toDateString();
        $to = $valid($request->query('to')) ? $request->query('to') : Dubai::today()->endOfMonth()->toDateString();

        return $from <= $to ? [$from, $to] : [$to, $from];
    }
}
