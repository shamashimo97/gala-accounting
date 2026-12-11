@props(['attachments', 'targetType', 'targetId', 'types'])
<div class="card overflow-hidden">
    <div class="card-header"><h2 class="card-title">Documents</h2></div>
    <table class="table">
        <thead><tr><th>Type</th><th>File</th><th>Uploaded</th><th></th></tr></thead>
        <tbody>
        @forelse ($attachments->sortByDesc('id') as $attachment)
            <tr @class(['opacity-60' => $attachment->archived_at])>
                <td class="whitespace-nowrap">{{ $attachment->type->label() }}</td>
                <td>
                    <a class="font-medium text-brand-600 hover:underline" href="{{ route('attachments.download', $attachment) }}">{{ $attachment->original_name }}</a>
                    <div class="text-xs text-slate-500">{{ number_format($attachment->size / 1024, 0) }} KB · sha256 {{ substr($attachment->sha256, 0, 12) }}…</div>
                </td>
                <td class="whitespace-nowrap">@dubai($attachment->created_at)<div class="text-xs text-slate-500">{{ $attachment->uploader?->name }}</div></td>
                <td class="text-right">
                    @if ($attachment->archived_at)
                        <span class="badge bg-slate-100 text-slate-600">Archived</span>
                    @else
                        @can('manage-masterdata')
                            <form method="POST" action="{{ route('attachments.archive', $attachment) }}">@csrf
                                <button class="btn btn-secondary">Archive</button>
                            </form>
                        @endcan
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="4" class="text-slate-500">No documents uploaded yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    @can('manage-masterdata')
        <form method="POST" action="{{ route('attachments.store', [$targetType, $targetId]) }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-4 border-t border-slate-200 p-5">
            @csrf
            <div class="w-56">
                <label class="label" for="attachment-type">Document type</label>
                <select class="input" id="attachment-type" name="type">
                    @foreach ($types as $type)<option value="{{ $type->value }}">{{ $type->label() }}</option>@endforeach
                </select>
            </div>
            <div class="min-w-64 flex-1">
                <label class="label" for="attachment-file">File</label>
                <input class="input" id="attachment-file" type="file" name="file" required accept=".pdf,.jpg,.jpeg,.png,.heic,.xlsx,.csv,.eml">
                <p class="help">PDF, image, XLSX, CSV or EML, up to 15 MB. Files are archived, never deleted.</p>
            </div>
            <button class="btn btn-secondary">Upload</button>
        </form>
    @endcan
</div>
