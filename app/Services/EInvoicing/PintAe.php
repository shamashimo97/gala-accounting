<?php

namespace App\Services\EInvoicing;

/**
 * UAE e-invoicing constants: PINT AE (Peppol International, UAE specialisation) over the five-corner model.
 *
 * Sources and dates are in DECISIONS.md ("E-invoicing readiness"). Values marked [VERIFY] come from public
 * summaries of the specification and must be checked against the official PINT AE schematron (docs.peppol.eu)
 * and with the appointed ASP before go-live.
 */
final class PintAe
{
    public const CUSTOMIZATION_ID = 'urn:peppol:pint:billing-1@ae-1';

    public const PROFILE_ID = 'urn:peppol:bis:billing';

    /** [VERIFY] Self-billing specialisation (Golden Pearl cleaning self-bills). */
    public const SELF_BILLING_CUSTOMIZATION_ID = 'urn:peppol:pint:selfbilling-1@ae-1';

    public const SELF_BILLING_PROFILE_ID = 'urn:peppol:bis:selfbilling';

    /** Peppol electronic address scheme for UAE participants: 0235 + the 10-digit TIN (first 10 digits of the TRN). */
    public const EAS = '0235';

    /** Predefined endpoints: a UAE buyer not live on Peppol, an export buyer without a Peppol ID, deemed supplies. */
    public const ENDPOINT_NON_LIVE_BUYER = '9900000098';

    public const ENDPOINT_EXPORT_BUYER = '9900000099';

    public const ENDPOINT_DEEMED_SUPPLY = '9900000097';

    public const INVOICE = '380';

    public const CREDIT_NOTE = '381';

    public const SELF_BILLED_INVOICE = '389';

    /** Settled by deduction from the money Gala holds for the landlord (UNCL 4461 "clearing between partners"). */
    public const PAYMENT_CLEARING = '97';

    public const PAYMENT_CREDIT_TRANSFER = '30';

    public const EMIRATES = ['AUH' => 'Abu Dhabi', 'DXB' => 'Dubai', 'SHJ' => 'Sharjah', 'AJM' => 'Ajman', 'UAQ' => 'Umm Al Quwain', 'RAK' => 'Ras Al Khaimah', 'FUJ' => 'Fujairah'];

    /**
     * Invoice transaction type (BTAE-02, cbc:ProfileExecutionID): eight 0/1 flags. Position 6 (index 5) is
     * disclosed agent billing, which is how Gala issues guest invoices in the landlord's name.
     */
    public static function transactionType(bool $disclosedAgent = false): string
    {
        $flags = str_split('00000000');
        if ($disclosedAgent) {
            $flags[5] = '1';
        }

        return implode('', $flags);
    }

    /** ibr-132-ae: a TRN has 15 digits and starts with 1. */
    public static function validTrn(?string $trn): bool
    {
        return is_string($trn) && preg_match('/^1\d{14}$/', $trn) === 1;
    }

    /** The participant's Peppol ID: the TIN, which is the first ten digits of the TRN. */
    public static function tin(string $trn): string
    {
        return substr($trn, 0, 10);
    }

    /**
     * The mandate as it stands (Ministerial Decisions 243 and 244 of 2025, as amended in 2026).
     *
     * @return list<array{group: string, appoint_asp_by: string, go_live: string}>
     */
    public static function timeline(): array
    {
        return [
            ['group' => 'Revenue AED 50m or more (phase 1)', 'appoint_asp_by' => '2026-10-30', 'go_live' => '2027-01-01'],
            ['group' => 'Revenue under AED 50m (phase 2), Gala Guests', 'appoint_asp_by' => '2027-03-31', 'go_live' => '2027-07-01'],
            ['group' => 'Government entities', 'appoint_asp_by' => '2027-03-31', 'go_live' => '2027-10-01'],
        ];
    }
}
