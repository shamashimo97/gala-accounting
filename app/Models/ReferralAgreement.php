<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The agent's percent of the management fee base on one property, for a period. */
class ReferralAgreement extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['percent' => 'decimal:2', 'valid_from' => 'date', 'valid_to' => 'date'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(ReferralAgent::class, 'referral_agent_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
