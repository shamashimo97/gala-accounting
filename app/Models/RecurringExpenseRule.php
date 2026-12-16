<?php

namespace App\Models;

use App\Enums\VatTreatment;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bill that repeats (rent, internet, software). Each period it creates a draft that still needs the real invoice. */
class RecurringExpenseRule extends Model
{
    use Auditable;

    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['vat_treatment' => VatTreatment::class, 'next_due' => 'date', 'net' => 'decimal:2', 'active' => 'boolean', 'due_day' => 'integer'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
