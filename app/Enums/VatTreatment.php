<?php

namespace App\Enums;

/** How VAT applies to one line of a company expense. Each maps to one tax code (VAT201 box and FAF code). */
enum VatTreatment: string
{
    case StandardRecoverable = 'standard_recoverable';
    case StandardNonRecoverable = 'standard_non_recoverable';
    case ZeroRated = 'zero_rated';
    case Exempt = 'exempt';
    case OutOfScope = 'out_of_scope';
    case ReverseChargeServices = 'reverse_charge_import_services';
    case ImportGoods = 'import_goods';

    public function label(): string
    {
        return match ($this) {
            self::StandardRecoverable => 'Standard 5%, recoverable',
            self::StandardNonRecoverable => 'Standard 5%, not recoverable (blocked input tax)',
            self::ZeroRated => 'Zero-rated',
            self::Exempt => 'Exempt',
            self::OutOfScope => 'Out of scope',
            self::ReverseChargeServices => 'Reverse charge: services from abroad',
            self::ImportGoods => 'Imported goods',
        };
    }

    public function taxCode(): string
    {
        return match ($this) {
            self::StandardRecoverable => 'P-SR',
            self::StandardNonRecoverable => 'P-SR-NR',
            self::ZeroRated => 'P-ZR',
            self::Exempt => 'P-EX',
            self::OutOfScope => 'P-OS',
            self::ReverseChargeServices => 'P-RC',
            self::ImportGoods => 'P-IMG',
        };
    }

    /** The supplier's invoice shows VAT. */
    public function supplierChargesVat(): bool
    {
        return in_array($this, [self::StandardRecoverable, self::StandardNonRecoverable], true);
    }

    /** Gala accounts for the VAT itself: output and input VAT are both posted. */
    public function selfAccounted(): bool
    {
        return in_array($this, [self::ReverseChargeServices, self::ImportGoods], true);
    }
}
