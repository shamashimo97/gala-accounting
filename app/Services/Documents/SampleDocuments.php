<?php

namespace App\Services\Documents;

use App\Enums\BreakdownCode;
use App\Enums\DocumentType;
use App\Enums\FeeBasis;
use App\Enums\VatMode;
use App\Models\Channel;
use App\Models\Document;
use App\Models\FeeAgreement;
use App\Models\Landlord;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationLine;

/**
 * Sample documents for /styleguide/invoices. Made-up data pushed through the real calculation and the
 * real template, so the samples always show what the system would issue. Nothing is saved.
 */
class SampleDocuments
{
    public const SAMPLES = [
        'guest-tax-invoice' => 'Guest tax invoice, VAT-registered landlord',
        'guest-invoice' => 'Guest invoice, landlord not VAT-registered',
        'fee-tax-invoice' => 'Management fee tax invoice',
        'fee-tax-invoice-inclusive' => 'Management fee tax invoice, VAT-inclusive agreement',
        'pro-forma' => 'Pro forma (guest)',
        'credit-note' => 'Management fee tax credit note',
    ];

    public function __construct(
        private GuestInvoiceBuilder $guestBuilder,
        private FeeCalculator $feeCalculator,
        private DocumentDataFactory $data,
        private DocumentIssuer $issuer,
    ) {}

    /** @return array<string, mixed> */
    public function make(string $sample): array
    {
        abort_unless(isset(self::SAMPLES[$sample]), 404);

        $registered = $sample !== 'guest-invoice';

        $landlord = new Landlord(['code' => 'LL0007', 'legal_name' => 'Sample Landlord Holdings LLC', 'vat_registered' => $registered, 'trn' => $registered ? '100123456700003' : null]);
        $property = new Property(['official_name' => 'Urban Oasis 1007', 'building' => 'Urban Oasis', 'unit_no' => '1007', 'community' => 'Business Bay']);
        $property->setRelation('landlord', $landlord);

        $reservation = new Reservation([
            'hostaway_reservation_id' => 31415926, 'guest_name' => 'Sample Guest', 'guests' => 2, 'check_in' => '2026-10-05', 'check_out' => '2026-10-09',
            'nights' => 4, 'currency' => 'AED', 'channel_confirmation_code' => 'HMSAMPLE01', 'total_guest_paid' => '2370.00', 'expected_payout' => '2070.00',
        ]);
        $reservation->setRelation('channel', new Channel(['code' => 'airbnb', 'name' => 'Airbnb']));
        $reservation->setRelation('lines', collect([
            new ReservationLine(['code' => BreakdownCode::Accommodation, 'amount' => '2100.00']),
            new ReservationLine(['code' => BreakdownCode::CleaningFee, 'amount' => '210.00']),
            new ReservationLine(['code' => BreakdownCode::TourismDirham, 'amount' => '60.00']),
            new ReservationLine(['code' => BreakdownCode::OtaHostCommission, 'amount' => '-300.00']),
        ]));

        $agreement = new FeeAgreement([
            'fee_percent' => '20.00', 'fee_basis' => FeeBasis::NetOfOtaAndPassThrough,
            'vat_mode' => $sample === 'fee-tax-invoice-inclusive' ? VatMode::Inclusive : VatMode::Exclusive,
        ]);

        $guest = $this->guestBuilder->build($reservation, $landlord);

        [$type, $payload, $attributes] = match ($sample) {
            'guest-tax-invoice', 'guest-invoice' => [DocumentType::TaxInvoiceGuest, $this->data->guest($reservation, $property, $landlord, $guest, '2026-10-05'), ['serial' => 'LL0007-INV-000042']],
            'pro-forma' => [DocumentType::ProFormaGuest, $this->data->guest($reservation, $property, $landlord, $guest, '2026-10-05'), ['serial' => 'PF-LL0007-000042', 'issue_date' => '2026-09-20']],
            default => [
                $sample === 'credit-note' ? DocumentType::CreditNoteFee : DocumentType::TaxInvoiceFee,
                $this->data->fee($reservation, $property, $landlord, $this->feeCalculator->calculate($reservation, $agreement, $guest), '2026-10-05'),
                $sample === 'credit-note'
                    ? ['serial' => 'GG-LL0007-CN-000003', 'master_serial' => 'GG-CN-2026-000011', 'issue_date' => '2026-11-02']
                    : ['serial' => 'GG-LL0007-000042', 'master_serial' => 'GG-2026-000318'],
            ],
        };

        if ($sample === 'credit-note') {
            $payload['credit'] = ['credits_serial' => 'GG-LL0007-000042', 'credits_master_serial' => 'GG-2026-000318', 'credits_issue_date' => '2026-10-19', 'reason' => 'Sample: booking cancelled by the channel after conversion'];
        }

        $payload = $this->issuer->compose($type, $payload, $attributes + ['issue_date' => '2026-10-19']);
        $payload['sample'] = true;

        if (! $type->isProForma()) {
            $hash = hash('sha256', $this->issuer->canonical($payload));
            $payload['verification'] = ['content_hash' => $hash, 'prev_hash' => Document::GENESIS_HASH, 'chain_hash' => hash('sha256', Document::GENESIS_HASH.$hash), 'chain_position' => 42];
        }

        return $payload;
    }
}
