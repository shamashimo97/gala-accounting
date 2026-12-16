<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Services\Expenses\MonthlyPayables;
use App\Support\AuditContext;
use Illuminate\Console\Command;

class PayablesMonthlyCommand extends Command
{
    protected $signature = 'payables:monthly {--month= : YYYY-MM, default last month} {--scheduled : Run as the scheduler}';

    protected $description = 'Work out last month\'s referral commissions and the self-billed cleaning invoice, as draft expenses with their statements';

    public function handle(MonthlyPayables $payables, AuditContext $audit): int
    {
        $month = $this->option('month') ?: MonthlyPayables::lastMonth();

        try {
            $results = $audit->runAs($this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console, fn () => $payables->run($month));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Payee', 'Kind', 'AED', 'Expense', 'Note'], array_map(fn ($r) => [$r['payee'], $r['kind'], $r['amount'], $r['expense'] ?? '', $r['skipped'] ?? 'draft created'], $results));

        return self::SUCCESS;
    }
}
