<?php

namespace Tests\Feature\Hostaway;

use App\Enums\DiscrepancyStatus;
use App\Enums\Role;
use App\Jobs\SyncHostawayReservation;
use App\Models\Discrepancy;
use App\Models\Reservation;
use App\Models\SyncRun;
use App\Services\Hostaway\HostawayClient;
use App\Services\Hostaway\HostawaySync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\TestCase;

class ScreensAndWebhookTest extends TestCase
{
    use FakesHostaway, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->fakeHostaway();
        $this->listings = [['id' => 419948, 'name' => 'Urban Oasis 1007B']];
        config(['hostaway.webhook_user' => 'hostaway', 'hostaway.webhook_password' => 'hook-secret']);
    }

    private function webhook(array $body, ?array $auth = ['hostaway', 'hook-secret'])
    {
        return $this->postJson('/webhooks/hostaway', $body, $auth ? ['Authorization' => 'Basic '.base64_encode(implode(':', $auth))] : []);
    }

    public function test_webhook_needs_basic_auth_and_only_queues_a_fresh_fetch(): void
    {
        Queue::fake();
        $body = ['object' => 'reservation', 'event' => 'reservation.updated', 'data' => ['id' => 1001, 'totalPrice' => 1]];

        $this->webhook($body, null)->assertUnauthorized();
        $this->webhook($body, ['hostaway', 'wrong'])->assertUnauthorized();
        Queue::assertNothingPushed();

        $this->webhook($body)->assertStatus(202);
        Queue::assertPushed(SyncHostawayReservation::class, fn ($job) => $job->hostawayReservationId === 1001 && $job->source === 'webhook');

        // Other events are acknowledged and ignored.
        $this->webhook(['object' => 'conversationMessage', 'event' => 'message.received', 'data' => ['id' => 5]])->assertOk()->assertJson(['status' => 'ignored']);
        Queue::assertPushed(SyncHostawayReservation::class, 1);

        // Nothing was written from the webhook body.
        $this->assertSame(0, Reservation::count());

        // With no credentials configured the endpoint refuses everything.
        config(['hostaway.webhook_password' => null]);
        $this->webhook($body)->assertStatus(503);
    }

    public function test_the_webhook_job_stores_what_the_api_returns_not_what_the_webhook_said(): void
    {
        $this->remote[1001] = $this->hostawayReservation(1001);

        $this->webhook(['event' => 'reservation.created', 'data' => ['id' => 1001, 'totalPrice' => 1]])->assertStatus(202);

        $reservation = Reservation::sole();
        $this->assertSame('1150.00', $reservation->total_guest_paid);
        $this->assertSame('webhook', $reservation->latestSnapshot->source);
        $this->assertSame(['scope' => 'reservation', 'source' => 'webhook', 'status' => 'completed'], SyncRun::sole()->only(['scope', 'source', 'status']));

        // A reservation Hostaway does not know is recorded, not an error.
        (new SyncHostawayReservation(4040))->handle(app(HostawaySync::class));
        $this->assertSame(1, SyncRun::latest('id')->first()->counts['not_found']);
    }

    public function test_screens_render_and_respect_roles(): void
    {
        $this->remote[1001] = $this->hostawayReservation(1001);
        $this->remote[1002] = $this->hostawayReservation(1002, ['totalPrice' => 2000, 'guestName' => 'Flagged Person']);
        app(HostawaySync::class)->window('2026-10-01', '2026-12-31');

        $reservation = Reservation::where('hostaway_reservation_id', 1002)->sole();
        $snapshot = $reservation->latestSnapshot;

        foreach (Role::cases() as $role) {
            $user = $this->userWithRole($role);
            $this->actingAs($user)->get('/')->assertOk()->assertSee('Open discrepancies');
            $this->actingAs($user)->get('/reservations')->assertOk()->assertSee('Flagged Person')->assertSee('Unmapped listing');
            $this->actingAs($user)->get("/reservations/{$reservation->id}")->assertOk()->assertSee('Host channel fee')->assertSee('Snapshot history');
            $this->actingAs($user)->get('/discrepancies')->assertOk()->assertSee('Components add up to 1150.00');
            $this->actingAs($user)->get('/sync')->assertOk()->assertSee('Recent runs')->assertDontSee('test-secret');
        }

        $this->actingAs($this->userWithRole(Role::ReadOnly))->get('/reservations?breakdown=flagged&status=confirmed&mapping=unmapped&from=2026-10-01&q=Flagged')
            ->assertOk()->assertSee('Flagged Person')->assertDontSee('Test Guest');

        // Raw JSON carries guest contact details: accountant and super admin only.
        $raw = "/reservations/{$reservation->id}/snapshots/{$snapshot->id}";
        $this->actingAs($this->userWithRole(Role::Operations))->get($raw)->assertForbidden();
        $this->actingAs($this->userWithRole(Role::ReadOnly))->get($raw)->assertForbidden();
        $this->actingAs($this->userWithRole(Role::Accountant))->get($raw)->assertOk()->assertJsonPath('guestEmail', 'guest@example.com');

        // Running a sync: writers only.
        $this->actingAs($this->userWithRole(Role::ReadOnly))->post('/sync', ['action' => 'window'])->assertForbidden();
        $this->actingAs($this->userWithRole(Role::ReadOnly))->post("/reservations/{$reservation->id}/sync")->assertForbidden();

        $operations = $this->userWithRole(Role::Operations);
        $this->actingAs($operations)->post('/sync', ['action' => 'test'])->assertSessionHas('status', 'Connected. Hostaway reports 1 listing(s).');
        $this->actingAs($operations)->post('/sync', ['action' => 'window', 'from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $this->assertSame($operations->id, SyncRun::latest('id')->value('started_by'));
        $this->actingAs($operations)->post("/reservations/{$reservation->id}/sync")->assertSessionHas('status', 'No change in Hostaway.');

        // Not connected: a clear message, not a crash.
        config(['hostaway.account_id' => null]);
        app(HostawayClient::class)->forgetToken();
        $this->actingAs($operations)->post('/sync', ['action' => 'listings'])->assertSessionHasErrors('sync');
        $this->actingAs($operations)->get('/sync')->assertSee('not connected yet');
    }

    public function test_discrepancies_need_a_note_to_close_and_are_never_deleted(): void
    {
        $this->remote[1001] = $this->hostawayReservation(1001, ['totalPrice' => 2000, 'airbnbExpectedPayoutAmount' => null]);
        app(HostawaySync::class)->window('2026-10-01', '2026-12-31');

        $discrepancy = Discrepancy::sole();
        $accountant = $this->userWithRole(Role::Accountant);

        $this->actingAs($this->userWithRole(Role::Operations))->put("/discrepancies/{$discrepancy->id}", ['status' => 'investigating'])->assertForbidden();

        $this->actingAs($accountant)->put("/discrepancies/{$discrepancy->id}", ['status' => 'investigating'])->assertSessionHasNoErrors();
        $this->assertSame([DiscrepancyStatus::Investigating, $accountant->id], [$discrepancy->fresh()->status, $discrepancy->fresh()->owner_id]);
        $this->assertTrue($discrepancy->reservation->hasBlockingDiscrepancy());

        foreach (['resolved', 'accepted'] as $status) {
            $this->actingAs($accountant)->put("/discrepancies/{$discrepancy->id}", ['status' => $status])->assertSessionHasErrors('resolution_note');
        }

        $this->actingAs($accountant)->put("/discrepancies/{$discrepancy->id}", ['status' => 'accepted', 'resolution_note' => 'Airbnb adjustment confirmed against the payout report.'])
            ->assertSessionHasNoErrors();

        $discrepancy->refresh();
        $this->assertSame([DiscrepancyStatus::Accepted, $accountant->id], [$discrepancy->status, $discrepancy->resolved_by]);
        $this->assertFalse($discrepancy->reservation->hasBlockingDiscrepancy());
        $this->assertDatabaseHas('audit_logs', ['event' => 'updated', 'auditable_type' => Discrepancy::class, 'user_id' => $accountant->id]);

        // The same problem on a later, different snapshot is raised again rather than hidden by the old acceptance.
        $this->remote[1001]['totalPrice'] = 2100;
        app(HostawaySync::class)->window('2026-10-01', '2026-12-31');
        $this->assertSame(1, Discrepancy::active()->count());
        $this->assertSame(2, Discrepancy::count());

        $this->expectException(LogicException::class);
        $discrepancy->delete();
    }
}
