<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelMapping extends Model
{
    use Auditable;

    protected $guarded = [];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }
}
