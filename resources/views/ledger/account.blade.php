<x-layouts.app :title="$account->code.' '.$account->name.($landlord ? ' – '.$landlord->code : '')">
    <x-slot:subtitle>{{ $account->book === 'gala' ? 'Gala Guests\' books' : 'Books of '.$landlord->code.' · '.$landlord->legal_name }}. {{ ucfirst($account->type) }} account; the balance column runs oldest to newest.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('ledger.trial-balance', array_filter(['landlord_id' => $account->book === 'landlord' ? $landlord->id : null])) }}">Trial balance</a>
    </x-slot:actions>

    <div class="card overflow-x-auto">
        @include('ledger._rows', ['rows' => $rows])
    </div>
</x-layouts.app>
