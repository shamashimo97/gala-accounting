<?php

namespace App\Models;

use App\Enums\DiscrepancyStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class Discrepancy extends Model
{
    use Auditable;

    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    public const LOW = 'low';

    public const TYPES = [
        'breakdown_sum_mismatch' => 'Components do not add up to total guest paid',
        'payout_mismatch' => 'OTA deductions do not tie to the channel payout',
        'unclassified_finance_field' => 'Hostaway finance field not classified',
        'no_finance_breakdown' => 'No finance breakdown from Hostaway',
        'guest_vat_mismatch' => 'Guest VAT does not match the VAT rule',
        'changed_after_conversion' => 'Reservation changed after its tax invoice was issued',
        'breakdown_stale' => 'Stored totals differ from the latest Hostaway snapshot',
        'hostaway_drift' => 'Invoiced amount differs from Hostaway',
        'ledger_behind_hostaway' => 'Ledger differs from Hostaway\'s expected payout',
        'payout_missing' => 'Channel payout not received',
        'payout_partial' => 'Channel payout is short',
        'payout_overpaid' => 'Channel paid more than expected',
        'payout_duplicate' => 'Channel payout appears twice',
        'payout_late' => 'Channel payout was late',
        'payout_unmatched_line' => 'Channel statement line matches no reservation',
        'bank_unmatched' => 'Bank movement not explained',
        'missing_money' => 'Money expected and not received',
        'bank_cycle_overdue' => 'Bank statement not uploaded',
        'payout_not_in_bank' => 'Recorded landlord payout is not on the bank statement',
        'receipt_not_in_bank' => 'Recorded channel payout is not on the bank statement',
        'serial_problem' => 'Serial, hash chain or PDF problem',
        'serial_date_order' => 'Document dated before an earlier number',
        'converted_without_invoice' => 'Converted without a tax invoice',
        'invoice_without_reservation' => 'Tax invoice without a reservation',
        'ledger_problem' => 'Ledger does not balance',
        'mirror_broken' => 'Client money does not match the landlord\'s ledger',
        'vat_tie_out' => 'VAT return does not tie to the ledger',
        'statement_tie_out' => 'Owner statement does not tie to the ledger',
        'statement_stale' => 'Ledger changed after the statement was finalised',
        'property_statement_difference' => 'Hostaway differs from the books at the monthly property statement',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DiscrepancyStatus::class,
            'details' => 'array',
            'resolved_at' => 'datetime',
            'detected_at' => 'datetime',
            'last_detected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Discrepancies cannot be deleted. Resolve or accept them with a note.'));
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [DiscrepancyStatus::Open, DiscrepancyStatus::Investigating]);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
