<?php

namespace Tests\Feature\Bank;

use App\Enums\Role;
use App\Mail\BankCycleReminderMail;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\Discrepancy;
use App\Models\ExpectedMovement;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Bank\BankCycles;
use App\Services\Bank\BankReports;
use App\Services\Ledger\LedgerReports;
use App\Services\Reconciliation\ReconciliationRunner;
use Carbon\CarbonImmutable;
use Database\Seeders\BankDemoSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class BankDemoAndControlsTest extends TestCase
{
    use BuildsBank, RefreshDatabase;

    public function test_the_demo_month_is_uploaded_matched_reconciled_to_zero_locked_and_exported_in_the_audit_pack(): void
    {
        Storage::fake('local');
        Storage::fake('documents');
        $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00', 'Asia/Dubai'));
        $this->seed(BankDemoSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00', 'Asia/Dubai'));

        // Three channels, nine stays, two accounts.
        $this->assertSame(9, Reservation::count());
        $this->assertEqualsCanonicalizing(['airbnb', 'booking_com', 'expedia'], Reservation::with('channel')->get()->pluck('channel.code')->unique()->values()->all());
        [$client, $operating] = [BankAccount::where('type', 'client_money')->sole(), BankAccount::where('type', 'operating')->sole()];

        // [RULE] October: every cycle of every account locked, every line matched, the bank equal to the ledger to the fil.
        $october = BankCycle::where('period', '2026-10')->get();
        $this->assertSame([6, ['locked']], [$october->count(), $october->pluck('status')->unique()->all()]);
        $this->assertSame(0, BankLine::whereDate('booked_on', '<=', '2026-10-31')->where('status', '!=', 'matched')->count());
        $reports = app(BankReports::class);
        foreach ([$client, $operating] as $account) {
            $r = $reports->reconciliation($account, '2026-10-01', '2026-10-31');
            $this->assertTrue($r['reconciled'], $account->name.' '.json_encode(['diff' => $r['difference_fils'], 'unposted' => $r['unposted_fils'], 'outstanding' => $r['outstanding_fils']]));
            $this->assertSame([$r['bank_aed_fils'], true], [$r['ledger_fils'], $r['locked']]);
            $this->assertSame($r['closing_fils'], app(LedgerReports::class)->balance('gala', $account->glCode(), null, '2026-10-31'));
        }
        $this->assertSame([], app(BankCycles::class)->monthBlockers('2026-10'));

        // The matching methods all had their turn: reference, payout batch, amount and date, a recorded payout linked, a rule.
        $methods = BankLine::whereDate('booked_on', '<=', '2026-10-31')->pluck('match_method')->unique()->all();
        foreach (['reference', 'amount_date', 'rule', 'manual'] as $method) {
            $this->assertContains($method, $methods);
        }

        // November C1 is left open: a short-paid Expedia payout, a transfer pair and a deposit nobody expected.
        $open = BankLine::where('status', '!=', 'matched')->get();
        $this->assertSame(6, $open->count());
        $this->assertSame('short_payment', $open->firstWhere('reference', 'EXPD-551870')->suggestion['variances'][0]['category']);
        $this->assertSame('transfer', $open->firstWhere('description', 'TRANSFER TO OPERATING ACCOUNT FEES OCT')->match_method);
        $this->assertNull($open->firstWhere('reference', 'CD-0442')->suggestion);

        // The audit pack carries the bank: reconciliation statements, cycles, the files as uploaded, and the reports.
        $response = $this->actingAs($this->userWithRole(Role::SuperAdmin))->post(route('audit-pack.export'), ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->getFile()->getPathname()));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i));
        foreach (['bank/reconciliation/enbd-client-money_2026-10-01_to_2026-10-31.pdf', 'bank/reconciliation/enbd-operating_2026-10-01_to_2026-10-31.xlsx', 'bank/cycles.csv',
            'bank/statements/statements.csv', 'bank/expected-vs-received.csv', 'bank/ota-ageing.csv', 'bank/income-audit.csv', 'bank/missing-money.csv', 'bank/variances.csv'] as $file) {
            $this->assertContains($file, $names->all());
        }
        $this->assertSame(6, $names->filter(fn ($n) => str_starts_with($n, 'bank/statements/') && str_ends_with($n, '.csv') && ! str_ends_with($n, 'statements.csv'))->count());
        $this->assertSame(7, substr_count($zip->getFromName('bank/cycles.csv'), ',"Locked","')); // the heading and the six October cycles
        $this->assertStringNotContainsString('AE0703312345678901', $zip->getFromName('bank/cycles.csv'));
        $this->assertStringContainsString('bank/cycles.csv', $zip->getFromName('manifest.csv'));
        $zip->close();

        // Seeding twice does nothing.
        $this->seed(BankDemoSeeder::class);
        $this->assertSame(9, Reservation::count());
    }

    public function test_a_reminder_goes_out_on_the_day_a_cycle_ends_and_again_when_it_is_overdue(): void
    {
        $this->setUpBank();
        Mail::fake();
        $admin = $this->owner;
        $this->userWithRole(Role::Operations);

        $this->at('2026-10-09 08:00');
        $this->artisan('bank:remind')->expectsOutputToContain('No bank statement reminder is due')->assertSuccessful();
        Mail::assertNothingSent();

        // [RULE] Reminder on the cycle end date, to accountants and the Owner only.
        $this->at('2026-10-10 08:00');
        $this->artisan('bank:remind')->assertSuccessful();
        Mail::assertSent(BankCycleReminderMail::class, 1);
        Mail::assertSent(BankCycleReminderMail::class, fn ($mail) => $mail->hasTo($this->accountant->email) && $mail->hasTo($admin->email) && $mail->cycles->count() === 2
            && ! $mail->hasTo(User::where('role', Role::Operations)->value('email')));

        // Not every day.
        $this->at('2026-10-12 08:00');
        $this->artisan('bank:remind')->assertSuccessful();
        Mail::assertSent(BankCycleReminderMail::class, 1);

        // [RULE] Overdue = no upload within 3 days of the cycle end: one more reminder, and it shows on the dashboard.
        $this->at('2026-10-14 08:00');
        $this->artisan('bank:remind')->assertSuccessful();
        Mail::assertSent(BankCycleReminderMail::class, 2);
        Mail::assertSent(BankCycleReminderMail::class, fn ($mail) => $mail->cycles->every(fn ($c) => $c['overdue']) && str_contains($mail->envelope()->subject, 'overdue'));
        $this->get(route('dashboard'))->assertOk()->assertSee('Bank cycles due')->assertSee('2 overdue');

        // An uploaded cycle is not reminded again; the scheduler runs the command every morning.
        $this->upload($this->operating, '10000.00', [['2026-10-03', 'FEE', '', '-25.00']]);
        app(BankCycles::class)->confirmNoMovement($this->cycle($this->client, '2026-10', 1), '0.00', $this->accountant);
        $this->at('2026-10-18 08:00');
        $this->artisan('bank:remind')->assertSuccessful();
        Mail::assertSent(BankCycleReminderMail::class, 2);
        $this->assertNotNull(collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'bank:remind')));
    }

    public function test_the_nightly_checks_raise_unexplained_lines_missing_money_and_overdue_statements_and_clear_them_again(): void
    {
        $this->setUpBank();
        $stay = $this->stay(9001);
        $this->at('2026-10-11 09:00');
        $this->upload($this->client, '0.00', [['2026-10-09', 'CASH DEPOSIT', 'CD-1', '500.00']]);

        $this->at('2026-10-30 04:00');
        $run = app(ReconciliationRunner::class)->run();
        $types = Discrepancy::active()->where('check_code', 'bank')->pluck('type')->countBy()->all();
        $this->assertSame(1, $types['bank_unmatched']);     // the deposit nobody explained
        $this->assertSame(1, $types['missing_money']);      // Airbnb never paid reservation 9001
        $this->assertGreaterThanOrEqual(2, $types['bank_cycle_overdue']);
        $this->assertSame('problems', $run->results['bank']['status']);
        $this->assertSame($stay->id, Discrepancy::active()->where('type', 'missing_money')->sole()->reservation_id);

        // The money arrives and the deposit is explained: both close by themselves on the next run.
        $this->upload($this->client, '500.00', [['2026-10-29', 'AIRBNB HM9001', 'TT1', '2006.00']], 'late.csv');
        $this->matching()->confirm($this->line($this->client, '2006.00'), null, $this->accountant);
        $this->matching()->confirm($this->line($this->client, '500.00'), ['explanations' => [['category' => 'owner_contribution', 'landlord_id' => $stay->property()->landlord_id, 'note' => 'Top-up']]], $this->accountant);
        app(ReconciliationRunner::class)->run();

        $this->assertSame(0, Discrepancy::active()->whereIn('type', ['bank_unmatched', 'missing_money'])->count());
        $this->assertSame('matched', ExpectedMovement::where('reservation_id', $stay->id)->sole()->status);

        // The reservation page shows the bank line, its file and cycle; the landlord page shows received against expected.
        $this->get(route('reservations.show', $stay))->assertOk()->assertSee('S4 · Channel payout on the bank')->assertSee('late.csv')->assertSee('2026-10 C3');
        $this->get(route('landlords.show', $stay->property()->landlord))->assertOk()->assertSee('Bank: received against expected')->assertSee('2,006.00');
    }
}
