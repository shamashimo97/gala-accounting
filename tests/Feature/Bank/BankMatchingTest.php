<?php

namespace Tests\Feature\Bank;

use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\BankLineMatch;
use App\Models\BankMatchRule;
use App\Models\Channel;
use App\Models\ExpectedMovement;
use App\Models\JournalEntry;
use App\Models\Payout;
use App\Services\Bank\BankAccounts;
use App\Services\Bank\BankMatching;
use App\Services\Bank\BankStatements;
use App\Services\Bank\ExpectedMovements;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\SupplierService;
use App\Services\Reconciliation\StatementImporter;
use App\Services\Statements\PayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BankMatchingTest extends TestCase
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

    public function test_an_ota_batch_payout_is_split_across_its_reservations_and_posted_at_the_bank_date_only_on_confirmation(): void
    {
        $stays = collect([9001, 9002, 9003])->map(fn ($id) => $this->stay($id));
        $this->at('2026-10-11 09:00');

        // One Airbnb transfer for three reservations, no payout report: the set that adds up is found.
        $this->upload($this->client, '0.00', [['2026-10-07', 'AIRBNB PAYMENTS LUXEMBOURG', 'TT123456', '6018.00']]);
        $line = $this->line($this->client, '6018.00');

        $this->assertSame(['batch', 90, 'unmatched'], [$line->match_method, $line->confidence, $line->status]); // below 95: waits for a person
        $this->assertCount(3, $line->suggestion['parts']);
        $this->assertSame(0, JournalEntry::where('stage', 'S4')->count()); // [RULE] nothing posted before confirmation
        $this->assertSame(BankCycle::MATCHING, $this->cycle($this->client, '2026-10', 1)->status);

        $this->matching()->confirm($line, null, $this->accountant);

        $receipts = JournalEntry::posted()->where('book', 'gala')->where('stage', 'S4')->get();
        $this->assertSame([3, ['2026-10-07']], [$receipts->count(), $receipts->map(fn ($e) => $e->entry_date->format('Y-m-d'))->unique()->values()->all()]);
        $this->assertEqualsCanonicalizing($stays->pluck('id')->all(), $receipts->pluck('reservation_id')->all());
        $this->assertSame(['6018.00', '0.00'], [$this->gl('1000'), $this->gl('1100')]);
        $this->assertSame(3, JournalEntry::where('book', 'landlord')->where('stage', 'S4')->where('kind', 'memo')->count()); // the landlord's book gets its trace
        $this->assertSame(['matched', 'matched', 'matched'], ExpectedMovement::where('source', 'channel_payout')->pluck('status')->all());
        $this->assertSame(['matched', 'batch'], [$line->fresh()->status, $line->fresh()->match_method]);

        // Every check but the previous-cycle one already passes; the cycle is reconciled and can be locked.
        $cycle = $this->cycle($this->client, '2026-10', 1);
        $this->assertSame(BankCycle::RECONCILED, $cycle->status);
        $this->assertTrue($this->cycles()->report($cycle)['ok']);
    }

    public function test_a_payout_report_gives_the_exact_batch_and_an_exact_reference_is_matched_automatically(): void
    {
        $this->stay(9001);
        $this->stay(9002);
        $this->stay(9003);
        $this->at('2026-10-11 09:00');

        app(StatementImporter::class)->importChannelPayouts(Channel::where('code', 'airbnb')->sole(), UploadedFile::fake()->createWithContent('airbnb.csv',
            "Date,Confirmation Code,Amount,Payout ID\n2026-10-07,HM9001,2006.00,G-778899\n2026-10-07,HM9002,2006.00,G-778899\n"));

        $this->upload($this->client, '0.00', [
            ['2026-10-07', 'AIRBNB PAYMENTS G-778899', 'TT1', '4012.00'],   // names the payout batch
            ['2026-10-08', 'AIRBNB HM9003 SINGLE PAYOUT', 'TT2', '2006.00'], // names the booking
        ]);

        $batch = $this->line($this->client, '4012.00');
        $single = $this->line($this->client, '2006.00');
        $this->assertSame([['reference', 99, 'suggested'], ['reference', 99, 'suggested']], [[$batch->match_method, $batch->confidence, $batch->status], [$single->match_method, $single->confidence, $single->status]]);
        $this->assertCount(2, $batch->suggestion['parts']);
        $this->assertSame(BankCycle::REVIEW, $this->cycle($this->client, '2026-10', 1)->status); // auto-matched, still to be confirmed

        $result = $this->matching()->confirmMany(BankLine::where('status', 'suggested')->get(), $this->accountant);

        $this->assertSame([2, []], [$result['confirmed'], $result['failed']]);
        $this->assertSame(['6018.00', '0.00', 3], [$this->gl('1000'), $this->gl('1100'), JournalEntry::posted()->where('book', 'gala')->where('stage', 'S4')->count()]);
    }

    public function test_a_short_paid_expedia_payout_needs_a_variance_with_a_category_and_a_note_and_gets_its_own_journal(): void
    {
        $expedia = Channel::where('code', 'expedia')->sole();
        $stay = $this->stay(9101, overrides: ['channelId' => 2007, 'channelName' => 'expedia', 'channelReservationId' => 'EXP9101']);
        $this->at('2026-11-12 09:00');

        $this->upload($this->client, '0.00', [['2026-11-10', 'EXPEDIA INC PAYMENT EXP9101', 'EX-1', '1950.00']]);
        $line = $this->line($this->client, '1950.00');

        // The reference names the booking; the 56.00 shortfall is suggested as a short payment and waits for a person.
        $this->assertSame(['reference', 70, 'unmatched'], [$line->match_method, $line->confidence, $line->status]);
        $this->assertSame([['category' => 'short_payment', 'amount' => -5600]], array_map(fn ($v) => ['category' => $v['category'], 'amount' => $v['amount']], $line->suggestion['variances']));

        // [RULE] A match must add up, and a variance needs a category and a note.
        $movement = ExpectedMovement::where('reservation_id', $stay->id)->sole();
        $this->refuses(fn () => $this->matching()->confirm($line, ['parts' => [['expected_id' => $movement->id, 'amount' => '1950.00']]], $this->accountant), 'Match that amount and record the difference as a variance');
        $this->refuses(fn () => $this->matching()->confirm($line, ['parts' => [['expected_id' => $movement->id, 'amount' => '2006.00']]], $this->accountant), 'does not add up');
        $this->refuses(fn () => $this->matching()->confirm($line, null, $this->accountant), 'needs a note');
        $this->assertSame(0, JournalEntry::where('stage', 'S4')->count());

        $this->matching()->confirm($line, [
            'parts' => [['expected_id' => $movement->id, 'amount' => '2006.00']],
            'variances' => [['category' => 'short_payment', 'amount' => '-56.00', 'expected_id' => $movement->id, 'note' => 'Expedia withheld a guest relocation fee']],
        ], $this->accountant);

        $this->assertSame(['1950.00', '0.00', '56.00'], [$this->gl('1000'), $this->gl('1100', ['channel_id' => $expedia->id]), $this->gl('6900', ['channel_id' => $expedia->id])]);
        $variance = BankLineMatch::where('kind', 'variance')->sole();
        $this->assertSame(['short_payment', '-56.00', 'Expedia withheld a guest relocation fee', 'BNK', '2026-11-10'],
            [$variance->category, $variance->amount, $variance->note, $variance->journalEntry->stage, $variance->journalEntry->entry_date->format('Y-m-d')]);
        $this->assertNotSame($variance->journal_entry_id, BankLineMatch::where('kind', 'expected')->sole()->journal_entry_id);
        $this->assertTrue($this->cycles()->untiedLines($this->cycle($this->client, '2026-11', 1))->isEmpty()); // bank = ledger for the line
    }

    public function test_an_fx_difference_on_a_foreign_currency_account_goes_to_its_own_ledger_account(): void
    {
        $usd = app(BankAccounts::class)->create(['name' => 'USD Operating', 'currency' => 'USD', 'type' => 'other', 'opening_balance' => '0', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->at('2026-10-11 09:00');
        $movement = app(ExpectedMovements::class)->createManual(['direction' => 'out', 'account_type' => 'operating', 'description' => 'Cloudware subscription USD 100',
            'reference' => 'CLOUDWARE', 'amount' => '367.25', 'expected_date' => '2026-10-05', 'category' => 'other', 'gl_account' => '6050'], $this->accountant);

        $statements = app(BankStatements::class);
        $import = $statements->preview($usd, $this->csv('0.00', [['2026-10-05', 'CLOUDWARE INC', 'CW-1', '-100.00']], 'usd.csv'), ['fx_rate' => '3.6900']);
        $statements->confirm($import, $this->accountant);
        $line = $this->line($usd, '-369.00');

        // Booked at 3.6725, paid at 3.6900: the 1.75 is an FX difference, suggested with the right category.
        $this->assertSame('fx_difference', $line->suggestion['variances'][0]['category']);
        $this->matching()->confirm($line, [
            'parts' => [['expected_id' => $movement->id, 'amount' => '-367.25']],
            'variances' => [['category' => 'fx_difference', 'amount' => '-1.75', 'note' => 'Rate on the bank date 3.6900 against 3.6725']],
        ], $this->accountant);

        $this->assertSame(['-369.00', '367.25', '1.75'], [$this->gl($usd->glCode()), $this->gl('6050'), $this->gl('6810')]);
    }

    public function test_bank_charges_are_explained_once_and_then_recognised_by_a_learned_rule(): void
    {
        $this->at('2026-10-21 09:00');
        $this->upload($this->operating, '10000.00', [['2026-10-03', 'MONTHLY ACCOUNT FEE OCT', '', '-25.00']]);
        $line = $this->line($this->operating, '-25.00');
        $this->assertNull($line->suggestion);

        $this->matching()->confirm($line, ['explanations' => [['category' => 'bank_charges', 'note' => 'Monthly fee', 'save_rule' => 'MONTHLY ACCOUNT FEE']]], $this->accountant);

        $this->assertSame(['9975.00', '25.00'], [$this->gl('1010'), $this->gl('6080')]);
        $this->assertSame(['MONTHLY ACCOUNT FEE', 'out', 'bank_charges'], array_values(BankMatchRule::sole()->only(['pattern', 'direction', 'category'])));

        // The next statement: the rule explains the line on its own, at a confidence that pre-selects it.
        $this->upload($this->operating, '9975.00', [['2026-10-13', 'Monthly Account Fee NOV', '', '-25.00']], 'second.csv');
        $next = $this->line($this->operating, '-25.00', '2026-10-13');
        $this->assertSame(['rule', 96, 'suggested'], [$next->match_method, $next->confidence, $next->status]);

        $this->matching()->confirm($next, null, $this->accountant);
        $this->assertSame(['50.00', 1], [$this->gl('6080'), BankMatchRule::sole()->hits]);
    }

    public function test_unmatching_reverses_the_journals_and_the_line_can_be_matched_again(): void
    {
        $stay = $this->stay(9001);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'AIRBNB HM9001', 'TT1', '2000.00']]);
        $line = $this->line($this->client, '2000.00');
        $movement = ExpectedMovement::where('reservation_id', $stay->id)->sole();
        $plan = fn (string $note) => [
            'parts' => [['expected_id' => $movement->id, 'amount' => '2006.00']],
            'variances' => [['category' => 'short_payment', 'amount' => '-6.00', 'expected_id' => $movement->id, 'note' => $note]],
        ];

        $this->matching()->confirm($line, $plan('First attempt'), $this->accountant);
        $entries = JournalEntry::count();
        $this->refuses(fn () => $this->matching()->unmatch($line, '', $this->accountant), 'Say why');

        $this->matching()->unmatch($line, 'Wrong category', $this->accountant);

        // [RULE] Nothing is deleted: the receipt and the variance are each reversed, the match is kept as history.
        $this->assertSame(['0.00', '2006.00', '0.00'], [$this->gl('1000'), $this->gl('1100'), $this->gl('6900', ['channel_id' => $stay->channel_id])]);
        $this->assertSame($entries + 2, JournalEntry::posted()->count() + JournalEntry::where('kind', 'memo')->count());
        $this->assertSame(2, JournalEntry::whereNotNull('reverses_id')->count());
        $this->assertSame([2, 0], [$line->matchHistory()->count(), $line->matches()->count()]);
        $this->assertSame('Wrong category', $line->matchHistory()->first()->reverse_reason);
        $this->assertSame(['unmatched', 'due', '0.00'], [$line->fresh()->status, $movement->fresh()->status, $movement->fresh()->matched_amount]);
        $this->assertSame(BankCycle::MATCHING, $this->cycle($this->client, '2026-10', 1)->status);

        // Matched again, this time as an OTA adjustment.
        $again = $plan('Airbnb resolution centre adjustment');
        $again['variances'][0]['category'] = 'ota_adjustment';
        $this->matching()->confirm($line->fresh(), $again, $this->accountant);

        $this->assertSame(['2000.00', '0.00', '6.00'], [$this->gl('1000'), $this->gl('1100'), $this->gl('6900', ['channel_id' => $stay->channel_id])]);
        $this->assertSame(['ota_adjustment'], $line->matches()->where('kind', 'variance')->pluck('category')->all());
        $this->assertSame('matched', $movement->fresh()->status);
    }

    public function test_client_money_and_operating_accounts_are_kept_apart(): void
    {
        $stay = $this->stay(9001);
        $this->at('2026-10-11 09:00');
        app(ExpectedMovements::class)->sync();
        $payout = ExpectedMovement::where('reservation_id', $stay->id)->sole();
        $bill = app(ExpectedMovements::class)->createManual(['direction' => 'out', 'account_type' => 'operating', 'description' => 'Office cleaning',
            'amount' => '300.00', 'expected_date' => '2026-10-06', 'category' => 'other', 'gl_account' => '6090'], $this->accountant);

        $this->upload($this->operating, '10000.00', [['2026-10-07', 'AIRBNB HM9001', 'TT1', '2006.00']]);
        $this->upload($this->client, '0.00', [['2026-10-06', 'OFFICE CLEANING CO', 'OC-1', '-300.00'], ['2026-10-08', 'CARD PURCHASE STATIONERY', 'CP-1', '-80.00']], 'client.csv');

        // [RULE] A channel payout is landlords' money: it is never offered for, or accepted on, the operating account.
        $onOperating = $this->line($this->operating, '2006.00');
        $this->assertNull($onOperating->suggestion);
        $this->refuses(fn () => $this->matching()->confirm($onOperating, ['parts' => [['expected_id' => $payout->id, 'amount' => '2006.00']]], $this->accountant), 'belongs on the client money account');

        // [RULE] Gala's own bills and costs are never taken from the client money account.
        $onClient = $this->line($this->client, '-300.00');
        $this->assertNull($onClient->suggestion);
        $this->refuses(fn () => $this->matching()->confirm($onClient, ['parts' => [['expected_id' => $bill->id, 'amount' => '-300.00']]], $this->accountant), 'only takes landlord-money movements');
        $this->refuses(fn () => $this->matching()->confirm($this->line($this->client, '-80.00'), ['explanations' => [['category' => 'other', 'gl_account' => '6090', 'note' => 'Stationery']]], $this->accountant), 'only takes landlord-money movements');
        $this->refuses(fn () => $this->matching()->confirm($onOperating, ['explanations' => [['category' => 'owner_contribution', 'landlord_id' => $stay->property()->landlord_id, 'note' => 'Top-up']]], $this->accountant), 'on a client money account');

        $this->assertSame(0, BankLineMatch::count());
        $this->assertSame(['0.00', '10000.00'], [$this->gl('1000'), $this->gl('1010')]);
    }

    public function test_a_transfer_between_our_accounts_is_one_journal_matched_on_both_statements_and_cannot_take_landlords_money(): void
    {
        $this->stay(9001);
        $this->at('2026-10-19 03:00');
        $this->convert(); // the tax invoice is issued: Gala's fee is now Gala's
        $this->at('2026-10-21 09:00');
        $this->upload($this->client, '0.00', [['2026-10-07', 'AIRBNB HM9001', 'TT1', '2006.00'], ['2026-10-15', 'TRANSFER TO OPERATING', 'IBT-1', '-345.66'], ['2026-10-16', 'TRANSFER TO OPERATING', 'IBT-2', '-1900.00']]);
        $this->upload($this->operating, '10000.00', [['2026-10-15', 'TRANSFER FROM CLIENT ACCOUNT', 'IBT-1', '345.66'], ['2026-10-16', 'TRANSFER FROM CLIENT ACCOUNT', 'IBT-2', '1900.00']], 'operating.csv');
        app(BankMatching::class)->suggestForAccount($this->client);

        $out = $this->line($this->client, '-345.66');
        $in = $this->line($this->operating, '345.66');
        $this->assertSame(['transfer', 95, $in->id], [$out->match_method, $out->confidence, $out->suggestion['transfer_line_id']]);

        // The receipt is not matched yet, so the ledger holds nothing in the client account: no transfer out of it.
        $this->refuses(fn () => $this->matching()->confirm($out, null, $this->accountant), 'held for landlords');

        $this->matching()->confirm($this->line($this->client, '2006.00'), null, $this->accountant);
        $this->matching()->confirm($out->fresh(), null, $this->accountant);

        // Gala's fee (329.20 + 16.46 VAT) moves to the operating account: one TRF entry, both lines matched.
        $transfer = JournalEntry::where('stage', 'TRF')->sole();
        $this->assertSame(['1660.34', '10345.66', '2026-10-15'], [$this->gl('1000'), $this->gl('1010'), $transfer->entry_date->format('Y-m-d')]);
        $this->assertSame(['matched', 'matched'], [$out->fresh()->status, $in->fresh()->status]);
        $this->assertSame([$transfer->id, $transfer->id], BankLineMatch::where('category', 'transfer')->pluck('journal_entry_id')->all());

        // [RULE] The rest belongs to the landlord: it cannot be moved to the operating account.
        $this->refuses(fn () => $this->matching()->confirm($this->line($this->client, '-1900.00'), null, $this->accountant), 'held for landlords');

        // Unmatching either side reverses the one journal and reopens both lines.
        $this->matching()->unmatch($in->fresh(), 'Testing the reversal', $this->accountant);
        $this->assertSame(['unmatched', 'unmatched', '2006.00', '10000.00'], [$out->fresh()->status, $in->fresh()->status, $this->gl('1000'), $this->gl('1010')]);
    }

    public function test_a_payment_already_recorded_by_a_person_is_linked_and_one_the_bank_shows_first_is_recorded_with_the_statement_as_proof(): void
    {
        $stay = $this->stay(9001);
        $landlord = $stay->property()->landlord;
        $this->at('2026-10-19 03:00');
        $this->convert();
        $this->at('2026-10-21 09:00');

        // Recorded by the accountant, with proof, before the statement arrived.
        $recorded = app(PayoutService::class)->record($landlord, ['amount' => '1000.00', 'paid_on' => '2026-10-20', 'bank_reference' => 'TRF-1000'], UploadedFile::fake()->createWithContent('proof.pdf', '%PDF-1.4 proof'));
        $entries = JournalEntry::posted()->count();

        $this->upload($this->client, '0.00', [
            ['2026-10-07', 'AIRBNB HM9001', 'TT1', '2006.00'],
            ['2026-10-20', 'OUTWARD TRANSFER TRF-1000', 'TRF-1000', '-1000.00'],
        ]);
        $line = $this->line($this->client, '-1000.00');
        $this->assertSame(['reference', 99, 'suggested'], [$line->match_method, $line->confidence, $line->status]);

        $this->matching()->confirmMany(BankLine::where('status', 'suggested')->get(), $this->accountant);

        // Linked, not posted a second time.
        $match = $line->matches()->sole();
        $this->assertSame([false, JournalEntry::where('pair_id', $recorded->pair_id)->where('book', 'gala')->value('id')], [$match->posted, $match->journal_entry_id]);
        $this->assertSame([$entries + 1, '1006.00', 1], [JournalEntry::posted()->count(), $this->gl('1000'), Payout::count()]); // only the Airbnb receipt was posted

        // Unmatching a linked payment leaves the recording alone.
        $this->matching()->unmatch($line, 'Linked to the wrong transfer', $this->accountant);
        $this->assertSame(['recorded', '1006.00'], [$recorded->fresh()->status, $this->gl('1000')]);

        // A supplier bill the bank shows before anyone marked it paid: confirming the match records the payment at the bank date.
        $supplier = app(SupplierService::class)->save(['name' => 'Bay Square Offices LLC', 'country' => 'ae', 'emirate' => 'Dubai', 'trn' => '100 4000 5000 6003']);
        $expenses = app(ExpenseService::class);
        $expense = $expenses->post($expenses->saveDraft(['supplier_id' => $supplier->id, 'supplier_invoice_no' => 'BSQ-881', 'invoice_date' => '2026-10-10',
            'lines' => [['description' => 'Office rent', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000.00', 'vat' => '50.00']]], null,
            UploadedFile::fake()->createWithContent('invoice.pdf', '%PDF-1.4 invoice')));

        $this->upload($this->operating, '10000.00', [['2026-10-18', 'BAY SQUARE OFFICES BSQ-881', 'CHQ-1', '-1050.00']], 'operating.csv');
        $this->matching()->confirm($this->line($this->operating, '-1050.00'), null, $this->accountant);

        $expense->refresh();
        $this->assertSame(['2026-10-18', 'CHQ-1', '8950.00', '0.00'], [$expense->paid_on->format('Y-m-d'), $expense->payment_reference, $this->gl('1010'), $this->gl('2400')]);

        // Undoing that match reverses the payment and the bill is unpaid again.
        $this->matching()->unmatch($this->line($this->operating, '-1050.00'), 'Paid a different invoice', $this->accountant);
        $this->assertSame([null, '10000.00', '-1050.00'], [$expense->fresh()->paid_on, $this->gl('1010'), $this->gl('2400')]);

        // Reversing the bill afterwards: the movement keeps its match history, so it is written off, not deleted.
        $expenses->reverse($expense->fresh(), 'Booked in error');
        app(ExpectedMovements::class)->sync();
        $this->assertSame(ExpectedMovement::WRITTEN_OFF, ExpectedMovement::where('key', "exp:{$expense->id}")->value('status'));
    }

    public function test_money_that_does_not_arrive_ages_into_missing_money_and_can_be_written_off(): void
    {
        $airbnb = $this->stay(9001);
        $expedia = $this->stay(9101, overrides: ['channelId' => 2007, 'channelName' => 'expedia', 'channelReservationId' => 'EXP9101']);
        $register = app(ExpectedMovements::class);
        $status = fn ($stay) => ExpectedMovement::where('reservation_id', $stay->id)->sole()->status;
        Channel::where('code', 'airbnb')->update(['payout_basis' => 'check_in', 'payout_days' => 1]);
        Channel::where('code', 'expedia')->update(['payout_basis' => 'check_out', 'payout_days' => 30]);

        $this->at('2026-10-05 09:00');
        $register->sync();
        $this->assertSame(['expected', 'expected'], [$status($airbnb), $status($expedia)]); // Airbnb due 6 Oct, Expedia 8 Nov

        $this->at('2026-10-10 09:00');
        $register->sync();
        $this->assertSame(['due', 'expected'], [$status($airbnb), $status($expedia)]);

        // Airbnb is missing once it is more than 10 days late; Expedia once 35 days have passed since check-out.
        $this->at('2026-10-17 09:00');
        $register->sync();
        $this->assertSame(['overdue', 'expected'], [$status($airbnb), $status($expedia)]);

        $this->at('2026-11-13 09:00');
        $register->sync();
        $this->assertSame('due', $status($expedia));
        $this->at('2026-11-14 09:00');
        $register->sync();
        $this->assertSame('overdue', $status($expedia));

        // Writing it off takes the receivable to OTA Variance and closes the expectation.
        $movement = ExpectedMovement::where('reservation_id', $airbnb->id)->sole();
        $this->refuses(fn () => $register->writeOff($movement, '', $this->accountant), 'Say why');
        $register->writeOff($movement, 'Airbnb confirmed the payout was clawed back', $this->accountant);

        $this->assertSame(['written_off', '2006.00', '2006.00'], [$movement->fresh()->status, $this->gl('6900', ['channel_id' => $airbnb->channel_id]), $this->gl('1100')]);
        $register->sync();
        $this->assertSame('written_off', $movement->fresh()->status);
    }
}
