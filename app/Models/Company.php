<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** Gala Guests itself. There is exactly one row. */
class Company extends Model
{
    use Auditable;

    protected $guarded = [];

    public static function current(): self
    {
        return static::query()->first() ?? static::create(['legal_name' => 'Gala Guests Vacation Homes']);
    }
}
