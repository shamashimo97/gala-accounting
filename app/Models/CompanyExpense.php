<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/** A Gala Guests company expense. A draft can be edited; once posted it can only be reversed. */
class CompanyExpense extends Model
{
    use Auditable;

    public const DRAFT = 'draft';

    public const POSTED = 'posted';

    public const REVERSED = 'reversed';

    public const COST_CENTRES = ['Operations', 'Marketing', 'Software', 'Office', 'Staff', 'Cleaning', 'Maintenance-own-assets'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date', 'received_on' => 'date', 'posted_on' => 'date', 'paid_on' => 'date', 'registered_at' => 'datetime',
            'net' => 'decimal:2', 'vat' => 'decimal:2', 'gross' => 'decimal:2', 'fx_rate' => 'decimal:6',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (self $expense) {
            if ($expense->status !== self::DRAFT) {
                throw new LogicException('A posted expense cannot be deleted. Reverse it instead.');
            }
        });
    }

    public function isPaid(): bool
    {
        return $this->paid_on !== null;
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CompanyExpenseLine::class)->orderBy('sort');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function paymentEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_entry_id');
    }

    public function recurringRule(): BelongsTo
    {
        return $this->belongsTo(RecurringExpenseRule::class, 'recurring_expense_rule_id');
    }

    public function vatClaimReturn(): BelongsTo
    {
        return $this->belongsTo(VatReturn::class, 'vat_claim_return_id');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
