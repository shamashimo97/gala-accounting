<x-layouts.app title="Channels">
    <x-slot:subtitle>How Hostaway's channel ID and name map to our channels. Anything unmapped falls under "Other".</x-slot:subtitle>

    @php($agents = $channels->filter->isAgent())
    <div class="card">
        <div class="card-header"><h2 class="card-title">Booking agents</h2>
            <span class="text-xs text-slate-500">Agents with a referral agreement sell a stay as a disclosed agent, like an OTA. The guest pays Gala Guests in full; Gala then pays the agent their percentage, and that cut is taken off before the management fee.</span></div>
        @if ($agents->isNotEmpty())
            <table class="table">
                <thead><tr><th>Agent</th><th class="text-right">Cut of what the guest paid</th><th>Paid to</th><th>Referral agreement</th><th></th></tr></thead>
                <tbody>
                @foreach ($agents as $agent)
                    <tr>
                        <td class="font-medium text-slate-900">{{ $agent->name }}</td>
                        <td class="text-right tabular-nums">{{ $agent->agent_percent }}%</td>
                        <td>{{ $agent->agent_payee ?? '—' }}</td>
                        <td>
                            @forelse ($agent->attachments as $file)
                                <a class="text-brand-600 hover:underline" href="{{ route('attachments.download', $file) }}">{{ $file->original_name }}</a>@if (! $loop->last), @endif
                            @empty
                                <span class="badge bg-amber-100 text-amber-800">Not on file</span>
                            @endforelse
                        </td>
                        <td class="text-right">
                            @can('manage-fee-agreements')
                                <form method="POST" action="{{ route('channels.agreement', $agent) }}" enctype="multipart/form-data" class="flex items-center justify-end gap-2">
                                    @csrf
                                    <input type="file" name="agreement" class="text-xs" aria-label="Referral agreement for {{ $agent->name }}" required>
                                    <button class="btn btn-secondary">Upload</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        @can('manage-fee-agreements')
            <form method="POST" action="{{ route('channels.agents.store') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-4 border-t border-slate-100 p-5">
                @csrf
                <div class="w-52"><x-field name="name" label="Agent's name" required /></div>
                <div class="w-36"><x-field name="agent_percent" label="Cut (%)" inputmode="decimal" required help="Of what the guest paid." /></div>
                <div class="min-w-56 flex-1"><x-field name="agent_payee" label="Paid to" help="As on the agreement (optional)." /></div>
                <div><label class="label" for="agreement">Referral agreement</label><input type="file" id="agreement" name="agreement" class="text-sm"></div>
                <button class="btn btn-secondary">Add booking agent</button>
            </form>
        @endcan
    </div>

    @can('manage-fee-agreements')
        <div class="card">
            <div class="card-header"><h2 class="card-title">Add or move a mapping</h2></div>
            <form method="POST" action="{{ route('channel-mappings.store') }}" class="flex flex-wrap items-end gap-4 p-5">
                @csrf
                <div class="w-52"><x-select name="channel_id" label="Our channel" :options="$channels->pluck('name', 'id')->all()" /></div>
                <div class="w-48"><x-field name="hostaway_channel_id" label="Hostaway channel ID" inputmode="numeric" /></div>
                <div class="min-w-56 flex-1"><x-field name="hostaway_channel_name" label="Hostaway channel name" help="Matched without regard to case." /></div>
                <button class="btn btn-secondary">Save mapping</button>
            </form>
        </div>
    @endcan

    <div class="card overflow-hidden">
        <table class="table">
            <thead><tr><th>Channel</th><th>Hostaway channel ID</th><th>Hostaway channel name</th><th></th></tr></thead>
            <tbody>
            @foreach ($channels as $channel)
                @forelse ($channel->mappings as $mapping)
                    <tr>
                        <td class="font-medium text-slate-900">{{ $channel->name }}</td>
                        <td class="font-mono text-xs">{{ $mapping->hostaway_channel_id ?? '—' }}</td>
                        <td class="font-mono text-xs">{{ $mapping->hostaway_channel_name ?? '—' }}</td>
                        <td class="text-right">
                            @can('manage-fee-agreements')
                                <form method="POST" action="{{ route('channel-mappings.destroy', $mapping) }}">@csrf @method('DELETE')
                                    <button class="btn btn-danger">Remove</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="font-medium text-slate-900">{{ $channel->name }}</td>
                        <td colspan="3" class="text-slate-500">{{ $channel->code === 'other' ? 'Catches every Hostaway channel with no mapping.' : 'No mapping yet.' }}</td>
                    </tr>
                @endforelse
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Payout timing and commission VAT</h2><span class="text-xs text-slate-500">Used by the reconciliation checks and the VAT return. Provisional until confirmed.</span></div>
        <table class="table">
            <thead><tr><th>Channel</th><th>Pays</th><th>Days after</th><th>Host commission is, for VAT</th><th></th></tr></thead>
            <tbody>
            @foreach ($channels as $channel)
                <tr>
                    <td class="font-medium text-slate-900">{{ $channel->name }}</td>
                    @can('manage-fee-agreements')
                        <td><select class="input w-40" name="payout_basis" form="channel-{{ $channel->id }}" aria-label="{{ $channel->name }} pays after">
                            <option value="check_in" @selected($channel->payout_basis === 'check_in')>After check-in</option>
                            <option value="check_out" @selected($channel->payout_basis === 'check_out')>After check-out</option>
                        </select></td>
                        <td><input class="input w-20" type="number" min="0" max="120" name="payout_days" value="{{ $channel->payout_days }}" form="channel-{{ $channel->id }}" aria-label="{{ $channel->name }} payout days"></td>
                        <td><select class="input" name="commission_vat_treatment" form="channel-{{ $channel->id }}" aria-label="{{ $channel->name }} commission VAT">
                            @foreach (\App\Models\Channel::COMMISSION_VAT as $key => $label)<option value="{{ $key }}" @selected($channel->commission_vat_treatment === $key)>{{ $label }}</option>@endforeach
                        </select></td>
                        <td class="text-right"><form method="POST" id="channel-{{ $channel->id }}" action="{{ route('channels.update', $channel) }}">@csrf @method('PUT')
                            @if ($channel->isAgent())
                                <input class="input mb-1 w-20" name="agent_percent" value="{{ $channel->agent_percent }}" inputmode="decimal" aria-label="{{ $channel->name }} cut (%)" title="Cut (%)">
                                <input type="hidden" name="agent_payee" value="{{ $channel->agent_payee }}">
                            @endif
                            <button class="btn btn-secondary">Save</button></form></td>
                    @else
                        <td>{{ $channel->payout_basis === 'check_in' ? 'After check-in' : 'After check-out' }}</td><td>{{ $channel->payout_days }}</td>
                        <td>{{ \App\Models\Channel::COMMISSION_VAT[$channel->commission_vat_treatment] ?? $channel->commission_vat_treatment }}</td><td></td>
                    @endcan
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</x-layouts.app>
