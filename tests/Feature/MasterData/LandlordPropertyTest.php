<?php

namespace Tests\Feature\MasterData;

use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Landlord;
use App\Models\Property;
use App\Services\MasterData\LandlordService;
use App\Services\MasterData\PropertyService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class LandlordPropertyTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlord_codes_are_assigned_in_order_and_are_immutable(): void
    {
        $service = app(LandlordService::class);

        $a = $service->save(['legal_name' => 'First Owner', 'type' => 'individual']);
        $b = $service->save(['legal_name' => 'Second Owner LLC', 'type' => 'company']);
        $c = $service->save(['legal_name' => 'Seventh Owner', 'type' => 'individual', 'code' => 'LL0007']);
        $d = $service->save(['legal_name' => 'Next Owner', 'type' => 'individual']);

        $this->assertSame(['LL0001', 'LL0002', 'LL0007', 'LL0008'], [$a->code, $b->code, $c->code, $d->code]);

        // The service ignores a code on update, and the model refuses a direct change.
        $service->save(['code' => 'LL0099', 'legal_name' => 'First Owner Renamed'], $a);
        $this->assertSame('LL0001', $a->fresh()->code);
        $this->assertSame('First Owner Renamed', $a->fresh()->legal_name);

        $this->expectException(LogicException::class);
        $a->update(['code' => 'LL0099']);
    }

    public function test_vat_registration_requires_a_15_digit_trn(): void
    {
        $service = app(LandlordService::class);

        foreach ([null, '12345', '10000000000000A', '1000000000000030'] as $trn) {
            try {
                $service->save(['legal_name' => 'Owner', 'type' => 'company', 'vat_registered' => true, 'trn' => $trn]);
                $this->fail('Accepted TRN '.var_export($trn, true));
            } catch (ValidationException) {
            }
        }

        $registered = $service->save(['legal_name' => 'Owner', 'type' => 'company', 'vat_registered' => true, 'trn' => '100000000000003', 'vat_period_type' => 'quarterly']);
        $this->assertSame('100000000000003', $registered->trn);

        // Switching to not registered clears the TRN and VAT period.
        $service->save(['vat_registered' => false], $registered);
        $this->assertNull($registered->fresh()->trn);
        $this->assertNull($registered->fresh()->vat_period_type);

        // Unknown VAT status is allowed and stays unknown.
        $this->assertNull($service->save(['legal_name' => 'Unknown', 'type' => 'individual'])->vat_registered);
    }

    public function test_id_numbers_are_encrypted_at_rest_and_never_reach_the_audit_log(): void
    {
        $landlord = app(LandlordService::class)->save([
            'legal_name' => 'Private Person', 'type' => 'individual',
            'id_document_type' => 'emirates_id', 'id_document_ref' => '784-1990-1234567-1',
        ]);
        app(LandlordService::class)->save(['id_document_ref' => '784-1991-7654321-2'], $landlord);

        $this->assertSame('784-1991-7654321-2', $landlord->fresh()->id_document_ref);
        $this->assertStringNotContainsString('784-1991', (string) DB::table('landlords')->value('id_document_ref'));

        $logged = AuditLog::all()->map(fn ($log) => $log->getRawOriginal('before').$log->getRawOriginal('after'))->implode('|');
        $this->assertStringNotContainsString('784-19', $logged);
        $this->assertStringContainsString('[redacted]', $logged);
    }

    public function test_invoice_address_resolves_from_building_unit_and_community(): void
    {
        $landlord = Landlord::factory()->create();
        $service = app(PropertyService::class);

        $full = $service->save(['landlord_id' => $landlord->id, 'official_name' => 'Urban Oasis 1007B', 'building' => 'Urban Oasis', 'unit_no' => '1007B', 'community' => 'Business Bay']);
        $this->assertSame('Urban Oasis 1007B, Business Bay, Dubai, UAE', $full->invoiceAddress());

        $noCommunity = $service->save(['landlord_id' => $landlord->id, 'official_name' => 'Urban Oasis 1007', 'building' => 'Urban Oasis', 'unit_no' => '1007']);
        $this->assertSame('Urban Oasis 1007, Dubai, UAE', $noCommunity->invoiceAddress());

        $override = $service->save(['invoice_address_override' => 'Villa 12, Street 4, Jumeirah 1, Dubai, UAE'], $full);
        $this->assertSame('Villa 12, Street 4, Jumeirah 1, Dubai, UAE', $override->invoiceAddress());

        $bare = $service->save(['landlord_id' => $landlord->id, 'official_name' => 'Unknown unit']);
        $this->assertNull($bare->invoiceAddress());
    }

    public function test_a_property_cannot_change_landlord_or_be_deleted(): void
    {
        $property = Property::factory()->create();
        $other = Landlord::factory()->create();

        app(PropertyService::class)->save(['landlord_id' => $other->id, 'official_name' => 'Renamed'], $property);
        $this->assertNotSame($other->id, $property->fresh()->landlord_id);
        $this->assertSame('Renamed', $property->fresh()->official_name);

        try {
            $property->update(['landlord_id' => $other->id]);
            $this->fail('Landlord changed.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $property->delete();
    }

    public function test_title_deed_numbers_are_unique(): void
    {
        $landlord = Landlord::factory()->create();
        $service = app(PropertyService::class);
        $service->save(['landlord_id' => $landlord->id, 'official_name' => 'A', 'title_deed_no' => 'TD-1']);

        $this->expectException(ValidationException::class);
        $service->save(['landlord_id' => $landlord->id, 'official_name' => 'B', 'title_deed_no' => 'TD-1']);
    }

    public function test_status_changes_are_dated_and_kept_as_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $service = app(PropertyService::class);
        $property = $service->save(['landlord_id' => Landlord::factory()->create()->id, 'official_name' => 'Marina Wharf II 201']);

        $this->assertSame(PropertyStatus::Onboarding, $property->status);

        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Asia/Dubai'));
        $service->setStatus($property, PropertyStatus::Active, '2026-12-15', 'Went live');

        $this->assertSame(PropertyStatus::Active, $property->fresh()->status);
        $this->assertNull($service->statusOn($property, '2026-12-10'));
        $this->assertSame(PropertyStatus::Onboarding, $service->statusOn($property, '2026-12-14'));
        $this->assertSame(PropertyStatus::Active, $service->statusOn($property, '2026-12-15'));
        $this->assertSame(2, $property->statusHistory()->count());

        foreach ([[PropertyStatus::Offboarded, '2026-12-25'], [PropertyStatus::Offboarded, '2026-12-01'], [PropertyStatus::Active, '2026-12-18']] as [$status, $date]) {
            try {
                $service->setStatus($property, $status, $date);
                $this->fail("Accepted {$status->value} on {$date}");
            } catch (ValidationException) {
            }
        }
    }

    public function test_role_access_to_master_data_screens(): void
    {
        $landlord = Landlord::factory()->create();
        $property = Property::factory()->create(['landlord_id' => $landlord->id]);
        $payload = ['legal_name' => 'New Owner', 'type' => 'individual'];

        // Everyone can read.
        foreach (Role::cases() as $role) {
            $user = $this->userWithRole($role);
            foreach (['/landlords', "/landlords/{$landlord->id}", '/properties', "/properties/{$property->id}", '/listings', '/channels', '/completeness', '/company'] as $uri) {
                $this->actingAs($user)->get($uri)->assertOk();
            }
        }

        // Read-only cannot write.
        $readOnly = $this->userWithRole(Role::ReadOnly);
        $this->actingAs($readOnly)->post('/landlords', $payload)->assertForbidden();
        $this->actingAs($readOnly)->get('/landlords/create')->assertForbidden();
        $this->actingAs($readOnly)->get('/import')->assertForbidden();
        $this->actingAs($readOnly)->put('/company', ['legal_name' => 'X'])->assertForbidden();
        $this->actingAs($this->userWithRole(Role::Accountant))->put('/company', ['legal_name' => 'X'])->assertForbidden();

        // Operations can create and edit through the screens.
        $operations = $this->userWithRole(Role::Operations);
        $this->actingAs($operations)->get('/landlords/create')->assertOk();
        $this->actingAs($operations)->get("/landlords/{$landlord->id}/edit")->assertOk();
        $this->actingAs($operations)->get('/properties/create')->assertOk();
        $this->actingAs($operations)->get("/properties/{$property->id}/edit")->assertOk();
        $this->actingAs($operations)->post('/landlords', $payload)->assertRedirect();

        $created = Landlord::where('legal_name', 'New Owner')->sole();
        $this->assertSame('LL0002', $created->code);
        $this->assertDatabaseHas('audit_logs', ['event' => 'created', 'auditable_type' => Landlord::class, 'auditable_id' => $created->id, 'user_id' => $operations->id, 'source' => 'ui']);

        $this->actingAs($operations)->post('/properties', ['landlord_id' => $created->id, 'official_name' => 'Reva 506', 'building' => 'Reva Residences', 'unit_no' => '506'])->assertRedirect();
        $this->assertSame('Reva Residences 506, Dubai, UAE', Property::where('official_name', 'Reva 506')->sole()->invoiceAddress());
    }

    public function test_company_profile_is_edited_by_super_admin_only_and_validates_the_trn(): void
    {
        $admin = $this->userWithRole(Role::SuperAdmin);

        $this->actingAs($admin)->put('/company', ['legal_name' => 'Gala Guests Vacation Homes Rental L.L.C', 'trn' => '123'])->assertSessionHasErrors('trn');
        $this->actingAs($admin)->put('/company', ['legal_name' => 'Gala Guests Vacation Homes Rental L.L.C', 'trn' => '100000000000003', 'bank_iban' => 'ae07 0331 2345 6789 0123 456'])
            ->assertSessionHasNoErrors();

        $company = Company::current();
        $this->assertSame('100000000000003', $company->trn);
        $this->assertSame('AE070331234567890123456', $company->bank_iban);
        $this->assertSame(1, Company::count());
    }
}
