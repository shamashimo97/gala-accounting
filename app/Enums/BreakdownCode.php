<?php

namespace App\Enums;

/** Normalised components of a reservation's money, as listed in the brief (section 3.2). */
enum BreakdownCode: string
{
    case Accommodation = 'accommodation';
    case CleaningFee = 'cleaning_fee';
    case ExtraGuestFee = 'extra_guest_fee';
    case PetFee = 'pet_fee';
    case OtherGuestFee = 'other_guest_fee';
    case Discount = 'discount';
    case TourismDirham = 'tourism_dirham';
    case MunicipalityFee = 'municipality_fee';
    case VatCollected = 'vat_collected';
    case OtaHostCommission = 'ota_host_commission';
    case OtaPaymentProcessing = 'ota_payment_processing';
    case OtaResolution = 'ota_resolution';
    case AgentCommission = 'agent_commission';
    case SecurityDeposit = 'security_deposit';
    case TotalGuestPaid = 'total_guest_paid';
    case ExpectedPayout = 'expected_payout_from_channel';
    case Excluded = 'excluded';
    case Unclassified = 'unclassified';

    public function label(): string
    {
        return match ($this) {
            self::Accommodation => 'Accommodation',
            self::CleaningFee => 'Cleaning fee',
            self::ExtraGuestFee => 'Extra guest fee',
            self::PetFee => 'Pet fee',
            self::OtherGuestFee => 'Other guest fee',
            self::Discount => 'Discount',
            self::TourismDirham => 'Tourism Dirham',
            self::MunicipalityFee => 'Municipality fee',
            self::VatCollected => 'VAT collected',
            self::OtaHostCommission => 'OTA host commission',
            self::OtaPaymentProcessing => 'OTA payment processing',
            self::OtaResolution => 'OTA resolution / adjustment',
            self::AgentCommission => 'Booking agent commission (paid by Gala Guests)',
            self::SecurityDeposit => 'Security deposit (not revenue)',
            self::TotalGuestPaid => 'Total guest paid (channel figure)',
            self::ExpectedPayout => 'Expected payout (channel figure)',
            self::Excluded => 'Excluded (information only)',
            self::Unclassified => 'Not classified yet',
        };
    }

    /** Components that must add up to the total the guest paid. */
    public function isGuestComponent(): bool
    {
        return in_array($this, [
            self::Accommodation, self::CleaningFee, self::ExtraGuestFee, self::PetFee, self::OtherGuestFee,
            self::Discount, self::TourismDirham, self::MunicipalityFee, self::VatCollected,
        ], true);
    }

    /** Amounts the channel keeps or adjusts before paying out. */
    public function isOtaDeduction(): bool
    {
        return in_array($this, [self::OtaHostCommission, self::OtaPaymentProcessing, self::OtaResolution], true);
    }

    /** Channel charges the landlord bears: what an OTA keeps, and what Gala pays a booking agent. */
    public function isChannelCharge(): bool
    {
        return $this->isOtaDeduction() || $this === self::AgentCommission;
    }

    /** Codes an accountant may map a Hostaway finance field to. The agent's cut is worked out here, never mapped. */
    public static function mappable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $c) => ! in_array($c, [self::Unclassified, self::AgentCommission], true)));
    }
}
