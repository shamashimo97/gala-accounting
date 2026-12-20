@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app title="Match review">
    <x-slot:subtitle>Bank lines on the left, what they settle on the right. Nothing is posted until you confirm; the journal is dated the day the money moved.</x-slot:subtitle>
    <x-slot:actions>
        @can('manage-bank')
            <form method="POST" action="{{ route('bank.lines.suggest') }}">@csrf<input type="hidden" name="account" value="{{ $account?->id }}"><button class="btn btn-secondary">Run matching again</button></form>
            <form method="POST" action="{{ route('bank.lines.allocate-confident') }}">@csrf<input type="hidden" name="account" value="{{ $account?->id }}"><button class="btn btn-primary" title="Allocates every credit where the guest's name and the amount point at one reservation">Allocate clear guest payments</button></form>
        @endcan
        <a class="btn btn-secondary" href="{{ route('bank.index') }}">Bank cycles</a>
    </x-slot:actions>

    @php
        $tabs = ['open' => 'Open', 'review' => 'To confirm ('.$kpis['to_review'].')', 'unmatched' => 'Unmatched ('.$kpis['unmatched'].')', 'unexpected' => 'Unexpected ('.$kpis['unexpected'].')', 'matched' => 'Matched', 'all' => 'All'];
        $url = fn (array $extra = []) => route('bank.review', array_filter($extra + $filters, fn ($v) => $v !== null && $v !== ''));
        $ids = $lines->pluck('id')->values();
        $at = $line ? $ids->search($line->id) : false;
        $prev = $at !== false && $at > 0 ? $ids[$at - 1] : null;
        $next = $at !== false && $at < $ids->count() - 1 ? $ids[$at + 1] : null;
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-3">
        <nav class="flex flex-wrap gap-1 text-sm">
            @foreach ($tabs as $key => $label)
                <a href="{{ $url(['queue' => $key === 'open' ? null : $key, 'line' => null]) }}" @class(['rounded-full px-3 py-1.5 font-medium', 'bg-brand-950 text-white' => $queue === $key, 'text-slate-600 hover:bg-slate-100' => $queue !== $key])>{{ $label }}</a>
            @endforeach
        </nav>
        <form method="GET" class="flex items-center gap-2 text-sm">
            @if ($queue !== 'open')<input type="hidden" name="queue" value="{{ $queue }}">@endif
            <select class="input w-56" name="account" onchange="this.form.submit()" aria-label="Bank account">
                <option value="">All accounts</option>
                @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected($account?->id === $a->id)>{{ $a->name }}</option>@endforeach
            </select>
            @if ($cycle)<span class="badge bg-slate-100 text-slate-700">{{ $cycle->label() }} <a class="ml-1 text-brand-600" href="{{ $url(['cycle' => null, 'line' => null]) }}" aria-label="Clear cycle filter">×</a></span>@endif
        </form>
    </div>

    <div class="grid items-start gap-4 xl:grid-cols-12">
        {{-- Left: the bank lines --}}
        <div class="card overflow-hidden xl:col-span-5">
            <form method="POST" action="{{ route('bank.lines.confirm-many') }}" id="bulk">@csrf
                <div class="card-header">
                    <h2 class="card-title">{{ $lines->count() }} bank {{ Str::plural('line', $lines->count()) }}</h2>
                    @can('manage-bank')
                        <span class="flex items-center gap-2">
                            <label class="flex items-center gap-1.5 text-xs text-slate-600"><input type="checkbox" id="check-all"> All suggested</label>
                            <button class="btn btn-primary px-3 py-1.5 text-xs" id="bulk-button">Confirm selected</button>
                        </span>
                    @endcan
                </div>
                <div class="max-h-[44rem] divide-y divide-slate-100 overflow-y-auto" id="lines">
                    @forelse ($lines as $l)
                        <div @class(['flex items-start gap-3 px-4 py-3 text-sm', 'bg-brand-50 ring-1 ring-inset ring-brand-500/40' => $line && $l->id === $line->id, 'hover:bg-slate-50' => ! $line || $l->id !== $line->id]) @if ($line && $l->id === $line->id) id="current" @endif>
                            <span class="w-4 pt-0.5">@if ($l->status === 'suggested')<input type="checkbox" name="lines[]" value="{{ $l->id }}" class="bulk" aria-label="Select line">@endif</span>
                            <a class="min-w-0 flex-1" href="{{ $url(['line' => $l->id]) }}">
                                <div class="flex items-baseline justify-between gap-3">
                                    <span class="truncate font-medium text-slate-900">{{ $l->description ?: $l->reference ?: 'Bank line' }}</span>
                                    <span class="shrink-0 font-semibold tabular-nums {{ $l->amount < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ Money::format($l->amount_fcy ?? $l->amount) }}</span>
                                </div>
                                <div class="mt-0.5 flex items-center justify-between gap-3 text-xs text-slate-500">
                                    <span class="truncate">{{ $l->booked_on->format('d M Y') }} · {{ $l->account->name }}@if ($l->reference) · {{ $l->reference }}@endif</span>
                                    <span class="shrink-0">
                                        @if ($l->status === 'matched')<span class="badge bg-emerald-100 text-emerald-800">Matched</span>
                                        @elseif ($l->status === 'suggested')<span class="badge bg-amber-100 text-amber-800">{{ $l->confidence }}% · confirm</span>
                                        @elseif ($l->suggestion)<span class="badge bg-sky-100 text-sky-800">{{ $l->confidence }}% · check</span>
                                        @else<span class="badge bg-red-100 text-red-800">Unexpected</span>@endif
                                    </span>
                                </div>
                            </a>
                        </div>
                    @empty
                        <div class="px-5 py-8 text-center text-sm text-slate-500">Nothing in this queue.</div>
                    @endforelse
                </div>
            </form>
            <div class="border-t border-slate-200 bg-slate-50 px-4 py-2 text-xs text-slate-500">Keys: <kbd>J</kbd> next · <kbd>K</kbd> previous · <kbd>X</kbd> select · <kbd>C</kbd> confirm this line · <kbd>L</kbd> allocate to the top reservation · <kbd>A</kbd> confirm selected · <kbd>/</kbd> search</div>
        </div>

        {{-- Right: what the selected line is --}}
        <div class="space-y-4 xl:col-span-7">
            @if (! $line)
                <div class="card p-8 text-center text-sm text-slate-500">Choose a bank line on the left.</div>
            @else
                <div class="card p-5">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <div class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ $line->account->name }} · {{ $line->cycle?->label() }} · {{ $line->account->isMixed() ? 'Client money and Gala Guests\' own' : ($line->account->holdsClientMoney() ? 'Client money' : 'Gala Guests\' own money') }}</div>
                            <div class="mt-1 text-base font-semibold text-slate-900">{{ $line->description ?: 'Bank line' }}</div>
                            <div class="mt-1 text-sm text-slate-600">Booked {{ $line->booked_on->format('d M Y') }}@if ($line->value_date && ! $line->value_date->equalTo($line->booked_on)) · value date {{ $line->value_date->format('d M Y') }}@endif
                                @if ($line->reference) · reference <span class="font-mono text-xs">{{ $line->reference }}</span>@endif</div>
                            <div class="mt-1 text-xs text-slate-500">From <a class="text-brand-600 hover:underline" href="{{ route('bank.imports.show', $line->import) }}">{{ $line->import->original_name }}</a>, line {{ $line->line_no }}
                                @if ($line->amount_fcy !== null && $line->currency !== 'AED') · {{ $line->currency }} {{ Money::format($line->amount_fcy) }} at {{ rtrim(rtrim($line->fx_rate, '0'), '.') }}@endif</div>
                        </div>
                        <div class="text-right">
                            <div class="text-2xl font-semibold tabular-nums {{ $line->amount < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ Money::format($line->amount) }}</div>
                            <div class="text-xs text-slate-500">{{ $line->amount < 0 ? 'Money out' : 'Money in' }} · AED</div>
                        </div>
                    </div>
                </div>

                @if ($line->isMatched())
                    <div class="card overflow-x-auto">
                        <div class="card-header"><h2 class="card-title">Matched @dubai($line->matched_at)</h2><span class="text-xs text-slate-500">{{ $line->match_method ? ucfirst(str_replace('_', ' ', $line->match_method)) : '' }}@if ($line->confidence) · {{ $line->confidence }}%@endif</span></div>
                        <table class="table">
                            <thead><tr><th>What</th><th class="text-right">Amount</th><th>Journal</th><th>By</th></tr></thead>
                            <tbody>
                            @foreach ($line->matches as $match)
                                <tr>
                                    <td>
                                        @if ($match->kind === 'variance')<span class="badge bg-amber-100 text-amber-800">{{ $match->categoryLabel() }}</span> {{ $match->note }}
                                        @elseif ($match->expected){{ $match->expected->description }}<div class="text-xs text-slate-500">{{ $match->expected->sourceLabel() }}@if (! $match->posted) · already recorded, linked @endif</div>
                                        @else<span class="badge bg-slate-100 text-slate-700">{{ $match->categoryLabel() }}</span> {{ $match->note }}@endif
                                        @foreach ($match->attachments as $attachment)<div class="text-xs"><a class="text-brand-600 hover:underline" href="{{ route('attachments.download', $attachment) }}">{{ $attachment->original_name }}</a></div>@endforeach
                                    </td>
                                    <td class="text-right tabular-nums whitespace-nowrap">{{ Money::format($match->amount) }}</td>
                                    <td class="whitespace-nowrap">@if ($match->journalEntry)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $match->journalEntry) }}">{{ $match->journalEntry->ref }}</a><div class="text-xs text-slate-500">{{ $match->journalEntry->entry_date->format('d M Y') }}</div>@endif</td>
                                    <td>{{ $match->createdBy?->name }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                        @can('manage-bank')
                            @unless ($line->cycle?->isLocked())
                                <form method="POST" action="{{ route('bank.lines.unmatch', $line) }}" class="flex items-center gap-2 border-t border-slate-200 px-5 py-4">@csrf
                                    <input class="input" name="reason" placeholder="Why is this match being undone?" required>
                                    <button class="btn btn-danger shrink-0">Unmatch</button>
                                </form>
                                <p class="px-5 pb-4 text-xs text-slate-500">Unmatching reverses the journal entries this match posted. Nothing is deleted.</p>
                            @else
                                <p class="border-t border-slate-200 px-5 py-4 text-xs text-slate-500">The cycle is locked. The match can only be changed after the Owner unlocks the cycle.</p>
                            @endunless
                        @endcan
                    </div>
                @elseif ($locked)
                    <div class="card p-5 text-sm text-slate-600">This line is in a locked cycle and is read-only.</div>
                @else
                    @if ($suggestion)
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                            <strong>Suggested ({{ $suggestion['confidence'] }}%):</strong> {{ $suggestion['reason'] }}.
                            @if ($suggestion['confidence'] < 95) Below the automatic threshold, so check it before confirming.@endif
                        </div>
                    @endif

                    @can('manage-bank')
                    @if ($line->amount > 0)
                        <div class="card overflow-hidden ring-2 ring-brand-500/30" id="allocate">
                            <div class="card-header">
                                <div>
                                    <h2 class="card-title">Allocate to reservation</h2>
                                    <p class="mt-0.5 text-xs text-slate-500">Money in is almost always a guest's payment. Best guesses from the name on the transfer, the amount and the date. Any difference is booked for you.</p>
                                </div>
                                <form method="GET" action="{{ route('bank.review') }}">@foreach ($filters + ['line' => $line->id] as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
                                    <input class="input w-56 py-1.5" name="q" value="{{ $search }}" placeholder="Guest, booking or amount" aria-label="Search reservations"></form>
                            </div>
                            <div class="divide-y divide-slate-100">
                                @forelse ($likely as $i => $r)
                                    @php $m = $r['movement']; $res = $m->reservation; @endphp
                                    <form method="POST" action="{{ route('bank.lines.allocate', $line) }}" class="flex flex-wrap items-center gap-3 px-5 py-3 text-sm @if ($i === 0 && $r['score'] >= 70) bg-emerald-50/60 @endif">@csrf
                                        @foreach ($filters as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
                                        <input type="hidden" name="reservations[]" value="{{ $m->id }}">
                                        <span @class(['badge shrink-0', 'bg-emerald-100 text-emerald-800' => $r['score'] >= 85, 'bg-amber-100 text-amber-800' => $r['score'] >= 60 && $r['score'] < 85, 'bg-slate-100 text-slate-700' => $r['score'] < 60])>{{ $r['score'] }}%</span>
                                        <div class="min-w-0 flex-1">
                                            <div class="font-medium text-slate-900">{{ $res?->guest_name ?? $m->description }} <span class="font-normal text-slate-500">· {{ $m->channel?->name }} · {{ $res?->hostaway_reservation_id }}@if ($res?->check_in) · {{ $res->check_in->format('d M') }}–{{ $res->check_out?->format('d M Y') }}@endif</span></div>
                                            <div class="text-xs text-slate-500">{{ implode(' · ', $r['reasons']) }}</div>
                                        </div>
                                        <div class="text-right tabular-nums">
                                            <div class="font-semibold text-slate-900">{{ Money::format(Money::decimal($r['remaining'])) }}</div>
                                            @if ($r['difference'] !== 0)<div class="text-xs {{ $r['difference'] > 0 ? 'text-sky-700' : 'text-amber-700' }}">{{ $r['difference'] > 0 ? '+' : '−' }}{{ Money::format(Money::decimal(abs($r['difference']))) }}</div>@endif
                                        </div>
                                        <button class="btn {{ $i === 0 ? 'btn-primary' : 'btn-secondary' }} shrink-0 px-3 py-1.5 text-xs" @if ($i === 0) data-allocate-first @endif>Allocate</button>
                                    </form>
                                @empty
                                    <div class="px-5 py-4 text-sm text-slate-500">No reservation waiting for money fits{{ $search ? ' the search' : '' }}. Search by guest name, booking number or amount, or explain the line below (rent, owner money, refund).</div>
                                @endforelse
                            </div>
                        </div>
                    @endif
                    <form method="POST" enctype="multipart/form-data" action="{{ route('bank.lines.confirm', $line) }}" id="match" data-total="{{ Money::fils($line->amount) }}" class="space-y-4">@csrf
                        @foreach ($filters as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach

                        <div class="card overflow-hidden">
                            <div class="card-header">
                                <h2 class="card-title">Expected movements</h2>
                                <span class="flex items-center gap-2"><input class="input w-56 py-1.5" id="search" form="search-form" name="q" value="{{ $search }}" placeholder="Search reference or name"></span>
                            </div>
                            <div class="max-h-80 overflow-y-auto">
                                <table class="table">
                                    <thead><tr><th></th><th>Expected</th><th>Date</th><th class="text-right">Open</th><th class="text-right">Take</th></tr></thead>
                                    <tbody>
                                    @forelse ($candidates as $m)
                                        @php $open = Money::fils($m->expected_net) - Money::fils($m->matched_amount); $take = $picked->get($m->id, $open); @endphp
                                        <tr>
                                            <td class="w-8"><input type="checkbox" class="pick" name="pick[]" value="{{ $m->id }}" @checked($picked->has($m->id)) aria-label="Match to this"></td>
                                            <td><div class="font-medium text-slate-900">{{ $m->description }}</div>
                                                <div class="text-xs text-slate-500">{{ $m->sourceLabel() }}@if ($m->reference) · {{ $m->reference }}@endif @if ($m->batch_reference) · batch {{ $m->batch_reference }}@endif
                                                    @if ($m->estimate) · <span class="text-amber-700">estimate, not yet in the ledger</span>@endif @if ($m->journal_entry_id) · already recorded @endif
                                                    @if ($m->reported_net !== null && $m->reported_net !== $m->expected_net) · payout report says {{ Money::format($m->reported_net) }}@endif</div></td>
                                            <td class="whitespace-nowrap">{{ $m->expected_date->format('d M Y') }}<div>@include('bank._status', ['status' => $m->status, 'label' => $m->statusLabel()])</div></td>
                                            <td class="text-right tabular-nums whitespace-nowrap">{{ Money::format(Money::decimal($open)) }}</td>
                                            <td class="text-right"><input class="input take w-28 py-1 text-right tabular-nums" name="amount[{{ $m->id }}]" value="{{ Money::decimal($take) }}" inputmode="decimal" aria-label="Amount to match"></td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="text-slate-500">Nothing open is expected {{ $line->amount < 0 ? 'out of' : 'into' }} {{ $line->account->isMixed() ? 'this' : 'a '.($line->account->holdsClientMoney() ? 'client money' : 'non-client') }} account{{ $search ? ' that matches the search' : '' }}. Explain the line below.</td></tr>
                                    @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <details class="card p-5" @if (! empty($suggestion['variances'])) open @endif>
                            <summary class="card-title cursor-pointer">Variance: the bank shows a different amount</summary>
                            <p class="mt-2 text-xs text-slate-500">Each variance gets its own journal entry. The amount is what the bank shows more (+) or less (−) than expected. A note is required.</p>
                            @foreach ([0, 1] as $i)
                                @php $v = $suggestion['variances'][$i] ?? []; @endphp
                                <div class="mt-3 grid gap-3 sm:grid-cols-12">
                                    <select class="input sm:col-span-3" name="variances[{{ $i }}][category]" aria-label="Variance category"><option value="">Category</option>
                                        @foreach (\App\Models\BankLineMatch::VARIANCES as $key => $label)<option value="{{ $key }}" @selected(($v['category'] ?? '') === $key)>{{ $label }}</option>@endforeach</select>
                                    <input class="input variance sm:col-span-2 text-right tabular-nums" name="variances[{{ $i }}][amount]" value="{{ isset($v['amount']) ? Money::decimal((int) $v['amount']) : '' }}" placeholder="0.00" inputmode="decimal" aria-label="Variance amount">
                                    <select class="input sm:col-span-3" name="variances[{{ $i }}][expected_id]" aria-label="Against which expected movement"><option value="">Against (optional)</option>
                                        @foreach ($candidates as $m)<option value="{{ $m->id }}" @selected(($v['expected_id'] ?? null) === $m->id)>{{ Str::limit($m->reference ?: $m->description, 40) }}</option>@endforeach</select>
                                    <input class="input sm:col-span-4" name="variances[{{ $i }}][note]" value="{{ $v['note'] ?? '' }}" placeholder="Note: what is the difference?" aria-label="Variance note">
                                    <select class="input sm:col-span-4" name="variances[{{ $i }}][channel_id]" aria-label="Channel"><option value="">Channel (when not against a payout)</option>@foreach ($channels as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                                    <input class="input sm:col-span-8" type="file" name="variances[{{ $i }}][attachment]" aria-label="Attachment for the variance">
                                </div>
                            @endforeach
                        </details>

                        @php $e = $suggestion['explanations'][0] ?? []; $isTransfer = ! empty($suggestion['transfer_line_id']); @endphp
                        <details class="card p-5" @if ($candidates->isEmpty() || $e || $isTransfer) open @endif>
                            <summary class="card-title cursor-pointer">Nothing was expecting this line (or part of it)</summary>
                            <div class="mt-3 grid gap-3 sm:grid-cols-12">
                                <select class="input sm:col-span-5" name="explain[category]" id="explain-category" aria-label="What is it"><option value="">What is it?</option>
                                    @foreach ($explanations as $key => $label)<option value="{{ $key }}" @selected(($isTransfer ? 'transfer' : ($e['category'] ?? '')) === $key)>{{ $label }}</option>@endforeach</select>
                                <input class="input sm:col-span-2 text-right tabular-nums" name="explain[amount]" id="explain-amount" placeholder="The rest" inputmode="decimal" aria-label="Amount, empty for the rest of the line">
                                <input class="input sm:col-span-5" name="explain[note]" value="{{ $e['note'] ?? '' }}" placeholder="Note" aria-label="Note">

                                <div class="sm:col-span-6" data-for="other"><select class="input" name="explain[gl_account]" aria-label="Ledger account"><option value="">Ledger account</option>@foreach ($glAccounts as $code => $name)<option value="{{ $code }}" @selected(($e['gl_account'] ?? '') === (string) $code)>{{ $name }}</option>@endforeach</select></div>
                                <div class="sm:col-span-6" data-for="owner_contribution owner_payout"><select class="input" name="explain[landlord_id]" aria-label="Landlord"><option value="">Landlord</option>@foreach ($landlords as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></div>
                                <div class="sm:col-span-12" data-for="owner_payment">
                                    <p class="text-xs text-slate-500">One row per unit, with its amount from the building's invoice (attach the invoice below). Leave an amount empty and the rest of the line is shared between those units by size (sq ft). Each unit's part comes off its owner's balance.</p>
                                    @for ($i = 0; $i < 8; $i++)
                                        <div class="mt-2 grid gap-2 sm:grid-cols-12">
                                            <select class="input sm:col-span-6" name="explain[split][{{ $i }}][property_id]" aria-label="Unit {{ $i + 1 }}"><option value="">Unit</option>@foreach ($properties as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                                            <input class="input sm:col-span-2 text-right tabular-nums" name="explain[split][{{ $i }}][amount]" placeholder="Amount" inputmode="decimal" data-split-amount aria-label="Amount for unit {{ $i + 1 }}">
                                            <input class="input sm:col-span-4" name="explain[split][{{ $i }}][note]" placeholder="Note (optional)" aria-label="Note for unit {{ $i + 1 }}">
                                        </div>
                                    @endfor
                                </div>
                                <div class="sm:col-span-6" data-for="refund"><select class="input" name="explain[channel_id]" aria-label="Channel"><option value="">Channel</option>@foreach ($channels as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></div>
                                <div class="sm:col-span-6" data-for="transfer">
                                    @if ($counterparts->isNotEmpty())
                                        <select class="input" name="transfer_line_id" aria-label="The other side of the transfer">
                                            @foreach ($counterparts as $c)<option value="{{ $c->id }}" @selected(($suggestion['transfer_line_id'] ?? null) === $c->id)>{{ $c->account->name }} · {{ $c->booked_on->format('d M Y') }} · {{ Money::format($c->amount) }} · {{ Str::limit($c->narrative(), 40) }}</option>@endforeach
                                            <option value="">The other statement is not uploaded yet</option>
                                        </select>
                                    @endif
                                </div>
                                <div class="sm:col-span-6" data-for="transfer"><select class="input" name="transfer_account_id" aria-label="Other bank account"><option value="">Other account (when its statement is not uploaded yet)</option>@foreach ($otherAccounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select></div>
                                <div class="sm:col-span-6" data-for="bank_charges other refund suspense"><input class="input" name="explain[save_rule]" placeholder="Remember: narrative text to recognise next time (optional)" aria-label="Save as a rule"></div>
                                <div class="sm:col-span-6" data-for="bank_charges other refund owner_contribution owner_payment suspense"><input class="input" type="file" name="explain[attachment]" aria-label="Attachment"></div>
                            </div>
                            <p class="mt-2 text-xs text-slate-500">Suspense is for a line you cannot explain yet. It has to be cleared before the cycle can be locked.</p>
                        </details>

                        <div class="card flex flex-wrap items-center justify-between gap-4 p-5">
                            <div class="text-sm">
                                <div class="text-slate-600">Bank line <strong class="tabular-nums text-slate-900">{{ Money::format($line->amount) }}</strong> · matched so far <strong class="tabular-nums text-slate-900" id="allocated">0.00</strong></div>
                                <div id="left-row" class="font-semibold">Left to explain: <span class="tabular-nums" id="left">0.00</span></div>
                            </div>
                            <button class="btn btn-primary" id="confirm">Confirm and post</button>
                        </div>
                    </form>
                    <form method="GET" id="search-form" action="{{ route('bank.review') }}">@foreach ($filters + ['line' => $line->id] as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach</form>

                    <details class="card p-5">
                        <summary class="card-title cursor-pointer">This should have been expected: add it to the register</summary>
                        <form method="POST" action="{{ route('bank.lines.expect', $line) }}" class="mt-3 grid gap-3 sm:grid-cols-12">@csrf
                            <input class="input sm:col-span-6" name="description" value="{{ $line->description }}" placeholder="Description" required aria-label="Description">
                            <select class="input sm:col-span-3" name="category" aria-label="Kind">@foreach (collect($explanations)->except(['transfer', 'suspense', 'owner_contribution', 'owner_payout']) as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                            <select class="input sm:col-span-3" name="gl_account" aria-label="Ledger account"><option value="">Ledger account</option>@foreach ($glAccounts as $code => $name)<option value="{{ $code }}">{{ $name }}</option>@endforeach</select>
                            <button class="btn btn-secondary sm:col-span-3">Add as expected</button>
                        </form>
                    </details>
                    @else
                        <div class="card p-5 text-sm text-slate-600">You can see the bank lines. Matching is for Accountants and the Owner.</div>
                    @endcan
                @endif

                @if ($line->matchHistory->isNotEmpty())
                    <div class="card overflow-x-auto">
                        <div class="card-header"><h2 class="card-title">Earlier matches, undone</h2></div>
                        <table class="table"><tbody>
                        @foreach ($line->matchHistory as $match)
                            <tr class="text-slate-500"><td>{{ $match->expected?->description ?? $match->categoryLabel() }} {{ $match->note }}</td><td class="text-right tabular-nums">{{ Money::format($match->amount) }}</td><td>Undone @dubai($match->reversed_at): {{ $match->reverse_reason }}</td></tr>
                        @endforeach
                        </tbody></table>
                    </div>
                @endif
            @endif
        </div>
    </div>

    <script>
        (function () {
            var prev = @json($prev ? $url(['line' => $prev]) : null), next = @json($next ? $url(['line' => $next]) : null);
            var form = document.getElementById('match'), bulk = document.getElementById('bulk');
            var fils = function (text) { var n = Math.round(parseFloat(String(text).replace(/,/g, '')) * 100); return isNaN(n) ? 0 : n; };
            var money = function (n) { return (n / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };

            function recalc() {
                if (! form) return;
                var total = parseInt(form.dataset.total, 10), sign = total < 0 ? -1 : 1, sum = 0;
                form.querySelectorAll('.pick:checked').forEach(function (box) { sum += sign * Math.abs(fils(form.querySelector('[name="amount[' + box.value + ']"]').value)); });
                form.querySelectorAll('.variance').forEach(function (input) { sum += fils(input.value); });
                var category = document.getElementById('explain-category').value, explained = document.getElementById('explain-amount').value;
                if (category === 'owner_payment') { var open = false; form.querySelectorAll('[data-split-amount]').forEach(function (input) { if (input.value === '' && form.querySelector('[name="' + input.name.replace('[amount]', '[property_id]') + '"]').value) { open = true; } sum += sign * Math.abs(fils(input.value)); }); if (open) { sum = total; } }
                else if (category === 'transfer') { sum = total; } else if (category && explained === '') { sum = total; } else if (category) { sum += fils(explained); }
                var left = total - sum;
                document.getElementById('allocated').textContent = money(sum);
                document.getElementById('left').textContent = money(left);
                document.getElementById('left-row').className = 'font-semibold ' + (left === 0 ? 'text-emerald-700' : 'text-red-700');
                form.querySelectorAll('[data-for]').forEach(function (el) { el.style.display = el.dataset.for.split(' ').indexOf(category) === -1 ? 'none' : ''; });
            }
            if (form) { form.addEventListener('input', recalc); form.addEventListener('change', recalc); recalc(); }

            var all = document.getElementById('check-all');
            if (all) all.addEventListener('change', function () { document.querySelectorAll('.bulk').forEach(function (box) { box.checked = all.checked; }); });
            var current = document.getElementById('current');
            if (current) current.scrollIntoView({ block: 'nearest' });

            document.addEventListener('keydown', function (e) {
                if (e.ctrlKey || e.metaKey || e.altKey || /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName)) return;
                var key = e.key.toLowerCase();
                if (key === 'j' && next) { window.location = next; }
                else if (key === 'k' && prev) { window.location = prev; }
                else if (key === 'x' && current) { var box = current.querySelector('.bulk'); if (box) box.checked = ! box.checked; }
                else if (key === 'c' && form) { e.preventDefault(); form.requestSubmit(); }
                else if (key === 'l') { var first = document.querySelector('[data-allocate-first]'); if (first) { e.preventDefault(); first.closest('form').requestSubmit(); } }
                else if (key === 'a' && bulk && document.querySelector('.bulk:checked')) { e.preventDefault(); bulk.requestSubmit(); }
                else if (key === '/') { var s = document.getElementById('search'); if (s) { e.preventDefault(); s.focus(); } }
            });
        })();
    </script>
</x-layouts.app>
