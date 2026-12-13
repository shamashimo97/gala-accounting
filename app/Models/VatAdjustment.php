<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class VatAdjustment extends Model
{
    use Auditable;

    public const REASONS = [
        'bad_debt_relief' => 'Bad-debt relief',
        'input_apportionment' => 'Input tax apportionment wash-up',
        'prior_period_error' => 'Correction of an earlier period',
        'other' => 'Other',
    ];

    public const ROUTES = [
        'not_a_correction' => 'Not a correction',
        'next_return_adjustment' => 'Corrected through this return\'s adjustment column',
        'voluntary_disclosure' => 'Voluntary disclosure filed with the FTA',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'vat' => 'decimal:2', 'removed_at' => 'datetime'];
    }

    public function vatReturn(): BelongsTo
    {
        return $this->belongsTo(VatReturn::class);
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
}
