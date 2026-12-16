<?php

namespace App\Enums;

enum AttachmentType: string
{
    case TitleDeed = 'title_deed';
    case ManagementAgreement = 'management_agreement';
    case ReferralAgreement = 'referral_agreement';
    case DtcmPermit = 'dtcm_permit';
    case LandlordId = 'landlord_id';
    case TradeLicence = 'trade_licence';
    case SupplierInvoice = 'supplier_invoice';
    case PayoutProof = 'payout_proof';
    case VatAcknowledgment = 'vat_acknowledgment';
    case VatPaymentProof = 'vat_payment_proof';
    case VatAdjustment = 'vat_adjustment';
    case OwnerCorrespondence = 'owner_correspondence';
    case DtcmPaymentProof = 'dtcm_payment_proof';
    case Other = 'other';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
