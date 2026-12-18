<?php

namespace Tests\Feature\MasterData;

use App\Enums\Role;
use App\Models\Landlord;
use App\Models\OwnerExpense;
use App\Models\Property;
use App\Services\MasterData\PropertyMatcher;
use App\Services\Statements\ExpenseSheetImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class PropertyMatcherTest extends TestCase
{
    use RefreshDatabase;

    private Property $marina;

    private Property $bay;

    private Property $vera;

    protected function setUp(): void
    {
        parent::setUp();
        $l = Landlord::factory()->create();
        $this->marina = Property::factory()->for($l)->create(['official_name' => 'Marina View Tower A 504', 'building' => 'Marina View Tower A', 'unit_no' => '504']);
        $this->bay = Property::factory()->for($l)->create(['official_name' => 'Bay Central West 504', 'building' => 'Bay Central', 'unit_no' => '504']);
        $this->vera = Property::factory()->for($l)->create(['official_name' => 'Vera Residences 1609', 'building' => 'Vera Residences', 'unit_no' => '1609']);
    }

    public function test_sure_matches_by_id_building_and_unit_or_name(): void
    {
        $m = app(PropertyMatcher::class);

        $this->assertSame([$this->bay->id, 'exact'], [$m->match('Ref PR0002 cleaning')['property']?->id, $m->match('PR0002')['status']]);
        $this->assertSame($this->marina->id, $m->match('Marina View Twr A - Apt 504')['property']?->id);
        $this->assertSame($this->bay->id, $m->match('BAY CENTRAL 504')['property']?->id);
        $this->assertSame('exact', $m->match('Vera Residences 1609')['status']);
    }

    public function test_unit_number_alone_is_never_applied(): void
    {
        $m = app(PropertyMatcher::class);

        $r = $m->match('Unit 504');
        $this->assertSame('confirm', $r['status']);
        $this->assertNull($r['property']);
        $this->assertEqualsCanonicalizing([$this->marina->id, $this->bay->id], array_map(fn ($p) => $p->id, $r['candidates']));

        $this->assertSame('confirm', $m->match('1609')['status']);   // only one 1609, still confirmed
        $this->assertSame('confirm', $m->match('Bay Central')['status']);
        $this->assertSame('none', $m->match('Something else')['status']);
    }

    public function test_sheet_upload_ticks_sure_lines_and_holds_the_rest(): void
    {
        $this->actingAs($this->userWithRole(Role::Accountant));
        $csv = "Date,Property,Description,Amount\n"
            ."05/11/2026,Bay Central 504,AC repair,350.00\n"
            ."06/11/2026,504,Plumber,200\n"
            ."07/11/2026,PR0003,DEWA,\"1,120.50\"\n"
            .",,Total,1670.50\n";
        $file = UploadedFile::fake()->createWithContent('expenses.csv', $csv);

        $this->post(route('expense-sheets.upload'), ['file' => $file])->assertRedirect();
        $sheet = app(ExpenseSheetImporter::class)->read(UploadedFile::fake()->createWithContent('expenses.csv', $csv));

        $this->assertCount(3, $sheet['rows']);
        $this->assertSame(['exact', 'confirm', 'exact'], array_column($sheet['rows'], 'status'));
        $this->assertSame([$this->bay->id, null, $this->vera->id], array_column($sheet['rows'], 'property_id'));

        // Apply: line 3 (Plumber) left unticked, so only the two sure lines are saved.
        $c = app(ExpenseSheetImporter::class)->apply($sheet, [2 => $this->bay->id, 4 => $this->vera->id], $this->accountantUser());
        $this->assertSame(['created' => 2, 'duplicates' => 0, 'skipped' => 1], $c);
        $this->assertSame('-350.00', OwnerExpense::where('property_id', $this->bay->id)->value('amount'));

        // Re-applying the same sheet adds nothing.
        $again = app(ExpenseSheetImporter::class)->apply($sheet, [2 => $this->bay->id, 4 => $this->vera->id], $this->accountantUser());
        $this->assertSame(2, $again['duplicates']);
    }

    private function accountantUser()
    {
        return auth()->user();
    }
}
