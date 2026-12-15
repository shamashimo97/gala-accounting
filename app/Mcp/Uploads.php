<?php

namespace App\Mcp;

use App\Enums\AttachmentType;
use App\Models\ApiToken;
use App\Models\Attachment;
use App\Models\CompanyExpense;
use App\Models\Landlord;
use App\Models\McpUpload;
use App\Models\Payout;
use App\Models\Property;
use App\Models\VatReturn;
use App\Services\MasterData\AttachmentService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/** Files sent through the MCP: staged, hashed, checked for duplicates, then attached or imported. */
final class Uploads
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    public const BASE64_MAX_BYTES = 15 * 1024 * 1024;

    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'heic', 'webp', 'xlsx', 'csv', 'eml', 'txt', 'xml', 'sta', 'mt940', '940'];

    /** Purposes that become an attachment of a given type when attached to a record. */
    private const ATTACHMENT_TYPES = [
        'supplier_invoice' => AttachmentType::SupplierInvoice, 'expense_receipt' => AttachmentType::SupplierInvoice,
        'title_deed' => AttachmentType::TitleDeed, 'management_agreement' => AttachmentType::ManagementAgreement,
        'dtcm_permit' => AttachmentType::DtcmPermit, 'landlord_id' => AttachmentType::LandlordId,
        'trade_licence' => AttachmentType::TradeLicence, 'payout_proof' => AttachmentType::PayoutProof,
        'owner_correspondence' => AttachmentType::OwnerCorrespondence, 'vat_acknowledgment' => AttachmentType::VatAcknowledgment,
        'vat_payment_proof' => AttachmentType::VatPaymentProof,
    ];

    /** Records an upload can be attached to, as the screens allow. */
    public const TARGETS = [
        'landlord' => Landlord::class,
        'property' => Property::class,
        'company_expense' => CompanyExpense::class,
        'payout' => Payout::class,
        'vat_return' => VatReturn::class,
    ];

    public function __construct(private AttachmentService $attachments) {}

    /** @return array{upload: McpUpload, url: string, expires_at: string} */
    public function start(ApiToken $token, string $filename, ?string $mime, int $size, string $purpose): array
    {
        $this->check($filename, $size, $purpose);

        $upload = McpUpload::create([
            'uuid' => (string) Str::uuid(), 'api_token_id' => $token->id, 'purpose' => $purpose,
            'original_name' => mb_substr($filename, 0, 255), 'mime' => $mime, 'expected_size' => $size,
        ]);
        $expires = now()->addMinutes(15);

        return ['upload' => $upload, 'url' => URL::temporarySignedRoute('mcp.uploads.put', $expires, ['uuid' => $upload->uuid]), 'expires_at' => $expires->setTimezone(config('gala.timezone'))->toIso8601String()];
    }

    public function fromBase64(ApiToken $token, string $filename, ?string $mime, string $base64, string $purpose): McpUpload
    {
        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '') {
            throw new ToolError('content_base64 is not valid base64.');
        }
        if (strlen($bytes) > self::BASE64_MAX_BYTES) {
            throw new ToolError('Files over 15 MB go through get_upload_url.');
        }
        $this->check($filename, strlen($bytes), $purpose);

        $upload = McpUpload::create([
            'uuid' => (string) Str::uuid(), 'api_token_id' => $token->id, 'purpose' => $purpose,
            'original_name' => mb_substr($filename, 0, 255), 'mime' => $mime, 'expected_size' => strlen($bytes),
        ]);

        return $this->receive($upload, $bytes);
    }

    /**
     * Store the bytes. If the same file (by SHA-256) was sent before, the earlier upload is returned and
     * this one is not kept; the answer says so.
     */
    public function receive(McpUpload $upload, string $bytes): McpUpload
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ToolError('The file is over 20 MB.');
        }

        $hash = hash('sha256', $bytes);
        $earlier = McpUpload::where('sha256', $hash)->where('status', 'received')->where('id', '!=', $upload->id)->orderBy('id')->first();

        if ($earlier) {
            $upload->update(['status' => 'duplicate', 'sha256' => $hash, 'size' => strlen($bytes), 'extraction' => ['duplicate_of' => $earlier->uuid]]);
            $earlier->setAttribute('duplicate_notice', 'This file was already uploaded as '.$earlier->uuid.' ('.$earlier->original_name.'); that upload is used.');

            return $earlier;
        }

        $path = 'mcp-uploads/'.now()->format('Y/m').'/'.$upload->uuid.($upload->extension() !== '' ? '.'.$upload->extension() : '');
        Storage::disk('local')->put($path, $bytes);

        $mime = $upload->mime ?: (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: null;
        $upload->update(['status' => 'received', 'path' => $path, 'sha256' => $hash, 'size' => strlen($bytes), 'mime' => $mime]);

        return $upload;
    }

    public function find(string $uuid): McpUpload
    {
        $upload = McpUpload::where('uuid', $uuid)->first() ?? throw new ToolError("No upload {$uuid}.");
        if ($upload->status === 'duplicate') {
            $upload = McpUpload::where('uuid', $upload->extraction['duplicate_of'] ?? '')->first() ?? $upload;
        }
        if (! $upload->isReceived()) {
            throw new ToolError("Upload {$uuid} has not been received yet: PUT the file to its upload URL first.");
        }

        return $upload;
    }

    /** Attach to a landlord, property, expense, payout or VAT return. The same file on the same record is kept once. */
    public function attach(McpUpload $upload, string $targetType, int $targetId, ?string $type = null): Attachment
    {
        $class = self::TARGETS[$targetType] ?? throw new ToolError('target_type must be one of: '.implode(', ', array_keys(self::TARGETS)).'.');
        /** @var Model $target */
        $target = $class::findOrFail($targetId);

        $attachmentType = $type !== null ? AttachmentType::tryFrom($type) : (self::ATTACHMENT_TYPES[$upload->purpose] ?? AttachmentType::Other);
        if ($attachmentType === null) {
            throw new ToolError('Unknown attachment type '.$type.'.');
        }

        $attachment = $this->attachments->store($upload->asUploadedFile(), $target, $attachmentType);
        $upload->update(['attachment_id' => $attachment->id]);

        return $attachment;
    }

    /** Where an identical file is already stored as an attachment. */
    public function existingAttachments(McpUpload $upload): array
    {
        return Attachment::where('sha256', $upload->sha256)->get()
            ->map(fn (Attachment $a) => ['attachment_id' => $a->id, 'on' => class_basename($a->attachable_type).' #'.$a->attachable_id, 'archived' => $a->archived_at !== null])
            ->all();
    }

    /** A signed link (30 minutes) to a file the server produced, such as an audit pack. */
    public function offer(string $absolutePath, string $name, bool $move = false): array
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin';
        $file = Str::uuid().'.'.$extension;
        $target = Storage::disk('local')->path('mcp-downloads/'.$file);
        @mkdir(dirname($target), 0775, true);
        $move ? rename($absolutePath, $target) : copy($absolutePath, $target);
        Storage::disk('local')->put('mcp-downloads/'.$file.'.name', $name);
        $expires = now()->addMinutes(30);

        return [
            'name' => $name, 'bytes' => filesize($target), 'sha256' => hash_file('sha256', $target),
            'download_url' => URL::temporarySignedRoute('mcp.downloads', $expires, ['file' => $file]),
            'expires_at' => $expires->setTimezone(config('gala.timezone'))->toIso8601String(),
        ];
    }

    /** Small files come back inline as base64; larger ones as a download link. */
    public function deliver(string $bytes, string $name, string $mime): array
    {
        if (strlen($bytes) <= 4 * 1024 * 1024) {
            return ['name' => $name, 'mime' => $mime, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'content_base64' => base64_encode($bytes)];
        }
        $temp = tempnam(sys_get_temp_dir(), 'mcp');
        file_put_contents($temp, $bytes);

        return $this->offer($temp, $name, move: true);
    }

    private function check(string $filename, int $size, string $purpose): void
    {
        if (! in_array($purpose, McpUpload::PURPOSES, true)) {
            throw new ToolError('purpose must be one of: '.implode(', ', McpUpload::PURPOSES).'.');
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new ToolError('Accepted files: '.implode(', ', self::EXTENSIONS).'.');
        }
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw new ToolError('Files must be between 1 byte and 20 MB.');
        }
    }
}
