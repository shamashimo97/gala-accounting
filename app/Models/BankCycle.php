<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One statement cycle of a bank account: by default the 1st–10th, 11th–20th and 21st–month end. */
class BankCycle extends Model
{
    public const AWAITING = 'awaiting_upload';

    public const UPLOADED = 'uploaded';

    public const PARSED = 'parsed';

    public const MATCHING = 'matching';

    public const REVIEW = 'review';

    public const RECONCILED = 'reconciled';

    public const LOCKED = 'locked';

    public const STATUSES = [
        'awaiting_upload' => 'Awaiting upload', 'uploaded' => 'Uploaded', 'parsed' => 'Parsed', 'matching' => 'Matching',
        'review' => 'Review', 'reconciled' => 'Reconciled', 'locked' => 'Locked',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'from_date' => 'date', 'to_date' => 'date', 'statement_opening' => 'decimal:2', 'statement_closing' => 'decimal:2',
            'uploaded_at' => 'datetime', 'reconciled_at' => 'datetime', 'locked_at' => 'datetime', 'unlocked_at' => 'datetime', 'reminded_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BankLine::class)->orderBy('booked_on')->orderBy('id');
    }

    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function isLocked(): bool
    {
        return $this->status === self::LOCKED;
    }

    public function label(): string
    {
        return "{$this->period} C{$this->number}";
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
