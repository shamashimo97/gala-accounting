<?php

namespace App\Models;

use App\Enums\VatTreatment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyExpenseLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'vat_treatment' => VatTreatment::class,
            'net' => 'decimal:2', 'vat' => 'decimal:2', 'net_fcy' => 'decimal:2', 'vat_fcy' => 'decimal:2', 'vat_rate' => 'decimal:2',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
