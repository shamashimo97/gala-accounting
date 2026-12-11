<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Channel extends Model
{
    protected $guarded = [];

    public function mappings(): HasMany
    {
        return $this->hasMany(ChannelMapping::class);
    }
}
