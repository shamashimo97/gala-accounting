<?php

namespace Tests\Feature\MasterData;

use App\Models\Landlord;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class PropertyCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_properties_get_permanent_ids_in_order(): void
    {
        $landlord = Landlord::factory()->create();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();

        $this->assertSame(['PR0001', 'PR0002'], [$a->code, $b->code]);
        $this->assertStringStartsWith('PR0001 · ', $a->label());

        $this->expectException(LogicException::class);
        $a->update(['code' => 'PR0099']);
    }
}
