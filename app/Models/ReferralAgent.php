<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone who brought a property to Gala and earns a share of Gala's fee on it. Paid as a Gala expense. */
class ReferralAgent extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['vat_registered' => 'boolean', 'active' => 'boolean'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function agreements(): HasMany
    {
        return $this->hasMany(ReferralAgreement::class);
    }
}
