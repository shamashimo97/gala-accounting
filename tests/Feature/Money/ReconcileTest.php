<?php

namespace Tests\Feature\Money;

use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\CompanyExpense;
use App\Models\DtcmRemittance;
use App\Models\ExpectedMovement;
use App\Models\Landlord;
use App\Models\RecurringExpenseRule;
use App\Models\Supplier;
use App\Services\Bank\BankAccounts;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\RecurringExpenses;
use App\Services\Expenses\SupplierService;
use App\Services\Ledger\MoneyMovements;
use App\Services\Reconciliation\CleaningReconciliation;
use App\Services\Reconciliation\OwnerPayoutReconciliation;
use App\Services\Reconciliation\TourismDirhamReconciliation;
use App\Services\Statements\PayableBalance;
use App\Services\Statements\PayoutService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Bank\BuildsBank;
use Tests\TestCase;

/** Tourism Dirham against DTCM, owner payouts on the 15th–14th cycle, cleaning per reservation, recurring bills. */
class ReconcileTest extends TestCase
{
    use BuildsBank, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
    }

    private function pdf(string $name = 'proof.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, '%PDF-1.4 '.uniqid());
    }

    public function test_tourism_dirham_collected_against_dtcm_payments_shows_surplus_and_deficit_and_ties_to_the_bank(): void
    {
        $a = $this->stay(8101);                                           // checks in 5 Oct, 60.00 Tourism Dirham
        $b = $this->stay(8102, arrive: '2026-10-20', leave: '2026-10-22'); // another property, 60.00
        $this->stay(8103, arrive: '2026-11-02', leave: '2026-11-04');      // November
        $this->at('2026-11-10 09:00');
        $td = app(TourismDirhamReconciliation::class);

        $report = $td->report('2026-10', '2026-11');
        $october = $report['periods'][0];
        $this->assertSame(12000, $october['collected']['total']);
        $this->assertSame(2, $october['reservations']);
        $this->assertSame('surplus', $october['status']);
        $this->assertCount(2, $report['properties']['2026-10']['rows']);

        // Paid 100 for one property and 30 for all: 10 overpaid in October.
        $td->record(['period' => '2026-10', 'property_id' => $a->property()->id, 'amount' => '100.00', 'paid_on' => '2026-11-08', 'reference' => 'DTCM-1'], $this->pdf());
        $td->record(['period' => '2026-10', 'amount' => '30.00', 'paid_on' => '2026-11-08', 'reference' => 'DTCM-2'], $this->pdf());

        $report = $td->report('2026-10', '2026-11');
        $october = $report['periods'][0];
        $this->assertSame(13000, $october['remitted']);
        $this->assertSame(-1000, $october['position']);
        $this->assertSame('deficit', $october['status']);
        $rowA = collect($report['properties']['2026-10']['rows'])->firstWhere('property_id', $a->property()->id);
        $this->assertSame(-4000, $rowA['position']);
        $this->assertSame(3000, $report['properties']['2026-10']['unsplit']);
        $this->assertSame(-1000 + 6000, $report['totals']['closing'], 'November 60 still to pay, October 10 overpaid');
        $this->assertCount(2, $report['unbanked'], 'no bank payment for either yet');

        // Once the bank payment is in the ledger, the proof ties to it by amount and date.
        $this->convert('2026-11-10');
        app(MoneyMovements::class)->govtFeesRemitted(3000, '2026-11-09', 'DTCM-2');
        $this->assertSame(1, $td->linkAll());
        $this->assertNotNull(DtcmRemittance::where('reference', 'DTCM-2')->value('journal_entry_id'));

        // A reversed payment drops out.
        $td->reverse(DtcmRemittance::where('reference', 'DTCM-1')->sole(), 'Entered twice');
        $this->assertSame(3000, $td->report('2026-10', '2026-10')['periods'][0]['remitted']);

        $this->get(route('reconcile.tourism-dirham', ['from' => '2026-10', 'to' => '2026-11', 'period' => '2026-10']))->assertOk()->assertSee('DTCM payments');
    }

    public function test_an_owner_payout_cycle_nets_to_zero_and_a_short_payment_is_flagged_and_carried(): void
    {
        $stay = $this->stay(8201); // 5–9 Oct: falls in the cycle 15 Sep – 14 Oct, paid on 15 Oct
        $landlord = $stay->property()->landlord;
        $this->at('2026-10-15 10:00');

        $recon = app(OwnerPayoutReconciliation::class);
        [$cycle] = array_values(array_filter($recon->cycles($landlord), fn ($c) => $c['key'] === '2026-09'));
        $owed = $cycle['owed'];
        $this->assertGreaterThan(0, $owed);
        $this->assertSame(app(PayableBalance::class)->for($landlord)['payable'], $owed, 'owed equals what is payable: deductions still to be invoiced are held back');
        $this->assertSame('due', $cycle['status']);

        // Paid short by 100.00 on the 16th.
        $this->at('2026-10-16 10:00');
        app(PayoutService::class)->record($landlord, ['amount' => Money::decimal($owed - 10000), 'paid_on' => '2026-10-16', 'bank_reference' => 'TRF-1'], $this->pdf());
        $this->at('2026-11-15 10:00');

        $cycles = collect($recon->cycles($landlord))->keyBy('key');
        $this->assertSame(10000, $cycles['2026-09']['difference']);
        $this->assertSame('underpaid', $cycles['2026-09']['status']);
        $this->assertSame(10000, $cycles['2026-10']['carried'], 'the shortfall carries into the next cycle');

        // The next payout makes up the shortfall: that cycle nets to zero.
        app(PayoutService::class)->record($landlord, ['amount' => '100.00', 'paid_on' => '2026-11-15', 'bank_reference' => 'TRF-2'], $this->pdf());
        $cycles = collect($recon->cycles($landlord))->keyBy('key');
        $this->assertSame(0, $cycles['2026-10']['difference']);
        $this->assertSame('settled', $cycles['2026-10']['status']);

        $summary = $recon->summary('2026-09');
        $this->assertSame(10000, $summary['totals']['difference']);
        $this->get(route('reconcile.owner-payouts', ['cycle' => '2026-09']))->assertOk()->assertSee('Underpaid');
        $this->get(route('reconcile.owner-payouts.landlord', $landlord))->assertOk()->assertSee('Stay 8201');
    }

    public function test_cleaning_collected_per_reservation_against_the_cleaners_job_list(): void
    {
        $a = $this->stay(8301);                                           // cleaning 300, out 9 Oct
        $b = $this->stay(8302, arrive: '2026-10-12', leave: '2026-10-15');
        $c = $this->stay(8303, arrive: '2026-10-20', leave: '2026-10-24');
        $this->at('2026-11-03 09:00');
        $cleaning = app(CleaningReconciliation::class);

        $csv = UploadedFile::fake()->createWithContent('golden-pearl.csv', implode("\n", [
            'Golden Pearl job list October',
            'Date,Reservation,Unit,Amount,Job',
            '09/10/2026,8301,,300.00,J1',
            '15/10/2026,8302,,350.00,J2',
            '18/10/2026,,Nowhere Tower,120.00,J3',
        ]));
        $result = $cleaning->import($csv, null);
        $this->assertSame(['added' => 3, 'matched' => 2, 'unmatched' => 1, 'skipped' => 0], $result);

        // The same file again adds nothing.
        $again = UploadedFile::fake()->createWithContent('golden-pearl.csv', "Date,Reservation,Amount,Job\n09/10/2026,8301,300.00,J1\n");
        $this->assertSame(0, $cleaning->import($again, null)['added']);

        $report = $cleaning->report('2026-10');
        $rows = collect($report['rows'])->keyBy(fn ($r) => $r['reservation']->hostaway_reservation_id);
        $this->assertSame('matched', $rows[8301]['status']);
        $this->assertSame('overpaid', $rows[8302]['status']);
        $this->assertSame(-5000, $rows[8302]['difference']);
        $this->assertSame('no_charge', $rows[8303]['status']);
        $this->assertSame(90000, $report['totals']['collected']);
        $this->assertSame(65000, $report['totals']['charged']);
        $this->assertSame(12000, $report['totals']['unmatched']);

        // A charge added by hand clears the missing one.
        $cleaning->add($c, ['amount' => '280.00', 'reference' => 'J4'], null);
        $this->assertSame('underpaid', collect($cleaning->report('2026-10')['rows'])->firstWhere('reservation.id', $c->id)['status']);

        // What went to the cleaning company from the bank, found by its bank words.
        $single = app(BankAccounts::class)->create(['name' => 'Gala 8981', 'currency' => 'AED', 'type' => BankAccount::COMBINED, 'opening_balance' => '5000.00', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->upload($single, '5000.00', [['2026-10-28', 'IPP KALYANI KARUPPAIH ADMIN AND GENERAL', 'K1', '-700.00']]);
        $golden = app(SupplierService::class)->save(['name' => 'Golden Pearl', 'country' => 'AE', 'emirate' => 'Dubai']);
        $golden->update(['self_billed_cleaning' => true]);
        $cleaning->setBankWords('kalyani');
        $bank = $cleaning->report('2026-10')['bank'];
        $this->assertSame(70000, $bank['paid_in_month']);
        $this->assertSame(90000, $bank['collected_to_date']);
        $this->assertSame(20000, $bank['position'], 'still owed to the cleaners');

        $this->get(route('reconcile.cleaning', ['month' => '2026-10']))->assertOk()->assertSee('Paid more than collected')->assertSee('KALYANI');
    }

    public function test_recurring_bills_are_found_on_the_bank_marked_paid_and_booked_from_the_bank(): void
    {
        $this->client->update(['active' => false]);
        $this->operating->update(['active' => false]);
        $single = app(BankAccounts::class)->create(['name' => 'Gala 8981', 'currency' => 'AED', 'type' => BankAccount::COMBINED, 'opening_balance' => '50000.00', 'opening_date' => '2026-10-01'], $this->accountant);
        $this->at('2026-12-16 09:00');
        Landlord::factory()->create(['legal_name' => 'Anro Schroeder']);

        $this->upload($single, '50000.00', [
            ['2026-10-15', 'TRANSFER TO ANRO SCHROEDER', 'L10', '-3941.32'],
            ['2026-11-15', 'TRANSFER TO ANRO SCHROEDER', 'L11', '-3941.32'],
            ['2026-10-16', 'PAYMENTS', 'P10', '-4049.05'],
            ['2026-11-16', 'PAYMENTS', 'P11', '-4049.05'],
            ['2026-10-15', 'ONLINE INTL BJIOMXMLXXX RENT PAYMENTS FOR HOLIDAY HOMES', 'H10', '-40.00'],
            ['2026-11-15', 'ONLINE INTL BJIOMXMLXXX RENT PAYMENTS FOR HOLIDAY HOMES', 'H11', '-40.00'],
            ['2026-10-15', 'BANK ALICIA BJIOMXMLXXX CORR BANK CHARGES', 'C10', '-25.00'],
            ['2026-11-15', 'BANK ALICIA BJIOMXMLXXX CORR BANK CHARGES', 'C11', '-25.00'],
            ['2026-10-15', 'ONLINE INTL ALICIA LOPEZ ARREDONDO RENT PAYMENTS', 'X10', '-918.50'],
            ['2026-11-15', 'ONLINE INTL ALICIA LOPEZ ARREDONDO RENT PAYMENTS', 'X11', '-918.50'],
            ['2026-10-20', 'ACCOUNT TRANSFER', 'A10', '-15900.00'],
            ['2026-11-20', 'ACCOUNT TRANSFER', 'A11', '-15900.00'],
            ['2026-10-15', 'IPP TRANSFER TO REVENUE GURU FZE', 'R10', '-3000.00'],
            ['2026-10-25', 'SWIFTSTAY TECHNOLOGIES LLC', 'S10', '-10000.00'],
            ['2026-10-26', 'DEWA BILL ONE OFF', 'D1', '-80.00'],
            ['2026-11-15', 'IPP TRANSFER TO REVENUE GURU FZE', 'R11', '-3000.00'],
            ['2026-11-25', 'SWIFTSTAY TECHNOLOGIES LLC', 'S11', '-10000.00'],
            ['2026-12-15', 'IPP TRANSFER TO REVENUE GURU FZE', 'R12', '-3000.00'],
        ]);

        $recurring = app(RecurringExpenses::class);
        $found = collect($recurring->detect())->keyBy('pattern');
        $this->assertTrue($found->has('SWIFTSTAY'));
        $this->assertSame(1000000, $found['SWIFTSTAY']['amount']);
        $this->assertSame(25, $found['SWIFTSTAY']['day']);
        $this->assertSame('6020', $found['SWIFTSTAY']['account']);
        $guru = $found->first(fn ($d) => str_contains($d['key'], 'REVENUE'));
        $this->assertNotNull($guru);
        $this->assertSame(15, $guru['day']);
        $this->assertFalse($found->contains(fn ($d) => str_contains($d['key'], 'DEWA')), 'a one-off is not recurring');
        $this->assertTrue($found['SWIFTSTAY']['known']);
        $this->assertFalse($guru['known'], 'an unnamed payee is only offered, not set up automatically');
        $this->assertSame(['REVENUE GURU', 'SWIFTSTAY'], $found->pluck('key')->sort()->values()->all(), 'owners, "PAYMENTS" and "ACCOUNT" are not bills');

        // The command sets up only the payees known by name; a dry run keeps nothing.
        $this->artisan('expenses:recurring-from-bank', ['--apply' => true, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, RecurringExpenseRule::count());

        $swift = $recurring->createRule(['name' => 'SwiftStay', 'pattern' => 'SWIFTSTAY', 'amount' => '10000.00', 'day' => 25, 'account' => '6020',
            'vat_treatment' => 'out_of_scope', 'first_month' => '2026-10'], $this->owner);
        $guruRule = $recurring->createRule(['name' => 'Revenue Guru', 'pattern' => $guru['pattern'], 'amount' => '3000.00', 'day' => 15, 'account' => '6070',
            'vat_treatment' => 'out_of_scope', 'first_month' => '2026-10'], $this->owner);

        // October: both are in the bank, not booked. Book everything found in the bank.
        $october = collect($recurring->month('2026-10')['rows'])->keyBy(fn ($r) => $r['rule']->id);
        $this->assertSame('in_bank', $october[$swift->id]['state']);
        $done = $recurring->bookAllFromBank($this->accountant, '2026-10');
        $this->assertCount(5, array_filter($done, fn ($d) => $d['error'] === null), json_encode($done));

        $october = collect($recurring->month('2026-10')['rows'])->keyBy(fn ($r) => $r['rule']->id);
        $this->assertSame('paid', $october[$swift->id]['state']);
        $this->assertTrue(BankLine::where('reference', 'S10')->sole()->isMatched());
        $expense = $october[$swift->id]['expense'];
        $this->assertSame('10000.00', $expense->gross);
        $this->assertTrue($october[$swift->id]['invoice_missing']);

        // December SwiftStay is not in the bank yet: Mark paid books and pays it in one step.
        $december = collect($recurring->month('2026-12')['rows'])->keyBy(fn ($r) => $r['rule']->id);
        $this->assertSame('upcoming', $december[$swift->id]['state']);
        $this->at('2026-12-26 09:00');
        $paid = $recurring->markPaid($swift, '2026-12', ['paid_on' => '2026-12-25', 'reference' => 'SWIFT-DEC', 'bank_account_id' => $single->id], $this->pdf('invoice.pdf'), $this->owner);
        $this->assertSame(CompanyExpense::POSTED, $paid->status);
        $this->assertSame('2026-12-25', $paid->paid_on->toDateString());
        $this->assertSame('paid', collect($recurring->month('2026-12')['rows'])->firstWhere('rule.id', $swift->id)['state']);

        // The daily run does not book December again.
        app(ExpenseService::class)->generateRecurring('2026-12-26');
        $this->assertSame(1, CompanyExpense::where('recurring_expense_rule_id', $swift->id)->where('supplier_invoice_no', "REC-{$swift->id}-2026-12")->count());

        // When the December statement arrives, the line is linked to the payment already recorded, not booked twice.
        $this->upload($single, Money::decimal(Money::fils(BankLine::where('bank_account_id', $single->id)->orderByDesc('booked_on')->orderByDesc('id')->value('running_balance'))), [
            ['2026-12-25', 'SWIFTSTAY TECHNOLOGIES LLC', 'S12', '-10000.00'],
        ], 'december.csv');
        $line = BankLine::where('reference', 'S12')->sole();
        $this->assertSame('suggested', $line->status);
        $this->assertSame("exp:{$paid->id}", ExpectedMovement::find($line->suggestion['parts'][0]['expected_id'])->key);

        $this->get(route('expenses.recurring', ['month' => '2026-12']))->assertOk()->assertSee('SwiftStay');
        $this->assertSame(1, Supplier::where('name', 'SwiftStay')->count());
    }
}
