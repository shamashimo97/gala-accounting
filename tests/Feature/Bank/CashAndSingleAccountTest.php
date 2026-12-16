<?php

namespace Tests\Feature\Bank;

use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\ExpectedMovement;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\ExpectedMovements;
use App\Services\Bank\HandRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Gala Guests has one bank account for everything, and some guests pay in cash or crypto. */
class CashAndSingleAccountTest extends TestCase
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

    private function account(string $name, string $type): BankAccount
    {
        return app(BankAccounts::class)->create(['name' => $name, 'currency' => 'AED', 'type' => $type, 'opening_balance' => '0', 'opening_date' => '2026-10-01'], $this->accountant);
    }

    public function test_one_combined_account_takes_ota_payouts_and_company_costs_and_expects_no_fee_transfer(): void
    {
        $this->client->update(['active' => false]);
        $this->operating->update(['active' => false]);
        $single = $this->account('Gala current account', BankAccount::COMBINED);
        $this->stay(9001);
        $this->at('2026-10-11 09:00');

        $this->upload($single, '0.00', [
            ['2026-10-07', 'AIRBNB HM9001 SINGLE PAYOUT', 'TT1', '2006.00'],
            ['2026-10-08', 'DEWA BILL', 'D1', '-80.00'],
        ]);

        $payout = $this->line($single, '2006.00');
        $this->assertSame('reference', $payout->match_method);
        $this->matching()->confirm($payout, null, $this->accountant);
        $this->assertSame('matched', $payout->fresh()->status);

        // A company cost on the same account is allowed: it is not a dedicated client money account.
        $this->matching()->confirm($this->line($single, '-80.00'), ['explanations' => [['category' => 'other', 'gl_account' => '6090', 'note' => 'Utilities']]], $this->accountant);
        $this->assertSame(['80.00', '1926.00'], [$this->gl('6090'), $this->gl($single->glCode())]);

        // With no separate operating account the fees never move, so no monthly fee transfer is expected.
        $this->at('2026-11-10 09:00');
        app(ExpectedMovements::class)->sync();
        $this->assertSame(0, ExpectedMovement::where('source', 'fee_transfer')->count());
    }

    public function test_a_booking_paid_in_cash_is_recorded_and_matched_and_no_longer_missing(): void
    {
        $cash = $this->account('Cash in hand', BankAccount::CASH);
        $stay = $this->stay(9002);
        $this->at('2026-11-30 09:00');
        app(ExpectedMovements::class)->sync();

        $movement = ExpectedMovement::where('reservation_id', $stay->id)->sole();
        $this->assertSame(ExpectedMovement::OVERDUE, $movement->status);

        $line = app(HandRecords::class)->settle($movement, $cash, ['date' => '2026-10-10', 'note' => 'paid at check-in'], $this->accountant);

        $this->assertSame(['matched', '2006.00'], [$line->status, $line->amount]);
        $this->assertSame(ExpectedMovement::MATCHED, $movement->fresh()->status);
        $this->assertSame(['2006.00', '0.00'], [$this->gl($cash->glCode()), $this->gl('1100')]);
        $this->assertStringContainsString('Received in cash', $line->description);

        // Cash has no statement: its cycle is not waiting for one and does not count as overdue.
        $cycle = $line->cycle;
        $check = collect($this->cycles()->report($cycle)['checks'])->keyBy('key');
        $this->assertTrue($check['uploaded']['ok']);
        $this->assertTrue($check['closing']['ok']);
        $this->assertFalse($this->cycles()->due()->contains(fn ($c) => $c->bank_account_id === $cash->id));
    }

    public function test_a_cash_payment_is_recorded_by_hand_and_explained_and_bank_accounts_refuse_hand_records(): void
    {
        $crypto = $this->account('Crypto wallet', BankAccount::CRYPTO);
        $this->at('2026-10-20 09:00');

        $line = app(HandRecords::class)->record($crypto, ['date' => '2026-10-15', 'amount' => '-150.00', 'description' => 'Cleaning supplies'], $this->accountant);
        $this->assertSame(['unmatched', '-150.00', 'Recorded by hand'], [$line->status, $line->amount, $line->import->original_name]);

        $this->matching()->confirm($line, ['explanations' => [['category' => 'other', 'gl_account' => '6090', 'note' => 'Cleaning supplies']]], $this->accountant);
        $this->assertSame(['matched', '-150.00'], [$line->fresh()->status, $this->gl($crypto->glCode())]);

        $this->refuses(fn () => app(HandRecords::class)->record($this->client, ['date' => '2026-10-15', 'amount' => '10.00', 'description' => 'x'], $this->accountant), 'its movements come from its statement');
        $this->refuses(fn () => app(HandRecords::class)->record($crypto, ['date' => '2026-10-25', 'amount' => '10.00', 'description' => 'x'], $this->accountant), 'cannot be in the future');
        $this->assertSame(1, BankLine::where('bank_account_id', $crypto->id)->count());
    }
}
