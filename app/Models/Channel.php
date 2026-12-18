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

    /** When a channel pays: the date it counts from, then the days after it. */
    public const PAYOUT_BASES = [
        'check_in' => 'After check-in',
        'check_out' => 'After check-out',
        'check_out_thursday' => 'The Thursday after check-out',
    ];

    /**
     * The day this channel's payout for a stay is due. Airbnb pays the day after check-in, Booking.com on the
     * Thursday after check-out, Expedia about 30 days after check-out (Owner's rules, 18 Dec 2026).
     */
    public static function payoutDueFor(?self $channel, \DateTimeInterface $checkIn, \DateTimeInterface $checkOut): \Carbon\CarbonImmutable
    {
        $basis = $channel?->payout_basis ?? 'check_out';
        $days = (int) ($channel?->payout_days ?? 35);
        $date = \Carbon\CarbonImmutable::parse(($basis === 'check_in' ? $checkIn : $checkOut)->format('Y-m-d'), 'UTC');

        if ($basis === 'check_out_thursday') {
            // The first Thursday after check-out (a Thursday check-out is paid the following week).
            $date = $date->next(\Carbon\CarbonInterface::THURSDAY);
        }

        return $date->addDays($days);
    }
}
