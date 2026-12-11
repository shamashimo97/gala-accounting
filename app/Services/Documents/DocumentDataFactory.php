<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Enums\FeeBasis;
use App\Models\Company;
use App\Models\Landlord;
use App\Models\Property;
use App\Models\Reservation;
use App\Support\Money;

/**
 * Builds the frozen, structured content of a document.
 *
 * [RULE] Privacy: this is a whitelist. Every value is picked by name; no model is ever passed on.
 * A landlord's phone, email and ID number and a guest's phone and email are never read here, so they
 * cannot reach a PDF, an export or an API response through a template change.
 */
class DocumentDataFactory
{
    public const SCHEMA = 'gala.document.v1';

    /** The guest-side document: the landlord is the supplier, Gala Guests the disclosed agent. */
    public function guest(Reservation $reservation, Property $property, Landlord $landlord, array $guest, string $dateOfSupply): array
    {
        $company = Company::current();
        $registered = $landlord->vat_registered === true;

        return [
            'schema' => self::SCHEMA,
            'side' => 'guest',
            'vat_registered_supplier' => $registered,
            'currency' => 'AED',
            'date_of_supply' => $dateOfSupply,
            'agent' => $this->agent($company),
            'agent_statement' => 'Issued by '.$company->legal_name.(filled($company->trn) ? ' (TRN '.$company->trn.')' : '').', Dubai, as disclosed agent, in the name and on behalf of the Supplier below.',
            'supplier' => [
                'name' => $landlord->legal_name,
                'address' => $property->invoiceAddress(),
                'trn' => $registered ? $landlord->trn : null,
            ],
            'recipient' => [
                'name' => filled($reservation->guest_name) ? $reservation->guest_name : 'Guest',
                'address' => null,
                'trn' => null,
            ],
            'stay' => $this->stay($reservation, $property),
            'lines' => array_map(fn (array $line) => $this->line($line), $guest['lines']),
            'totals' => ['net' => Money::decimal($guest['net']), 'vat' => Money::decimal($guest['vat']), 'gross' => Money::decimal($guest['gross'])],
            'vat_note' => match (true) {
                ! $registered => 'The supplier is not registered for VAT. No VAT is charged on this invoice.',
                $guest['vat_method'] === 'inclusive' => 'Prices include VAT at the rate shown. Tourism Dirham and government fees are outside the scope of VAT.',
                default => 'VAT is charged at the rate shown. Tourism Dirham and government fees are outside the scope of VAT.',
            },
            // Channels that collect from the guest; for direct bookings the payment state is not known here.
            'payment' => in_array($reservation->channel->code, ['direct', 'other'], true) ? null : [
                'paid' => Money::decimal($guest['gross']),
                'via' => $reservation->channel->name,
                'balance' => '0.00',
            ],
            'fee' => null,
            'footer' => $company->invoice_footer,
        ];
    }

    /** The management fee document: Gala Guests is the supplier, the landlord the recipient. */
    public function fee(Reservation $reservation, Property $property, Landlord $landlord, array $fee, string $dateOfSupply): array
    {
        $company = Company::current();
        $inclusive = $fee['vat_mode'] === 'inclusive';
        $basis = lcfirst(FeeBasis::from($fee['basis'])->label());

        return [
            'schema' => self::SCHEMA,
            'side' => 'fee',
            'vat_registered_supplier' => true,
            'currency' => 'AED',
            'date_of_supply' => $dateOfSupply,
            'agent' => $this->agent($company),
            'agent_statement' => null,
            'supplier' => ['name' => $company->legal_name, 'address' => $company->address, 'trn' => $company->trn],
            'recipient' => [
                'name' => $landlord->legal_name,
                'address' => $property->invoiceAddress(),
                'trn' => $landlord->vat_registered ? $landlord->trn : null,
            ],
            'stay' => $this->stay($reservation, $property),
            'lines' => [$this->line([
                'code' => 'management_fee',
                'description' => "Management fee {$fee['fee_percent']}% of {$fee['fee_base']} AED ({$basis}), reservation {$reservation->hostaway_reservation_id}",
                'quantity' => 1,
                'unit_price' => $fee['fils']['net'],
                'discount' => 0,
                'net' => $fee['fils']['net'],
                'vat_rate' => $fee['vat_rate'],
                'vat' => $fee['fils']['vat'],
                'gross' => $fee['fils']['gross'],
                'tax_code' => 'SR-DXB',
            ])],
            'totals' => ['net' => $fee['net'], 'vat' => $fee['vat'], 'gross' => $fee['gross']],
            'vat_note' => $inclusive
                ? "The management fee of {$fee['fee_percent']}% is inclusive of VAT at {$fee['vat_rate']}%."
                : "The management fee of {$fee['fee_percent']}% is exclusive of VAT; VAT at {$fee['vat_rate']}% is added.",
            'payment' => null,
            'fee' => array_diff_key($fee, ['fils' => true]),
            'footer' => $company->invoice_footer,
        ];
    }

    /** Gala's own contact details: the only contact details printed on any document. */
    private function agent(Company $company): array
    {
        return [
            'name' => $company->legal_name,
            'trn' => $company->trn,
            'address' => $company->address,
            'email' => $company->email,
            'phone' => $company->phone,
        ];
    }

    private function stay(Reservation $reservation, Property $property): array
    {
        return [
            'property' => $property->official_name,
            'check_in' => $reservation->check_in->format('Y-m-d'),
            'check_out' => $reservation->check_out->format('Y-m-d'),
            'nights' => $reservation->nights,
            'guests' => $reservation->guests,
            'channel' => $reservation->channel->name,
            'confirmation_code' => $reservation->channel_confirmation_code,
            'hostaway_reservation_id' => $reservation->hostaway_reservation_id,
        ];
    }

    private function line(array $line): array
    {
        return [
            'code' => $line['code'],
            'description' => $line['description'],
            'quantity' => $line['quantity'],
            'unit_price' => Money::decimal($line['unit_price']),
            'discount' => Money::decimal($line['discount']),
            'net' => Money::decimal($line['net']),
            'vat_rate' => $line['vat_rate'],
            'vat' => Money::decimal($line['vat']),
            'gross' => Money::decimal($line['gross']),
            'tax_code' => $line['tax_code'],
        ];
    }

    /** Title printed at the top right, by document type and the supplier's VAT status. */
    public static function title(DocumentType $type, bool $supplierRegistered): string
    {
        return match (true) {
            $type->isProForma() => 'Pro Forma Invoice — Not a Tax Invoice',
            $type->isCreditNote() => $supplierRegistered ? 'Tax Credit Note' : 'Credit Note',
            default => $supplierRegistered ? 'Tax Invoice' : 'Invoice',
        };
    }
}
