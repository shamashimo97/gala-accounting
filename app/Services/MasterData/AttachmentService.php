<?php

namespace App\Services\MasterData;

use App\Enums\AttachmentType;
use App\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/** Stores uploaded source documents on the private disk. Files are archived, never deleted. */
class AttachmentService
{
    public const MAX_KILOBYTES = 15360; // 15 MB

    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'heic', 'xlsx', 'csv', 'eml', 'txt', 'xml', 'sta'];

    public function store(UploadedFile $file, Model $target, AttachmentType $type): Attachment
    {
        Validator::make(['file' => $file], [
            'file' => ['required', 'file', 'max:'.self::MAX_KILOBYTES, 'extensions:'.implode(',', self::EXTENSIONS)],
        ])->validate();

        $hash = hash_file('sha256', $file->getRealPath());

        // The same file on the same record is returned, not stored twice.
        $existing = Attachment::query()->current()
            ->where('attachable_type', $target->getMorphClass())
            ->where('attachable_id', $target->getKey())
            ->where('sha256', $hash)
            ->first();

        if ($existing) {
            return $existing;
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs('attachments/'.now()->format('Y/m'), "{$hash}.{$extension}", 'local');

        return Attachment::create([
            'attachable_type' => $target->getMorphClass(),
            'attachable_id' => $target->getKey(),
            'type' => $type,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'disk' => 'local',
            'path' => $path,
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
            'sha256' => $hash,
            'uploaded_by' => auth()->id(),
        ]);
    }

    public function archive(Attachment $attachment): Attachment
    {
        if ($attachment->archived_at === null) {
            $attachment->update(['archived_at' => now()]);
        }

        return $attachment;
    }
}
