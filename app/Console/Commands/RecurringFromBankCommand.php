<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Enums\Role;
use App\Models\RecurringExpenseRule;
use App\Models\User;
use App\Services\Expenses\RecurringExpenses;
use App\Support\AuditContext;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecurringFromBankCommand extends Command
{
    protected $signature = 'expenses:recurring-from-bank
        {--narrations : List outgoing bank lines around the 15th and the 25th, to find each payee\'s bank words}
        {--apply : Set up monthly bills for the payees known by name (Hostaway, PriceLabs, SwiftStay) found on the statement}
        {--seed=* : Set up a monthly bill by hand: "Name|BANK WORDS|amount|day|account", e.g. "Revenue manager|JOHNDOE|3000|15|6070"}
        {--book : Book and match every bank line a monthly bill recognises that is not matched yet}
        {--from= : First month to book, YYYY-MM (default three months back)}
        {--dry-run : Show what would happen, then undo everything}';

    protected $description = 'Find monthly bills on the bank statement, set them up, and book past months from the bank (VAT out of scope, Owner 2026-12-16)';

    public function handle(RecurringExpenses $recurring, AuditContext $audit): int
    {
        $user = User::where('role', Role::SuperAdmin)->orderBy('id')->first();
        if ($user === null) {
            $this->error('No super admin to act as.');

            return self::FAILURE;
        }
        auth()->setUser($user);

        if ($this->option('narrations')) {
            $this->table(['Date', 'Amount', 'Status', 'Narration'], $recurring->narrations());

            return self::SUCCESS;
        }

        $found = $recurring->detect();
        $this->table(['Payee', 'Known', 'Bank words', 'Months', 'Usual amount', 'Day', 'Rule', 'Example'], array_map(fn ($d) => [
            $d['name'], $d['known'] ? 'yes' : 'no (confirm on screen)', $d['pattern'], implode(' ', $d['months']), Money::decimal($d['amount']), $d['day'],
            $d['rule']?->description ?? '—', $d['examples'][0] ?? '',
        ], $found));

        $dry = (bool) $this->option('dry-run');
        if ($dry) {
            $this->warn('Dry run: nothing below is kept.');
            DB::beginTransaction();
        }

        try {
            $audit->runAs(AuditSource::Console, function () use ($found, $recurring, $user) {
                if ($this->option('apply')) {
                    foreach (array_filter($found, fn ($d) => $d['known'] && $d['rule'] === null) as $d) {
                        $this->made($recurring->createRule([
                            'name' => $d['name'], 'pattern' => $d['pattern'], 'amount' => Money::decimal($d['amount']), 'day' => min(28, $d['day']),
                            'account' => $d['account'], 'country' => $d['country'], 'first_month' => $d['months'][0], 'vat_treatment' => 'out_of_scope',
                        ], $user));
                    }
                }

                foreach ($this->option('seed') as $seed) {
                    $parts = array_map('trim', explode('|', $seed));
                    if (count($parts) < 4) {
                        $this->error("Seed \"{$seed}\" needs Name|BANK WORDS|amount|day[|account].");

                        continue;
                    }
                    [$name, $words, $amount, $day] = $parts;
                    if (RecurringExpenseRule::where('bank_pattern', mb_strtoupper($words))->exists()) {
                        $this->line("{$name}: a monthly bill with bank words {$words} already exists.");

                        continue;
                    }
                    $this->made($recurring->createRule([
                        'name' => $name, 'pattern' => $words, 'amount' => $amount, 'day' => (int) $day, 'account' => $parts[4] ?? '6070',
                        'first_month' => $this->option('from') ?? '2026-10', 'vat_treatment' => 'out_of_scope',
                    ], $user));
                }

                if ($this->option('book')) {
                    $done = $recurring->bookAllFromBank($user, $this->option('from'));
                    foreach ($done as $d) {
                        $d['error'] ? $this->warn("{$d['rule']} {$d['month']}: {$d['error']}") : $this->info("{$d['rule']} {$d['month']}: booked {$d['expense']} and matched.");
                    }
                    $this->info(count(array_filter($done, fn ($d) => ! $d['error'])).' bill(s) booked from the bank.');
                }
            });
        } catch (Throwable $e) {
            if ($dry) {
                DB::rollBack();
            }
            throw $e;
        }

        if ($dry) {
            DB::rollBack();
            $this->warn('Dry run finished: everything above was undone.');
        }

        return self::SUCCESS;
    }

    private function made(RecurringExpenseRule $rule): void
    {
        $this->info("Monthly bill: {$rule->description}, AED {$rule->net}, due on the {$rule->due_day}, bank words {$rule->bank_pattern}.");
    }
}
