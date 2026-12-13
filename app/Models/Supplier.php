<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Someone Gala Guests buys from. */
class Supplier extends Model
{
    use Auditable, HasFactory;

    public const EMIRATES = ['Abu Dhabi', 'Dubai', 'Sharjah', 'Ajman', 'Umm Al Quwain', 'Ras Al Khaimah', 'Fujairah'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Suppliers are never deleted; mark them inactive instead.'));
    }

    public function isForeign(): bool
    {
        return $this->country !== 'AE';
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(CompanyExpense::class);
    }
}
