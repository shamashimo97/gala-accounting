<?php

namespace App\Services\MasterData;

use App\Enums\AttachmentType;
use App\Enums\LandlordType;
use App\Models\Company;
use App\Models\Landlord;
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

    /**
     * Everything missing for one property: its landlord's items plus its own unit items.
     *
     * @return list<array{key: string, label: string, blocking: bool, level: string}>
     */
    public function forProperty(Property $property): array
    {
        $property->loadMissing(['landlord.attachments', 'attachments', 'listings', 'feeAgreements']);

        return [...$this->forLandlord($property->landlord), ...$this->forUnit($property)];
    }

    /**
     * Items that belong to the landlord, not the unit: filled once, they clear for every property
     * the landlord owns. An uploaded trade licence / ID counts the same as a typed number.
     *
     * @return list<array{key: string, label: string, blocking: bool, level: string}>
     */
    public function forLandlord(Landlord $landlord): array
    {
        $landlord->loadMissing('attachments');
        $issues = [];
        $add = $this->collector($issues, 'landlord');
        $docs = $this->docTypes($landlord->attachments);
        $isCompany = $landlord->type === LandlordType::Company;

        $add($landlord->vat_registered === null, 'landlord_vat_status', 'VAT status not confirmed');
        $add($landlord->vat_registered === true && blank($landlord->trn), 'landlord_trn', 'TRN missing');
        $add(blank($landlord->email) && blank($landlord->phone), 'landlord_contact', 'Contact (email or phone) missing', false);
        // A person proves who they are with an Emirates ID or passport; only a company has a trade licence.
        $idUploaded = in_array($isCompany ? AttachmentType::TradeLicence->value : AttachmentType::LandlordId->value, $docs, true);
        $add(blank($landlord->id_document_ref) && ! $idUploaded, 'landlord_id_document', $isCompany
            ? 'Trade licence missing' : 'Emirates ID or passport missing', false);
        $add(! $landlord->hasBankDetails(), 'landlord_bank', 'Payout bank details missing', false);

        return $issues;
    }

    /**
     * Items that belong to the unit itself (address, permit, title deed, agreement, listing, fee).
     *
     * @return list<array{key: string, label: string, blocking: bool, level: string}>
     */
    public function forUnit(Property $property): array
    {
        $property->loadMissing(['landlord.attachments', 'attachments', 'listings', 'feeAgreements']);
        $issues = [];
        $add = $this->collector($issues, 'unit');

        $add($property->invoiceAddress() === null, 'invoice_address', 'Invoice address missing (building and unit, or an override)');
        // Neither appears on a tax invoice: they are needed for the audit pack and DTCM, so they never stop invoicing.
        $add(blank($property->title_deed_no), 'title_deed_no', 'Title deed number missing', false);
        $add(blank($property->dtcm_permit_no), 'dtcm_permit_no', 'DTCM permit number missing', false);
        $add($property->listings->isEmpty(), 'listing', 'No Hostaway listing mapped');

        $agreement = $this->fees->inForceOn($property, Dubai::today());
        $add($agreement === null, 'fee_agreement', 'No management fee agreement in force (fee %, basis, VAT mode)');
        $add($agreement !== null && ! $agreement->isConfirmed(), 'fee_agreement_unconfirmed', 'Management fee agreement not yet confirmed');

        $types = $this->docTypes($property->attachments);
        // One management agreement uploaded on the landlord covers all their units.
        $landlordTypes = $this->docTypes($property->landlord->attachments);
        $add(! in_array(AttachmentType::TitleDeed->value, $types, true), 'doc_title_deed', 'Title deed document not uploaded', false);
        $add(! in_array(AttachmentType::ManagementAgreement->value, [...$types, ...$landlordTypes], true), 'doc_management_agreement', 'Management agreement not uploaded', false);
        $add(! in_array(AttachmentType::DtcmPermit->value, $types, true), 'doc_dtcm_permit', 'DTCM permit document not uploaded', false);

        return $issues;
    }

    /** @return Collection<int, array{property: Property, issues: list<array{key: string, label: string, blocking: bool, level: string}>, blocking: int}> */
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

    /**
     * One row per landlord with what is missing on the landlord, and how many units it holds up.
     *
     * @return Collection<int, array{landlord: Landlord, issues: list<array>, blocking: int, properties: Collection<int, Property>}>
     */
    public function landlordReport(): Collection
    {
        return Landlord::with(['attachments', 'properties'])
            ->whereHas('properties')
            ->orderBy('legal_name')
            ->get()
            ->map(function (Landlord $landlord) {
                $issues = $this->forLandlord($landlord);

                return [
                    'landlord' => $landlord,
                    'issues' => $issues,
                    'blocking' => count(array_filter($issues, fn ($issue) => $issue['blocking'])),
                    'properties' => $landlord->properties->sortBy('official_name')->values(),
                ];
            });
    }

    /**
     * One row per property with only the unit's own items.
     *
     * @return Collection<int, array{property: Property, issues: list<array>, blocking: int}>
     */
    public function unitReport(): Collection
    {
        return Property::with(['landlord.attachments', 'attachments', 'listings', 'feeAgreements'])
            ->orderBy('official_name')
            ->get()
            ->map(function (Property $property) {
                $issues = $this->forUnit($property);

                return [
                    'property' => $property,
                    'issues' => $issues,
                    'blocking' => count(array_filter($issues, fn ($issue) => $issue['blocking'])),
                ];
            });
    }

    private function collector(array &$issues, string $level): \Closure
    {
        return function (bool $missing, string $key, string $label, bool $blocking = true) use (&$issues, $level) {
            if ($missing) {
                $issues[] = compact('key', 'label', 'blocking', 'level');
            }
        };
    }

    /** @return list<string> */
    private function docTypes(Collection $attachments): array
    {
        return $attachments->whereNull('archived_at')->pluck('type')->map->value->all();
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
