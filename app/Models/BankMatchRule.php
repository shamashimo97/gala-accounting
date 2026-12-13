<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A narrative pattern learned from a confirmed match: "DEWA" means utilities, "CHGS" means bank charges. */
class BankMatchRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public static function normalise(?string $text): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $text));
    }
}
