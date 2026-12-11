<?php

namespace Tests\Feature\MasterData;

use App\Enums\AttachmentType;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\Channel;
use App\Models\HostawayListing;
use App\Models\Property;
use App\Services\MasterData\AttachmentService;
use App\Services\MasterData\ChannelResolver;
use App\Services\MasterData\ListingMappingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class ListingChannelAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_listings_are_mapped_to_properties_and_unmapped_ones_are_listed(): void
    {
        $service = app(ListingMappingService::class);
        $property = Property::factory()->create(['official_name' => 'Urban Oasis 1007B']);

        $listing = $service->register(419948, 'Urban Oasis 1007B');
        $second = $service->register(500001, 'Urban Oasis 1007B (annex)');
        $this->assertSame(2, HostawayListing::unmapped()->count());

        $operations = $this->userWithRole(Role::Operations);
        $this->actingAs($operations)->post("/listings/{$listing->id}/map", ['property_id' => $property->id])->assertSessionHasNoErrors();
        $service->map($second, $property);

        // A property can hold more than one listing.
        $this->assertSame([419948, 500001], $property->listings()->orderBy('hostaway_listing_id')->pluck('hostaway_listing_id')->all());
        $this->assertSame($operations->id, $listing->fresh()->mapped_by);
        $this->assertSame(0, HostawayListing::unmapped()->count());

        $this->actingAs($operations)->post("/listings/{$listing->id}/unmap")->assertSessionHasNoErrors();
        $this->assertSame(1, HostawayListing::unmapped()->count());

        $this->actingAs($this->userWithRole(Role::ReadOnly))->post("/listings/{$listing->id}/map", ['property_id' => $property->id])->assertForbidden();
    }

    public function test_internal_only_listings_are_never_mapped_and_do_not_count_as_unmapped(): void
    {
        $service = app(ListingMappingService::class);
        $property = Property::factory()->create();
        $internal = $service->register(122458, 'Lovely 2BR Holiday Home');

        try {
            $service->setInternalOnly($internal, true);
            $this->fail('A reason should be required.');
        } catch (ValidationException) {
        }

        $service->setInternalOnly($internal, true, 'Internal log only, not a real stay');

        $this->assertTrue($internal->fresh()->internal_only);
        $this->assertSame(0, HostawayListing::unmapped()->count());

        try {
            $service->map($internal, $property);
            $this->fail('An internal-only listing was mapped.');
        } catch (ValidationException) {
        }

        // A mapped listing must be unmapped before it can be flagged.
        $mapped = $service->map($service->register(1, 'Real listing'), $property);
        $this->expectException(ValidationException::class);
        $service->setInternalOnly($mapped, true, 'oops');
    }

    public function test_channels_resolve_from_hostaway_id_or_name_with_admin_overrides(): void
    {
        $resolver = app(ChannelResolver::class);

        $this->assertSame(['airbnb', 'booking_com', 'expedia', 'travel_station', 'blueground', 'direct', 'other'], Channel::orderBy('sort')->pluck('code')->all());

        $this->assertSame('airbnb', $resolver->resolve(2018, 'airbnbOfficial')->code);
        $this->assertSame('booking_com', $resolver->resolve(2005)->code);
        $this->assertSame('expedia', $resolver->resolve(null, ' Expedia ')->code);
        $this->assertSame('direct', $resolver->resolve(2000)->code);
        $this->assertSame('travel_station', $resolver->resolve(null, 'Travel Station')->code);
        $this->assertSame('blueground', $resolver->resolve(999999, 'Blueground')->code);
        $this->assertSame('other', $resolver->resolve(31337, 'Some New OTA')->code);
        $this->assertSame('other', $resolver->resolve(null, null)->code);

        // An admin maps the new channel, then moves an existing ID to a different channel.
        $accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($accountant)->post('/channel-mappings', ['channel_id' => Channel::where('code', 'expedia')->value('id'), 'hostaway_channel_id' => 31337, 'hostaway_channel_name' => 'Some New OTA'])
            ->assertSessionHasNoErrors();
        $this->assertSame('expedia', $resolver->resolve(31337)->code);
        $this->assertSame('expedia', $resolver->resolve(null, 'some new ota')->code);

        $resolver->map(Channel::where('code', 'direct')->first(), 31337, null);
        $this->assertSame('direct', $resolver->resolve(31337)->code);

        $this->actingAs($this->userWithRole(Role::Operations))->post('/channel-mappings', ['channel_id' => 1, 'hostaway_channel_id' => 5])->assertForbidden();
        $this->actingAs($accountant)->post('/channel-mappings', ['channel_id' => 1])->assertSessionHasErrors('hostaway_channel_id');
    }

    public function test_documents_are_stored_privately_deduplicated_and_never_deleted(): void
    {
        Storage::fake('local');
        $property = Property::factory()->create();
        $operations = $this->userWithRole(Role::Operations);
        $file = UploadedFile::fake()->createWithContent('title-deed.pdf', '%PDF-1.4 fake title deed');

        $this->actingAs($operations)->post("/attachments/property/{$property->id}", ['type' => 'title_deed', 'file' => $file])->assertSessionHasNoErrors();

        $attachment = Attachment::sole();
        $this->assertSame(AttachmentType::TitleDeed, $attachment->type);
        $this->assertSame(hash('sha256', '%PDF-1.4 fake title deed'), $attachment->sha256);
        $this->assertSame($operations->id, $attachment->uploaded_by);
        Storage::disk('local')->assertExists($attachment->path);

        // The same file again on the same property returns the existing record.
        $again = app(AttachmentService::class)->store(UploadedFile::fake()->createWithContent('copy.pdf', '%PDF-1.4 fake title deed'), $property, AttachmentType::TitleDeed);
        $this->assertSame($attachment->id, $again->id);
        $this->assertSame(1, Attachment::count());

        // Download needs a login; archive keeps the file.
        $this->actingAs($this->userWithRole(Role::ReadOnly))->get("/attachments/{$attachment->id}")->assertOk()->assertDownload('title-deed.pdf');
        auth()->logout();
        $this->get("/attachments/{$attachment->id}")->assertRedirect('/login');

        $this->actingAs($operations)->post("/attachments/{$attachment->id}/archive")->assertSessionHasNoErrors();
        $this->assertNotNull($attachment->fresh()->archived_at);
        Storage::disk('local')->assertExists($attachment->path);

        $this->actingAs($operations)->post("/attachments/property/{$property->id}", ['type' => 'other', 'file' => UploadedFile::fake()->create('script.exe', 10)])
            ->assertSessionHasErrors('file');
        $this->actingAs($this->userWithRole(Role::ReadOnly))->post("/attachments/property/{$property->id}", ['type' => 'other', 'file' => $file])->assertForbidden();

        $this->expectException(LogicException::class);
        $attachment->delete();
    }
}
