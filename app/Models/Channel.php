<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Channel extends Model
{
    /** Who the channel's host commission is a service to, for VAT. Decided by the tax agent, per channel. */
    public const COMMISSION_VAT = [
        'undecided' => 'Not decided yet (on no return)',
        'gala_reverse_charge' => 'Service to Gala Guests (reverse charge on Gala\'s return)',
        'landlord' => 'Service to the landlord (on the landlord\'s side)',
        'none' => 'No VAT to account for',
    ];

    public const OTA = 'ota';

    public const DIRECT = 'direct';

    public const AGENT = 'agent';

    public const OTHER = 'other';

    public const KINDS = [
        self::OTA => 'Online travel agency',
        self::DIRECT => 'Direct booking',
        self::AGENT => 'Booking agent (referral agreement)',
        self::OTHER => 'Other',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['agent_percent' => 'decimal:2', 'active' => 'boolean'];
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ChannelMapping::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * A booking agent: sells the stay as a disclosed agent, like an OTA, but the guest pays Gala Guests
     * the full amount and Gala pays the agent their cut afterwards.
     */
    public function isAgent(): bool
    {
        return $this->kind === self::AGENT;
    }
}
