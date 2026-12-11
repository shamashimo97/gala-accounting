<x-layouts.app title="Sample invoices">
    <x-slot:subtitle>Made-up data pushed through the real calculation and the real PDF template. Nothing here is saved or numbered.</x-slot:subtitle>

    <div class="card overflow-hidden">
        <table class="table">
            <thead><tr><th>Sample</th><th></th></tr></thead>
            <tbody>
            @foreach ($samples as $key => $label)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('styleguide.invoices.sample', $key) }}" target="_blank" rel="noopener">Open PDF</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</x-layouts.app>
