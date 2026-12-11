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
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
