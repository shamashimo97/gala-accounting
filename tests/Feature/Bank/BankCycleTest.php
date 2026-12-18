<?php

namespace Tests\Feature\Bank;

use App\Models\AuditLog;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\JournalEntry;
use App\Models\Reservation;
use App\Services\Bank\BankMatching;
use App\Services\Ledger\LedgerReports;
use App\Services\PeriodLocks;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BankCycleTest extends TestCase
{
    use BuildsBank, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
    }

    private function refuses(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail("Expected a refusal containing \"{$message}\".");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, collect($e->errors())->flatten()->implode(' '));
        }
    }

    private function check(BankCycle $cycle, string $key): array
    {
        return collect($this->cycles()->report($cycle->fresh())['checks'])->firstWhere('key', $key);
    }

    public function test_a_cycle_cannot_be_locked_with_unexplained_lines_or_anything_left_in_suspense(): void
    {
        $this->stay(9001);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'AIRBNB HM9001', 'TT1', '2006.00'], ['2026-10-09', 'CASH DEPOSIT', 'CD-1', '500.00']]);
        $cycle = $this->cycle($this->client, '2026-10', 1);

        // [RULE] Every line matched or explained.
        $this->refuses(fn () => $this->cycles()->lock($cycle, $this->accountant), 'cannot be locked');
        $this->assertFalse($this->check($cycle, 'matched')['ok']);

        $this->matching()->confirm($this->line($this->client, '2006.00'), null, $this->accountant);
        $deposit = $this->line($this->client, '500.00');
        $this->matching()->confirm($deposit, ['explanations' => [['category' => 'suspense', 'note' => 'Unknown cash deposit, asking the bank']]], $this->accountant);

        // [RULE] Suspense is allowed while the cycle is open, never in a locked one.
        $this->assertSame(['-500.00', 'SUSP'], [$this->gl('1900'), JournalEntry::where('stage', 'SUSP')->sole()->stage]);
        $this->assertSame([true, false], [$this->check($cycle, 'matched')['ok'], $this->check($cycle, 'suspense')['ok']]);
        $this->assertSame(BankCycle::REVIEW, $cycle->fresh()->status);
        $this->refuses(fn () => $this->cycles()->lock($cycle->fresh(), $this->accountant), 'suspense');

        // Cleared: the deposit was the landlord topping up their account.
        $this->matching()->unmatch($deposit, 'The bank confirmed the sender', $this->accountant);
        $landlord = Reservation::where('hostaway_reservation_id', 9001)->sole()->property()->landlord;
        $this->matching()->confirm($deposit->fresh(), ['explanations' => [['category' => 'owner_contribution', 'landlord_id' => $landlord->id, 'note' => 'Top-up for maintenance']]], $this->accountant);

        $this->assertSame('0.00', $this->gl('1900'));
        $this->assertTrue($this->check($cycle, 'mirror')['ok']); // Gala's Client Money = the landlord's Due from Gala Guests
        $locked = $this->cycles()->lock($cycle->fresh(), $this->accountant);
        $this->assertSame([BankCycle::LOCKED, $this->accountant->id], [$locked->status, $locked->locked_by]);
    }

    public function test_a_month_of_three_cycles_is_uploaded_matched_reconciled_to_zero_and_locked_in_order(): void
    {
        $this->stay(9001);
        $this->stay(9002, arrive: '2026-10-14', leave: '2026-10-18');
        $this->stay(9003, arrive: '2026-10-24', leave: '2026-10-28');

        $statements = [
            1 => ['2026-10-11 09:00', '0.00', [['2026-10-07', 'AIRBNB HM9001', 'TT1', '2006.00']]],
            2 => ['2026-10-21 09:00', '2006.00', [['2026-10-16', 'AIRBNB HM9002', 'TT2', '2006.00']]],
            3 => ['2026-11-01 09:00', '4012.00', [['2026-10-26', 'AIRBNB HM9003', 'TT3', '2006.00'], ['2026-10-31', 'ACCOUNT MAINTENANCE FEE', '', '-10.00']]],
        ];

        foreach ($statements as $number => [$when, $opening, $lines]) {
            $this->at($when);
            $this->upload($this->client, $opening, $lines, "client-c{$number}.csv");
            $this->matching()->confirmMany(BankLine::where('status', 'suggested')->get(), $this->accountant);
        }
        $this->matching()->confirm($this->line($this->client, '-10.00'), ['explanations' => [['category' => 'bank_charges', 'note' => 'Maintenance fee']]], $this->accountant);

        // [RULE] A cycle is locked only after the one before it.
        $this->refuses(fn () => $this->cycles()->lock($this->cycle($this->client, '2026-10', 2), $this->accountant), 'cannot be locked');
        $this->assertFalse($this->check($this->cycle($this->client, '2026-10', 2), 'previous')['ok']);

        // [RULE] The month cannot be locked until every cycle of every account is.
        $this->refuses(fn () => app(PeriodLocks::class)->lock('2026-10', $this->owner), 'bank cycles are not locked yet');

        foreach ([1, 2, 3] as $number) {
            $cycle = $this->cycle($this->client, '2026-10', $number);
            $report = $this->cycles()->report($cycle);
            $this->assertTrue($report['ok'], json_encode(collect($report['checks'])->where('ok', false)->values()));
            $this->cycles()->lock($cycle, $this->accountant);
        }

        // Opening = prior closing, closing = statement closing, bank = ledger to the fil.
        $third = $this->cycle($this->client, '2026-10', 3);
        $figures = $this->cycles()->report($third)['figures'];
        $this->assertSame([401200, 600800, 600800], [$figures['opening'], $figures['closing'], $figures['statement_closing']]);
        $this->assertSame('6008.00', $this->gl('1000'));

        // The operating account had no movement, but its cycles still have to be closed: a person confirms there was no movement.
        $this->refuses(fn () => app(PeriodLocks::class)->lock('2026-10', $this->owner), 'ENBD Operating');
        $this->refuses(fn () => $this->cycles()->confirmNoMovement($this->cycle($this->operating, '2026-10', 1), '9000.00', $this->accountant), 'has to equal the balance brought forward');
        foreach ([1, 2, 3] as $number) {
            $cycle = $this->cycles()->confirmNoMovement($this->cycle($this->operating, '2026-10', $number), '10000.00', $this->accountant);
            $this->cycles()->lock($cycle, $this->accountant);
        }

        app(PeriodLocks::class)->lock('2026-10', $this->owner);
        $this->assertTrue(app(PeriodLocks::class)->isLocked('2026-10-15'));
        $this->assertSame(6, AuditLog::where('event', 'bank_cycle.locked')->count());
    }

    public function test_a_locked_cycle_is_read_only_and_only_the_owner_unlocks_it_with_a_reason(): void
    {
        $this->stay(9001);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'AIRBNB HM9001', 'TT1', '2006.00']]);
        $line = $this->line($this->client, '2006.00');
        $this->matching()->confirm($line, null, $this->accountant);
        $cycle = $this->cycles()->lock($this->cycle($this->client, '2026-10', 1), $this->accountant);

        // [RULE] Locked means read-only: no unmatching, no new lines.
        $this->refuses(fn () => $this->matching()->unmatch($line, 'Trying', $this->accountant), 'is locked');
        $late = $this->preview($this->client, $this->csv('2006.00', [['2026-10-08', 'LATE LINE', 'L-1', '5.00']], 'late.csv'));
        $this->assertFalse($late->preview['can_commit']);
        $this->assertFalse(collect($late->preview['checks'])->firstWhere('key', 'range')['ok']);

        // [RULE] Unlock = Owner + reason, logged.
        $this->refuses(fn () => $this->cycles()->unlock($cycle, $this->accountant, 'Please'), 'Only the Owner');
        $this->refuses(fn () => $this->cycles()->unlock($cycle, $this->owner, ' '), 'reason is required');

        $unlocked = $this->cycles()->unlock($cycle, $this->owner, 'Bank reissued the statement');
        $this->assertNotSame(BankCycle::LOCKED, $unlocked->status);
        $log = AuditLog::where('event', 'bank_cycle.unlocked')->sole();
        $this->assertSame([$this->owner->id, 'Bank reissued the statement'], [$log->user_id, $log->after['reason'] ?? $log->meta['reason'] ?? null]);

        $this->matching()->unmatch($line->fresh(), 'Open again', $this->accountant);
        $this->assertSame('unmatched', $line->fresh()->status);
    }

    public function test_a_payout_read_off_the_statement_is_recorded_as_a_payout_and_not_expected_again(): void
    {
        $unit = $this->unit();
        $landlord = $unit->landlord;
        $landlord->update(['bank_iban' => null]);
        $this->at('2026-10-30 09:00');
        $this->upload($this->client, '0.00', [['2026-10-15', 'FUND TRANSFER - OWNER RENT PAYMENTS', 'PO-1', '-2500.00']]);
        $line = $this->line($this->client, '-2500.00');

        $this->matching()->confirm($line, ['explanations' => [['category' => 'owner_payout', 'landlord_id' => $landlord->id, 'amount' => -250000]]], $this->accountant);

        $payout = \App\Models\Payout::sole();
        $this->assertSame([$landlord->id, '2500.00', '2026-10-15'], [$payout->landlord_id, $payout->amount, $payout->paid_on->toDateString()]);
        $this->assertStringContainsString('Already paid', (string) $payout->override_reason);
        $this->assertSame('matched', $line->fresh()->status);
        $this->assertFalse(\App\Models\ExpectedMovement::where('source', 'owner_payout')->get()->contains(fn ($m) => $m->isOpen()));

        $this->matching()->unmatch($line->fresh(), 'Wrong landlord', $this->accountant);
        $this->assertSame(\App\Models\Payout::REVERSED, $payout->fresh()->status);
    }

    public function test_a_bulk_payment_for_several_units_is_split_per_unit_by_invoice_amounts_or_by_size(): void
    {
        $vera = $this->unit();
        $reva = $this->unit();
        $vera->update(['size_sqft' => 1000]);
        $reva->update(['size_sqft' => 600]);
        $this->at('2026-10-30 09:00');
        $this->upload($this->client, '0.00', [['2026-10-28', 'SKY VIEW TOWER GENERAL FUND', 'GF-1', '-1600.00'], ['2026-10-29', 'SKY VIEW TOWER GENERAL FUND', 'GF-2', '-1000.00']]);
        $reports = app(LedgerReports::class);

        // Shared by size: 1,000 and 600 sq ft of 1,600.00.
        $first = $this->line($this->client, '-1600.00');
        $parts = BankMatching::splitBySize(160000, [$vera->id, $reva->id]);
        $this->assertSame([$vera->id => 100000, $reva->id => 60000], $parts);
        $this->matching()->confirm($first, ['explanations' => [
            ['category' => 'owner_payment', 'property_id' => $vera->id, 'amount' => -$parts[$vera->id], 'note' => 'General fund Q4'],
            ['category' => 'owner_payment', 'property_id' => $reva->id, 'amount' => -$parts[$reva->id], 'note' => 'General fund Q4'],
        ]], $this->accountant);
        $this->assertSame([-100000, -60000], [$reports->dueFromGala($vera->landlord, '2026-10-31'), $reports->dueFromGala($reva->landlord, '2026-10-31')]);
        $this->assertSame('1000.00', $this->gl('2000', ['landlord_id' => $vera->landlord_id]));

        // The invoice's own amounts win; the line must add up.
        $second = $this->line($this->client, '-1000.00');
        $this->refuses(fn () => $this->matching()->confirm($second, ['explanations' => [['category' => 'owner_payment', 'property_id' => $vera->id, 'amount' => -90000]]], $this->accountant), 'does not add up');
        $this->matching()->confirm($second->fresh(), ['explanations' => [
            ['category' => 'owner_payment', 'property_id' => $vera->id, 'amount' => -70000], ['category' => 'owner_payment', 'property_id' => $reva->id, 'amount' => -30000],
        ]], $this->accountant);
        $this->assertSame([-170000, -90000], [$reports->dueFromGala($vera->landlord, '2026-10-31'), $reports->dueFromGala($reva->landlord, '2026-10-31')]);
        $this->assertSame(4, JournalEntry::where('book', 'landlord')->where('stage', 'BNK')->count());

        // On the screen: the invoice gives Vera 200.00; the rest goes to the units left empty, shared by size.
        $this->upload($this->client, '-2600.00', [['2026-10-30', 'SKY VIEW TOWER GENERAL FUND', 'GF-3', '-1000.00']], 'c3b.csv');
        $vera->update(['size_sqft' => 500]);
        $reva->update(['size_sqft' => 300]);
        $third = $this->line($this->client, '-1000.00', '2026-10-30');
        $this->get(route('bank.review', ['line' => $third->id]))->assertOk()->assertSee('split per unit')->assertSee('Leave an amount empty');
        $this->post(route('bank.lines.confirm', $third), ['explain' => ['category' => 'owner_payment', 'note' => 'General fund Nov', 'split' => [
            ['property_id' => $vera->id, 'amount' => '200.00'], ['property_id' => $reva->id, 'amount' => ''],
        ]]])->assertSessionHasNoErrors();
        $this->assertSame(['matched', -190000, -170000], [$third->fresh()->status, $reports->dueFromGala($vera->landlord, '2026-10-31'), $reports->dueFromGala($reva->landlord, '2026-10-31')]);

        // Never with a unit missing its size.
        $reva->update(['size_sqft' => null]);
        $this->refuses(fn () => BankMatching::splitBySize(1000, [$vera->id, $reva->id]), 'needs its size');
    }
}
