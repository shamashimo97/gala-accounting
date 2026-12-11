<x-layouts.app title="Import master data">
    <x-slot:subtitle>Bulk load landlords, properties, listing mappings and fee agreements from one CSV. One row per property.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('import.template') }}">Download template</a>
    </x-slot:actions>

    <div class="card">
        <div class="card-header"><h2 class="card-title">1. Upload and preview</h2></div>
        <form method="POST" action="{{ route('import.preview') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-4 p-5">
            @csrf
            <div class="min-w-64 flex-1">
                <label class="label" for="file">CSV file</label>
                <input class="input" id="file" type="file" name="file" accept=".csv,text/csv" required>
                @error('file')<p class="error">{{ $message }}</p>@enderror
            </div>
            <button class="btn btn-secondary">Preview</button>
        </form>
        <div class="space-y-1 border-t border-slate-200 px-5 py-4 text-xs text-slate-500">
            <p>Nothing is saved at this step. A landlord is matched by code, otherwise by exact legal name. A property is matched by title deed number, otherwise by building and unit. Blank cells never overwrite existing data.</p>
            <p>Imported fee agreements are marked "needs confirmation" and cannot be invoiced until an accountant confirms them.</p>
            <p class="font-mono">{{ implode(', ', $columns) }}</p>
        </div>
    </div>

    @if ($result)
        <div class="card overflow-hidden">
            <div class="card-header">
                <h2 class="card-title">2. Preview: {{ count($result['rows']) }} {{ Str::plural('row', count($result['rows'])) }}, {{ $result['errors'] }} with errors</h2>
                @if ($result['errors'] === 0)
                    <form method="POST" action="{{ route('import.commit') }}">@csrf
                        <input type="hidden" name="import_id" value="{{ $importId }}">
                        <button class="btn btn-primary">Commit import</button>
                    </form>
                @else
                    <span class="badge bg-red-100 text-red-800">Fix the errors and upload again</span>
                @endif
            </div>
            <table class="table">
                <thead><tr><th>Line</th><th>Landlord</th><th>Property</th><th>What will happen</th></tr></thead>
                <tbody>
                @foreach ($result['rows'] as $row)
                    <tr @class(['bg-red-50' => $row['errors'] !== []])>
                        <td class="tabular-nums">{{ $row['line'] }}</td>
                        <td>{{ $row['landlord'] }}</td>
                        <td>{{ $row['property'] }}</td>
                        <td>
                            @foreach ($row['errors'] as $error)<div class="text-red-800">{{ $error }}</div>@endforeach
                            @foreach ($row['actions'] as $action)<div>{{ $action }}</div>@endforeach
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layouts.app>
