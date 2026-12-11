<x-layouts.app title="Channels">
    <x-slot:subtitle>How Hostaway's channel ID and name map to our channels. Anything unmapped falls under "Other".</x-slot:subtitle>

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
</x-layouts.app>
