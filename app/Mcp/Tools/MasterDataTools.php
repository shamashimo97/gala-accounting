<?php

namespace App\Mcp\Tools;

use App\Enums\PropertyStatus;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\ChannelMapping;
use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\LandlordBankChange;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Supplier;
use App\Services\Bank\BankReports;
use App\Services\Expenses\SupplierService;
use App\Services\MasterData\AttachmentService;
use App\Services\MasterData\ChannelResolver;
use App\Services\MasterData\ChannelService;
use App\Services\MasterData\FeeAgreementService;
use App\Services\MasterData\LandlordService;
use App\Services\MasterData\ListingMappingService;
use App\Services\MasterData\MasterDataCompleteness;
use App\Services\MasterData\MasterDataImporter;
use App\Services\MasterData\PropertyMatcher;
use App\Services\MasterData\PropertyService;
use App\Support\Dubai;
use Illuminate\Support\Facades\Storage;

final class MasterDataTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $landlordFields = [
            'legal_name' => S::string('Legal name as on the ID or trade licence', 255),
            'type' => S::enum(['individual', 'company']),
            'id_document_type' => S::enum(['emirates_id', 'passport', 'trade_licence']),
            'id_document_ref' => S::string('Stored encrypted; never returned', 100),
            'email' => S::string('', 255), 'phone' => S::string('', 50),
            'vat_registered' => S::bool(), 'trn' => S::string('15 digits, required when VAT-registered', 15),
            'vat_period_type' => S::enum(['quarterly', 'monthly']), 'vat_stagger' => S::enum(['jan_mar', 'feb_apr', 'mar_may']),
            'gala_files_return' => S::bool('Gala Guests files this landlord\'s VAT return'),
            'bank_name' => S::string('', 255), 'bank_account_name' => S::string('', 255),
            'bank_iban' => S::string('A change on an existing landlord waits for a second person\'s approval in the app', 40),
            'bank_swift' => S::string('', 11),
            'status' => S::enum(['active', 'inactive', 'offboarded']), 'notes' => S::text(),
        ];

        $propertyFields = [
            'official_name' => S::string('Name from the title deed, not the Hostaway nickname', 255),
            'building' => S::string('', 255), 'unit_no' => S::string('', 50), 'community' => S::string('', 255),
            'title_deed_no' => S::string('', 100), 'plot_no' => S::string('', 100), 'size_sqft' => S::number(),
            'bedrooms' => S::int(), 'property_type' => S::enum(PropertyService::TYPES), 'dtcm_permit_no' => S::string('', 100),
            'invoice_address_override' => S::string('', 255), 'notes' => S::text(),
        ];

        return [
            // ---- Landlords ----------------------------------------------------------------------
            Tool::make('list_landlords', 'Landlords with their property count. Search by name or code.')
                ->covers('LandlordController@index')
                ->args(['q' => S::string('', 100)])
                ->handle(function (array $a) {
                    $q = trim($a['q'] ?? '');
                    $rows = Landlord::withCount('properties')
                        ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('legal_name', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")))
                        ->orderBy('code')->get();

                    return Result::ok($rows, $rows->count().' landlord(s).');
                }),

            Tool::make('get_landlord', 'One landlord: details, properties and listings, documents, bank position, any bank-detail change waiting for approval.')
                ->covers('LandlordController@show')
                ->args(['landlord_id!' => S::int()])
                ->handle(function (array $a) {
                    $landlord = Landlord::with(['properties.listings', 'attachments'])->findOrFail($a['landlord_id']);

                    return Result::ok([
                        'landlord' => $landlord,
                        'bank_position' => app(BankReports::class)->landlordPosition($landlord),
                        'pending_bank_change' => LandlordBankChange::where('landlord_id', $landlord->id)->where('status', 'pending')->first(['id', 'status', 'created_at']),
                    ], "{$landlord->code} {$landlord->legal_name}.");
                }),

            Tool::make('upsert_landlord', 'Create a landlord (no landlord_id) or update one (only the fields sent change). New bank details on an existing landlord wait for a second person to approve them in the app; payouts are held until then.')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('LandlordController@store', 'LandlordController@update')
                ->args(['landlord_id' => S::int('Leave out to create')] + $landlordFields)
                ->handle(function (array $a) {
                    $service = app(LandlordService::class);
                    $landlord = isset($a['landlord_id']) ? Landlord::findOrFail($a['landlord_id']) : null;
                    unset($a['landlord_id']);
                    $saved = $service->save($a, $landlord);
                    $pending = $service->pendingBankChange !== null;

                    return Result::ok(['landlord' => $saved, 'bank_change_waiting_for_approval' => $pending],
                        ($landlord ? "{$saved->code} updated." : "{$saved->code} created.").($pending ? ' The new bank details wait for a second person\'s approval in the app.' : ''));
                }),

            // ---- Properties ---------------------------------------------------------------------
            Tool::make('list_properties', 'Properties with their data-completeness (what is missing before they can be invoiced).')
                ->covers('PropertyController@index')
                ->args(['status' => S::enum(array_map(fn ($c) => $c->value, PropertyStatus::cases())), 'q' => S::string('', 100), 'landlord_id' => S::int()])
                ->handle(function (array $a) {
                    $q = mb_strtolower(trim($a['q'] ?? ''));
                    $rows = app(MasterDataCompleteness::class)->report()
                        ->when($a['status'] ?? null, fn ($rows, $s) => $rows->filter(fn ($r) => $r['property']->status->value === $s))
                        ->when($a['landlord_id'] ?? null, fn ($rows, $id) => $rows->filter(fn ($r) => $r['property']->landlord_id === (int) $id))
                        ->when($q !== '', fn ($rows) => $rows->filter(fn ($r) => str_contains(mb_strtolower($r['property']->code.' '.$r['property']->official_name.' '.$r['property']->landlord->legal_name.' '.$r['property']->landlord->code), $q)))
                        ->map(fn ($r) => ['property' => $r['property']->only(['id', 'landlord_id', 'official_name', 'building', 'unit_no', 'status'])
                            + ['landlord_code' => $r['property']->landlord->code], 'blocking' => $r['blocking'], 'issues' => $r['issues']])
                        ->values();

                    return Result::ok($rows, $rows->count().' propert'.($rows->count() === 1 ? 'y' : 'ies').'.');
                }),

            Tool::make('match_property', 'Find the property a text is about (property ID PR0001, building + unit, or full name). status exact = sure; confirm = ask a person to pick from candidates (e.g. a unit number alone, which repeats across buildings); none = not found. With no text, lists every property ID.')
                ->covers('PropertyController@exportIds')
                ->args(['text' => S::string('', 500)])
                ->handle(function (array $a) {
                    if (blank($a['text'] ?? null)) {
                        $ids = Property::orderBy('code')->get(['id', 'code', 'official_name', 'building', 'unit_no'])->map->only(['id', 'code', 'official_name', 'building', 'unit_no']);

                        return Result::ok(['properties' => $ids], $ids->count().' property IDs.');
                    }
                    $m = app(PropertyMatcher::class)->match($a['text']);
                    $brief = fn ($p) => $p->only(['id', 'code', 'official_name', 'building', 'unit_no']);

                    return Result::ok(['status' => $m['status'], 'reason' => $m['reason'], 'property' => $m['property'] ? $brief($m['property']) : null,
                        'candidates' => array_map($brief, $m['candidates'])], $m['reason'].'.');
                }),

            Tool::make('get_property', 'One property: landlord, fee agreements, listings, status history, documents, and what is missing.')
                ->covers('PropertyController@show')
                ->args(['property_id!' => S::int()])
                ->handle(function (array $a) {
                    $property = Property::with(['landlord', 'feeAgreements', 'listings', 'statusHistory', 'attachments'])->findOrFail($a['property_id']);

                    return Result::ok([
                        'property' => $property,
                        'issues' => app(MasterDataCompleteness::class)->forProperty($property),
                        'fee_agreement_in_force' => app(FeeAgreementService::class)->inForceOn($property, Dubai::today()),
                    ], $property->official_name.'.');
                }),

            Tool::make('upsert_property', 'Create a property for a landlord (no property_id) or update one. The landlord and status are set at creation; later status changes go through set_property_status.')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('PropertyController@store', 'PropertyController@update')
                ->args(['property_id' => S::int('Leave out to create'), 'landlord_id' => S::int('Required when creating'), 'status' => S::enum(['active', 'inactive', 'onboarding', 'offboarded'], 'Only when creating')] + $propertyFields)
                ->handle(function (array $a) {
                    $service = app(PropertyService::class);
                    if (isset($a['property_id'])) {
                        $property = Property::findOrFail($a['property_id']);
                        if (isset($a['landlord_id']) || isset($a['status'])) {
                            throw new ToolError('The landlord cannot change, and a status change needs set_property_status (it is dated).');
                        }
                        unset($a['property_id']);

                        return Result::ok($service->save($a, $property), "{$property->official_name} updated.");
                    }
                    $property = $service->save($a);

                    return Result::ok($property, "{$property->official_name} created.");
                }),

            Tool::make('set_property_status', 'Change a property\'s status from a date (active, inactive, onboarding, offboarded).')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('PropertyController@status')
                ->args(['property_id!' => S::int(), 'status!' => S::enum(['active', 'inactive', 'onboarding', 'offboarded']), 'effective_from!' => S::date(), 'note' => S::string('', 1000)])
                ->handle(function (array $a) {
                    $property = app(PropertyService::class)->setStatus(Property::findOrFail($a['property_id']), PropertyStatus::from($a['status']), $a['effective_from'], $a['note'] ?? null);

                    return Result::ok($property, "{$property->official_name} is {$a['status']} from {$a['effective_from']}.");
                }),

            Tool::make('set_invoice_address', 'Set or clear the address printed on this property\'s invoices instead of the default.')
                ->scope('write:masterdata')->can('manage-masterdata')
                ->args(['property_id!' => S::int(), 'invoice_address_override' => S::string('Empty clears it', 255)])
                ->handle(function (array $a) {
                    $property = app(PropertyService::class)->save(['invoice_address_override' => ($a['invoice_address_override'] ?? '') ?: null], Property::findOrFail($a['property_id']));

                    return Result::ok($property, 'Invoice address saved.');
                }),

            Tool::make('masterdata_completeness_report', 'Every property with what is missing, which items block invoicing, and what the company profile lacks.')
                ->covers('CompletenessController@index', 'CompletenessController@export')
                ->handle(function () {
                    $service = app(MasterDataCompleteness::class);
                    $rows = $service->report()->map(fn ($r) => ['property_id' => $r['property']->id, 'property' => $r['property']->official_name,
                        'landlord_code' => $r['property']->landlord->code, 'status' => $r['property']->status->value, 'blocking' => $r['blocking'], 'issues' => $r['issues']])->values();

                    return Result::ok(['properties' => $rows, 'company_missing' => $service->forCompany()],
                        $rows->where('blocking', 0)->count().' of '.$rows->count().' properties ready to invoice.');
                }),

            // ---- Fee agreements -----------------------------------------------------------------
            Tool::make('list_fee_agreements', 'A property\'s fee agreements (effective-dated), with who confirmed each.')
                ->args(['property_id!' => S::int()])
                ->handle(fn (array $a) => Result::ok(FeeAgreement::where('property_id', Property::findOrFail($a['property_id'])->id)->orderBy('valid_from')->get(), 'Fee agreements.')),

            Tool::make('upsert_fee_agreement', 'Add an effective-dated management fee agreement to a property. Entered through the MCP it stays unconfirmed (so it cannot be invoiced) until a person confirms it in the app.')
                ->scope('write:masterdata')->can('manage-fee-agreements')->covers('FeeAgreementController@store')
                ->args([
                    'property_id!' => S::int(), 'fee_percent!' => S::string('Management fee percent, e.g. "20" or "18.5"', 6),
                    'fee_basis' => S::enum(['net_of_ota_and_pass_through', 'gross_guest_paid', 'accommodation_only', 'net_payout']),
                    'vat_mode!' => S::enum(['exclusive', 'inclusive']), 'valid_from!' => S::date(), 'valid_to' => S::date(),
                    'attachment_id' => S::int('The signed agreement, if already attached'), 'notes' => S::text(),
                ])
                ->handle(function (array $a) {
                    $property = Property::findOrFail($a['property_id']);
                    unset($a['property_id']);
                    $agreement = app(FeeAgreementService::class)->set($property, $a, confirmedBy: null, source: 'mcp');

                    return Result::ok($agreement, "Management fee {$agreement->fee_percent}% from {$a['valid_from']} added to {$property->official_name}. A person must confirm it in the app before it is used.");
                }),

            // ---- Listings and channels ----------------------------------------------------------
            Tool::make('list_listings', 'Hostaway listings: unmapped first, then internal-only, then mapped to a property.')
                ->covers('ListingController@index')
                ->args(['unmapped_only' => S::bool()])
                ->handle(function (array $a) {
                    $rows = HostawayListing::with('property:id,official_name,landlord_id')
                        ->when($a['unmapped_only'] ?? false, fn ($q) => $q->unmapped())->get()
                        ->sortBy(fn (HostawayListing $l) => [$l->property_id !== null ? 2 : ($l->internal_only ? 1 : 0), mb_strtolower($l->name)])->values();

                    return Result::ok($rows, $rows->count().' listing(s), '.$rows->whereNull('property_id')->where('internal_only', false)->count().' unmapped.');
                }),

            Tool::make('register_listing', 'Add a Hostaway listing by its id and name (normally the sync does this).')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('ListingController@store')
                ->args(['hostaway_listing_id!' => S::int(), 'name!' => S::string('', 255)])
                ->handle(function (array $a) {
                    if (HostawayListing::where('hostaway_listing_id', $a['hostaway_listing_id'])->exists()) {
                        throw new ToolError("Listing {$a['hostaway_listing_id']} is already registered.");
                    }

                    return Result::ok(app(ListingMappingService::class)->register((int) $a['hostaway_listing_id'], $a['name']), 'Listing added.');
                }),

            Tool::make('map_listing', 'Map a Hostaway listing to a property.')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('ListingController@map')
                ->args(['listing_id!' => S::int('Our listing id or the Hostaway listing id'), 'property_id!' => S::int()])
                ->handle(function (array $a) {
                    $listing = self::listing($a['listing_id']);
                    $property = Property::findOrFail($a['property_id']);

                    return Result::ok(app(ListingMappingService::class)->map($listing, $property), "Listing {$listing->hostaway_listing_id} mapped to {$property->official_name}.");
                }),

            Tool::make('unmap_listing', 'Remove a listing\'s property mapping.')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('ListingController@unmap')
                ->args(['listing_id!' => S::int('Our listing id or the Hostaway listing id')])
                ->handle(function (array $a) {
                    $listing = self::listing($a['listing_id']);

                    return Result::ok(app(ListingMappingService::class)->unmap($listing), "Listing {$listing->hostaway_listing_id} unmapped.");
                }),

            Tool::make('mark_listing_internal_only', 'Flag a listing as an internal log only (never invoiced), or clear the flag.')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('ListingController@internalOnly')
                ->args(['listing_id!' => S::int('Our listing id or the Hostaway listing id'), 'internal_only!' => S::bool(), 'reason' => S::string('', 255)])
                ->handle(function (array $a) {
                    $listing = app(ListingMappingService::class)->setInternalOnly(self::listing($a['listing_id']), $a['internal_only'], $a['reason'] ?? null);

                    return Result::ok($listing, "Listing {$listing->hostaway_listing_id} ".($a['internal_only'] ? 'is internal only.' : 'is no longer internal only.'));
                }),

            Tool::make('list_channels', 'Booking channels with their payout timing, the VAT treatment of the channel\'s own commission and Hostaway mappings.')
                ->covers('ChannelController@index')
                ->handle(fn () => Result::ok(Channel::with('mappings')->orderBy('sort')->get(), 'Channels.')),

            Tool::make('update_channel', 'Set when a channel pays (basis and days) and whose VAT return the channel\'s host commission belongs on (the OTA\'s charge to Gala, not Gala\'s management fee). That VAT treatment is a tax decision.')
                ->scope('write:masterdata')->can('manage-fee-agreements')->confirm()->covers('ChannelController@update')
                ->args(['channel_id!' => S::int(), 'payout_basis!' => S::enum(array_keys(Channel::PAYOUT_BASES)), 'payout_days!' => S::int(),
                    'commission_vat_treatment!' => S::enum(array_keys(Channel::COMMISSION_VAT)), 'agent_percent' => S::string('Booking agents only'), 'agent_payee' => S::string('', 255)])
                ->handle(function (array $a) {
                    $channel = Channel::findOrFail($a['channel_id']);
                    unset($a['channel_id']);

                    return Result::ok(app(ChannelService::class)->update($channel, $a), "{$channel->name} updated.");
                }),

            Tool::make('add_booking_agent', 'Add a booking agent with a referral agreement as a channel of its own. The agent sells as a disclosed agent, like an OTA; the guest pays Gala Guests in full and Gala pays the agent agent_percent of what the guest paid, taken off before the management fee. Attach the agreement with an upload_id.')
                ->scope('write:masterdata')->can('manage-fee-agreements')->confirm()->covers('ChannelController@storeAgent')
                ->args(['name!' => S::string('', 100), 'agent_percent!' => S::string('Percentage, e.g. 5'), 'agent_payee' => S::string('', 255), 'upload_id' => S::string('The referral agreement')])
                ->handle(function (array $a) {
                    $file = isset($a['upload_id']) ? app(Uploads::class)->find($a['upload_id'])->asUploadedFile() : null;
                    $channel = app(ChannelService::class)->createAgent($a, $file, auth()->user());

                    return Result::ok($channel, "{$channel->name} added as a booking agent.");
                }),

            Tool::make('add_referral_agreement', 'Keep a booking agent\'s referral agreement on file (an upload_id).')
                ->scope('write:masterdata')->can('manage-fee-agreements')->covers('ChannelController@storeAgreement')
                ->args(['channel_id!' => S::int(), 'upload_id!' => S::string()])
                ->handle(function (array $a) {
                    $channel = Channel::findOrFail($a['channel_id']);
                    app(ChannelService::class)->addAgreement($channel, app(Uploads::class)->find($a['upload_id'])->asUploadedFile());

                    return Result::ok($channel->attachments()->current()->get(), "Referral agreement saved on {$channel->name}.");
                }),

            Tool::make('assign_booking_agent', 'Put a booking under a booking agent (Hostaway shows it as direct), or back under Hostaway\'s channel with channel_id omitted. Reworks the agent\'s cut and the pro formas. Not after the tax invoices.')
                ->scope('write:masterdata')->can('manage-fee-agreements')->confirm()->covers('ChannelController@assign')
                ->args(['reservation_id!' => S::int('Our reservation id or the Hostaway reservation id'), 'channel_id' => S::int('The agent; omit to undo')])
                ->handle(function (array $a) {
                    $reservation = Reservation::where('id', $a['reservation_id'])->orWhere('hostaway_reservation_id', $a['reservation_id'])->firstOrFail();
                    $reservation = app(ChannelService::class)->assign($reservation, isset($a['channel_id']) ? Channel::findOrFail($a['channel_id']) : null, auth()->user());

                    return Result::ok($reservation->load('lines', 'channel'), "Reservation {$reservation->hostaway_reservation_id} is under {$reservation->channel->name}.");
                }),

            Tool::make('upsert_channel_mapping', 'Map a Hostaway channel id and/or name to one of our channels.')
                ->scope('write:masterdata')->can('manage-fee-agreements')->covers('ChannelController@storeMapping')
                ->args(['channel_id!' => S::int(), 'hostaway_channel_id' => S::int(), 'hostaway_channel_name' => S::string('', 255)])
                ->handle(fn (array $a) => Result::ok(app(ChannelResolver::class)->map(Channel::findOrFail($a['channel_id']), $a['hostaway_channel_id'] ?? null, $a['hostaway_channel_name'] ?? null), 'Channel mapping saved.')),

            Tool::make('delete_channel_mapping', 'Remove a Hostaway channel mapping. Unmapped Hostaway channels fall under "Other".')
                ->scope('write:masterdata')->can('manage-fee-agreements')->covers('ChannelController@destroyMapping')->destructive()
                ->args(['mapping_id!' => S::int()])
                ->handle(function (array $a) {
                    app(ChannelService::class)->removeMapping(ChannelMapping::findOrFail($a['mapping_id']));

                    return Result::ok(['removed' => $a['mapping_id']], 'Channel mapping removed.');
                }),

            // ---- Documents on landlords and properties ------------------------------------------
            Tool::make('get_attachment', 'Download a stored document (title deed, invoice, proof…). Small files come back as base64, larger ones as a 30-minute link.')
                ->covers('AttachmentController@download')
                ->args(['attachment_id!' => S::int()])
                ->handle(function (array $a) {
                    $attachment = Attachment::findOrFail($a['attachment_id']);
                    $bytes = Storage::disk($attachment->disk)->get($attachment->path) ?? throw new ToolError('The stored file is missing.');
                    AuditLog::record('attachment.downloaded', $attachment);

                    return Result::ok(app(Uploads::class)->deliver($bytes, $attachment->original_name, (string) $attachment->mime), "{$attachment->original_name}.");
                }),

            Tool::make('archive_attachment', 'Archive a document. The file is kept; nothing is ever deleted.')
                ->scope('write:documents')->can('manage-masterdata')->covers('AttachmentController@archive')
                ->args(['attachment_id!' => S::int()])
                ->handle(fn (array $a) => Result::ok(app(AttachmentService::class)->archive(Attachment::findOrFail($a['attachment_id'])), 'Archived. The file is kept.')),

            // ---- CSV import ---------------------------------------------------------------------
            Tool::make('masterdata_import_template', 'The CSV template (columns and one example row) for bulk_import_masterdata.')
                ->covers('ImportController@template')
                ->handle(fn () => Result::ok(['columns' => MasterDataImporter::COLUMNS, 'csv' => app(MasterDataImporter::class)->template()], 'Master data CSV template.')),

            Tool::make('bulk_import_masterdata', 'Import landlords, properties, listing mappings and fee agreements from a CSV upload (purpose masterdata_csv or other). All rows or none. Imported fee agreements stay unconfirmed.')
                ->scope('write:masterdata')->can('manage-masterdata')->covers('ImportController@preview', 'ImportController@commit')->confirm()
                ->preview(function (array $a) {
                    $result = app(MasterDataImporter::class)->preview(app(Uploads::class)->find($a['upload_id'])->absolutePath());

                    return Result::ok($result, count($result['rows']).' row(s), '.$result['errors'].' with errors.');
                })
                ->args(['upload_id!' => S::string('From get_upload_url or upload_file_base64')])
                ->handle(function (array $a) {
                    $upload = app(Uploads::class)->find($a['upload_id']);
                    $result = app(MasterDataImporter::class)->commit($upload->absolutePath());
                    if (! $result['committed']) {
                        throw new ToolError('Nothing was imported: '.$result['errors'].' row(s) have errors. Run the preview to see them.');
                    }
                    AuditLog::record('masterdata.import', meta: ['file_sha256' => $upload->sha256, 'rows' => count($result['rows'])]);

                    return Result::ok($result, 'Imported '.count($result['rows']).' row(s). Imported fee agreements still need confirmation in the app.');
                }),

            // ---- Suppliers ----------------------------------------------------------------------
            Tool::make('list_suppliers', 'Suppliers of Gala Guests\' company expenses.')
                ->covers('SupplierController@index')
                ->handle(fn () => Result::ok(Supplier::withCount('expenses')->orderBy('name')->get(), 'Suppliers.')),

            Tool::make('upsert_supplier', 'Create a supplier (no supplier_id) or update one.')
                ->scope('write:masterdata')->can('manage-expenses')->covers('SupplierController@store', 'SupplierController@update')
                ->args(['supplier_id' => S::int('Leave out to create'), 'name' => S::string('', 255), 'country' => S::string('ISO code, e.g. AE', 2),
                    'emirate' => S::string('', 50), 'trn' => S::string('15 digits for UAE VAT-registered suppliers', 15), 'address' => S::string('', 1000),
                    'email' => S::string('', 255), 'notes' => S::text(), 'active' => S::bool()])
                ->handle(function (array $a) {
                    $supplier = isset($a['supplier_id']) ? Supplier::findOrFail($a['supplier_id']) : null;
                    unset($a['supplier_id']);
                    $input = $supplier ? $a + $supplier->only(['name', 'country', 'emirate', 'trn', 'address', 'email', 'notes', 'active']) : $a + ['active' => true];
                    $saved = app(SupplierService::class)->save($input, $supplier);

                    return Result::ok($saved, $supplier ? "{$saved->name} updated." : "{$saved->name} added.");
                }),
        ];
    }

    private static function listing(int $id): HostawayListing
    {
        return HostawayListing::find($id) ?? HostawayListing::where('hostaway_listing_id', $id)->firstOrFail();
    }
}
