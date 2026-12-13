<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Channel extends Model
{
    /** Who the channel's host commission is a service to, for VAT. Decided by the tax agent, per channel. */
    public const COMMISSION_VAT = [
        'undecided' => 'Not decided yet (on no return)',
        'gala_reverse_charge' => 'Service to Gala Guests (reverse charge on Gala\'s return)',
        'landlord' => 'Service to the landlord (on the landlord\'s side)',
        'none' => 'No VAT to account for',
    ];

    protected $guarded = [];

    public function mappings(): HasMany
    {
        return $this->hasMany(ChannelMapping::class);
    }
}
