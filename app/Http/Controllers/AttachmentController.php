<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentType;
use App\Models\Attachment;
use App\Models\Landlord;
use App\Models\Property;
use App\Services\MasterData\AttachmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    private const TARGETS = ['landlord' => Landlord::class, 'property' => Property::class];

    public function store(Request $request, string $targetType, int $targetId, AttachmentService $attachments): RedirectResponse
    {
        abort_unless(isset(self::TARGETS[$targetType]), 404);

        $data = $request->validate([
            'type' => ['required', Rule::enum(AttachmentType::class)],
            'file' => ['required', 'file'],
        ]);

        $target = self::TARGETS[$targetType]::findOrFail($targetId);
        $attachment = $attachments->store($request->file('file'), $target, AttachmentType::from($data['type']));

        return back()->with('status', $attachment->wasRecentlyCreated ? 'Document uploaded.' : 'This file was already uploaded here; the existing copy was kept.');
    }

    public function download(Attachment $attachment): StreamedResponse
    {
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404);

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name);
    }

    public function archive(Attachment $attachment, AttachmentService $attachments): RedirectResponse
    {
        $attachments->archive($attachment);

        return back()->with('status', 'Document archived. The file is kept.');
    }
}
