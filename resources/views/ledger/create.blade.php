@php
    $scope = old('scope', 'gala');
    $sides = ['lines' => ['Gala Guests\' books', 'gala'], 'landlord_lines' => ['Landlord\'s books', 'landlord']];
@endphp
<x-layouts.app title="Manual journal">
    <x-slot:subtitle>For adjustments the system does not post itself. It must balance, it needs a reason, and the period must be open. It can never be edited afterwards, only reversed.</x-slot:subtitle>

    <form method="POST" action="{{ route('ledger.store') }}" class="space-y-6">
        @csrf
        <div class="card grid gap-4 p-4 sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <label class="label" for="scope">Which books</label>
                <select class="input" id="scope" name="scope">
                    <option value="gala" @selected($scope === 'gala')>Gala Guests only</option>
                    <option value="landlord" @selected($scope === 'landlord')>One landlord only</option>
                    <option value="pair" @selected($scope === 'pair')>Both (client money moves)</option>
                </select>
            </div>
            <div>
                <label class="label" for="landlord_id">Landlord</label>
                <select class="input" id="landlord_id" name="landlord_id">
                    <option value="">Not needed for Gala only</option>
                    @foreach ($landlords as $landlord)<option value="{{ $landlord->id }}" @selected((string) old('landlord_id') === (string) $landlord->id)>{{ $landlord->code }} · {{ $landlord->legal_name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="label" for="date">Date</label>
                <input class="input" type="date" id="date" name="date" value="{{ old('date', \App\Support\Dubai::today()->toDateString()) }}" required>
            </div>
            <div class="sm:col-span-2 lg:col-span-4">
                <label class="label" for="memo">Reason (kept with the entry)</label>
                <input class="input" id="memo" name="memo" value="{{ old('memo') }}" maxlength="240" required>
            </div>
            <p class="text-sm text-slate-600 sm:col-span-2 lg:col-span-4">
                Client Money (Gala) and Due from Gala Guests (landlord) can only be used with "Both": fill in both tables, and the two must move by the same amount.
                Lines left empty are ignored.
            </p>
        </div>

        @foreach ($sides as $field => [$label, $book])
            <fieldset class="card overflow-x-auto">
                <legend class="sr-only">{{ $label }}</legend>
                <div class="card-header"><h2 class="card-title">{{ $label }}</h2></div>
                <table class="table">
                    <thead><tr><th>Account</th><th>Channel (if the account needs one)</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
                    <tbody>
                    @for ($i = 0; $i < 6; $i++)
                        <tr>
                            <td>
                                <select class="input" name="{{ $field }}[{{ $i }}][account]" aria-label="{{ $label }} line {{ $i + 1 }} account">
                                    <option value=""></option>
                                    @foreach ($accounts[$book] as $account)<option value="{{ $account->code }}" @selected(old("$field.$i.account") === $account->code)>{{ $account->code }} {{ $account->name }}</option>@endforeach
                                </select>
                            </td>
                            <td>
                                <select class="input" name="{{ $field }}[{{ $i }}][channel_id]" aria-label="{{ $label }} line {{ $i + 1 }} channel">
                                    <option value=""></option>
                                    @foreach ($channels as $channel)<option value="{{ $channel->id }}" @selected((string) old("$field.$i.channel_id") === (string) $channel->id)>{{ $channel->name }}</option>@endforeach
                                </select>
                            </td>
                            <td><input class="input text-right tabular-nums" inputmode="decimal" name="{{ $field }}[{{ $i }}][debit]" value="{{ old("$field.$i.debit") }}" aria-label="{{ $label }} line {{ $i + 1 }} debit"></td>
                            <td><input class="input text-right tabular-nums" inputmode="decimal" name="{{ $field }}[{{ $i }}][credit]" value="{{ old("$field.$i.credit") }}" aria-label="{{ $label }} line {{ $i + 1 }} credit"></td>
                        </tr>
                    @endfor
                    </tbody>
                </table>
            </fieldset>
        @endforeach

        <div class="flex gap-2">
            <button class="btn btn-primary">Post journal</button>
            <a class="btn btn-secondary" href="{{ route('ledger.journals') }}">Cancel</a>
        </div>
    </form>
</x-layouts.app>
