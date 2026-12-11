<?php

namespace App\Models;

use App\Enums\DocumentType;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A pro forma, tax invoice or credit note.
 *
 * [RULE] A tax invoice or credit note is never edited or deleted (refused here and by database triggers).
 * A pro forma is never edited either: a change produces a new version and the old one is superseded.
 */
class Document extends Model
{
    use Auditable;

    // Pro forma statuses
    public const CURRENT = 'current';

    public const SUPERSEDED = 'superseded';

    public const VOIDED = 'voided';

    public const CONVERTED = 'converted';

    // Tax invoice / credit note status
    public const ISSUED = 'issued';

    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    protected $guarded = [];

    /** The frozen document is large and already has its own hashes; keep it out of the audit log. */
    protected array $auditRedacted = ['payload'];

    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'issue_date' => 'date',
            'date_of_supply' => 'date',
            'conversion_due_date' => 'date',
            'net' => 'decimal:2',
            'vat' => 'decimal:2',
            'gross' => 'decimal:2',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Document $document) {
            if (! $document->type->isProForma()) {
                throw new LogicException('Tax invoices and credit notes are immutable. Issue a credit note instead.');
            }

            if (array_diff(array_keys($document->getDirty()), ['status', 'reason', 'voided_at', 'updated_at']) !== []) {
                throw new LogicException('A pro forma is never edited. Generate a new version instead.');
            }
        });

        static::deleting(fn () => throw new LogicException('Documents cannot be deleted.'));
    }

    /** @return array<string, mixed> the frozen, privacy-safe document as issued */
    public function data(): array
    {
        return json_decode($this->payload, true, flags: JSON_THROW_ON_ERROR);
    }

    public function isTaxDocument(): bool
    {
        return ! $this->type->isProForma();
    }

    public function scopeTax(Builder $query): void
    {
        $query->whereNotIn('type', [DocumentType::ProFormaGuest, DocumentType::ProFormaFee]);
    }

    public function scopeCurrentProForma(Builder $query): void
    {
        $query->whereIn('type', [DocumentType::ProFormaGuest, DocumentType::ProFormaFee])->where('status', self::CURRENT);
    }

    /** Invoices that have not been credited. */
    public function scopeLiveInvoices(Builder $query): void
    {
        $query->whereIn('type', [DocumentType::TaxInvoiceGuest, DocumentType::TaxInvoiceFee])->whereDoesntHave('creditNotes');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class)->orderBy('sort');
    }

    public function proForma(): BelongsTo
    {
        return $this->belongsTo(self::class, 'pro_forma_id');
    }

    public function creditedDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'credits_document_id');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(self::class, 'credits_document_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
