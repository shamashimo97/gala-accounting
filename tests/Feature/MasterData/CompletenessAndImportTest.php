<?php

namespace Tests\Feature\MasterData;

use App\Enums\AttachmentType;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\Property;
use App\Services\MasterData\FeeAgreementService;
use App\Services\MasterData\ListingMappingService;
use App\Services\MasterData\MasterDataCompleteness;
use App\Services\MasterData\MasterDataImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompletenessAndImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
    }

    private function keys(Property $property, ?bool $blocking = null): array
    {
        $issues = app(MasterDataCompleteness::class)->forProperty($property->fresh());

        return collect($issues)->when($blocking !== null, fn ($c) => $c->where('blocking', $blocking))->pluck('key')->sort()->values()->all();
    }

    public function test_completeness_report_lists_exactly_what_is_missing(): void
    {
        $landlord = Landlord::factory()->create(['vat_registered' => null]);
        $property = Property::factory()->create(['landlord_id' => $landlord->id, 'building' => null, 'unit_no' => null]);

        $this->assertSame(
            ['dtcm_permit_no', 'fee_agreement', 'invoice_address', 'landlord_vat_status', 'listing', 'title_deed_no'],
            $this->keys($property, blocking: true),
        );
        $this->assertSame(
            ['doc_dtcm_permit', 'doc_management_agreement', 'doc_title_deed', 'landlord_bank', 'landlord_contact', 'landlord_id_document'],
            $this->keys($property, blocking: false),
        );

        // Fill it in step by step.
        $landlord->update(['vat_registered' => true]);
        $this->assertContains('landlord_trn', $this->keys($property, true));

        $landlord->update(['trn' => '100000000000003', 'email' => 'owner@example.com', 'id_document_ref' => 'TL-1', 'bank_iban' => 'AE070331234567890123456', 'bank_account_name' => 'Owner']);
        $property->update(['building' => 'Urban Oasis', 'unit_no' => '1007B', 'title_deed_no' => 'TD-1', 'dtcm_permit_no' => 'BUS-URB-1']);
        app(ListingMappingService::class)->map(app(ListingMappingService::class)->register(419948, 'Urban Oasis 1007B'), $property);

        $agreement = app(FeeAgreementService::class)->set($property, ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-10-01'], confirmedBy: null, source: 'import');
        $this->assertSame(['fee_agreement_unconfirmed'], $this->keys($property, true));

        app(FeeAgreementService::class)->confirm($agreement, $this->userWithRole(Role::Accountant));
        $this->assertSame([], $this->keys($property, true));

        foreach ([AttachmentType::TitleDeed, AttachmentType::ManagementAgreement, AttachmentType::DtcmPermit] as $i => $type) {
            Attachment::create(['attachable_type' => $property->getMorphClass(), 'attachable_id' => $property->id, 'type' => $type, 'original_name' => 'f.pdf', 'disk' => 'local', 'path' => "x/{$i}.pdf", 'size' => 1, 'sha256' => str_repeat((string) $i, 64)]);
        }
        $this->assertSame([], $this->keys($property));

        // An agreement that has ended no longer counts.
        $agreement->update(['valid_to' => '2026-11-30']);
        $this->assertSame(['fee_agreement'], $this->keys($property, true));
    }

    public function test_completeness_screen_and_csv_export(): void
    {
        $property = Property::factory()->create(['official_name' => 'Marina Wharf II 201']);
        $user = $this->userWithRole(Role::ReadOnly);

        $this->actingAs($user)->get('/completeness')->assertOk()
            ->assertSee('Marina Wharf II 201')
            ->assertSee('Title deed number missing')
            ->assertSee('own profile is incomplete');

        $csv = $this->actingAs($user)->get('/completeness/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('landlord_code,landlord,property,status,invoice_ready', $csv);
        $this->assertStringContainsString('Marina Wharf II 201', $csv);
        $this->assertStringContainsString(',no,', $csv);
    }

    private function csv(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gala').'.csv';
        $lines = [implode(',', MasterDataImporter::COLUMNS)];

        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(fn ($column) => $row[$column] ?? '', MasterDataImporter::COLUMNS));
        }

        file_put_contents($path, implode("\r\n", $lines)."\r\n");

        return $path;
    }

    public function test_import_preview_saves_nothing_and_commit_creates_everything(): void
    {
        $path = $this->csv([
            ['landlord_legal_name' => 'Haya Example Leasing LLC', 'landlord_type' => 'company', 'vat_registered' => 'yes', 'trn' => '100000000000003',
                'official_name' => 'Urban Oasis 1007', 'building' => 'Urban Oasis', 'unit_no' => '1007', 'community' => 'Business Bay', 'title_deed_no' => 'TD-1',
                'bedrooms' => '1', 'property_type' => 'apartment', 'property_status' => 'active', 'hostaway_listing_ids' => '419947',
                'fee_percent' => '20', 'vat_mode' => 'exclusive', 'fee_valid_from' => '2026-10-01'],
            ['landlord_legal_name' => 'Haya Example Leasing LLC',
                'official_name' => 'Urban Oasis 1008', 'building' => 'Urban Oasis', 'unit_no' => '1008', 'title_deed_no' => 'TD-2',
                'hostaway_listing_ids' => '419949;419950', 'fee_percent' => '18', 'vat_mode' => 'inclusive', 'fee_basis' => 'net_payout', 'fee_valid_from' => '2026-10-01'],
            ['landlord_legal_name' => 'Private Owner', 'landlord_type' => 'individual', 'vat_registered' => 'no',
                'official_name' => 'Marina Wharf II 201', 'building' => 'Marina Wharf II', 'unit_no' => '201', 'community' => 'Dubai Marina'],
        ]);

        $importer = app(MasterDataImporter::class);
        $preview = $importer->preview($path);

        $this->assertSame(0, $preview['errors']);
        $this->assertFalse($preview['committed']);
        $this->assertCount(3, $preview['rows']);
        $this->assertContains('Create landlord LL0001', $preview['rows'][0]['actions']);
        $this->assertSame([0, 0, 0, 0], [Landlord::count(), Property::count(), FeeAgreement::count(), HostawayListing::count()]);

        $result = $importer->commit($path);
        $this->assertTrue($result['committed']);

        $this->assertSame(['LL0001', 'LL0002'], Landlord::orderBy('code')->pluck('code')->all());
        $this->assertSame(3, Property::count());
        $this->assertSame(3, HostawayListing::whereNotNull('property_id')->count());

        $first = Property::where('title_deed_no', 'TD-1')->sole();
        $this->assertSame('Urban Oasis 1007, Business Bay, Dubai, UAE', $first->invoiceAddress());
        $this->assertSame('LL0001', $first->landlord->code);
        $this->assertSame('100000000000003', $first->landlord->trn);

        // Imported fee agreements exist but are not confirmed.
        $agreement = app(FeeAgreementService::class)->inForceOn($first, '2026-10-20');
        $this->assertSame('20.00', $agreement->fee_percent);
        $this->assertSame('import', $agreement->source);
        $this->assertFalse($agreement->isConfirmed());
        $this->assertSame('net_payout', app(FeeAgreementService::class)->inForceOn(Property::where('title_deed_no', 'TD-2')->sole(), '2026-10-20')->fee_basis->value);

        // Running the same file again changes nothing.
        $again = $importer->commit($path);
        $this->assertTrue($again['committed']);
        $this->assertSame([2, 3, 2, 3], [Landlord::count(), Property::count(), FeeAgreement::count(), HostawayListing::count()]);
        $this->assertContains('Fee agreement unchanged', $again['rows'][0]['actions']);
    }

    public function test_import_is_all_or_nothing_and_reports_every_bad_row(): void
    {
        $path = $this->csv([
            ['landlord_legal_name' => 'Good Owner', 'landlord_type' => 'individual', 'official_name' => 'Good Unit', 'building' => 'Tower', 'unit_no' => '1'],
            ['landlord_legal_name' => 'Bad VAT Owner', 'landlord_type' => 'company', 'vat_registered' => 'yes', 'trn' => '123', 'official_name' => 'Bad TRN Unit'],
            ['landlord_legal_name' => 'Good Owner', 'official_name' => 'Bad Fee Unit', 'building' => 'Tower', 'unit_no' => '2', 'fee_percent' => '150', 'vat_mode' => 'exclusive', 'fee_valid_from' => '2026-10-01'],
        ]);

        $result = app(MasterDataImporter::class)->commit($path);

        $this->assertFalse($result['committed']);
        $this->assertSame(2, $result['errors']);
        $this->assertSame([], $result['rows'][0]['errors']);
        $this->assertNotEmpty($result['rows'][1]['errors']);
        $this->assertNotEmpty($result['rows'][2]['errors']);
        $this->assertSame([0, 0], [Landlord::count(), Property::count()]);
    }

    public function test_import_updates_existing_records_without_blanking_them(): void
    {
        $landlord = Landlord::factory()->create(['legal_name' => 'Existing Owner', 'email' => 'keep@example.com']);
        $property = Property::factory()->create(['landlord_id' => $landlord->id, 'official_name' => 'Old Name', 'building' => 'Tower', 'unit_no' => '9', 'community' => 'Keep Me', 'title_deed_no' => 'TD-9']);

        $path = $this->csv([
            ['landlord_code' => $landlord->code, 'official_name' => 'Tower 9 (official)', 'title_deed_no' => 'TD-9', 'dtcm_permit_no' => 'BUS-9'],
        ]);

        $this->assertTrue(app(MasterDataImporter::class)->commit($path)['committed']);

        $property->refresh();
        $this->assertSame('Tower 9 (official)', $property->official_name);
        $this->assertSame('BUS-9', $property->dtcm_permit_no);
        $this->assertSame('Keep Me', $property->community);
        $this->assertSame('keep@example.com', $landlord->fresh()->email);
        $this->assertSame([1, 1], [Landlord::count(), Property::count()]);
    }

    public function test_import_through_the_screens_with_preview_then_commit(): void
    {
        Storage::fake('local');
        $operations = $this->userWithRole(Role::Operations);
        $content = file_get_contents($this->csv([
            ['landlord_legal_name' => 'Screen Owner', 'landlord_type' => 'individual', 'official_name' => 'Screen Unit', 'building' => 'Tower', 'unit_no' => '5'],
        ]));

        $this->actingAs($operations)->get('/import/template')->assertOk()->assertSee('landlord_legal_name');

        $response = $this->actingAs($operations)->post('/import/preview', ['file' => UploadedFile::fake()->createWithContent('masterdata.csv', $content)]);
        $response->assertOk()->assertSee('Create landlord LL0001')->assertSee('Commit import');
        $this->assertSame(0, Landlord::count());

        $importId = $response->viewData('importId');
        $this->actingAs($operations)->post('/import/commit', ['import_id' => $importId])->assertRedirect('/completeness');

        $this->assertSame('Screen Owner', Landlord::sole()->legal_name);
        $this->assertDatabaseHas('audit_logs', ['event' => 'masterdata.import', 'user_id' => $operations->id]);

        $this->actingAs($operations)->post('/import/preview', ['file' => UploadedFile::fake()->createWithContent('bad.csv', "wrong,columns\r\n1,2\r\n")])
            ->assertSessionHasErrors('file');
    }
}
