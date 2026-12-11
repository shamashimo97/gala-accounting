<?php

namespace App\Enums;

enum FeeBasis: string
{
    case NetOfOtaAndPassThrough = 'net_of_ota_and_pass_through';
    case GrossGuestPaid = 'gross_guest_paid';
    case AccommodationOnly = 'accommodation_only';
    case NetPayout = 'net_payout';

    public function label(): string
    {
        return match ($this) {
            self::NetOfOtaAndPassThrough => 'Net of OTA charges and pass-through fees',
            self::GrossGuestPaid => 'Gross guest paid',
            self::AccommodationOnly => 'Accommodation only',
            self::NetPayout => 'Net payout',
        };
    }
}
