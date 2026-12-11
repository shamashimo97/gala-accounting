<?php

namespace App\Enums;

enum AttachmentType: string
{
    case TitleDeed = 'title_deed';
    case ManagementAgreement = 'management_agreement';
    case DtcmPermit = 'dtcm_permit';
    case LandlordId = 'landlord_id';
    case TradeLicence = 'trade_licence';
    case Other = 'other';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
