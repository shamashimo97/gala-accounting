<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One movement on Gala Guests' bank statement. Money in is positive, money out is negative. */
class BankLine extends Model
{
    public const MATCH_LABELS = [
        'channel_payout' => 'Channel payout',
        'channel_batch' => 'Channel payout batch',
        'ledger_receipt' => 'Channel payout recorded in the ledger',
        'landlord_payout' => 'Payout to landlord',
        'govt_fees' => 'Government fees',
        'supplier_payment' => 'Supplier payment',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'booked_on' => 'date', 'value_date' => 'date', 'amount' => 'decimal:2', 'running_balance' => 'decimal:2', 'amount_fcy' => 'decimal:2', 'fx_rate' => 'decimal:6',
            'raw' => 'array', 'suggestion' => 'array', 'matched_at' => 'datetime',
        ];
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(StatementImport::class, 'statement_import_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(BankCycle::class, 'bank_cycle_id');
    }

    /** Lines imported on the old Reconciliation screen, before bank accounts existed. */
    public function scopeLegacy($query): void
    {
        $query->whereNull('bank_account_id');
    }

    /** The confirmed parts of this line. Reversed ones stay in the table as history. */
    public function matches(): HasMany
    {
        return $this->hasMany(BankLineMatch::class)->whereNull('reversed_at');
    }

    public function matchHistory(): HasMany
    {
        return $this->hasMany(BankLineMatch::class)->whereNotNull('reversed_at');
    }

    /** The date the money moved, which is the date its journal carries. */
    public function bankDate(): string
    {
        return ($this->value_date ?? $this->booked_on)->format('Y-m-d');
    }

    public function isMatched(): bool
    {
        return $this->status === 'matched';
    }

    public function narrative(): string
    {
        return trim($this->reference.' '.$this->description);
    }

    public function matchLabel(): ?string
    {
        return $this->match_type ? (self::MATCH_LABELS[$this->match_type] ?? $this->match_type).($this->match_ref ? ' '.$this->match_ref : '') : null;
    }
}
