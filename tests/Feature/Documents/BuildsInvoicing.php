<?php

namespace Tests\Feature\Documents;

use App\Enums\Role;
use App\Models\Company;
use App\Models\Document;
use App\Models\FinanceFieldMapping;
use App\Models\Landlord;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Documents\ConversionService;
use App\Services\Hostaway\ReservationImporter;
use App\Services\MasterData\FeeAgreementService;
use App\Services\MasterData\ListingMappingService;
use Illuminate\Support\Facades\Storage;

/** Master data and bookings ready to invoice. Bookings go through the real importer. */
trait BuildsInvoicing
{
    /** Private details that must never appear on a document. */
    protected array $secrets = [
        'landlord_email' => 'owner.private@example.test',
        'landlord_phone' => '+971501112233',
        'landlord_id' => '784-1985-1234567-1',
        'guest_email' => 'guest.private@example.test',
        'guest_phone' => '+447700900123',
        'guest_address' => '221B Baker Street',
    ];

    protected function setUpInvoicing(): void
    {
        Storage::fake('documents');

        Company::current()->update([
            'legal_name' => 'Gala Guests Vacation Homes',
            'trn' => '100200300400003',
            'address' => 'Office 12, Bay Square, Business Bay, Dubai, UAE',
            'email' => 'accounts@galaguests.example',
            'phone' => '+97140000000',
        ]);

        FinanceFieldMapping::create(['hostaway_name' => 'tourismfee', 'code' => 'tourism_dirham']);
        FinanceFieldMapping::create(['hostaway_name' => 'weeklydiscount', 'code' => 'discount']);
    }

    /** A property that is complete for invoicing, with a mapped listing and a confirmed fee agreement. */
    protected function unit(bool $registered = false, array $agreement = [], ?Landlord $landlord = null): Property
    {
        $landlord ??= ($registered ? Landlord::factory()->vatRegistered() : Landlord::factory())->create([
            'email' => $this->secrets['landlord_email'],
            'phone' => $this->secrets['landlord_phone'],
            'id_document_type' => 'emirates_id',
            'id_document_ref' => $this->secrets['landlord_id'],
        ]);

        $property = Property::factory()->create(['landlord_id' => $landlord->id]);
        $property->update(['title_deed_no' => 'TD-'.$property->id, 'dtcm_permit_no' => 'DTCM-'.$property->id]);

        $listings = app(ListingMappingService::class);
        $listings->map($listings->register(419000 + $property->id, 'Listing '.$property->id), $property);

        app(FeeAgreementService::class)->set($property, $agreement + [
            'fee_percent' => '20.00', 'fee_basis' => 'net_of_ota_and_pass_through', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01',
        ], $this->userWithRole(Role::Accountant));

        return $property->fresh();
    }

    /**
     * Import a booking. Default money: 2,000 accommodation + 300 cleaning + 60 Tourism Dirham = 2,360
     * guest paid; OTA host commission 354. Fee base 1,646; 20% = 329.20; VAT 16.46; total 345.66.
     */
    protected function book(Property $property, int $id, array $overrides = [], ?array $finance = null): Reservation
    {
        $finance ??= [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 2000],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 300],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 60],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => 354],
        ];

        $payload = $overrides + [
            'id' => $id,
            'hostawayReservationId' => $id,
            'listingMapId' => 419000 + $property->id,
            'listingName' => 'Listing '.$property->id,
            'channelId' => 2018,
            'channelName' => 'airbnbOfficial',
            'channelReservationId' => 'HM'.$id,
            'status' => 'new',
            'guestName' => 'Amira Guest',
            'guestEmail' => $this->secrets['guest_email'],
            'phone' => $this->secrets['guest_phone'],
            'guestAddress' => $this->secrets['guest_address'],
            'numberOfGuests' => 2,
            'reservationDate' => '2026-09-20 08:15:00',
            'arrivalDate' => '2026-10-05',
            'departureDate' => '2026-10-09',
            'nights' => 4,
            'currency' => 'AED',
            'totalPrice' => 2360,
            'latestActivityOn' => '2026-09-20 08:15:00',
            'financeField' => array_map(fn ($f, $i) => $f + ['id' => $i + 1, 'isDeleted' => 0, 'isIncludedInTotalPrice' => 1], $finance, array_keys($finance)),
        ];

        app(ReservationImporter::class)->import($payload, 'test');

        return Reservation::where('hostaway_reservation_id', $id)->firstOrFail();
    }

    protected function convert(?string $asOf = null, bool $backdate = false): array
    {
        return app(ConversionService::class)->run($asOf, $backdate);
    }

    protected function proForma(Reservation $reservation, string $type = 'proforma_guest'): ?Document
    {
        return Document::where('reservation_id', $reservation->id)->where('type', $type)->where('status', Document::CURRENT)->first();
    }

    protected function invoice(Reservation $reservation, string $type = 'tax_invoice_guest'): ?Document
    {
        return Document::where('reservation_id', $reservation->id)->where('type', $type)->orderByDesc('id')->first();
    }
}
