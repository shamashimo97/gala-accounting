<?php

namespace App\Enums;

enum ReservationStatus: string
{
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case OwnerStay = 'owner_stay';
    case NotBooked = 'not_booked';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'Confirmed',
            self::Cancelled => 'Cancelled',
            self::OwnerStay => 'Owner stay',
            self::NotBooked => 'Not a booking',
        };
    }

    public static function fromHostaway(?string $status): self
    {
        foreach (config('hostaway.statuses') as $ours => $theirs) {
            if (in_array($status, $theirs, true)) {
                return self::from($ours);
            }
        }

        return self::NotBooked;
    }

    /** Only real guest bookings have their breakdown checked. */
    public function isChecked(): bool
    {
        return $this === self::Confirmed || $this === self::Cancelled;
    }
}
