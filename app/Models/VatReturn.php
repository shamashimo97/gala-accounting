<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class VatReturn extends Model
{
    use Auditable;

    public const DRAFT = 'draft';

    public const REVIEWED = 'reviewed';

    public const READY = 'ready_to_file';

    public const FILED = 'filed';

    public const PAID = 'paid';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::REVIEWED => 'Reviewed',
        self::READY => 'Ready to file',
        self::FILED => 'Filed',
        self::PAID => 'Paid',
    ];

    public const GALA = 'gala';

    public const LANDLORD = 'landlord';

    protected $guarded = [];

    /** The frozen payload is large and is kept as its own file; the audit log records only that it changed. */
    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'from_date' => 'date', 'to_date' => 'date', 'due_date' => 'date', 'filed_on' => 'date', 'paid_on' => 'date',
            'reviewed_at' => 'datetime', 'ready_at' => 'datetime', 'filed_at' => 'datetime', 'paid_at' => 'datetime',
            'refund_requested' => 'boolean', 'payable' => 'decimal:2', 'paid_amount' => 'decimal:2',
        ];
    }

    public function isFiled(): bool
    {
        return in_array($this->status, [self::FILED, self::PAID], true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(VatAdjustment::class)->whereNull('removed_at')->orderBy('id');
    }

    public function confirmations(): HasMany
    {
        return $this->hasMany(VatBoxConfirmation::class)->orderBy('id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(VatReturnNote::class)->latest('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function readyBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ready_by');
    }

    public function filedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filed_by');
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function closingEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'closing_journal_entry_id');
    }

    public function paymentEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_journal_entry_id');
    }
}
