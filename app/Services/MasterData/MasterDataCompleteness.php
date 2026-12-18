<?php

namespace App\Services\MasterData;

use App\Enums\AttachmentType;
use App\Enums\LandlordType;
use App\Models\Company;
use App\Models\Property;
use App\Support\Dubai;
use Illuminate\Support\Collection;

/**
 * What is missing before a property can be invoiced correctly.
 *
 * "blocking" items stop invoicing (a tax invoice would be wrong or impossible without them);
 * the others are needed for payouts or the audit pack but do not stop a document being issued.
 */
class MasterDataCompleteness
{
    public function __construct(private FeeAgreementService $fees) {}

    /** @return list<array{key: string, label: string, blocking: bool}> */
    public function forProperty(Property $property): array
    {
        $property->loadMissing(['landlord.attachments', 'attachments', 'listings', 'feeAgreements']);
        $landlord = $property->landlord;
        $issues = [];

        $add = function (bool $missing, string $key, string $label, bool $blocking = true) use (&$issues) {
            if ($missing) {
                $issues[] = compact('key', 'label', 'blocking');
            }
        };

        // Landlord
        $add($landlord->vat_registered === null, 'landlord_vat_status', 'Landlord VAT status not confirmed');
        $add($landlord->vat_registered === true && blank($landlord->trn), 'landlord_trn', 'Landlord TRN missing');
        $add(blank($landlord->email) && blank($landlord->phone), 'landlord_contact', 'Landlord contact (email or phone) missing', false);
        // A person proves who they are with an Emirates ID or passport; only a company has a trade licence.
        $add(blank($landlord->id_document_ref), 'landlord_id_document', $landlord->type === LandlordType::Company
            ? 'Landlord trade licence number missing' : 'Landlord Emirates ID or passport number missing', false);
        $add(! $landlord->hasBankDetails(), 'landlord_bank', 'Landlord payout bank details missing', false);

        // Property
        $add($property->invoiceAddress() === null, 'invoice_address', 'Invoice address missing (building and unit, or an override)');
        // Neither appears on a tax invoice: they are needed for the audit pack and DTCM, so they never stop invoicing.
        $add(blank($property->title_deed_no), 'title_deed_no', 'Title deed number missing', false);
        $add(blank($property->dtcm_permit_no), 'dtcm_permit_no', 'DTCM permit number missing', false);
        $add($property->listings->isEmpty(), 'listing', 'No Hostaway listing mapped');

        // Fee agreement in force today
        $agreement = $this->fees->inForceOn($property, Dubai::today());
        $add($agreement === null, 'fee_agreement', 'No management fee agreement in force (fee %, basis, VAT mode)');
        $add($agreement !== null && ! $agreement->isConfirmed(), 'fee_agreement_unconfirmed', 'Management fee agreement not yet confirmed');

        // Documents
        $types = $property->attachments->whereNull('archived_at')->pluck('type')->map->value->all();
        $add(! in_array(AttachmentType::TitleDeed->value, $types, true), 'doc_title_deed', 'Title deed document not uploaded', false);
        $add(! in_array(AttachmentType::ManagementAgreement->value, $types, true), 'doc_management_agreement', 'Management agreement not uploaded', false);
        $add(! in_array(AttachmentType::DtcmPermit->value, $types, true), 'doc_dtcm_permit', 'DTCM permit document not uploaded', false);

        return $issues;
    }

    /** @return Collection<int, array{property: Property, issues: list<array{key: string, label: string, blocking: bool}>, blocking: int}> */
    public function report(): Collection
    {
        return Property::with(['landlord.attachments', 'attachments', 'listings', 'feeAgreements'])
            ->orderBy('official_name')
            ->get()
            ->map(function (Property $property) {
                $issues = $this->forProperty($property);

                return [
                    'property' => $property,
                    'issues' => $issues,
                    'blocking' => count(array_filter($issues, fn ($issue) => $issue['blocking'])),
                ];
            });
    }

    /** What Gala Guests' own profile still needs before any tax invoice can be issued. */
    public function forCompany(): array
    {
        $company = Company::current();
        $missing = [];

        foreach (['trn' => 'TRN', 'address' => 'Registered address', 'trade_licence_no' => 'Trade licence number', 'email' => 'Contact email', 'phone' => 'Contact phone'] as $field => $label) {
            if (blank($company->{$field})) {
                $missing[] = $label;
            }
        }

        return $missing;
    }
}
