<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Something we expect to see on a bank statement: a channel payout, a payout to a landlord, a supplier bill, a tax payment. */
class ExpectedMovement extends Model
{
    public const EXPECTED = 'expected';

    public const DUE = 'due';

    public const OVERDUE = 'overdue';

    public const MATCHED = 'matched';

    public const PARTIAL = 'partially_matched';

    public const WRITTEN_OFF = 'written_off';

    public const STATUSES = [
        'expected' => 'Expected', 'due' => 'Due', 'overdue' => 'Overdue', 'matched' => 'Matched',
        'partially_matched' => 'Partially matched', 'written_off' => 'Written off',
    ];

    public const SOURCES = [
        'channel_payout' => 'Channel payout', 'owner_payout' => 'Payout to landlord', 'agent_commission' => 'Commission to a booking agent', 'fee_transfer' => 'Gala fees to operating account',
        'supplier_bill' => 'Supplier bill', 'govt_fees' => 'Tourism Dirham and govt fees', 'vat_payment' => 'VAT payment to the FTA', 'manual' => 'Entered by hand',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'gross' => 'decimal:2', 'deductions' => 'decimal:2', 'expected_net' => 'decimal:2', 'reported_net' => 'decimal:2', 'matched_amount' => 'decimal:2',
            'expected_date' => 'date', 'overdue_on' => 'date', 'estimate' => 'boolean', 'details' => 'array', 'written_off_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [self::EXPECTED, self::DUE, self::OVERDUE, self::PARTIAL]);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(BankLineMatch::class)->whereNull('reversed_at');
    }

    /** What the bank should show: the channel's own figure when its payout report gave one, else our estimate. */
    public function bankAmount(): string
    {
        return $this->reported_net ?? $this->expected_net;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::EXPECTED, self::DUE, self::OVERDUE, self::PARTIAL], true);
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? $this->source;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
