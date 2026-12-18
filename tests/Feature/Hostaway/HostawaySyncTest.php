<?php

namespace Tests\Feature\Hostaway;

use App\Enums\BreakdownCode;
use App\Enums\DiscrepancyStatus;
use App\Enums\ReservationStatus;
use App\Enums\Role;
use App\Events\ReservationMateriallyChanged;
use App\Exceptions\HostawayException;
use App\Models\Discrepancy;
use App\Models\FinanceFieldMapping;
use App\Models\HostawayListing;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationSnapshot;
use App\Models\SyncRun;
use App\Services\DiscrepancyService;
use App\Services\Hostaway\HostawayClient;
use App\Services\Hostaway\HostawaySync;
use App\Services\Hostaway\ReservationImporter;
use App\Services\MasterData\ListingMappingService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

class HostawaySyncTest extends TestCase
{
    use FakesHostaway, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->fakeHostaway();
        $this->listings = [['id' => 419948, 'name' => 'Urban Oasis | 1BR canal view', 'internalListingName' => 'Urban Oasis 1007B']];
    }

    private function sync(): SyncRun
    {
        return app(HostawaySync::class)->window('2026-10-01', '2027-12-31');
    }

    public function test_token_is_requested_once_cached_and_renewed_on_403(): void
    {
        $client = app(HostawayClient::class);

        iterator_to_array($client->listings());
        iterator_to_array($client->listings());
        $this->assertSame(1, $this->tokenRequests);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/accessTokens')
            && $request['grant_type'] === 'client_credentials' && $request['client_id'] === '12345' && $request['scope'] === 'general');

        // Hostaway says the token is no longer valid: a new one is requested and the call retried.
        $this->failNext = [403];
        $this->assertCount(1, iterator_to_array($client->listings()));
        $this->assertSame(2, $this->tokenRequests);

        // Rate limited, then a server error: wait and retry.
        $this->failNext = [429, 500];
        $this->assertCount(1, iterator_to_array($client->listings()));

        // The token is never stored in plain text.
        $this->assertStringNotContainsString('token-', (string) cache('hostaway.access_token'));
    }

    public function test_missing_or_wrong_credentials_fail_clearly(): void
    {
        config(['hostaway.client_secret' => 'wrong']);

        try {
            app(HostawaySync::class)->listingsOnly();
            $this->fail('Sync ran with bad credentials.');
        } catch (HostawayException $e) {
            $this->assertStringContainsString('refused the credentials', $e->getMessage());
        }

        $run = SyncRun::sole();
        $this->assertSame('failed', $run->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'hostaway.sync_failed']);

        config(['hostaway.client_secret' => null]);
        $this->expectExceptionMessage('not configured');
        app(HostawayClient::class)->testConnection();
    }

    /** Acceptance: every reservation in the window is imported, across pages, and breakdowns tie or are flagged. */
    public function test_window_sync_imports_every_listing_and_reservation_across_pages(): void
    {
        $this->listings[] = ['id' => 500001, 'name' => 'Marina 2BR'];
        $this->listings[] = ['id' => 500002, 'name' => 'Reva 506'];

        foreach (range(1001, 1005) as $i => $id) {
            $this->remote[$id] = $this->hostawayReservation($id, ['arrivalDate' => '2026-10-0'.($i + 1), 'departureDate' => '2026-10-1'.$i]);
        }
        $this->remote[999] = $this->hostawayReservation(999, ['arrivalDate' => '2026-09-30', 'departureDate' => '2026-10-02']);

        $property = Property::factory()->create(['official_name' => 'Urban Oasis 1007B']);
        app(ListingMappingService::class)->map(app(ListingMappingService::class)->register(419948, 'old name'), $property);

        $run = $this->sync();

        $this->assertSame('completed', $run->status);
        $this->assertSame(['listings' => 3, 'fetched' => 5, 'created' => 5, 'updated' => 0, 'unchanged' => 0], array_intersect_key($run->counts, array_flip(['listings', 'fetched', 'created', 'updated', 'unchanged'])));
        $this->assertSame(['from' => '2026-10-01', 'to' => '2027-12-31'], $run->params);

        // Listings are registered with Hostaway's internal name; the mapping survives the sync.
        $this->assertSame('Urban Oasis 1007B', HostawayListing::where('hostaway_listing_id', 419948)->value('name'));
        $this->assertSame(2, HostawayListing::unmapped()->count());

        // Only check-ins inside the window were imported.
        $this->assertSame([1001, 1002, 1003, 1004, 1005], Reservation::orderBy('hostaway_reservation_id')->pluck('hostaway_reservation_id')->all());

        $reservation = Reservation::where('hostaway_reservation_id', 1001)->sole();
        $this->assertSame($property->id, $reservation->property()->id);
        $this->assertSame('airbnb', $reservation->channel->code);
        $this->assertSame('HM1001', $reservation->channel_confirmation_code);
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);
        $this->assertSame(['2026-10-01', '2026-10-10', 9], [$reservation->check_in->format('Y-m-d'), $reservation->check_out->format('Y-m-d'), $reservation->check_in->diffInDays($reservation->check_out) | 0]);
        $this->assertSame('Test Guest', $reservation->guest_name);
        $this->assertSame('2026-09-20 08:15:00', $reservation->booked_at->format('Y-m-d H:i:s'));
        $this->assertSame(5, Reservation::where('breakdown_status', 'ties')->count());
        // The breakdowns tie. (The sample bookings carry a VAT line for a landlord who is not VAT-registered,
        // which the invoice engine flags separately: see InvoiceEngineTest.)
        $this->assertSame(0, Discrepancy::whereIn('type', ReservationImporter::BREAKDOWN_CHECKS)->count());
        $this->assertSame(5, Discrepancy::where('type', 'guest_vat_mismatch')->count());
    }

    public function test_a_list_row_without_finance_fields_is_fetched_again_on_its_own(): void
    {
        $this->listOmitsFinance = true;
        $this->remote[2001] = $this->hostawayReservation(2001, ['arrivalDate' => '2026-10-03', 'departureDate' => '2026-10-06']);

        $this->assertSame('completed', $this->sync()->status);

        $reservation = Reservation::where('hostaway_reservation_id', 2001)->sole();
        $this->assertSame('ties', $reservation->breakdown_status);
        $this->assertSame(0, Discrepancy::where('type', 'no_finance_breakdown')->count());
    }

    /** [RULE] Components sum exactly to total guest paid; total less OTA deductions equals the expected payout. */
    public function test_breakdown_lines_are_normalised_and_tie_to_the_fil(): void
    {
        $this->remote[1001] = $this->hostawayReservation(1001, ['totalPrice' => 1090.01, 'airbnbExpectedPayoutAmount' => 907.5], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 900.01],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 150],
            ['name' => 'weeklyDiscount', 'type' => 'discount', 'title' => 'Weekly discount', 'total' => 60],
            ['name' => 'vat', 'type' => 'tax', 'title' => 'VAT', 'total' => 100],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => 172.51],
            ['name' => 'otaPaymentProcessingFee', 'type' => 'commissions', 'title' => 'Payment processing', 'total' => -10],
            ['name' => 'damageDeposit', 'type' => 'fee', 'title' => 'Damage deposit', 'total' => 500],
            ['name' => 'removedFee', 'type' => 'fee', 'title' => 'Removed', 'total' => 75, 'isDeleted' => 1],
        ]);
        FinanceFieldMapping::create(['hostaway_name' => 'weeklydiscount', 'code' => 'discount']);

        $this->sync();
        $reservation = Reservation::sole();

        $this->assertSame([
            'accommodation' => '900.01',
            'cleaning_fee' => '150.00',
            'discount' => '-60.00',
            'vat_collected' => '100.00',
            'ota_host_commission' => '-172.51',
            'ota_payment_processing' => '-10.00',
            'security_deposit' => '500.00',
        ], $reservation->lines->mapWithKeys(fn ($l) => [$l->code->value => $l->amount])->all());

        // The channel's own label is kept next to our code.
        $this->assertSame('Host channel fee', $reservation->lines->firstWhere('source_name', 'hostChannelFee')->channel_label);

        $this->assertSame('1090.01', $reservation->total_guest_paid);
        $this->assertSame('907.50', $reservation->expected_payout);
        $this->assertSame('channel', $reservation->expected_payout_source);
        $this->assertSame('ties', $reservation->breakdown_status);
        $this->assertFalse($reservation->hasBlockingDiscrepancy());
    }

    /** [RULE] If the numbers do not tie, a discrepancy is raised. Never silent. */
    public function test_a_breakdown_that_does_not_tie_raises_blocking_discrepancies_and_clears_when_fixed(): void
    {
        // One fil short on the components, and a payout that does not match.
        $this->remote[1001] = $this->hostawayReservation(1001, ['totalPrice' => 1150.01, 'airbnbExpectedPayoutAmount' => 950]);
        $this->remote[1002] = $this->hostawayReservation(1002);

        $this->sync();

        $bad = Reservation::where('hostaway_reservation_id', 1001)->sole();
        $this->assertSame('flagged', $bad->breakdown_status);
        $this->assertTrue($bad->hasBlockingDiscrepancy());
        $this->assertSame('ties', Reservation::where('hostaway_reservation_id', 1002)->value('breakdown_status'));

        $sum = Discrepancy::where('type', 'breakdown_sum_mismatch')->sole();
        $this->assertSame(['high', DiscrepancyStatus::Open, $bad->id], [$sum->severity, $sum->status, $sum->reservation_id]);
        $this->assertSame(['components_sum' => '1150.00', 'total_guest_paid' => '1150.01', 'difference' => '-0.01'], array_intersect_key($sum->details, array_flip(['components_sum', 'total_guest_paid', 'difference'])));

        $payout = Discrepancy::where('type', 'payout_mismatch')->sole();
        $this->assertSame(['977.51', '950.00', '27.51'], [$payout->details['computed_payout'], $payout->details['channel_payout'], $payout->details['difference']]);

        // Syncing again does not duplicate them.
        $this->remote[1001]['hostNote'] = 'checked';
        $this->sync();
        $this->assertSame(2, Discrepancy::count());

        // Hostaway corrects the booking: both clear themselves, with a note saying why.
        $this->remote[1001] = $this->hostawayReservation(1001);
        $this->sync();

        $this->assertSame('ties', $bad->fresh()->breakdown_status);
        $this->assertFalse($bad->hasBlockingDiscrepancy());
        $this->assertSame(2, Discrepancy::where('status', 'resolved')->where('resolution_note', 'like', 'Cleared automatically%')->count());
    }

    public function test_unknown_finance_fields_are_never_guessed(): void
    {
        $this->remote[1001] = $this->hostawayReservation(1001, ['totalPrice' => 1180], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 900],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 150],
            ['name' => 'vat', 'type' => 'tax', 'title' => 'VAT', 'total' => 100],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 30],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => 202.5],
        ]);
        $this->remote[1002] = $this->hostawayReservation(1002, ['totalPrice' => 500, 'airbnbExpectedPayoutAmount' => null, 'financeField' => []]);

        $this->sync();

        $reservation = Reservation::where('hostaway_reservation_id', 1001)->sole();
        $this->assertSame('flagged', $reservation->breakdown_status);
        $this->assertSame('unclassified', $reservation->lines->firstWhere('source_name', 'tourismFee')->code->value);
        $this->assertSame(['tourismFee'], array_column(Discrepancy::where('type', 'unclassified_finance_field')->sole()->details['fields'], 'name'));

        // No finance fields at all is its own discrepancy.
        $this->assertSame('500.00', Discrepancy::where('type', 'no_finance_breakdown')->sole()->details['total_guest_paid']);

        // An accountant classifies the field; every reservation using it is re-derived and clears.
        $this->actingAs($this->userWithRole(Role::Operations))->post('/finance-field-mappings', ['hostaway_name' => 'tourismFee', 'code' => 'tourism_dirham'])->assertForbidden();
        $this->actingAs($this->userWithRole(Role::Accountant))->post('/finance-field-mappings', ['hostaway_name' => 'TourismFee', 'code' => 'tourism_dirham'])->assertSessionHasNoErrors();

        $reservation->refresh();
        $this->assertSame('ties', $reservation->breakdown_status);
        $this->assertSame('30.00', $reservation->lines->firstWhere('code', BreakdownCode::TourismDirham)->amount);
        $this->assertSame(0, Discrepancy::active()->where('reservation_id', $reservation->id)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'created', 'auditable_type' => FinanceFieldMapping::class]);
    }

    /** [RULE] Raw snapshots are stored, hashed, diffed against the previous one and never changed. */
    public function test_snapshots_are_append_only_and_a_change_is_diffed_and_re_derived(): void
    {
        Event::fake([ReservationMateriallyChanged::class]);
        $this->remote[1001] = $this->hostawayReservation(1001);

        $this->sync();
        $reservation = Reservation::sole();
        $first = ReservationSnapshot::sole();

        $this->assertSame($first->id, $reservation->latest_snapshot_id);
        $this->assertSame(64, strlen($first->sha256));
        $this->assertNull($first->changes);
        $this->assertSame('guest@example.com', $first->data()['guestEmail']);
        $this->assertEquals($this->remote[1001], $first->data());

        // Same data again, and a change to a noise field only: no new snapshot, the sync time moves on.
        $this->travel(1)->hours();
        $this->remote[1001]['latestActivityOn'] = '2026-12-11 09:00:00';
        $run = $this->sync();

        $this->assertSame(1, $run->counts['unchanged']);
        $this->assertSame(1, ReservationSnapshot::count());
        $this->assertTrue($reservation->fresh()->last_synced_at->gt($reservation->last_synced_at));

        // A note changes: new snapshot, but not material.
        $this->remote[1001]['hostNote'] = 'Late check-in';
        $this->sync();
        $second = ReservationSnapshot::latest('id')->first();
        $this->assertFalse($second->material);
        $this->assertSame([['field' => 'hostNote', 'old' => null, 'new' => 'Late check-in', 'material' => false]], $second->changes);
        Event::assertNotDispatched(ReservationMateriallyChanged::class);

        // The stay is extended and repriced: material, diffed, re-derived.
        $this->remote[1001] = $this->hostawayReservation(1001, ['departureDate' => '2026-10-09', 'nights' => 4, 'totalPrice' => 1450, 'airbnbExpectedPayoutAmount' => 1232.5, 'hostNote' => 'Late check-in', 'latestActivityOn' => '2026-12-11 09:00:00'], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 1200],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 150],
            ['name' => 'vat', 'type' => 'tax', 'title' => 'VAT', 'total' => 100],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => 217.5],
        ]);
        $run = $this->sync();
        $third = ReservationSnapshot::latest('id')->first();

        $this->assertSame(1, $run->counts['updated']);
        $this->assertSame(3, ReservationSnapshot::count());
        $this->assertTrue($third->material);
        $this->assertEqualsCanonicalizing(
            ['departureDate', 'nights', 'totalPrice', 'airbnbExpectedPayoutAmount', 'financeField.baseRate', 'financeField.hostChannelFee'],
            array_column($third->changes, 'field'),
        );
        $this->assertSame(['900.00', '1200.00'], [collect($third->changes)->firstWhere('field', 'financeField.baseRate')['old'], collect($third->changes)->firstWhere('field', 'financeField.baseRate')['new']]);
        Event::assertDispatched(ReservationMateriallyChanged::class, fn ($e) => $e->snapshot->id === $third->id);

        $reservation->refresh();
        $this->assertSame([4, '1450.00', '1232.50', 'ties'], [$reservation->nights, $reservation->total_guest_paid, $reservation->expected_payout, $reservation->breakdown_status]);
        $this->assertSame('1200.00', $reservation->lines->firstWhere('source_name', 'baseRate')->amount);
        $this->assertSame($third->id, $reservation->lines->first()->reservation_snapshot_id);

        // The first snapshot is still exactly what Hostaway sent then.
        $this->assertSame(1150, $first->fresh()->data()['totalPrice']);

        // Immutable in the model and in the database.
        foreach ([fn () => $first->update(['payload' => '{}']), fn () => $first->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A snapshot was changed.');
            } catch (LogicException) {
            }
        }

        try {
            DB::table('reservation_snapshots')->where('id', $first->id)->update(['payload' => '{}']);
            $this->fail('The database allowed a snapshot to be changed.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->expectException(QueryException::class);
        DB::table('reservation_snapshots')->delete();
    }

    public function test_internal_only_listings_are_excluded_and_unmapped_listings_still_import(): void
    {
        $mapping = app(ListingMappingService::class);
        $mapping->setInternalOnly($mapping->register(122458, 'Lovely 2BR Holiday Home'), true, 'Internal log only');

        $this->remote[1] = $this->hostawayReservation(1, ['listingMapId' => 122458]);
        $this->remote[2] = $this->hostawayReservation(2, ['listingMapId' => 777000, 'listingName' => 'Brand new listing']);

        $run = $this->sync();

        $this->assertSame(1, $run->counts['skipped_internal']);
        $this->assertSame([2], Reservation::pluck('hostaway_reservation_id')->all());
        $this->assertSame(1, ReservationSnapshot::count());

        // The listing was not in the listings feed: it is registered as unmapped and the reservation waits for it.
        $reservation = Reservation::sole();
        $this->assertNull($reservation->property());
        $this->assertSame('Brand new listing', $reservation->listing->name);

        $property = Property::factory()->create();
        $mapping->map($reservation->listing, $property);
        $this->assertSame($property->id, $reservation->fresh()->property()->id);
    }

    public function test_flagging_a_listing_internal_only_later_closes_its_discrepancies_and_raises_no_more(): void
    {
        $this->remote[1] = $this->hostawayReservation(1, ['listingMapId' => 122458, 'totalPrice' => 1, 'airbnbExpectedPayoutAmount' => null, 'financeField' => []]);
        $this->sync();
        $reservation = Reservation::sole();
        $this->assertSame(1, Discrepancy::active()->where('reservation_id', $reservation->id)->count());

        $mapping = app(ListingMappingService::class);
        $mapping->setInternalOnly($reservation->listing, true, 'Test listing: disregard');

        $closed = Discrepancy::where('reservation_id', $reservation->id)->sole();
        $this->assertSame(0, Discrepancy::active()->where('reservation_id', $reservation->id)->count());
        $this->assertStringContainsString('Test listing: disregard', $closed->resolution_note);

        // Nothing is raised for it again, by any check.
        $this->assertNull(app(DiscrepancyService::class)->raise('no_finance_breakdown', Discrepancy::HIGH, $reservation, 'again'));
        $this->assertNull(app(DiscrepancyService::class)->flag('payouts', 'payout_missing', Discrepancy::HIGH, 'again', ['reservation' => $reservation]));
        $this->assertSame(0, Discrepancy::active()->count());
    }

    public function test_statuses_are_normalised_and_only_bookings_are_checked(): void
    {
        $mismatch = ['totalPrice' => 9999];
        $this->remote[1] = $this->hostawayReservation(1, ['status' => 'modified']);
        $this->remote[2] = $this->hostawayReservation(2, ['status' => 'cancelled', 'cancellationDate' => '2026-09-25'] + $mismatch);
        $this->remote[3] = $this->hostawayReservation(3, ['status' => 'inquiry'] + $mismatch);
        $this->remote[4] = $this->hostawayReservation(4, ['status' => 'ownerStay'] + $mismatch);
        $this->remote[5] = $this->hostawayReservation(5, ['status' => 'somethingNew'] + $mismatch);

        $this->sync();
        $by = Reservation::all()->keyBy('hostaway_reservation_id');

        $this->assertSame(
            ['confirmed', 'cancelled', 'not_booked', 'owner_stay', 'not_booked'],
            $by->map(fn ($r) => $r->status->value)->values()->all(),
        );
        $this->assertSame(['ties', 'flagged', 'not_applicable', 'not_applicable', 'not_applicable'], $by->pluck('breakdown_status')->values()->all());
        $this->assertSame('2026-09-25', $by[2]->cancelled_on->format('Y-m-d'));
        $this->assertSame([$by[2]->id], Discrepancy::pluck('reservation_id')->unique()->values()->all());
    }

    public function test_sync_command_and_the_daily_schedule(): void
    {
        $this->remote[1001] = $this->hostawayReservation(1001);

        $this->artisan('hostaway:sync --test')->expectsOutputToContain('Connected')->assertSuccessful();
        $this->artisan('hostaway:sync --from=2026-10-01 --to=2026-10-31')->assertSuccessful();
        $this->assertSame(1, Reservation::count());
        $this->assertSame('console', SyncRun::latest('id')->value('source'));

        // Default window: check-in from today − 120 days to today + 365 days (Dubai).
        $this->artisan('hostaway:sync --scheduled')->assertSuccessful();
        $run = SyncRun::latest('id')->first();
        $this->assertSame(['from' => '2026-08-13', 'to' => '2027-12-11'], $run->params);
        $this->assertSame('scheduler', $run->source);

        $this->artisan('hostaway:sync --reservation=1001')->assertSuccessful();
        $this->artisan('hostaway:sync --from=october')->assertFailed();

        $this->failNext = [500, 500, 500, 500];
        $this->artisan('hostaway:sync --listings')->expectsOutputToContain('Sync failed')->assertFailed();

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'hostaway:sync'));
        $this->assertSame(['0 2 * * *', 'Asia/Dubai'], [$event->expression, (string) $event->timezone]);
    }
}
