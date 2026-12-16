<?php

namespace Tests\Feature\Money;

use App\Enums\Role;
use App\Models\Discrepancy;
use App\Models\JournalEntry;
use App\Models\OwnerExpense;
use App\Models\Property;
use App\Models\PropertyStatement;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Documents\ProFormaService;
use App\Services\Statements\OwnerExpenseService;
use App\Services\Statements\PropertyStatementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\Feature\Hostaway\FakesHostaway;
use Tests\TestCase;

class PropertyStatementTest extends TestCase
{
    use BuildsInvoicing, FakesHostaway, RefreshDatabase;

    private User $accountant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-09-25 09:00');
        Storage::fake('local');
        $this->setUpInvoicing();
        $this->accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($this->accountant);
        $this->property = $this->unit();
    }

    private function at(string $dubaiTime): void
    {
        $this->travelTo(CarbonImmutable::parse($dubaiTime, 'Asia/Dubai'));
    }

    private function stay(int $id, string $arrive, string $leave, array $overrides = [], ?array $finance = null): Reservation
    {
        $nights = CarbonImmutable::parse($arrive)->diffInDays(CarbonImmutable::parse($leave));
        $reservation = $this->book($this->property, $id, $overrides + ['arrivalDate' => $arrive, 'departureDate' => $leave, 'nights' => (int) $nights], $finance);
        app(ProFormaService::class)->sync($reservation);

        return $reservation->fresh();
    }

    private function service(): PropertyStatementService
    {
        return app(PropertyStatementService::class);
    }

    /** Owner share for the default booking: 2,000 revenue − 354 OTA − 345.66 management fee. */
    private const OWNER_SHARE = '1300.34';

    public function test_a_stay_crossing_month_end_is_split_pro_rata_by_night_and_the_rest_is_still_to_come(): void
    {
        $this->stay(7001, '2026-10-29', '2026-11-03'); // 3 nights in October, 2 in November

        $october = $this->service()->build($this->property, '2026-10');
        $row = $october['reservations'][0];

        $this->assertSame([0, 3, 2], [$row['nights_before'], $row['nights_in_month'], $row['nights_after']]);
        $this->assertSame('1200.00', $row['month']['revenue']);
        $this->assertSame('2000.00', $row['full']['revenue']);
        $this->assertSame(self::OWNER_SHARE, $row['full']['owner_share']);
        $this->assertSame('780.20', $october['totals']['owner_share']); // 1,300.34 × 3/5, rounded so the parts add back
        $this->assertSame('520.14', $october['future_totals']['owner_share']);
        $this->assertSame(2, $october['future_totals']['nights']);

        $november = $this->service()->build($this->property, '2026-11');
        $this->assertSame('520.14', $november['totals']['owner_share']);
        $this->assertSame([3, 2, 0], [$november['reservations'][0]['nights_before'], $november['reservations'][0]['nights_in_month'], $november['reservations'][0]['nights_after']]);
        $this->assertSame(self::OWNER_SHARE, number_format((float) $october['totals']['owner_share'] + (float) $november['totals']['owner_share'], 2, '.', ''));
    }

    public function test_every_reservation_is_listed_including_cancellations_and_future_bookings(): void
    {
        $this->stay(7002, '2026-10-05', '2026-10-09');
        $this->stay(7003, '2026-10-12', '2026-10-15', ['status' => 'cancelled', 'cancellationDate' => '2026-10-01', 'totalPrice' => 0], []);
        $this->stay(7004, '2026-12-10', '2026-12-14'); // booked in September, stays in December

        $s = $this->service()->build($this->property, '2026-10');

        $this->assertSame([7002, 7003], array_column($s['reservations'], 'hostaway_reservation_id'));
        $cancelled = $s['reservations'][1];
        $this->assertFalse($cancelled['counts']);
        $this->assertSame('0.00', $cancelled['month']['owner_share']);
        $this->assertSame(1, $s['kpis']['cancelled']);
        $this->assertSame(4, $s['kpis']['nights_sold']);
        $this->assertSame(self::OWNER_SHARE, $s['totals']['owner_share']);

        $this->assertSame([7004], array_column($s['future'], 'hostaway_reservation_id'));
        $this->assertSame('Booked, stay starts later', $s['future'][0]['basis']);
        $this->assertSame(self::OWNER_SHARE, $s['future_totals']['owner_share']);
        $this->assertSame([], $s['expenses']);
        $this->assertSame($this->property->landlord->code, $s['landlord']['code']);
    }

    public function test_month_end_run_re_pulls_hostaway_picks_up_changes_and_finalises_when_clean(): void
    {
        $this->fakeHostaway();
        $reservation = $this->stay(7005, '2026-10-05', '2026-10-09');

        // Hostaway has since changed the booking: one more night of revenue. The re-pull must bring it in.
        $payload = $reservation->latestSnapshot->data();
        $payload['financeField'][0]['total'] = 2400;
        $payload['totalPrice'] = 2760;
        $this->remote = [7005 => $payload];

        $this->at('2026-11-01 05:00');
        $statement = $this->service()->generate($this->property, '2026-10');

        $this->assertTrue($statement->reconciliation['pulled']);
        $this->assertSame(1, $statement->reconciliation['counts']['updated']);
        $this->assertSame('2400.00', $reservation->fresh()->lines->firstWhere('code.value', 'accommodation')->amount);
        $this->assertSame(0, $statement->differences, json_encode($statement->reconciliation['differences']));
        $this->assertSame(PropertyStatement::FINAL, $statement->status);
        $this->assertSame('scheduler', $statement->finalised_source);
        Storage::disk('documents')->assertExists($statement->pdf_path);
        $this->assertSame('2400.00', $statement->data()['totals']['revenue']);

        // A final statement is left alone by the next run.
        $this->assertSame($statement->content_hash, $this->service()->generate($this->property, '2026-10')->content_hash);
    }

    public function test_a_reservation_hostaway_no_longer_knows_is_flagged_and_the_statement_waits(): void
    {
        $this->fakeHostaway();
        $this->stay(7006, '2026-10-05', '2026-10-09');
        $this->remote = [];

        $this->at('2026-11-01 05:00');
        $statement = $this->service()->generate($this->property, '2026-10');

        $this->assertSame(PropertyStatement::DRAFT, $statement->status);
        $this->assertSame(1, $statement->differences);
        $this->assertSame([7006], $statement->reconciliation['missing_in_hostaway']);
        $this->assertDatabaseHas('discrepancies', ['type' => 'property_statement_difference', 'subject' => 'PS-P'.sprintf('%04d', $this->property->id).'-2026-10:missing:7006']);

        // Back in Hostaway: the difference closes itself at the next re-pull and the statement finalises.
        $this->remote = [7006 => Reservation::where('hostaway_reservation_id', 7006)->first()->latestSnapshot->data()];
        $statement = $this->service()->generate($this->property, '2026-10');
        $this->assertSame(PropertyStatement::FINAL, $statement->status);
        $this->assertSame(0, Discrepancy::active()->where('type', 'property_statement_difference')->count());
    }

    public function test_without_hostaway_it_stays_a_draft_and_cannot_be_finalised_before_month_end(): void
    {
        $this->stay(7007, '2026-10-05', '2026-10-09');

        $this->at('2026-10-20 10:00');
        $statement = $this->service()->generate($this->property, '2026-10');
        $this->assertSame(PropertyStatement::DRAFT, $statement->status);
        $this->assertSame('Hostaway is not configured.', $statement->reconciliation['pull_error']);

        try {
            $this->service()->finalise($statement, $this->accountant);
            $this->fail('Finalised before the month ended.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('month has ended', $e->getMessage());
        }

        $this->at('2026-11-02 10:00');
        $final = $this->service()->finalise($statement, $this->accountant);
        $this->assertSame(PropertyStatement::FINAL, $final->status);
        $this->assertSame(self::OWNER_SHARE, $final->owner_share);

        $reopened = $this->service()->reopen($final, 'Late change from Airbnb');
        $this->assertSame(PropertyStatement::DRAFT, $reopened->status);
    }

    public function test_backfill_command_generates_each_month_and_screens_show_them_linked_to_the_owner(): void
    {
        $this->property->update(['status' => 'active']);
        $this->stay(7008, '2026-10-30', '2026-11-02');

        $this->at('2026-12-16 10:00');
        $this->artisan('statements:properties', ['--from' => '2026-10', '--to' => '2026-11', '--no-pull' => true])->assertSuccessful();

        $this->assertSame(['2026-10', '2026-11'], PropertyStatement::orderBy('period')->pluck('period')->all());

        $landlord = $this->property->landlord;
        $this->get(route('property-statements.index', ['period' => '2026-10']))->assertOk()->assertSee($this->property->official_name)->assertSee($landlord->code);
        $this->get(route('property-statements.show', [$this->property, '2026-10']))->assertOk()->assertSee('7008')->assertSee('Still to come')->assertSee('pro rata 2/3');
        $this->get(route('landlords.show', $landlord))->assertOk()->assertSee('Monthly property statements')->assertSee('Oct 2026');
        $this->get(route('statements.show', [$landlord, '2026-10']))->assertOk()->assertSee(route('property-statements.show', [$this->property, '2026-10']), false);

        $statement = PropertyStatement::where('period', '2026-10')->first();
        $this->post(route('property-statements.finalise', $statement))->assertRedirect();
        $this->get(route('property-statements.pdf', $statement))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_owner_expenses_from_hostaway_and_entered_here_go_on_the_statement_only(): void
    {
        $this->fakeHostaway();
        $reservation = $this->stay(7009, '2026-10-05', '2026-10-09');
        $this->remote = [7009 => $reservation->latestSnapshot->data()];
        $listing = $this->property->listings()->first()->hostaway_listing_id;
        $this->hostawayExpenses = [
            ['id' => 901, 'listingMapId' => $listing, 'expenseDate' => '2026-10-12', 'concept' => 'AC repair', 'amount' => -450, 'categoriesNames' => ['Maintenance']],
            ['id' => 902, 'listingMapId' => $listing, 'expenseDate' => '2026-10-20', 'concept' => 'DEWA October', 'amount' => -380.5],
            ['id' => 903, 'listingMapId' => $listing, 'expenseDate' => '2026-10-21', 'concept' => 'Internal only', 'amount' => -99, 'isHidden' => true],
            ['id' => 904, 'listingMapId' => $listing, 'expenseDate' => '2026-11-02', 'concept' => 'Next month', 'amount' => -10],
        ];
        $journalsBefore = JournalEntry::count();

        $this->at('2026-11-01 05:00');
        $statement = $this->service()->generate($this->property, '2026-10');

        $this->assertSame(['fetched' => 4, 'created' => 3, 'updated' => 0, 'unchanged' => 0, 'skipped' => 1], $statement->reconciliation['expenses']);
        $data = $statement->data();
        $this->assertSame(['AC repair', 'DEWA October'], array_column($data['expenses'], 'concept'));
        $this->assertSame('-830.50', $data['expenses_total']);
        $this->assertSame('469.84', $data['net_to_owner']); // 1,300.34 − 830.50
        $this->assertSame(self::OWNER_SHARE, $data['totals']['owner_share']);
        $this->assertSame($journalsBefore, JournalEntry::count(), 'Owner expenses must not post to the ledger.');

        // Entered by hand, and excluded with a reason, on the Owner expenses tab.
        $this->post(route('owner-expenses.store'), ['property_id' => $this->property->id, 'expense_date' => '2026-11-05', 'kind' => 'extra', 'amount' => '200', 'concept' => 'Linen refund'])->assertRedirect();
        $ac = OwnerExpense::where('hostaway_expense_id', 901)->first();
        $this->post(route('owner-expenses.exclude', $ac), ['exclude' => 1])->assertSessionHasErrors('reason');
        $this->post(route('owner-expenses.exclude', $ac), ['exclude' => 1, 'reason' => 'Charged to the guest'])->assertRedirect();

        $november = $this->service()->build($this->property, '2026-11');
        $this->assertSame('200.00', $november['expenses_total']);
        $this->get(route('owner-expenses.index', ['month' => '2026-10']))->assertOk()->assertSee('DEWA October')->assertSee('Charged to the guest');
        $this->get(route('property-statements.show', [$this->property, '2026-10']))->assertOk()->assertSee('Net to owner')->assertSee('DEWA October');

        // A full pull adds only the November one the October run left out; the rest are unchanged.
        $pull = app(OwnerExpenseService::class)->pull();
        $this->assertSame([1, 0, 3], [$pull['created'], $pull['updated'], $pull['unchanged']]);
    }

    public function test_read_only_users_can_see_but_not_generate(): void
    {
        $this->actingAs($this->userWithRole(Role::ReadOnly));

        $this->get(route('property-statements.index', ['period' => '2026-10']))->assertOk();
        $this->post(route('property-statements.generate', [$this->property, '2026-10']))->assertForbidden();
    }
}
