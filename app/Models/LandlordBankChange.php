<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A requested change to a landlord's payout bank details, waiting for a second person. */
class LandlordBankChange extends Model
{
    use Auditable;

    public const FIELDS = ['bank_name', 'bank_account_name', 'bank_iban', 'bank_swift'];

    protected $guarded = [];

    protected $auditRedacted = ['bank_iban'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
