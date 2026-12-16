<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Enums\Role;
use App\Models\User;
use App\Services\Expenses\RecurringExpenses;
use App\Support\AuditContext;
use App\Support\Money;
use Illuminate\Console\Command;

class RecurringFromBankCommand extends Command
{
    protected $signature = 'expenses:recurring-from-bank
        {--apply : Set up a monthly bill for every repeating payee found (VAT: reverse charge outside the UAE, out of scope inside)}
        {--book : Book and match every bank line a monthly bill recognises that is not booked yet}
        {--from= : First month to book, YYYY-MM (default three months back)}';

    protected $description = 'Find repeating payments on the bank statement, set them up as monthly bills, and book past months from the bank';

    public function handle(RecurringExpenses $recurring, AuditContext $audit): int
    {
        $user = User::where('role', Role::SuperAdmin)->orderBy('id')->first();
        if ($user === null) {
            $this->error('No super admin to act as.');

            return self::FAILURE;
        }
        auth()->setUser($user);

        $found = $recurring->detect();
        $this->table(['Payee', 'Bank words', 'Months', 'Usual amount', 'Day', 'Rule'], array_map(fn ($d) => [
            $d['name'], $d['pattern'], implode(' ', $d['months']), Money::decimal($d['amount']), $d['day'], $d['rule']?->description ?? '—',
        ], $found));

        if ($this->option('apply')) {
            $audit->runAs(AuditSource::Console, function () use ($found, $recurring, $user) {
                foreach (array_filter($found, fn ($d) => $d['rule'] === null) as $d) {
                    $rule = $recurring->createRule([
                        'name' => $d['name'], 'pattern' => $d['pattern'], 'amount' => Money::decimal($d['amount']), 'day' => min(28, $d['day']),
                        'account' => $d['account'], 'country' => $d['country'], 'first_month' => $d['months'][0],
                        'vat_treatment' => $d['country'] === 'AE' ? 'out_of_scope' : 'reverse_charge_import_services',
                    ], $user);
                    $this->info("Monthly bill set up: {$rule->description}, due on the {$rule->due_day}, bank words {$rule->bank_pattern}.");
                }
            });
        }

        if ($this->option('book')) {
            $done = $audit->runAs(AuditSource::Console, fn () => $recurring->bookAllFromBank($user, $this->option('from')));
            foreach ($done as $d) {
                $d['error'] ? $this->warn("{$d['rule']} {$d['month']}: {$d['error']}") : $this->info("{$d['rule']} {$d['month']}: booked {$d['expense']} and matched.");
            }
            $this->info(count(array_filter($done, fn ($d) => ! $d['error'])).' bill(s) booked from the bank.');
        }

        return self::SUCCESS;
    }
}
