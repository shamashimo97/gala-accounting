<?php

namespace Tests\Feature\Money;

use App\Enums\Role;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\LandlordBankChange;
use App\Models\Payout;
use App\Models\PeriodLock;
use App\Models\Reservation;
use App\Models\Statement;
use App\Models\User;
use App\Services\Documents\ProFormaService;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\MoneyMovements;
use App\Services\MasterData\LandlordService;
use App\Services\PeriodLocks;
use App\Services\Statements\PayoutService;
use App\Services\Statements\StatementService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;

class StatementPayoutTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-10-01 09:00');
        Storage::fake('local');
        $this->setUpInvoicing();
        $this->accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($this->accountant);
    }

    private function at(string $dubaiTime): void
    {
        $this->travelTo(CarbonImmutable::parse($dubaiTime, 'Asia/Dubai'));
    }

    /** A landlord with one property, payout bank details on file, and one stay that has reached its date of supply. */
    private function stay(int $id = 5001, bool $registered = false, ?Landlord $landlord = null, string $arrive = '2026-10-05', string $leave = '2026-10-09'): Reservation
    {
        $property = $this->unit($registered, landlord: $landlord);
        $property->landlord->update(['bank_name' => 'Emirates NBD', 'bank_account_name' => $property->landlord->legal_name, 'bank_iban' => 'AE070331234567890123456']);

        $reservation = $this->book($property, $id, ['arrivalDate' => $arrive, 'departureDate' => $leave]);
        $this->at($arrive.' 02:30');
        app(ProFormaService::class)->sync($reservation);

        return $reservation->fresh();
    }

    private function proof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('transfer.pdf', '%PDF-1.4 proof '.uniqid());
    }

    private function pay(Landlord $landlord, string $amount, ?string $on = null, array $extra = [], bool $proof = true): Payout
    {
        return app(PayoutService::class)->record($landlord, $extra + ['amount' => $amount, 'paid_on' => $on ?? now('Asia/Dubai')->toDateString(), 'bank_reference' => 'TRF-'.uniqid()], $proof ? $this->proof() : null);
    }

    private function held(Landlord $landlord): string
    {
        return Money::decimal(app(LedgerReports::class)->clientMoney($landlord));
    }

    private function assertRefused(callable $attempt, string $contains): void
    {
        try {
            $attempt();
            $this->fail("Allowed, expected a refusal containing: {$contains}");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, implode(' ', array_merge(...array_values($e->errors()))));
        }
    }

    // ---- Statements --------------------------------------------------------------------------

    public function test_the_worked_example_statement_shows_every_column_and_points_at_the_right_document(): void
    {
        $reservation = $this->stay();
        $landlord = $reservation->property()->landlord;
        $statements = app(StatementService::class);

        // Before conversion the stay is on a pro forma, and the statement says so.
        $row = $statements->build($landlord, '2026-10')['properties'][0]['reservations'][0];
        $this->assertFalse($row['invoiced']);
        $this->assertSame($this->proForma($reservation)->serial, $row['guest_document']);
        $this->assertSame('2006.00', $row['owner_share']);

        $this->at('2026-10-19 03:00');
        $this->convert();
        $s = $statements->build($landlord, '2026-10');
        $row = $s['properties'][0]['reservations'][0];

        $this->assertTrue($row['invoiced']);
        $this->assertSame($this->invoice($reservation)->serial, $row['guest_document']);
        $this->assertSame($this->invoice($reservation, 'tax_invoice_fee')->serial, $row['fee_document']);
        $this->assertSame(
            ['revenue' => '2300.00', 'vat_collected' => '0.00', 'govt_fees_collected' => '60.00', 'ota_charges' => '354.00', 'management_fee' => '329.20',
                'management_fee_vat' => '16.46', 'cleaning' => '300.00', 'govt_fees_transferred' => '60.00', 'owner_share' => '1300.34'],
            array_intersect_key($row, $s['totals']),
        );
        $this->assertSame(['0.00', '1300.34', '0.00', '1300.34'], [$s['opening'], $s['totals']['owner_share'], $s['paid_out'], $s['closing']]);

        // Only reservations, OTA charges, government fees, the management fee and the owner's share: no expense columns.
        $this->assertSame(['revenue', 'vat_collected', 'govt_fees_collected', 'ota_charges', 'management_fee', 'management_fee_vat', 'cleaning', 'govt_fees_transferred', 'owner_share'], array_keys($s['totals']));
    }

    public function test_statement_equals_ledger_and_payouts_plus_closing_for_every_landlord_month(): void
    {
        $first = $this->stay(5001);
        $one = $first->property()->landlord;
        $two = $this->stay(5002, registered: true)->property()->landlord;

        $this->at('2026-10-19 03:00');
        $this->convert();
        $this->at('2026-10-25 11:00');
        $this->pay($one, '1000.00');

        $this->at('2026-11-01 09:00');
        $this->stay(5003, landlord: $one, arrive: '2026-11-10', leave: '2026-11-14');
        $this->stay(5004, landlord: $two, arrive: '2026-11-20', leave: '2026-11-23'); // still on a pro forma at month end
        $this->at('2026-11-24 03:00');
        $this->convert();
        $this->at('2026-11-28 10:00');
        $this->pay($two, '500.00');
        $this->at('2026-12-11 10:00');

        $reports = app(LedgerReports::class);
        $statements = app(StatementService::class);
        $fils = fn (string $v) => Money::fils($v);

        foreach ([$one, $two] as $landlord) {
            $previousClosing = '0.00';

            foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $period) {
                $s = $statements->build($landlord, $period);
                $monthEnd = CarbonImmutable::parse($period.'-01')->endOfMonth()->toDateString();
                $label = "{$landlord->code} {$period}";

                // Opening carries forward; opening + owner share + adjustments − payouts = closing.
                $this->assertSame($previousClosing, $s['opening'], $label);
                $this->assertSame($fils($s['closing']), $fils($s['opening']) + $fils($s['totals']['owner_share']) + $fils($s['adjustments_total']) - $fils($s['paid_out']), $label);

                // The statement is the landlord's sub-ledger, and that mirrors Gala's client money.
                $this->assertSame($fils($s['closing']), $reports->dueFromGala($landlord, $monthEnd), $label);
                $this->assertSame($fils($s['closing']), $reports->clientMoney($landlord, $monthEnd), $label);

                // Each line adds up, and the lines add up to the total.
                $sum = 0;
                foreach ($s['properties'] as $group) {
                    foreach ($group['reservations'] as $r) {
                        $this->assertSame($fils($r['owner_share']), $fils($r['revenue']) + $fils($r['vat_collected']) + $fils($r['govt_fees_collected']) - $fils($r['ota_charges'])
                            - $fils($r['management_fee']) - $fils($r['management_fee_vat']) - $fils($r['cleaning']) - $fils($r['govt_fees_transferred']), $label);
                        $sum += $fils($r['owner_share']);
                    }
                }
                $this->assertSame($fils($s['totals']['owner_share']), $sum, $label);
                $previousClosing = $s['closing'];
            }
        }

        $this->assertSame(['0.00', '300.34', '1600.68', '1600.68'], array_map(fn ($p) => $statements->build($one, $p)['closing'], ['2026-09', '2026-10', '2026-11', '2026-12']));
        $this->assertSame('1000.00', $statements->build($one, '2026-10')['paid_out']);
        $this->assertSame('500.00', $statements->build($two, '2026-11')['paid_out']);
        $this->assertFalse(collect($statements->build($two, '2026-11')['properties'][0]['reservations'])->firstWhere('hostaway_reservation_id', 5004)['invoiced']);
        $this->assertSame([], $reports->integrityProblems());
    }

    public function test_a_statement_goes_draft_final_locked_and_locking_closes_the_landlord_month(): void
    {
        $landlord = $this->stay()->property()->landlord;
        $this->at('2026-10-19 03:00');
        $this->convert();
        $statements = app(StatementService::class);

        // Not before the month has ended.
        $statement = $statements->open($landlord, '2026-10');
        $this->assertSame('draft', $statement->status);
        $this->assertSame("ST-{$landlord->code}-2026-10", $statement->number);
        $this->assertRefused(fn () => $statements->finalise($statement, $this->accountant), 'once its month has ended');

        $this->at('2026-11-03 10:00');
        $statement = $statements->finalise($statement, $this->accountant);
        $this->assertSame('final', $statement->status);
        $this->assertSame('1300.34', $statement->closing);
        $this->assertSame(64, strlen($statement->content_hash));
        Storage::disk('documents')->assertExists($statement->pdf_path);
        $this->assertStringStartsWith('%PDF', Storage::disk('documents')->get($statement->pdf_path));
        $this->assertSame(['gala', 'landlord'], JournalEntry::where('stage', 'S7')->orderBy('book')->pluck('book')->all());
        $this->assertSame(['memo'], JournalEntry::where('stage', 'S7')->pluck('kind')->unique()->all());
        $this->assertTrue($statements->matchesLedger($statement));

        // A late posting into the month: the final statement no longer matches, so it cannot be locked as it is.
        $this->pay($landlord, '300.00', '2026-10-30');
        $this->assertFalse($statements->matchesLedger($statement));
        $this->assertRefused(fn () => $statements->lock($statement, $this->accountant), 'has changed since');
        $this->assertRefused(fn () => $statements->reopen($statement, ' '), 'Say why');

        $statement = $statements->finalise($statements->reopen($statement, 'Payout of 30 Oct was recorded late'), $this->accountant);
        $this->assertSame(['1000.34', '300.00'], [$statement->closing, $statement->paid_out]);

        $statement = $statements->lock($statement, $this->accountant);
        $this->assertSame('locked', $statement->status);
        $this->assertTrue(app(PeriodLocks::class)->isLocked('2026-10-15', PeriodLock::ENTITY_LANDLORD, $landlord->id));
        $this->assertFalse(app(PeriodLocks::class)->isLocked('2026-10-15')); // Gala's own month is a separate lock

        // Nothing more goes into that landlord-month, and a locked statement does not reopen.
        $this->assertRefused(fn () => $this->pay($landlord, '10.00', '2026-10-31'), 'locked');
        $this->assertRefused(fn () => $statements->reopen($statement, 'Change of mind'), 'locked');
        $this->assertSame('1000.34', $this->held($landlord));
        $this->assertSame($statement->payload, Statement::find($statement->id)->payload);
        $this->assertSame('1000.34', $statements->build($landlord, '2026-11')['opening']);
    }

    // ---- Payouts -----------------------------------------------------------------------------

    public function test_a_payout_needs_proof_and_cannot_exceed_what_is_payable(): void
    {
        $landlord = $this->stay()->property()->landlord;
        $this->at('2026-10-06 10:00');

        // Held 2,006.00; the stay is not invoiced yet, so fee 345.66 + cleaning 300 + government fees 60 are kept back.
        $position = app(StatementService::class)->position($landlord);
        $this->assertSame(['2006.00', '705.66', '1300.34'], [$position['held'], $position['hold_back'], $position['payable']]);
        $this->assertSame(['345.66', '300.00', '60.00'], [$position['items'][0]['management_fee'], $position['items'][0]['cleaning'], $position['items'][0]['govt_fees']]);

        $this->assertRefused(fn () => $this->pay($landlord, '1300.34', proof: false), 'Attach the proof of transfer');
        $this->assertRefused(fn () => $this->pay($landlord, '1300.35'), 'Only a super admin can override');
        $this->assertRefused(fn () => $this->pay($landlord, '1300.35', extra: ['override_reason' => 'Because']), 'Only a super admin can override'); // an accountant's reason is not enough
        $this->assertRefused(fn () => $this->pay($landlord, '0'), 'more than zero');
        $this->assertRefused(fn () => $this->pay($landlord, '10.00', '2026-10-07'), 'future');
        $this->assertSame(0, Payout::count());

        $payout = $this->pay($landlord, '1300.34');
        $this->assertSame(['PO-000001', 'recorded', '1300.34', '1300.34', null], [$payout->ref, $payout->status, $payout->amount, $payout->payable_before, $payout->override_reason]);
        $this->assertCount(1, $payout->attachments);
        $this->assertSame($this->accountant->id, $payout->recorded_by);
        $this->assertSame(['gala', 'landlord'], JournalEntry::where('pair_id', $payout->pair_id)->orderBy('book')->pluck('book')->all());
        $this->assertSame('705.66', $this->held($landlord));
        $this->assertSame('0.00', app(StatementService::class)->position($landlord)['payable']);

        // A super admin may go over, but only with a reason, and it is kept on the payout.
        $this->actingAs($this->userWithRole(Role::SuperAdmin));
        $this->assertRefused(fn () => $this->pay($landlord, '100.00'), 'Only a super admin can override');
        $over = $this->pay($landlord, '100.00', extra: ['override_reason' => 'Advance agreed with the landlord by phone, 6 Oct']);
        $this->assertSame(['Advance agreed with the landlord by phone, 6 Oct', '0.00'], [$over->override_reason, $over->payable_before]);
        $this->assertSame('605.66', $this->held($landlord));

        // Reversing puts the money back; the payout row stays.
        $this->assertRefused(fn () => app(PayoutService::class)->reverse($over, ''), 'Say why');
        app(PayoutService::class)->reverse($over, 'Transfer bounced');
        $this->assertSame('reversed', $over->fresh()->status);
        $this->assertSame('705.66', $this->held($landlord));
        $this->assertRefused(fn () => app(PayoutService::class)->reverse($over, 'Again'), 'already reversed');
        $this->assertTrue(app(LedgerReports::class)->mirror($landlord)['ok']);
        $this->assertSame([], app(LedgerReports::class)->integrityProblems());
    }

    public function test_changed_bank_details_wait_for_a_second_person_and_hold_payouts_meanwhile(): void
    {
        $landlord = $this->stay()->property()->landlord;
        $this->at('2026-10-06 10:00');

        app(LandlordService::class)->save(['bank_iban' => 'AE46 0260 0010 1234 5678 901', 'bank_name' => 'Emirates NBD'], $landlord);

        // The landlord's record is untouched; the new number is parked.
        $this->assertSame('AE070331234567890123456', $landlord->fresh()->bank_iban);
        $change = LandlordBankChange::sole();
        $this->assertSame(['pending', 'AE460260001012345678901', $this->accountant->id], [$change->status, $change->bank_iban, $change->requested_by]);
        $this->assertRefused(fn () => $this->pay($landlord, '100.00'), 'waiting for approval');

        // Whoever entered it cannot approve it, in the service or on screen.
        $this->assertRefused(fn () => app(LandlordService::class)->decideBankChange($change, $this->accountant, true), 'second person');
        $this->get(route('landlords.show', $landlord))->assertOk()->assertSee('waiting for approval')->assertSee('A second person has to approve')->assertDontSee('Approve new bank details');
        $this->post(route('landlords.bank-change', $change), ['decision' => 'approve'])->assertSessionHasErrors();
        $this->assertSame('AE070331234567890123456', $landlord->fresh()->bank_iban);

        // Operations staff cannot approve at all.
        $this->actingAs($this->userWithRole(Role::Operations));
        $this->post(route('landlords.bank-change', $change), ['decision' => 'approve'])->assertForbidden();

        $second = $this->userWithRole(Role::SuperAdmin);
        $this->actingAs($second);
        $this->get(route('landlords.show', $landlord))->assertOk()->assertSee('Approve new bank details');
        $this->post(route('landlords.bank-change', $change), ['decision' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSame('AE460260001012345678901', $landlord->fresh()->bank_iban);
        $this->assertSame(['approved', $second->id], [$change->fresh()->status, $change->fresh()->decided_by]);
        $this->assertSame('recorded', $this->pay($landlord->fresh(), '100.00')->status);

        // Unchanged details are not parked again; a rejected change leaves the record alone.
        app(LandlordService::class)->save(['bank_iban' => 'AE460260001012345678901', 'notes' => 'Prefers email'], $landlord->fresh());
        $this->assertSame(0, LandlordBankChange::where('status', 'pending')->count());
        app(LandlordService::class)->save(['bank_iban' => 'AE210610012345678901234'], $landlord->fresh());
        app(LandlordService::class)->decideBankChange(LandlordBankChange::where('status', 'pending')->sole(), $this->accountant, false, 'Not confirmed by the landlord');
        $this->assertSame('AE460260001012345678901', $landlord->fresh()->bank_iban);

        // No bank details at all: nothing can be paid.
        $landlord->update(['bank_iban' => null]);
        $this->assertRefused(fn () => $this->pay($landlord->fresh(), '10.00'), 'no payout bank details');
    }

    // ---- Bank movements ----------------------------------------------------------------------

    public function test_a_channel_payout_is_recorded_once_and_government_fees_cannot_be_overpaid(): void
    {
        $reservation = $this->stay();
        $money = app(MoneyMovements::class);
        $this->at('2026-10-08 10:00');

        $money->channelPayoutReceived($reservation, 200600, '2026-10-08', 'ABNB-771');
        $this->assertRefused(fn () => $money->channelPayoutReceived($reservation, 200600, '2026-10-08', 'ABNB-771'), 'already');

        // Nothing is owed to the authority until the fees are transferred at conversion.
        $this->assertRefused(fn () => $money->govtFeesRemitted(6000, '2026-10-08', 'DTCM-1'), 'more than');
        $this->at('2026-10-19 03:00');
        $this->convert();
        $this->assertRefused(fn () => $money->govtFeesRemitted(6001, '2026-10-19', 'DTCM-1'), 'more than');
        $this->assertRefused(fn () => $money->govtFeesRemitted(0, '2026-10-19', 'DTCM-1'), 'more than zero');
        $money->govtFeesRemitted(6000, '2026-10-19', 'DTCM-1');

        $reports = app(LedgerReports::class);
        $this->assertSame(0, $reports->balance('gala', '2100'));
        $this->assertSame(0, $reports->balance('gala', '1100'));
        $this->assertSame(200600 - 6000, $reports->balance('gala', '1000'));
        $this->assertSame([], $reports->integrityProblems());
    }

    // ---- Screens -----------------------------------------------------------------------------

    public function test_statements_and_payouts_work_through_the_screens_with_the_right_roles(): void
    {
        $reservation = $this->stay();
        $landlord = $reservation->property()->landlord;
        $this->at('2026-10-06 10:00');

        $this->get(route('statements.index', ['period' => '2026-10']))->assertOk()->assertSee($landlord->code)->assertSee('2,006.00')->assertSee('has not ended yet');
        $this->get(route('statements.show', [$landlord, '2026-10']))->assertOk()->assertSee('Pro forma, not yet a tax invoice')->assertSee('1,300.34')->assertDontSee('Finalise statement');
        $this->get(route('reservations.show', $reservation))->assertOk()->assertSee('Channel payout received');
        $this->post(route('reservations.channel-payout', $reservation), ['amount' => '2006.00', 'date' => '2026-10-06', 'bank_reference' => 'ABNB-1'])->assertSessionHas('status');
        $this->get(route('reservations.show', $reservation))->assertOk()->assertDontSee('cp_amount');

        $this->get(route('payouts.create', $landlord))->assertOk()->assertSee('AE070331234567890123456')->assertSee('1,300.34')->assertDontSee('Override reason');
        $this->post(route('payouts.store', $landlord), ['amount' => '1300.34', 'paid_on' => '2026-10-06', 'bank_reference' => 'TRF-55'])->assertSessionHasErrors('proof');
        $this->post(route('payouts.store', $landlord), ['amount' => '1300.34', 'paid_on' => '2026-10-06', 'bank_reference' => 'TRF-55', 'proof' => $this->proof()])
            ->assertRedirect(route('payouts.index'))->assertSessionHas('status');
        $this->get(route('payouts.index'))->assertOk()->assertSee('PO-000001')->assertSee('TRF-55')->assertSee('transfer.pdf');

        $this->at('2026-10-19 03:00');
        $this->convert();
        $this->at('2026-11-02 10:00');
        $statement = Statement::sole();
        $this->get(route('statements.show', [$landlord, '2026-10']))->assertOk()->assertSee('Finalise statement')->assertSee($this->invoice($reservation)->serial);
        $this->get(route('statements.pdf', $statement))->assertNotFound(); // no PDF until it is final
        $this->post(route('statements.finalise', $statement))->assertSessionHas('status');
        $this->assertSame('application/pdf', $this->get(route('statements.pdf', $statement))->assertOk()->headers->get('content-type'));
        $this->post(route('statements.lock', $statement))->assertSessionHas('status');
        $this->get(route('statements.show', [$landlord, '2026-10']))->assertOk()->assertSee('Locked on');

        // A posting into a locked month comes back to the form with the reason, not as an error page.
        $this->post(route('bank.govt-fees'), ['amount' => '60.00', 'date' => '2026-10-20', 'bank_reference' => 'DTCM-9'])->assertSessionHasNoErrors();
        app(PeriodLocks::class)->lock('2026-10', $this->userWithRole(Role::SuperAdmin), 'Month closed');
        $this->from(route('payouts.index'))->post(route('bank.govt-fees'), ['amount' => '1.00', 'date' => '2026-10-21', 'bank_reference' => 'DTCM-10'])
            ->assertRedirect(route('payouts.index'))->assertSessionHasErrors();

        foreach ([Role::ReadOnly, Role::Operations] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(route('statements.index', ['period' => '2026-10']))->assertOk();
            $this->get(route('payouts.index'))->assertOk()->assertDontSee('>Record payout</a>', false);
            $this->get(route('payouts.create', $landlord))->assertForbidden();
            $this->post(route('payouts.store', $landlord), ['amount' => '1.00'])->assertForbidden();
            $this->post(route('statements.reopen', $statement), ['reason' => 'x'])->assertForbidden();
            $this->post(route('bank.govt-fees'), ['amount' => '1.00'])->assertForbidden();
            $this->post(route('reservations.channel-payout', $reservation), ['amount' => '1.00'])->assertForbidden();
        }

        // The override field is offered to a super admin only.
        $this->actingAs($this->userWithRole(Role::SuperAdmin));
        $this->get(route('payouts.create', $landlord))->assertOk()->assertSee('Override reason');
    }
}
