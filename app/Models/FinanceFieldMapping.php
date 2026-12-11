<?php

namespace App\Models;

use App\Enums\BreakdownCode;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** How one Hostaway finance field name is classified. Editable by an accountant; every change is audited. */
class FinanceFieldMapping extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['code' => BreakdownCode::class];
    }

    public static function normalise(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }
}
