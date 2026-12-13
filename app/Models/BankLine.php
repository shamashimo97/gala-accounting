<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        return ['booked_on' => 'date', 'amount' => 'decimal:2', 'raw' => 'array'];
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(StatementImport::class, 'statement_import_id');
    }

    public function matchLabel(): ?string
    {
        return $this->match_type ? (self::MATCH_LABELS[$this->match_type] ?? $this->match_type).($this->match_ref ? ' '.$this->match_ref : '') : null;
    }
}
