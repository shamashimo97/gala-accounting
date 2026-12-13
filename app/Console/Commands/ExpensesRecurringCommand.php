<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Services\Expenses\ExpenseService;
use App\Support\AuditContext;
use Illuminate\Console\Command;

class ExpensesRecurringCommand extends Command
{
    protected $signature = 'expenses:recurring {--scheduled : Run as the scheduler}';

    protected $description = 'Create a draft expense for every recurring bill that has fallen due (each still needs its invoice)';

    public function handle(ExpenseService $expenses, AuditContext $audit): int
    {
        $created = $audit->runAs($this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console, fn () => $expenses->generateRecurring());

        $this->info(count($created).' draft expense(s) created.');

        return self::SUCCESS;
    }
}
