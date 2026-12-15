<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * A file sent through the MCP server, staged until it is attached to a record or handed to an import.
 * Staged files are source documents too: they are never deleted.
 */
class McpUpload extends Model
{
    public const PURPOSES = [
        'supplier_invoice', 'expense_receipt', 'ota_statement', 'bank_statement', 'title_deed', 'management_agreement',
        'dtcm_permit', 'landlord_id', 'trade_licence', 'payout_proof', 'owner_correspondence', 'vat_acknowledgment',
        'vat_payment_proof', 'masterdata_csv', 'other',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['extraction' => 'array'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Uploaded files are never deleted.'));
    }

    public function isReceived(): bool
    {
        return $this->status === 'received' && $this->path !== null;
    }

    public function absolutePath(): string
    {
        return Storage::disk('local')->path($this->path);
    }

    /** The staged file as an upload, so the same services the screens use can take it. */
    public function asUploadedFile(): UploadedFile
    {
        return new UploadedFile($this->absolutePath(), $this->original_name, $this->mime, null, true);
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION));
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(ApiToken::class, 'api_token_id');
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }
}
