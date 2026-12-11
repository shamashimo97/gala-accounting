<?php

namespace App\Enums;

enum DocumentType: string
{
    case ProFormaGuest = 'proforma_guest';
    case ProFormaFee = 'proforma_fee';
    case TaxInvoiceGuest = 'tax_invoice_guest';
    case TaxInvoiceFee = 'tax_invoice_fee';
    case CreditNoteGuest = 'credit_note_guest';
    case CreditNoteFee = 'credit_note_fee';

    public function label(): string
    {
        return match ($this) {
            self::ProFormaGuest => 'Pro forma (guest)',
            self::ProFormaFee => 'Pro forma (management fee)',
            self::TaxInvoiceGuest => 'Guest invoice',
            self::TaxInvoiceFee => 'Management fee invoice',
            self::CreditNoteGuest => 'Guest credit note',
            self::CreditNoteFee => 'Management fee credit note',
        };
    }

    public function isProForma(): bool
    {
        return $this === self::ProFormaGuest || $this === self::ProFormaFee;
    }

    public function isCreditNote(): bool
    {
        return $this === self::CreditNoteGuest || $this === self::CreditNoteFee;
    }

    /** Guest side: the landlord is the supplier. Fee side: Gala Guests is the supplier. */
    public function isGuestSide(): bool
    {
        return in_array($this, [self::ProFormaGuest, self::TaxInvoiceGuest, self::CreditNoteGuest], true);
    }

    public function invoiceType(): self
    {
        return $this->isGuestSide() ? self::TaxInvoiceGuest : self::TaxInvoiceFee;
    }

    public function creditNoteType(): self
    {
        return $this->isGuestSide() ? self::CreditNoteGuest : self::CreditNoteFee;
    }
}
