<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/** One part of a confirmed bank line: an expected movement it settles, a variance, or an explanation. Never deleted. */
class BankLineMatch extends Model
{
    public const EXPECTED = 'expected';

    public const VARIANCE = 'variance';

    public const EXPLAINED = 'explained';

    /** What a difference between the bank and the expected amount can be. */
    public const VARIANCES = [
        'short_payment' => 'Short payment', 'over_payment' => 'Over payment', 'fx_difference' => 'FX difference',
        'bank_charges' => 'Bank charges', 'ota_adjustment' => 'OTA adjustment or resolution', 'chargeback' => 'Chargeback',
        'guest_surcharge' => 'Guest paid more than Hostaway (surcharge, held)', 'processing_fee' => 'Payment link or card fee',
    ];

    /** What a bank line nobody expected can be. */
    public const EXPLANATIONS = [
        'bank_charges' => 'Bank charges', 'owner_contribution' => 'Money paid in by a landlord', 'owner_payout' => 'Payout to a landlord (already paid, read off the statement)', 'owner_payment' => 'Paid for an owner (service charge, general fund, DEWA, repairs), split per unit', 'transfer' => 'Transfer between our accounts', 'refund' => 'Refund to a guest or channel',
        'suspense' => 'Uncategorised for now (suspense, categorise before the cycle locks)', 'other' => 'Other (choose the ledger account)',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'posted' => 'boolean', 'details' => 'array', 'reversed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('A bank match is never deleted. Unmatch it instead.'));
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(BankLine::class, 'bank_line_id');
    }

    public function expected(): BelongsTo
    {
        return $this->belongsTo(ExpectedMovement::class, 'expected_movement_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function categoryLabel(): ?string
    {
        return self::VARIANCES[$this->category] ?? self::EXPLANATIONS[$this->category] ?? $this->category;
    }
}
