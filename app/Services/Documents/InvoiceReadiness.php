<?php

namespace App\Services\Documents;

use App\Enums\ReservationStatus;
use App\Exceptions\MissingFeeAgreementException;
use App\Models\Company;
use App\Models\PeriodLock;
use App\Models\Reservation;
use App\Services\Ledger\LedgerReports;
use App\Services\MasterData\FeeAgreementService;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Works out everything needed to invoice a reservation, and every reason it cannot be invoiced yet.
 *
 * A blocker at stage "proforma" means the documents cannot even be drafted (data missing or not
 * trustworthy). A blocker at stage "conversion" lets the pro forma exist but stops the tax invoice.
 */
class InvoiceReadiness
{
    public function __construct(
        private Settings $settings,
        private FeeAgreementService $agreements,
        private GuestInvoiceBuilder $guestBuilder,
        private FeeCalculator $feeCalculator,
        private PeriodLocks $locks,
        private LedgerReports $ledger,
    ) {}

    /**
     * @return array{invoiceable: bool, blockers: list<array{key: string, label: string, stage: string}>, property: mixed, landlord: mixed, agreement: mixed, guest: ?array, fee: ?array, date_of_supply: ?CarbonImmutable, conversion_due: ?CarbonImmutable}
     */
    public function assess(Reservation $reservation): array
    {
        $reservation->loadMissing(['lines', 'listing.property.landlord', 'channel']);

        $result = ['invoiceable' => false, 'blockers' => [], 'property' => null, 'landlord' => null, 'agreement' => null, 'guest' => null, 'fee' => null, 'date_of_supply' => null, 'conversion_due' => null];
        $block = function (string $stage, string $key, string $label) use (&$result) {
            $result['blockers'][] = ['key' => $key, 'label' => $label, 'stage' => $stage];
        };

        // Only real bookings with money are invoiced. A cancellation that keeps revenue still is.
        $hasRevenue = Money::fils($reservation->total_guest_paid) > 0;

        if (! in_array($reservation->status, [ReservationStatus::Confirmed, ReservationStatus::Cancelled], true)
            || ($reservation->status === ReservationStatus::Cancelled && ! $hasRevenue)) {
            return $result;
        }

        $result['invoiceable'] = true;

        if (! $hasRevenue) {
            $block('proforma', 'no_revenue', 'Total guest paid is zero');
        }

        $rule = $this->settings->get('date_of_supply_rule');
        $supply = match ($rule) {
            'check_in' => CarbonImmutable::parse($reservation->check_in->format('Y-m-d')),
            'check_out' => CarbonImmutable::parse($reservation->check_out->format('Y-m-d')),
            default => null,
        };

        if ($supply === null) {
            $block('proforma', 'date_of_supply_rule', 'The "payment received" date of supply rule is not supported yet');
        } else {
            $result['date_of_supply'] = $supply;
            $result['conversion_due'] = $supply->addDays((int) $this->settings->get('conversion_offset_days'));
        }

        if ($reservation->currency !== 'AED') {
            $block('proforma', 'currency', "Reservation is in {$reservation->currency}; only AED is invoiced until an exchange-rate rule is agreed");
        }

        if ($reservation->breakdown_status !== Reservation::BREAKDOWN_TIES) {
            $block('proforma', 'breakdown', 'The financial breakdown does not tie');
        }

        $property = $reservation->property();

        if ($property === null) {
            $block('proforma', 'unmapped_listing', 'Hostaway listing is not mapped to a property');

            return $result;
        }

        $landlord = $property->landlord;
        $result['property'] = $property;
        $result['landlord'] = $landlord;

        if ($property->invoiceAddress() === null) {
            $block('proforma', 'invoice_address', 'Property has no invoice address');
        }
        if ($landlord->vat_registered === null) {
            $block('proforma', 'landlord_vat_status', 'Landlord VAT status is not confirmed');
        } elseif ($landlord->vat_registered && blank($landlord->trn)) {
            $block('proforma', 'landlord_trn', 'Landlord is VAT-registered but has no TRN');
        }

        try {
            $result['agreement'] = $this->agreements->requireForInvoicing($property, $reservation->check_in->format('Y-m-d'));
        } catch (MissingFeeAgreementException $e) {
            $block('proforma', 'fee_agreement', $e->getMessage());
        }

        if ($landlord->vat_registered !== null) {
            $guest = $this->guestBuilder->build($reservation, $landlord);
            $result['guest'] = $guest;

            foreach ($guest['problems'] as $key => $details) {
                $block('proforma', $key, $details['reason'] ?? 'Guest invoice total does not equal total guest paid');
            }

            if ($result['agreement']) {
                $result['fee'] = $this->feeCalculator->calculate($reservation, $result['agreement'], $guest);
            }
        }

        // The pro forma can exist; the tax invoice cannot be issued while any of these hold.
        if ($reservation->hasBlockingDiscrepancy()) {
            $block('conversion', 'discrepancy', 'An open high-severity discrepancy');
        }
        if ($this->settings->get('long_stay_invoicing') === 'periodic_monthly' && $reservation->nights >= (int) $this->settings->get('long_stay_threshold_nights')) {
            $block('conversion', 'long_stay', "Long stay ({$reservation->nights} nights): monthly invoicing rules are not agreed yet");
        }
        if (blank($property->title_deed_no)) {
            $block('conversion', 'title_deed_no', 'Title deed number missing');
        }
        if (blank($property->dtcm_permit_no)) {
            $block('conversion', 'dtcm_permit_no', 'DTCM permit number missing');
        }

        $company = Company::current();

        if (blank($company->trn) || blank($company->address)) {
            $block('conversion', 'company_profile', 'Gala Guests\' own TRN or address is missing');
        }

        // [RULE] A landlord whose two books disagree is frozen until the difference is explained.
        if (! $this->ledger->mirror($landlord)['ok']) {
            $block('conversion', 'ledger_mirror', 'Client money for '.$landlord->code.' does not match the landlord\'s ledger (mirror check)');
        }

        return $result;
    }

    /** Period-lock blockers for a given issue date (checked at conversion and for credit notes). */
    public function lockBlockers(string $issueDate, int $landlordId): array
    {
        $blockers = [];

        if ($this->locks->isLocked($issueDate)) {
            $blockers[] = ['key' => 'period_locked_gala', 'label' => 'Gala Guests\' period '.substr($issueDate, 0, 7).' is locked', 'stage' => 'conversion'];
        }
        if ($this->locks->isLocked($issueDate, PeriodLock::ENTITY_LANDLORD, $landlordId)) {
            $blockers[] = ['key' => 'period_locked_landlord', 'label' => 'The landlord\'s period '.substr($issueDate, 0, 7).' is locked', 'stage' => 'conversion'];
        }

        return $blockers;
    }
}
